<?php
// Session, login, cek admin, dan CSRF.

require_once __DIR__ . '/db.php';

const SESSION_LIFETIME   = 7 * 24 * 60 * 60; // pemain tetap login 7 hari
const LOGIN_MAX_FAILS    = 5;                // salah PIN maksimal 5x...
const LOGIN_LOCK_SECONDS = 60;               // ...lalu jeda 1 menit

/** Apakah request lewat HTTPS (termasuk di belakang proxy cPanel). */
function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Mulai session dengan pengaturan aman. Dipanggil otomatis saat file ini di-include. */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Simpan file session di data/sessions (diblokir .htaccess). Di shared hosting,
    // folder session bawaan sering dibersihkan setelah ~24 menit, padahal kita butuh 7 hari.
    $dir = dirname(DB_PATH) . '/sessions';
    if (is_dir($dir) || @mkdir($dir, 0700, true)) {
        session_save_path($dir);
    }
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('BETSESS');
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ---------------------------------------------------------------- CSRF

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Hidden input untuk form HTML. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Cek token CSRF. Token boleh dari field POST "csrf" atau header X-CSRF-Token (untuk fetch Alpine). */
function csrf_valid(): bool
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

/** Hentikan request kalau token CSRF tidak valid. */
function csrf_check(): void
{
    if (!csrf_valid()) {
        http_response_code(400);
        exit('Sesi kedaluwarsa atau permintaan tidak sah. Muat ulang halaman lalu coba lagi.');
    }
}

// ---------------------------------------------------------------- Login

/** Data pemain yang sedang login, atau null. Selalu dibaca ulang dari DB. */
function current_player(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    $id = $_SESSION['player_id'] ?? null;
    if (!$id) {
        return null;
    }
    // Batas mutlak 7 hari sejak login, walau session masih aktif.
    if (time() - (int) ($_SESSION['login_at'] ?? 0) > SESSION_LIFETIME) {
        logout();
        return null;
    }
    $stmt = db()->prepare('SELECT id, name, is_admin FROM players WHERE id = ?');
    $stmt->execute([$id]);
    $player = $stmt->fetch();
    if (!$player) { // pemain sudah tidak ada
        logout();
        return null;
    }
    $player['id'] = (int) $player['id'];
    $player['is_admin'] = (int) $player['is_admin'];
    return $cache = $player;
}

/** Wajib login. Belum login -> diarahkan ke login.php (atau JSON 401 untuk API). */
function require_login(bool $json = false): array
{
    $player = current_player();
    if ($player) {
        return $player;
    }
    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => 'Belum login.']));
    }
    header('Location: login.php');
    exit;
}

/** Wajib admin. Pemain biasa -> 403. */
function require_admin(bool $json = false): array
{
    $player = require_login($json);
    if ($player['is_admin'] === 1) {
        return $player;
    }
    http_response_code(403);
    if ($json) {
        header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => 'Khusus admin.']));
    }
    exit('Halaman ini khusus admin.');
}

/**
 * Sisa detik jeda untuk nama ini (0 = boleh mencoba).
 * Aturan: setelah 5x gagal berturut-turut, setiap percobaan berikutnya harus menunggu
 * 1 menit sejak kegagalan terakhir. Login berhasil menghapus hitungan gagal.
 * Catatan gagal yang lebih tua dari 1 jam dibuang (hitungan mulai dari nol lagi).
 */
function login_lock_remaining(PDO $pdo, string $key): int
{
    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')
        ->execute([date('Y-m-d H:i:s', time() - 3600)]);

    $stmt = $pdo->prepare('SELECT COUNT(*) AS n, MAX(attempted_at) AS last FROM login_attempts WHERE name = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if ((int) $row['n'] < LOGIN_MAX_FAILS) {
        return 0;
    }
    return max(0, strtotime($row['last']) + LOGIN_LOCK_SECONDS - time());
}

/**
 * Proses login. Mengembalikan null kalau berhasil, atau pesan error.
 * Pesan untuk "nama tidak ada" dan "PIN salah" sengaja sama.
 */
function attempt_login(string $name, string $pin): ?string
{
    $pdo  = db();
    $name = trim($name);
    $key  = mb_strtolower($name, 'UTF-8');

    if ($name === '' || $pin === '') {
        return 'Pilih nama dan isi PIN.';
    }

    $wait = login_lock_remaining($pdo, $key);
    if ($wait > 0) {
        return "Terlalu banyak percobaan salah. Coba lagi dalam {$wait} detik.";
    }

    $stmt = $pdo->prepare('SELECT id, pin_hash FROM players WHERE name = ?'); // kolom name COLLATE NOCASE
    $stmt->execute([$name]);
    $player = $stmt->fetch();

    // Tetap jalankan password_verify walau nama tidak ada, supaya waktu responsnya mirip.
    $hash = $player['pin_hash'] ?? '$2y$10$KHwbD.0n/9glgoHSLRvbMu3PxjCAz00lEuGSahEBJHsHF64EvuG1y';
    $ok   = password_verify($pin, $hash) && $player;

    if (!$ok) {
        $pdo->prepare('INSERT INTO login_attempts (name, ip, attempted_at) VALUES (?, ?, ?)')
            ->execute([$key, $_SERVER['REMOTE_ADDR'] ?? 'cli', now()]);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE name = ?');
        $cnt->execute([$key]);
        $left = LOGIN_MAX_FAILS - (int) $cnt->fetchColumn();
        return $left > 0
            ? "Nama atau PIN salah. Sisa percobaan: {$left}."
            : 'Nama atau PIN salah. Login dijeda 1 menit.';
    }

    $pdo->prepare('DELETE FROM login_attempts WHERE name = ?')->execute([$key]);

    session_regenerate_id(true); // cegah session fixation
    $_SESSION = [
        'player_id' => (int) $player['id'],
        'login_at'  => time(),
        'csrf'      => bin2hex(random_bytes(32)), // token baru setelah login
    ];
    return null;
}

function logout(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'],
            'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
        ]);
        session_destroy();
    }
}

start_session();
