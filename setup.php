<?php
// Setup sekali jalan: buat semua tabel + akun admin.
// Menolak jalan jika file database sudah ada (itulah "kuncinya").
// Bisa dibuka di browser atau dijalankan lewat CLI: php setup.php

require_once __DIR__ . '/db.php';

$is_cli = PHP_SAPI === 'cli';

function setup_out(string $msg, int $http_code = 200): void
{
    global $is_cli;
    if ($is_cli) {
        fwrite($http_code >= 400 ? STDERR : STDOUT, $msg . PHP_EOL);
        exit($http_code >= 400 ? 1 : 0);
    }
    http_response_code($http_code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Setup</title></head><body style="font-family:sans-serif;max-width:32rem;margin:2rem auto;padding:0 1rem">'
       . '<pre style="white-space:pre-wrap">' . e($msg) . '</pre></body></html>';
    exit;
}

// 1. Kunci: database sudah ada -> tolak.
if (file_exists(DB_PATH)) {
    setup_out('Setup ditolak: database sudah ada. Setup hanya boleh dijalankan sekali.', 403);
}

// 2. Validasi config admin.
$admin_name = trim((string) ADMIN_NAME);
$admin_pin  = (string) ADMIN_PIN;
if ($admin_name === '') {
    setup_out('Setup gagal: ADMIN_NAME di config.php masih kosong.', 500);
}
if (!preg_match('/^\d{4}$/', $admin_pin)) {
    setup_out('Setup gagal: ADMIN_PIN di config.php harus 4 digit angka. Isi dulu, lalu buka setup.php lagi.', 500);
}

// 3. Pastikan folder data ada dan bisa ditulis.
$data_dir = dirname(DB_PATH);
if (!is_dir($data_dir) && !mkdir($data_dir, 0755, true)) {
    setup_out("Setup gagal: tidak bisa membuat folder {$data_dir}.", 500);
}
if (!is_writable($data_dir)) {
    setup_out("Setup gagal: folder {$data_dir} tidak bisa ditulis. Ubah permission-nya (mis. 755).", 500);
}

// 4. Buat file DB secara eksklusif (mode 'x' gagal jika file sudah ada),
//    supaya dua request setup bersamaan tidak sama-sama jalan.
$fh = @fopen(DB_PATH, 'x');
if ($fh === false) {
    setup_out('Setup ditolak: database sudah ada. Setup hanya boleh dijalankan sekali.', 403);
}
fclose($fh);
@chmod(DB_PATH, 0640); // hanya pemilik (web server) yang boleh menulis

$schema = <<<'SQL'
CREATE TABLE players (
    id          INTEGER PRIMARY KEY,
    name        TEXT    NOT NULL UNIQUE COLLATE NOCASE,
    pin_hash    TEXT    NOT NULL,
    is_admin    INTEGER NOT NULL DEFAULT 0 CHECK (is_admin IN (0, 1)),
    created_at  TEXT    NOT NULL
);

CREATE TABLE runners (
    id        INTEGER PRIMARY KEY,
    name      TEXT NOT NULL,
    category  TEXT,
    bib       TEXT
);

CREATE TABLE questions (
    id          INTEGER PRIMARY KEY,
    title       TEXT    NOT NULL,
    type        TEXT    NOT NULL DEFAULT 'single' CHECK (type IN ('single', 'multi')),
    status      TEXT    NOT NULL DEFAULT 'draft'
                        CHECK (status IN ('draft', 'open', 'closed', 'settled', 'void')),
    closes_at   TEXT    NOT NULL,
    min_bet     INTEGER NOT NULL DEFAULT 1000 CHECK (min_bet > 0),
    created_at  TEXT    NOT NULL,
    settled_at  TEXT
);

CREATE TABLE options (
    id           INTEGER PRIMARY KEY,
    question_id  INTEGER NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
    label        TEXT    NOT NULL,
    runner_id    INTEGER REFERENCES runners(id) ON DELETE SET NULL,
    is_winner    INTEGER NOT NULL DEFAULT 0 CHECK (is_winner IN (0, 1))
);
CREATE INDEX idx_options_question ON options(question_id);

CREATE TABLE bets (
    id           INTEGER PRIMARY KEY,
    player_id    INTEGER NOT NULL REFERENCES players(id),
    question_id  INTEGER NOT NULL REFERENCES questions(id),
    option_id    INTEGER NOT NULL REFERENCES options(id),
    amount       INTEGER NOT NULL CHECK (amount > 0),
    created_at   TEXT    NOT NULL
);
CREATE INDEX idx_bets_question ON bets(question_id);
CREATE INDEX idx_bets_player   ON bets(player_id);

-- Buku besar (ledger). Saldo = SUM(amount) per pemain.
CREATE TABLE point_transactions (
    id               INTEGER PRIMARY KEY,
    player_id        INTEGER NOT NULL REFERENCES players(id),
    amount           INTEGER NOT NULL,
    type             TEXT    NOT NULL
                     CHECK (type IN ('initial', 'bet', 'payout', 'refund', 'bonus', 'adjustment')),
    ref_bet_id       INTEGER REFERENCES bets(id),
    ref_question_id  INTEGER REFERENCES questions(id),
    note             TEXT,
    created_by       INTEGER REFERENCES players(id),
    created_at       TEXT    NOT NULL
);
CREATE INDEX idx_tx_player ON point_transactions(player_id);

-- Ledger tidak boleh diubah atau dihapus. Dijaga langsung di level database.
CREATE TRIGGER point_transactions_no_update
BEFORE UPDATE ON point_transactions
BEGIN
    SELECT RAISE(ABORT, 'point_transactions tidak boleh di-UPDATE (ledger)');
END;

CREATE TRIGGER point_transactions_no_delete
BEFORE DELETE ON point_transactions
BEGIN
    SELECT RAISE(ABORT, 'point_transactions tidak boleh di-DELETE (ledger)');
END;

-- [Tambahan di luar SPEC] Pembatasan percobaan login (5x gagal -> jeda 1 menit).
CREATE TABLE login_attempts (
    id            INTEGER PRIMARY KEY,
    name          TEXT NOT NULL,
    ip            TEXT NOT NULL,
    attempted_at  TEXT NOT NULL
);
CREATE INDEX idx_login_attempts ON login_attempts(name, attempted_at);

-- [Tambahan di luar SPEC] Log settle/void, termasuk sisa pembulatan (floor).
CREATE TABLE settle_logs (
    id             INTEGER PRIMARY KEY,
    question_id    INTEGER NOT NULL REFERENCES questions(id),
    action         TEXT    NOT NULL CHECK (action IN ('settle', 'refund', 'void')),
    total_pool     INTEGER NOT NULL,
    winning_stake  INTEGER NOT NULL,
    total_paid     INTEGER NOT NULL,
    remainder      INTEGER NOT NULL,
    bet_count      INTEGER NOT NULL,
    note           TEXT,
    created_by     INTEGER REFERENCES players(id),
    created_at     TEXT    NOT NULL
);
SQL;

try {
    $pdo = new PDO('sqlite:' . DB_PATH);
    db_configure($pdo);

    $pdo->beginTransaction();
    $pdo->exec($schema);

    // Akun admin. Sesuai keputusan: admin TIDAK mendapat saldo awal (mulai 0 poin).
    $stmt = $pdo->prepare('INSERT INTO players (name, pin_hash, is_admin, created_at) VALUES (?, ?, 1, ?)');
    $stmt->execute([$admin_name, password_hash($admin_pin, PASSWORD_DEFAULT), now()]);

    $pdo->commit();
} catch (Throwable $ex) {
    // Gagal di tengah jalan: hapus file DB supaya setup bisa diulang.
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo = null;
    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink(DB_PATH . $suffix);
    }
    setup_out('Setup gagal: ' . $ex->getMessage(), 500);
}

setup_out(
    "Setup berhasil.\n"
    . "- Database dibuat di folder data/\n"
    . "- Akun admin: {$admin_name}\n\n"
    . "Langkah berikutnya: kosongkan lagi ADMIN_PIN di config.php (opsional, demi keamanan).\n"
    . "setup.php sekarang terkunci dan akan menolak jika dibuka lagi."
);
