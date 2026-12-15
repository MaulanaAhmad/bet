<?php
// Tes Tahap 2 (khusus CLI): php tests/test_tahap2.php
// Menjalankan server bawaan PHP + curl sungguhan, memakai database sementara.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/bet_t2_' . getmypid();
@mkdir($tmp, 0700, true);
$dbfile = "$tmp/app.db";
$port = 18000 + getmypid() % 1000;
$base = "http://127.0.0.1:$port";
$pass = 0; $fail = 0;

function check(string $label, bool $ok, string $info = ''): void
{
    global $pass, $fail;
    echo ($ok ? '  [OK]   ' : '  [GAGAL] ') . $label . ($ok || $info === '' ? '' : "  -> $info") . "\n";
    $ok ? $pass++ : $fail++;
}

/** Request HTTP lewat curl. $jar = nama "browser" (file cookie terpisah). */
function http(string $method, string $path, string $jar, array $post = null): array
{
    global $base, $tmp;
    $cmd = 'curl -s -i -X ' . $method . ' -b ' . escapeshellarg("$tmp/$jar.jar") . ' -c ' . escapeshellarg("$tmp/$jar.jar");
    if ($post !== null) {
        foreach ($post as $k => $v) {
            $cmd .= ' --data-urlencode ' . escapeshellarg("$k=$v");
        }
    }
    $raw = shell_exec($cmd . ' ' . escapeshellarg($base . $path));
    [$head, $body] = array_pad(explode("\r\n\r\n", (string) $raw, 2), 2, '');
    preg_match('#^HTTP/\S+ (\d+)#', $head, $m);
    preg_match('#^Location: (.*)$#mi', $head, $loc);
    return ['code' => (int) ($m[1] ?? 0), 'head' => $head, 'body' => $body, 'loc' => trim($loc[1] ?? '')];
}

function csrf_of(string $html): string
{
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m);
    return $m[1] ?? '';
}

function session_cookie(string $jar): string
{
    global $tmp;
    preg_match('/BETSESS\s+(\S+)/', (string) @file_get_contents("$tmp/$jar.jar"), $m);
    return $m[1] ?? '';
}

/** Login lengkap: ambil token dari form, lalu POST. */
function login(string $jar, string $name, string $pin): array
{
    $form = http('GET', '/login.php', $jar);
    return http('POST', '/login.php', $jar, ['csrf' => csrf_of($form['body']), 'name' => $name, 'pin' => $pin]);
}

