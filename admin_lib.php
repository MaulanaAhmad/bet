<?php
// Logika admin (tanpa HTML), supaya bisa dites langsung dari CLI.
// Setiap kesalahan input dilempar sebagai AppError berisi pesan untuk pengguna.

require_once __DIR__ . '/db.php';

// ================================================================ Validasi umum

function valid_name(string $name, string $what = 'Nama'): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    if ($name === '') {
        throw new AppError("$what wajib diisi.");
    }
    if (mb_strlen($name) > 50) {
        throw new AppError("$what maksimal 50 karakter.");
    }
    return $name;
}

function valid_pin(string $pin): string
{
    if (!preg_match('/^\d{4}$/', $pin)) {
        throw new AppError('PIN harus 4 digit angka.');
    }
    return $pin;
}

/** Terima "2026-12-20T18:00" (input datetime-local) atau "2026-12-20 18:00[:00]". */
function valid_datetime(string $value): string
{
    $value = str_replace('T', ' ', trim($value));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
        $dt = DateTime::createFromFormat('!' . $fmt, $value);
        if ($dt && $dt->format($fmt) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    throw new AppError('Waktu tutup tidak valid.');
}

// ================================================================ Pemain

/** Tambah pemain + transaksi saldo awal 100.000 dalam satu DB transaction. */
function create_player(string $name, string $pin, ?int $admin_id = null): int
{
    $name = valid_name($name, 'Nama pemain');
    $pin  = valid_pin($pin);
    $pdo  = db();
    $pdo->beginTransaction();
    try {
        assert_player_name_free($pdo, $name);
        $pdo->prepare('INSERT INTO players (name, pin_hash, is_admin, created_at) VALUES (?, ?, 0, ?)')
            ->execute([$name, password_hash($pin, PASSWORD_DEFAULT), now()]);
        $id = (int) $pdo->lastInsertId();
        add_transaction($pdo, $id, INITIAL_POINTS, 'initial', 'Saldo awal', null, null, $admin_id);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function assert_player_name_free(PDO $pdo, string $name, int $except_id = 0): void
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM players WHERE name = ? AND id <> ?'); // NOCASE
    $stmt->execute([$name, $except_id]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new AppError("Nama \"$name\" sudah dipakai.");
    }
}

function rename_player(int $id, string $name): void
{
    $name = valid_name($name, 'Nama pemain');
    $pdo  = db();
    find_or_fail($pdo, 'players', $id, 'Pemain');
    assert_player_name_free($pdo, $name, $id);
    $pdo->prepare('UPDATE players SET name = ? WHERE id = ?')->execute([$name, $id]);
}

function reset_pin(int $id, string $pin): void
{
    $pin = valid_pin($pin);
    $pdo = db();
    find_or_fail($pdo, 'players', $id, 'Pemain');
    $pdo->prepare('UPDATE players SET pin_hash = ? WHERE id = ?')
        ->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
}

/** Ambil satu baris berdasarkan id, atau lempar AppError. $table hanya dari kode, bukan input. */
function find_or_fail(PDO $pdo, string $table, int $id, string $what): array
{
    $stmt = $pdo->prepare("SELECT * FROM $table WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new AppError("$what tidak ditemukan.");
    }
    return $row;
}

// ================================================================ Pelari

function save_runner(?int $id, string $name, string $category, string $bib): int
{
    $name     = valid_name($name, 'Nama pelari');
    $category = mb_substr(trim($category), 0, 20);
    $bib      = mb_substr(trim($bib), 0, 20);
    $pdo      = db();
    if ($id === null) {
        $pdo->prepare('INSERT INTO runners (name, category, bib) VALUES (?, ?, ?)')
            ->execute([$name, $category === '' ? null : $category, $bib === '' ? null : $bib]);
        return (int) $pdo->lastInsertId();
    }
    find_or_fail($pdo, 'runners', $id, 'Pelari');
    $pdo->prepare('UPDATE runners SET name = ?, category = ?, bib = ? WHERE id = ?')
        ->execute([$name, $category === '' ? null : $category, $bib === '' ? null : $bib, $id]);
    return $id;
}

/** Hapus pelari, hanya jika belum dipakai di opsi mana pun. */
function delete_runner(int $id): void
{
    $pdo = db();
    find_or_fail($pdo, 'runners', $id, 'Pelari');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM options WHERE runner_id = ?');
    $stmt->execute([$id]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new AppError('Pelari ini sudah dipakai di pertanyaan, tidak bisa dihapus.');
    }
    $pdo->prepare('DELETE FROM runners WHERE id = ?')->execute([$id]);
}

function list_runners(): array
{
    return db()->query('SELECT * FROM runners ORDER BY category COLLATE NOCASE, name COLLATE NOCASE')->fetchAll();
}

function list_categories(): array
{
    return db()->query("SELECT DISTINCT category FROM runners WHERE category IS NOT NULL AND category <> ''
                        ORDER BY category COLLATE NOCASE")->fetchAll(PDO::FETCH_COLUMN);
}

// ================================================================ Pertanyaan

/**
 * Rapikan & validasi data pertanyaan dari form.
 * $options = [['label' => ..., 'runner_id' => ...], ...]; baris dengan label kosong diabaikan.
 */
function clean_question_input(array $in): array
{
    $title = trim((string) ($in['title'] ?? ''));
    if ($title === '') {
        throw new AppError('Judul pertanyaan wajib diisi.');
    }
    if (mb_strlen($title) > 200) {
        throw new AppError('Judul maksimal 200 karakter.');
    }
    $type = (string) ($in['type'] ?? 'single');
    if (!in_array($type, ['single', 'multi'], true)) {
        throw new AppError('Tipe pertanyaan tidak valid.');
    }
    $min_bet = filter_var($in['min_bet'] ?? 1000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($min_bet === false) {
        throw new AppError('Minimal taruhan harus bilangan bulat positif.');
    }

    $pdo     = db();
    $options = [];
    $seen    = [];
    foreach ((array) ($in['options'] ?? []) as $opt) {
        $label = trim((string) ($opt['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        if (mb_strlen($label) > 100) {
            throw new AppError('Label opsi maksimal 100 karakter.');
        }
        $key = mb_strtolower($label);
        if (isset($seen[$key])) {
            throw new AppError("Opsi \"$label\" ditulis lebih dari sekali.");
        }
        $seen[$key] = true;
        $runner_id = (int) ($opt['runner_id'] ?? 0) ?: null;
        if ($runner_id !== null) {
            find_or_fail($pdo, 'runners', $runner_id, 'Pelari di opsi');
        }
        $options[] = ['label' => $label, 'runner_id' => $runner_id];
    }
    if (count($options) < 2) {
        throw new AppError('Pertanyaan butuh minimal 2 opsi.');
    }

    return [
        'title'     => $title,
        'type'      => $type,
        'closes_at' => valid_datetime((string) ($in['closes_at'] ?? '')),
        'min_bet'   => $min_bet,
        'options'   => $options,
    ];
}

function insert_options(PDO $pdo, int $question_id, array $options): void
{
    $stmt = $pdo->prepare('INSERT INTO options (question_id, label, runner_id) VALUES (?, ?, ?)');
    foreach ($options as $opt) {
        $stmt->execute([$question_id, $opt['label'], $opt['runner_id']]);
    }
}

/** Buat pertanyaan baru (status draft) beserta opsinya. */
function create_question(array $in): int
{
    $q   = clean_question_input($in);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO questions (title, type, status, closes_at, min_bet, created_at)
                       VALUES (?, ?, \'draft\', ?, ?, ?)')
            ->execute([$q['title'], $q['type'], $q['closes_at'], $q['min_bet'], now()]);
        $id = (int) $pdo->lastInsertId();
        insert_options($pdo, $id, $q['options']);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function count_bets(PDO $pdo, int $question_id): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM bets WHERE question_id = ?');
    $stmt->execute([$question_id]);
    return (int) $stmt->fetchColumn();
}

/**
 * Edit pertanyaan.
 * - draft        : semua bisa diubah (opsi diganti seluruhnya; draft pasti belum ada taruhan).
 * - open/closed  : hanya judul & waktu tutup. Opsi, tipe, min_bet terkunci.
 * - settled/void : tidak bisa diubah.
 */
function update_question(int $id, array $in): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $cur = find_or_fail($pdo, 'questions', $id, 'Pertanyaan');

        if ($cur['status'] === 'draft') {
            $q = clean_question_input($in);
            if (count_bets($pdo, $id) > 0) { // pengaman tambahan
                throw new AppError('Pertanyaan ini sudah punya taruhan, opsi tidak bisa diubah.');
            }
            $pdo->prepare('UPDATE questions SET title = ?, type = ?, closes_at = ?, min_bet = ? WHERE id = ?')
                ->execute([$q['title'], $q['type'], $q['closes_at'], $q['min_bet'], $id]);
            $pdo->prepare('DELETE FROM options WHERE question_id = ?')->execute([$id]);
            insert_options($pdo, $id, $q['options']);
        } elseif (in_array($cur['status'], ['open', 'closed'], true)) {
            $title = trim((string) ($in['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 200) {
                throw new AppError('Judul wajib diisi (maksimal 200 karakter).');
            }
            $closes_at = valid_datetime((string) ($in['closes_at'] ?? ''));
            $pdo->prepare('UPDATE questions SET title = ?, closes_at = ? WHERE id = ?')
                ->execute([$title, $closes_at, $id]);
        } else {
            throw new AppError('Pertanyaan yang sudah selesai/dibatalkan tidak bisa diubah.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Hapus pertanyaan, hanya yang masih draft (opsi ikut terhapus lewat ON DELETE CASCADE). */
function delete_question(int $id): void
{
    $pdo = db();
    $cur = find_or_fail($pdo, 'questions', $id, 'Pertanyaan');
    if ($cur['status'] !== 'draft' || count_bets($pdo, $id) > 0) {
        throw new AppError('Hanya pertanyaan draft yang bisa dihapus.');
    }
    $pdo->prepare('DELETE FROM questions WHERE id = ?')->execute([$id]);
}

/**
 * Ubah status. Perpindahan yang diizinkan di tahap ini:
 *   draft -> open    (minimal 2 opsi, waktu tutup masih di masa depan)
 *   open  -> closed
 *   closed -> open   (waktu tutup masih di masa depan)
 * settled/void diurus di Tahap 5.
 */
function set_question_status(int $id, string $new): void
{
    $allowed = ['draft' => ['open'], 'open' => ['closed'], 'closed' => ['open']];
    $pdo = db();
    $cur = find_or_fail($pdo, 'questions', $id, 'Pertanyaan');
    $old = $cur['status'];

    if (!in_array($new, $allowed[$old] ?? [], true)) {
        throw new AppError("Status tidak bisa diubah dari $old ke $new.");
    }
    if ($new === 'open') {
        if ($cur['closes_at'] <= now()) {
            throw new AppError('Waktu tutup sudah lewat. Ubah dulu waktu tutupnya ke masa depan.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM options WHERE question_id = ?');
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() < 2) {
            throw new AppError('Pertanyaan butuh minimal 2 opsi sebelum dibuka.');
        }
    }
    // "AND status = ?" mencegah dua admin/klik ganda mengubah dari status yang sudah berubah.
    $stmt = $pdo->prepare('UPDATE questions SET status = ? WHERE id = ? AND status = ?');
    $stmt->execute([$new, $id, $old]);
    if ($stmt->rowCount() !== 1) {
        throw new AppError('Status pertanyaan baru saja berubah. Muat ulang halaman.');
    }
}

/** Daftar pertanyaan + opsi + total pool + jumlah taruhan per opsi. */
function list_questions(): array
{
    $pdo = db();
    $questions = $pdo->query(
        'SELECT q.*,
                (SELECT COALESCE(SUM(amount), 0) FROM bets b WHERE b.question_id = q.id) AS total_pool,
                (SELECT COUNT(*) FROM bets b WHERE b.question_id = q.id) AS bet_count
         FROM questions q
         ORDER BY CASE q.status WHEN \'open\' THEN 0 WHEN \'draft\' THEN 1 WHEN \'closed\' THEN 2 ELSE 3 END,
                  q.closes_at, q.id'
    )->fetchAll();

    $opts = $pdo->query(
        'SELECT o.*, (SELECT COALESCE(SUM(amount), 0) FROM bets b WHERE b.option_id = o.id) AS stake
         FROM options o ORDER BY o.id'
    )->fetchAll();
    $by_q = [];
    foreach ($opts as $o) {
        $by_q[$o['question_id']][] = $o;
    }
    foreach ($questions as &$q) {
        $q['options'] = $by_q[$q['id']] ?? [];
    }
    return $questions;
}

// ================================================================ Template cepat

/**
 * Buat isian form pertanyaan dari template. Tidak menyimpan apa pun ke DB;
 * hasilnya ditampilkan di form supaya admin bisa mengedit sebelum menyimpan.
 *
 * $kind: first | finish_dnf | h2h | top3 | over_under
 * $p   : category, runner_a, runner_b, time (teks, mis. "3 jam")
 */
function build_template(string $kind, array $p): array
{
    $pdo = db();
    $runner = function ($key) use ($pdo, $p): array {
        $id = (int) ($p[$key] ?? 0);
        if ($id <= 0) {
            throw new AppError('Pilih pelari terlebih dahulu.');
        }
        return find_or_fail($pdo, 'runners', $id, 'Pelari');
    };
    $by_category = function () use ($pdo, $p): array {
        $cat = trim((string) ($p['category'] ?? ''));
        if ($cat === '') {
            $rows = $pdo->query('SELECT * FROM runners ORDER BY name COLLATE NOCASE')->fetchAll();
        } else {
            $stmt = $pdo->prepare('SELECT * FROM runners WHERE category = ? ORDER BY name COLLATE NOCASE');
            $stmt->execute([$cat]);
            $rows = $stmt->fetchAll();
        }
        if (count($rows) < 2) {
            throw new AppError('Butuh minimal 2 pelari' . ($cat !== '' ? " di kategori $cat" : '') . '.');
        }
        return [$cat, array_map(fn($r) => ['label' => $r['name'], 'runner_id' => (int) $r['id']], $rows)];
    };
    $yes_no = [['label' => 'Ya', 'runner_id' => null], ['label' => 'Tidak', 'runner_id' => null]];
    $suffix = fn(string $cat) => $cat !== '' ? " kategori $cat" : '';

    switch ($kind) {
        case 'first':
            [$cat, $options] = $by_category();
            return ['title' => 'Siapa finish pertama' . $suffix($cat) . '?', 'type' => 'single', 'options' => $options];

        case 'top3':
            [$cat, $options] = $by_category();
            return ['title' => 'Siapa saja yang masuk Top 3' . $suffix($cat) . '?', 'type' => 'multi', 'options' => $options];

        case 'finish_dnf':
            $a = $runner('runner_a');
            return ['title' => "Apakah {$a['name']} berhasil finish (tidak DNF)?", 'type' => 'single', 'options' => $yes_no];

        case 'h2h':
            $a = $runner('runner_a');
            $b = $runner('runner_b');
            if ($a['id'] === $b['id']) {
                throw new AppError('Pilih dua pelari yang berbeda.');
            }
            return [
                'title'   => "{$a['name']} vs {$b['name']}: siapa finish lebih cepat?",
                'type'    => 'single',
                'options' => [
                    ['label' => $a['name'], 'runner_id' => (int) $a['id']],
                    ['label' => $b['name'], 'runner_id' => (int) $b['id']],
                ],
            ];

        case 'over_under':
            $a    = $runner('runner_a');
            $time = trim((string) ($p['time'] ?? ''));
            if ($time === '') {
                throw new AppError('Isi batas waktunya, mis. "3 jam" atau "1 jam 30 menit".');
            }
            return ['title' => "Apakah {$a['name']} finish di bawah {$time}?", 'type' => 'single', 'options' => $yes_no];
    }
    throw new AppError('Template tidak dikenal.');
}

// ================================================================ Bonus & koreksi poin

function valid_note(string $note): string
{
    $note = trim(preg_replace('/\s+/u', ' ', $note));
    if ($note === '') {
        throw new AppError('Catatan wajib diisi.');
    }
    if (mb_strlen($note) > 200) {
        throw new AppError('Catatan maksimal 200 karakter.');
    }
    return $note;
}

/** Nominal bulat dari input form. $allow_negative untuk koreksi. */
function valid_points($raw, bool $allow_negative): int
{
    $raw = is_string($raw) ? trim($raw) : $raw;
    if (is_int($raw)) {
        $n = $raw;
    } elseif (is_string($raw) && preg_match($allow_negative ? '/^[+-]?\d{1,9}$/' : '/^\d{1,9}$/', $raw)) {
        $n = (int) $raw;
    } else {
        throw new AppError($allow_negative ? 'Nominal harus bilangan bulat (boleh minus).' : 'Nominal harus bilangan bulat positif.');
    }
    if ($n === 0 || (!$allow_negative && $n < 0)) {
        throw new AppError($allow_negative ? 'Nominal koreksi tidak boleh 0.' : 'Nominal bonus harus lebih dari 0.');
    }
    return $n;
}

/** Bonus (positif) ke satu atau banyak pemain sekaligus, dalam satu DB transaction. */
function give_bonus(array $player_ids, $amount_raw, string $note, int $admin_id): int
{
    $amount = valid_points($amount_raw, false);
    $note   = valid_note($note);
    $ids    = array_values(array_unique(array_filter(array_map('intval', $player_ids))));
    if (!$ids) {
        throw new AppError('Pilih minimal satu pemain.');
    }
    return db_tx_immediate(function (PDO $pdo) use ($ids, $amount, $note, $admin_id) {
        foreach ($ids as $pid) {
            find_or_fail($pdo, 'players', $pid, 'Pemain');
            add_transaction($pdo, $pid, $amount, 'bonus', $note, null, null, $admin_id);
        }
        return count($ids);
    });
}

/** Koreksi (positif/negatif) ke satu pemain. Ditolak kalau membuat saldo minus. */
function adjust_points(int $player_id, $amount_raw, string $note, int $admin_id): int
{
    $amount = valid_points($amount_raw, true);
    $note   = valid_note($note);
    return db_tx_immediate(function (PDO $pdo) use ($player_id, $amount, $note, $admin_id) {
        find_or_fail($pdo, 'players', $player_id, 'Pemain');
        $balance = get_balance($player_id, $pdo);
        if ($balance + $amount < 0) {
            throw new AppError('Koreksi ditolak: saldo akan jadi minus (saldo sekarang ' . fmt_points($balance) . ' poin).');
        }
        add_transaction($pdo, $player_id, $amount, 'adjustment', $note, null, null, $admin_id);
        return $balance + $amount;
    });
}
