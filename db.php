<?php
// Koneksi database + helper umum.
// Aturan utama: saldo TIDAK PERNAH disimpan sebagai kolom.
// Saldo selalu dihitung dari SUM(amount) tabel point_transactions (ledger).

require_once __DIR__ . '/config.php';

date_default_timezone_set(APP_TIMEZONE);

/** Kesalahan input pengguna; pesannya aman ditampilkan ke pengguna. */
class AppError extends RuntimeException {}

/** Atur PRAGMA wajib di setiap koneksi. */
function db_configure(PDO $pdo): void
{
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000'); // tunggu maks 5 detik kalau DB sedang dikunci
}

/**
 * Koneksi PDO tunggal (singleton).
 * Sengaja menolak jika file DB belum ada, supaya PDO tidak diam-diam
 * membuat database kosong. Database hanya dibuat oleh setup.php.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (!is_file(DB_PATH)) {
            throw new RuntimeException('Database belum dibuat. Jalankan setup.php terlebih dahulu.');
        }
        $pdo = new PDO('sqlite:' . DB_PATH);
        db_configure($pdo);
    }
    return $pdo;
}

/** Waktu sekarang (WIB) dalam format yang dipakai di seluruh database. */
function now(): string
{
    return date('Y-m-d H:i:s');
}

/** Escape output HTML. */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Format angka poin: 100000 -> "100.000". */
function fmt_points(int $points): string
{
    return number_format($points, 0, ',', '.');
}

/** Saldo pemain = SUM(amount) dari ledger. */
function get_balance(int $player_id, ?PDO $pdo = null): int
{
    $pdo = $pdo ?? db();
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM point_transactions WHERE player_id = ?');
    $stmt->execute([$player_id]);
    return (int) $stmt->fetchColumn();
}

/**
 * Catat satu transaksi poin. Satu-satunya cara mengubah saldo.
 * Tidak ada UPDATE/DELETE pada ledger (dijaga juga oleh trigger di database).
 */
function add_transaction(
    PDO $pdo,
    int $player_id,
    int $amount,
    string $type,
    ?string $note = null,
    ?int $ref_bet_id = null,
    ?int $ref_question_id = null,
    ?int $created_by = null
): int {
    $stmt = $pdo->prepare(
        'INSERT INTO point_transactions
            (player_id, amount, type, ref_bet_id, ref_question_id, note, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$player_id, $amount, $type, $ref_bet_id, $ref_question_id, $note, $created_by, now()]);
    return (int) $pdo->lastInsertId();
}

/** Saldo semua pemain sekaligus (dari ledger), urut saldo terbesar. */
function get_all_balances(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    return $pdo->query(
        'SELECT p.id, p.name, p.is_admin, p.created_at, COALESCE(SUM(t.amount), 0) AS balance
         FROM players p
         LEFT JOIN point_transactions t ON t.player_id = p.id
         GROUP BY p.id
         ORDER BY balance DESC, p.name COLLATE NOCASE'
    )->fetchAll();
}

/** "2026-12-20 18:00:00" -> "20 Des 2026, 18:00". */
function fmt_datetime(?string $value): string
{
    if (!$value) {
        return '-';
    }
    $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $ts = strtotime($value);
    return date('j', $ts) . ' ' . $months[(int) date('n', $ts) - 1] . ' ' . date('Y, H:i', $ts);
}

/**
 * Jalankan $fn di dalam transaction "BEGIN IMMEDIATE".
 * IMMEDIATE langsung mengunci DB untuk penulisan sejak awal, sehingga dua request
 * bersamaan (mis. klik ganda) antre satu per satu dan yang kedua membaca saldo terbaru.
 * Kalau $fn melempar exception, semua perubahan dibatalkan (ROLLBACK).
 */
function db_tx_immediate(callable $fn, ?PDO $pdo = null)
{
    $pdo = $pdo ?? db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn($pdo);
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}