// ---- Persiapan: setup DB + pemain uji
$prepend = "$tmp/prepend.php";
file_put_contents($prepend, '<?php define("DB_PATH", ' . var_export($dbfile, true) . '); define("ADMIN_PIN", "1234");');
exec('php -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg("$root/setup.php"), $o, $code);
if ($code !== 0) { exit("Setup gagal\n"); }

define('DB_PATH', $dbfile);
require_once "$root/db.php";
$pdo = db();
$ins = $pdo->prepare('INSERT INTO players (name, pin_hash, created_at) VALUES (?, ?, ?)');
$ins->execute(['Budi', password_hash('1111', PASSWORD_DEFAULT), now()]);
$budi = (int) $pdo->lastInsertId();
add_transaction($pdo, $budi, 100000, 'initial', 'Saldo awal');
$ins->execute(['Citra', password_hash('2222', PASSWORD_DEFAULT), now()]);
$ins->execute(['<script>alert(1)</script>', password_hash('3333', PASSWORD_DEFAULT), now()]);

// ---- Jalankan server
$server = proc_open(
    ['php', '-d', "auto_prepend_file=$prepend", '-S', "127.0.0.1:$port", '-t', $root],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }

echo "1. Tanpa login\n";
$r = http('GET', '/index.php', 'anon');
check('index.php -> redirect ke login.php', $r['code'] === 302 && $r['loc'] === 'login.php', "{$r['code']} {$r['loc']}");
$r = http('GET', '/admin.php', 'anon');
check('admin.php -> redirect ke login.php', $r['code'] === 302 && $r['loc'] === 'login.php');

echo "2. Halaman login\n";
$r = http('GET', '/login.php', 'fresh'); // browser baru, belum punya cookie
check('login.php 200', $r['code'] === 200);
check('login pakai kotak teks nama (bukan dropdown)', str_contains($r['body'], 'type="text" name="name"') && !str_contains($r['body'], '<select'));
check('halaman login tidak menampilkan nama pemain mana pun',
    !str_contains($r['body'], 'Budi') && !str_contains($r['body'], 'Citra') && !str_contains($r['body'], 'alert(1)'));
$x = http('POST', '/login.php', 'fresh', ['csrf' => csrf_of($r['body']), 'name' => '"><script>alert(1)</script>', 'pin' => '0000']);
check('isian nama berbahaya dikembalikan ter-escape', !str_contains($x['body'], '<script>alert(1)</script>') && str_contains($x['body'], '&lt;script&gt;'));
check('ada token CSRF', strlen(csrf_of($r['body'])) === 64);
check('cookie session: HttpOnly', (bool) preg_match('/Set-Cookie: BETSESS=.*HttpOnly/i', $r['head']));
check('cookie session: SameSite=Lax', (bool) preg_match('/Set-Cookie: BETSESS=.*SameSite=Lax/i', $r['head']));
check('cookie session: berlaku 7 hari (Max-Age=604800)', (bool) preg_match('/Set-Cookie: BETSESS=.*Max-Age=604800/i', $r['head']));
check('file session disimpan di data/sessions', count(glob("$tmp/sessions/sess_*")) > 0);

echo "3. CSRF di form login\n";
$r = http('POST', '/login.php', 'anon', ['name' => 'Budi', 'pin' => '1111']);
check('POST tanpa token -> 400', $r['code'] === 400, (string) $r['code']);
$r = http('POST', '/login.php', 'anon', ['csrf' => str_repeat('a', 64), 'name' => 'Budi', 'pin' => '1111']);
check('POST dengan token palsu -> 400', $r['code'] === 400);

echo "4. Login salah & benar\n";
$r = login('budi', 'Budi', '9999');
check('PIN salah -> tetap di login, pesan + sisa 4', $r['code'] === 200 && str_contains($r['body'], 'Sisa percobaan: 4'));
$r = login('x', 'TidakAda', '1111');
check('nama tidak terdaftar -> pesan sama ("Nama atau PIN salah")', str_contains($r['body'], 'Nama atau PIN salah'));
$sid_before = session_cookie('budi');
$r = login('budi', 'Budi', '1111');
check('PIN benar -> redirect ke index.php', $r['code'] === 302 && $r['loc'] === 'index.php');
$sid_after = session_cookie('budi');
check('session ID berganti setelah login', $sid_before !== '' && $sid_after !== '' && $sid_before !== $sid_after);
check('hitungan gagal Budi dihapus setelah berhasil',
    (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'budi'")->fetchColumn() === 0);
$r = http('GET', '/index.php', 'budi');
check('index: nama Budi + saldo 100.000 poin (dari ledger)',
    str_contains($r['body'], '>Budi</h1>') && (bool) preg_match('/data-testid="balance">.*?100\.000/s', $r['body']));
check('pemain biasa tidak melihat link Panel Admin', !str_contains($r['body'], 'Panel Admin'));
$r = http('GET', '/login.php', 'budi');
check('sudah login, buka login.php -> redirect ke index', $r['code'] === 302 && $r['loc'] === 'index.php');

echo "5. Proteksi admin\n";
$r = http('GET', '/admin.php', 'budi');
check('pemain biasa -> admin.php 403', $r['code'] === 403, (string) $r['code']);
login('admin', 'admin', '1234'); // huruf kecil: nama tidak case-sensitive
$r = http('GET', '/admin.php', 'admin');
check('admin -> admin.php 200', $r['code'] === 200 && str_contains($r['body'], 'Panel Admin'));
$r = http('GET', '/index.php', 'admin');
check('admin melihat link Panel Admin & saldo 0 poin',
    str_contains($r['body'], 'href="admin.php"') && (bool) preg_match('/data-testid="balance">\s*<span[^>]*>0<\/span> poin/', $r['body']));

echo "6. Logout\n";
$r = http('GET', '/logout.php', 'budi');
check('logout lewat GET -> 405', $r['code'] === 405);
$r = http('POST', '/logout.php', 'budi', []);
check('logout POST tanpa token -> 400', $r['code'] === 400);
$tok = csrf_of(http('GET', '/index.php', 'budi')['body']);
$r = http('POST', '/logout.php', 'budi', ['csrf' => $tok]);
check('logout POST + token -> redirect login', $r['code'] === 302 && $r['loc'] === 'login.php');
$r = http('GET', '/index.php', 'budi');
check('setelah logout, index -> redirect login', $r['code'] === 302);

echo "7. Batas percobaan login (5x salah -> jeda 1 menit, per nama)\n";
for ($i = 1; $i <= 5; $i++) { $r = login('brute', 'Citra', '0000'); }
check('percobaan ke-5 -> "Login dijeda 1 menit"', str_contains($r['body'], 'dijeda 1 menit'));
$r = login('brute', 'Citra', '2222');
check('ke-6 dengan PIN BENAR tetap ditolak', $r['code'] === 200 && str_contains($r['body'], 'Coba lagi dalam'));
$r = login('citra-hp-lain', 'Citra', '2222');
check('dari "HP lain" juga ditolak (per nama, bukan per IP)', str_contains($r['body'], 'Coba lagi dalam'));
$r = login('budi', 'Budi', '1111');
check('pemain lain (Budi) tidak terpengaruh', $r['code'] === 302);
// Simulasikan 1 menit berlalu: mundurkan waktu catatan gagal 61 detik
$pdo->exec("UPDATE login_attempts SET attempted_at = datetime(attempted_at, '-61 seconds') WHERE name = 'citra'");
$r = login('brute', 'Citra', '0000');
check('setelah jeda, salah lagi -> langsung dijeda lagi', str_contains($r['body'], 'dijeda 1 menit'));
$pdo->exec("UPDATE login_attempts SET attempted_at = datetime(attempted_at, '-61 seconds') WHERE name = 'citra'");
$r = login('brute', 'Citra', '2222');
check('setelah jeda, PIN benar -> berhasil', $r['code'] === 302);

echo "8. Batas mutlak 7 hari\n";
$sid = session_cookie('budi');
$file = "$tmp/sessions/sess_$sid";
$data = (string) @file_get_contents($file);
file_put_contents($file, preg_replace('/login_at\|i:\d+;/', 'login_at|i:' . (time() - 8 * 86400) . ';', $data));
$r = http('GET', '/index.php', 'budi');
check('login 8 hari lalu -> dipaksa login ulang', $r['code'] === 302 && $r['loc'] === 'login.php');

echo "9. File sensitif (tidak bisa diuji di server bawaan PHP; .htaccess dicek di cPanel)\n";
$r = http('GET', '/db.php', 'anon');
check('db.php dibuka langsung -> halaman kosong (tidak bocor apa pun)', trim($r['body']) === '');
$r = http('GET', '/auth.php', 'anon');
check('auth.php dibuka langsung -> halaman kosong', trim($r['body']) === '');

// ---- Bersih-bersih
proc_terminate($server);
proc_close($server);
$pdo = null;
exec('rm -rf ' . escapeshellarg($tmp));

echo "\nHasil: $pass lolos, $fail gagal\n";
exit($fail ? 1 : 0);
