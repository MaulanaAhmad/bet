<?php
// Settle (pembagian pool parimutuel), refund, dan void. Tanpa HTML, supaya bisa dites langsung.
//
//   total_pool    = jumlah semua taruhan di pertanyaan
//   winning_stake = jumlah taruhan di opsi pemenang (multi / seri: semua opsi pemenang digabung)
//   payout        = floor(amount * total_pool / winning_stake)   (hitung integer murni, tanpa float)
//   winning_stake = 0 -> semua taruhan dikembalikan (refund)
//   sisa pembulatan dibiarkan hilang, dicatat di settle_logs.remainder

require_once __DIR__ . '/db.php';

/**
 * Hitung hasil settle TANPA menyimpan apa pun. Dipakai untuk preview DAN untuk settle sungguhan,
 * sehingga angka di preview pasti sama dengan yang dibayarkan.
 */
function compute_settlement(PDO $pdo, int $question_id, array $winner_ids): array
{
    $stmt = $pdo->prepare('SELECT * FROM questions WHERE id = ?');
    $stmt->execute([$question_id]);
    $q = $stmt->fetch();
    if (!$q) {
        throw new AppError('Pertanyaan tidak ditemukan.');
    }

    $stmt = $pdo->prepare('SELECT id, label FROM options WHERE question_id = ? ORDER BY id');
    $stmt->execute([$question_id]);
    $options = array_column($stmt->fetchAll(), 'label', 'id');

    $winner_ids = array_values(array_unique(array_map('intval', $winner_ids)));
    if (!$winner_ids) {
        throw new AppError('Centang minimal satu opsi pemenang.');
    }
    foreach ($winner_ids as $wid) {
        if (!isset($options[$wid])) {
            throw new AppError('Opsi pemenang tidak valid untuk pertanyaan ini.');
        }
    }

    $stmt = $pdo->prepare(
        'SELECT b.id, b.player_id, b.option_id, b.amount, p.name AS player_name
         FROM bets b JOIN players p ON p.id = b.player_id
         WHERE b.question_id = ? ORDER BY b.id'
    );
    $stmt->execute([$question_id]);
    $bets = $stmt->fetchAll();

    $is_winner     = array_fill_keys($winner_ids, true);
    $total_pool    = 0;
    $winning_stake = 0;
    foreach ($bets as $b) {
        $total_pool += (int) $b['amount'];
        if (isset($is_winner[(int) $b['option_id']])) {
            $winning_stake += (int) $b['amount'];
        }
    }
    $mode = $winning_stake > 0 ? 'payout' : 'refund';

    $rows = [];
    $players = [];
    $total_paid = 0;
    foreach ($bets as $b) {
        $amount = (int) $b['amount'];
        $won    = isset($is_winner[(int) $b['option_id']]);
        if ($mode === 'refund') {
            $credit = $amount;
        } else {
            $credit = $won ? intdiv($amount * $total_pool, $winning_stake) : 0;
        }
        $total_paid += $credit;
        $rows[] = [
            'bet_id'      => (int) $b['id'],
            'player_id'   => (int) $b['player_id'],
            'player_name' => $b['player_name'],
            'option'      => $options[(int) $b['option_id']],
            'amount'      => $amount,
            'won'         => $won,
            'credit'      => $credit,
        ];
        $pid = (int) $b['player_id'];
        $players[$pid] ??= ['player_id' => $pid, 'player_name' => $b['player_name'], 'staked' => 0, 'credit' => 0];
        $players[$pid]['staked'] += $amount;
        $players[$pid]['credit'] += $credit;
    }
    usort($players, fn($a, $b) => $b['credit'] <=> $a['credit'] ?: strcasecmp($a['player_name'], $b['player_name']));

    return [
        'question'      => $q,
        'winner_ids'    => $winner_ids,
        'winner_labels' => array_map(fn($id) => $options[$id], $winner_ids),
        'mode'          => $mode,                 // payout | refund
        'total_pool'    => $total_pool,
        'winning_stake' => $winning_stake,
        'total_paid'    => $total_paid,
        'remainder'     => $total_pool - $total_paid,
        'bet_count'     => count($bets),
        'multi_winner_single' => $q['type'] === 'single' && count($winner_ids) > 1,
        'bets'          => $rows,
        'players'       => array_values($players),
    ];
}

/**
 * Settle pertanyaan (hanya dari status 'closed'). Atomik & tidak bisa dua kali.
 * $expect = ['bet_count' => .., 'total_pool' => ..] dari preview; kalau berbeda, ditolak.
 */
