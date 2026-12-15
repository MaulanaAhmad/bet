<?php
// Logika taruhan & data halaman pemain (tanpa HTML), supaya bisa dites langsung.

require_once __DIR__ . '/db.php';

/**
 * Pasang taruhan. Mengembalikan id taruhan, atau melempar AppError.
 * Semua pengecekan (bagian 7 SPEC) dilakukan DI DALAM transaction yang sama dengan insert,
 * supaya klik ganda / request bersamaan tidak bisa membuat saldo minus.
 *
 * @param mixed $amount_raw nilai mentah dari request (int atau string angka)
 */
function place_bet(int $player_id, int $question_id, int $option_id, $amount_raw): int
{
    // Nominal: wajib bilangan bulat positif (tolak desimal, minus, "1e3", dsb.)
    if (is_int($amount_raw)) {
        $amount = $amount_raw;
    } elseif (is_string($amount_raw) && preg_match('/^\d{1,12}$/', trim($amount_raw))) {
        $amount = (int) trim($amount_raw);
    } else {
        throw new AppError('Nominal harus bilangan bulat.');
    }
    if ($amount <= 0) {
        throw new AppError('Nominal harus lebih dari 0.');
    }

    return db_tx_immediate(function (PDO $pdo) use ($player_id, $question_id, $option_id, $amount) {
        $stmt = $pdo->prepare('SELECT * FROM questions WHERE id = ?');
        $stmt->execute([$question_id]);
        $q = $stmt->fetch();
        if (!$q) {
            throw new AppError('Pertanyaan tidak ditemukan.');
        }
        if ($q['status'] !== 'open') {
            throw new AppError('Pertanyaan ini tidak sedang dibuka untuk tebakan.');
        }
        if (now() >= $q['closes_at']) { // waktu SERVER, bukan waktu HP
            throw new AppError('Waktu tebakan untuk pertanyaan ini sudah ditutup.');
        }

        $stmt = $pdo->prepare('SELECT id FROM options WHERE id = ? AND question_id = ?');
        $stmt->execute([$option_id, $question_id]);
        if (!$stmt->fetch()) {
            throw new AppError('Pilihan tidak valid untuk pertanyaan ini.');
        }

        if ($amount < (int) $q['min_bet']) {
            throw new AppError('Minimal tebakan ' . fmt_points((int) $q['min_bet']) . ' poin.');
        }
        $balance = get_balance($player_id, $pdo);
        if ($amount > $balance) {
            throw new AppError('Saldo tidak cukup. Saldo kamu ' . fmt_points($balance) . ' poin.');
        }

        $pdo->prepare('INSERT INTO bets (player_id, question_id, option_id, amount, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$player_id, $question_id, $option_id, $amount, now()]);
        $bet_id = (int) $pdo->lastInsertId();
        add_transaction($pdo, $player_id, -$amount, 'bet', null, $bet_id, $question_id, null);
        return $bet_id;
    });
}

/**
 * Pertanyaan untuk halaman pemain (tanpa draft), dengan opsi, total pool,
 * total per opsi, dan taruhan milik pemain ini saja (taruhan orang lain tidak dikirim).
 */
function player_questions(int $player_id): array
{
    $pdo = db();
    $questions = $pdo->query(
        "SELECT q.id, q.title, q.type, q.status, q.closes_at, q.min_bet, q.settled_at,
                (SELECT COALESCE(SUM(amount), 0) FROM bets b WHERE b.question_id = q.id) AS total_pool
         FROM questions q
         WHERE q.status IN ('open', 'closed', 'settled', 'void')
         ORDER BY q.closes_at, q.id"
    )->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT o.id, o.question_id, o.label, o.is_winner,
                COALESCE(SUM(b.amount), 0) AS stake,
                COALESCE(SUM(CASE WHEN b.player_id = ? THEN b.amount END), 0) AS my_stake
         FROM options o
         JOIN questions q ON q.id = o.question_id AND q.status <> 'draft'
         LEFT JOIN bets b ON b.option_id = o.id
         GROUP BY o.id
         ORDER BY o.id"
    );
    $stmt->execute([$player_id]);
    $by_q = [];
    foreach ($stmt as $o) {
        $by_q[$o['question_id']][] = [
            'id'        => (int) $o['id'],
            'label'     => $o['label'],
            'stake'     => (int) $o['stake'],
            'my_stake'  => (int) $o['my_stake'],
            'is_winner' => (int) $o['is_winner'] === 1,
        ];
    }

    $now = now();
    $out = [];
    foreach ($questions as $q) {
        // "open" tapi waktu tutup sudah lewat -> bagi pemain dianggap menunggu hasil.
        $phase = match ($q['status']) {
            'open'    => $q['closes_at'] > $now ? 'open' : 'waiting',
            'closed'  => 'waiting',
            'settled' => 'settled',
            'void'    => 'void',
        };
        $out[] = [
            'id'           => (int) $q['id'],
            'title'        => $q['title'],
            'type'         => $q['type'],
            'phase'        => $phase,
            'closes_at'    => fmt_datetime($q['closes_at']),
            'closes_ts'    => strtotime($q['closes_at']),
            'min_bet'      => (int) $q['min_bet'],
            'total_pool'   => (int) $q['total_pool'],
            'options'      => $by_q[$q['id']] ?? [],
        ];
    }
    return $out;
}

/**
 * Taruhan milik pemain + status:
 *   menunggu      : pertanyaan belum diselesaikan
 *   menang        : ada transaksi payout untuk taruhan ini (payout = jumlahnya)
 *   dikembalikan  : ada transaksi refund untuk taruhan ini
 *   kalah         : pertanyaan sudah settled, tanpa payout/refund
 * Status dibaca dari ledger, jadi otomatis benar setelah settle di Tahap 5.
 */
function my_bets(int $player_id): array
{
    $stmt = db()->prepare(
        "SELECT b.id, b.question_id, b.amount, b.created_at, q.title, q.status, o.label,
                (SELECT COALESCE(SUM(t.amount), 0) FROM point_transactions t
                  WHERE t.ref_bet_id = b.id AND t.type = 'payout') AS payout,
                (SELECT COUNT(*) FROM point_transactions t
                  WHERE t.ref_bet_id = b.id AND t.type = 'refund') AS refunded
         FROM bets b
         JOIN questions q ON q.id = b.question_id
         JOIN options o ON o.id = b.option_id
         WHERE b.player_id = ?
         ORDER BY b.id DESC"
    );
    $stmt->execute([$player_id]);
    $out = [];
    foreach ($stmt as $b) {
        $payout = (int) $b['payout'];
        if ((int) $b['refunded'] > 0) {
            $status = 'dikembalikan';
        } elseif ($payout > 0) {
            $status = 'menang';
        } elseif ($b['status'] === 'settled') {
            $status = 'kalah';
        } else {
            $status = 'menunggu';
        }
        $out[] = [
            'id'             => (int) $b['id'],
            'question_id'    => (int) $b['question_id'],
            'question_title' => $b['title'],
            'option_label'   => $b['label'],
            'amount'         => (int) $b['amount'],
            'created_at'     => fmt_datetime($b['created_at']),
            'status'         => $status,
            'payout'         => $payout,
        ];
    }
    return $out;
}

/** Semua data yang dibutuhkan halaman pemain, dalam satu paket (untuk index.php & api.php). */
function player_state(array $me): array
{
    return [
        'ok'        => true,
        'me'        => ['id' => $me['id'], 'name' => $me['name'], 'is_admin' => $me['is_admin'] === 1],
        'balance'   => get_balance($me['id']),
        'server_ts' => time(),
        'questions' => player_questions($me['id']),
        'bets'      => my_bets($me['id']),
        'leaderboard' => leaderboard(),
        'history'   => point_history($me['id']),
    ];
}

/**
 * Leaderboard: pemain biasa (admin tidak ikut), urut saldo terbesar.
 * Peringkat sama untuk saldo sama (1, 2, 2, 4).
 */
function leaderboard(): array
{
    $rows = db()->query(
        'SELECT p.id, p.name, COALESCE(SUM(t.amount), 0) AS balance
         FROM players p LEFT JOIN point_transactions t ON t.player_id = p.id
         WHERE p.is_admin = 0
         GROUP BY p.id
         ORDER BY balance DESC, p.name COLLATE NOCASE'
    )->fetchAll();
    $out = [];
    $rank = 0;
    $prev = null;
    foreach ($rows as $i => $r) {
        $balance = (int) $r['balance'];
        if ($balance !== $prev) {
            $rank = $i + 1;
            $prev = $balance;
        }
        $out[] = ['rank' => $rank, 'id' => (int) $r['id'], 'name' => $r['name'], 'balance' => $balance];
    }
    return $out;
}

/** Riwayat poin satu pemain dari ledger, terbaru dulu, dengan saldo setelah tiap transaksi. */
function point_history(int $player_id): array
{
    $stmt = db()->prepare(
        'SELECT t.id, t.amount, t.type, t.note, t.created_at, q.title AS question_title, o.label AS option_label
         FROM point_transactions t
         LEFT JOIN questions q ON q.id = t.ref_question_id
         LEFT JOIN bets b ON b.id = t.ref_bet_id
         LEFT JOIN options o ON o.id = b.option_id
         WHERE t.player_id = ?
         ORDER BY t.id'
    );
    $stmt->execute([$player_id]);
    $labels = ['initial' => 'Saldo awal', 'bet' => 'Tebakan', 'payout' => 'Menang', 'refund' => 'Dikembalikan',
               'bonus' => 'Bonus', 'adjustment' => 'Koreksi'];
    $running = 0;
    $out = [];
    foreach ($stmt as $t) {
        $running += (int) $t['amount'];
        // Keterangan: catatan transaksi; untuk tebakan pakai judul pertanyaan + pilihan.
        $desc = $t['type'] === 'bet'
            ? trim(($t['question_title'] ?? '') . ' → ' . ($t['option_label'] ?? ''))
            : ($t['note'] ?? '');
        $out[] = [
            'id'         => (int) $t['id'],
            'type'       => $t['type'],
            'type_label' => $labels[$t['type']] ?? $t['type'],
            'amount'     => (int) $t['amount'],
            'desc'       => $desc,
            'balance'    => $running,
            'created_at' => fmt_datetime($t['created_at']),
        ];
    }
    return array_reverse($out);
}