function settle_question(int $question_id, array $winner_ids, ?int $admin_id = null, ?array $expect = null): array
{
    return db_tx_immediate(function (PDO $pdo) use ($question_id, $winner_ids, $admin_id, $expect) {
        $s = compute_settlement($pdo, $question_id, $winner_ids);
        $q = $s['question'];

        if ($q['status'] === 'settled') {
            throw new AppError('Pertanyaan ini sudah di-settle. Settle tidak bisa dijalankan dua kali.');
        }
        if ($q['status'] !== 'closed') {
            throw new AppError('Hanya pertanyaan berstatus "Ditutup" yang bisa di-settle. Tutup dulu pertanyaannya.');
        }
        if ($expect !== null
            && ((int) $expect['bet_count'] !== $s['bet_count'] || (int) $expect['total_pool'] !== $s['total_pool'])) {
            throw new AppError('Data taruhan berubah sejak preview. Lihat preview lagi sebelum konfirmasi.');
        }

        // Kunci status lebih dulu: kalau ada proses lain yang sudah settle, berhenti di sini.
        $now  = now();
        $stmt = $pdo->prepare("UPDATE questions SET status = 'settled', settled_at = ? WHERE id = ? AND status = 'closed'");
        $stmt->execute([$now, $question_id]);
        if ($stmt->rowCount() !== 1) {
            throw new AppError('Pertanyaan ini sudah di-settle. Settle tidak bisa dijalankan dua kali.');
        }

        $pdo->prepare('UPDATE options SET is_winner = 0 WHERE question_id = ?')->execute([$question_id]);
        $mark = $pdo->prepare('UPDATE options SET is_winner = 1 WHERE id = ? AND question_id = ?');
        foreach ($s['winner_ids'] as $wid) {
            $mark->execute([$wid, $question_id]);
        }

        foreach ($s['bets'] as $b) {
            if ($s['mode'] === 'refund') {
                add_transaction($pdo, $b['player_id'], $b['credit'], 'refund',
                    'Dikembalikan: tidak ada yang memilih jawaban benar', $b['bet_id'], $question_id, $admin_id);
            } elseif ($b['credit'] > 0) {
                add_transaction($pdo, $b['player_id'], $b['credit'], 'payout',
                    'Menang: ' . $q['title'], $b['bet_id'], $question_id, $admin_id);
            }
        }

        $pdo->prepare('INSERT INTO settle_logs (question_id, action, total_pool, winning_stake, total_paid, remainder,
                                                bet_count, note, created_by, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$question_id, $s['mode'] === 'refund' ? 'refund' : 'settle', $s['total_pool'], $s['winning_stake'],
                       $s['total_paid'], $s['remainder'], $s['bet_count'],
                       'Pemenang: ' . implode(', ', $s['winner_labels']), $admin_id, $now]);
        return $s;
    });
}

/** Void: batalkan pertanyaan (open/closed), semua taruhan dikembalikan. Alasan wajib. */
function void_question(int $question_id, string $reason, ?int $admin_id = null): array
{
    $reason = trim(preg_replace('/\s+/u', ' ', $reason));
    if ($reason === '') {
        throw new AppError('Alasan pembatalan wajib diisi.');
    }
    if (mb_strlen($reason) > 200) {
        throw new AppError('Alasan maksimal 200 karakter.');
    }

    return db_tx_immediate(function (PDO $pdo) use ($question_id, $reason, $admin_id) {
        $stmt = $pdo->prepare('SELECT * FROM questions WHERE id = ?');
        $stmt->execute([$question_id]);
        $q = $stmt->fetch();
        if (!$q) {
            throw new AppError('Pertanyaan tidak ditemukan.');
        }
        if (!in_array($q['status'], ['open', 'closed'], true)) {
            $why = ['draft' => 'Pertanyaan draft cukup dihapus saja.',
                    'settled' => 'Pertanyaan sudah di-settle (final).',
                    'void' => 'Pertanyaan ini sudah dibatalkan.'][$q['status']] ?? '';
            throw new AppError("Pertanyaan ini tidak bisa dibatalkan. $why");
        }

        $now  = now();
        $stmt = $pdo->prepare("UPDATE questions SET status = 'void', settled_at = ? WHERE id = ? AND status = ?");
        $stmt->execute([$now, $question_id, $q['status']]);
        if ($stmt->rowCount() !== 1) {
            throw new AppError('Status pertanyaan baru saja berubah. Muat ulang halaman.');
        }

        $stmt = $pdo->prepare('SELECT id, player_id, amount FROM bets WHERE question_id = ? ORDER BY id');
        $stmt->execute([$question_id]);
        $total = 0;
        $count = 0;
        foreach ($stmt->fetchAll() as $b) {
            add_transaction($pdo, (int) $b['player_id'], (int) $b['amount'], 'refund',
                'Dibatalkan: ' . $reason, (int) $b['id'], $question_id, $admin_id);
            $total += (int) $b['amount'];
            $count++;
        }

        $pdo->prepare('INSERT INTO settle_logs (question_id, action, total_pool, winning_stake, total_paid, remainder,
                                                bet_count, note, created_by, created_at)
                       VALUES (?, \'void\', ?, 0, ?, 0, ?, ?, ?, ?)')
            ->execute([$question_id, $total, $total, $count, $reason, $admin_id, $now]);
        return ['total_refund' => $total, 'bet_count' => $count];
    });
}

/** Log settle/void terakhir per pertanyaan (untuk ditampilkan di admin). */
function settle_logs_by_question(): array
{
    $rows = db()->query('SELECT * FROM settle_logs ORDER BY id')->fetchAll();
    return array_column($rows, null, 'question_id');
}
