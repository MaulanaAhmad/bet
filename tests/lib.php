<?php
// Helper bersama untuk script tes (khusus CLI).
// Menyiapkan database sementara, server PHP bawaan, dan klien HTTP berbasis curl.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$ROOT = dirname(__DIR__);
$TMP  = sys_get_temp_dir() . '/bet_test_' . getmypid();
@mkdir($TMP, 0700, true);
$PASS = 0;
$FAIL = 0;
$SERVER = null;
$BASE = '';

function check(string $label, bool $ok, string $info = ''): void
{
    global $PASS, $FAIL;
    echo ($ok ? '  [OK]   ' : '  [GAGAL] ') . $label . ($ok || $info === '' ? '' : "  -> $info") . "\n";
    $ok ? $PASS++ : $FAIL++;
}

/** Harus melempar AppError yang pesannya mengandung $contains. */
function expect_error(string $label, callable $fn, string $contains = ''): void
{
    try {
        $fn();
        check($label, false, 'tidak ada error');
    } catch (AppError $e) {
        check($label, $contains === '' || str_contains($e->getMessage(), $contains), $e->getMessage());
    }
}

/** Buat DB sementara lewat setup.php (admin: Admin / 1234) lalu muat db.php. */
function setup_test_db(): PDO
{
    global $ROOT, $TMP;
    $db = "$TMP/app.db";
    file_put_contents("$TMP/prepend.php",
        '<?php define("DB_PATH", ' . var_export($db, true) . '); define("ADMIN_PIN", "1234");');
    exec('php -d auto_prepend_file=' . escapeshellarg("$TMP/prepend.php") . ' ' . escapeshellarg("$ROOT/setup.php"), $o, $code);
    if ($code !== 0) {
        exit("Setup gagal: " . implode("\n", $o) . "\n");
    }
    define('DB_PATH', $db);
    require_once "$ROOT/db.php";
    return db();
}

function start_server(): void
{
    global $ROOT, $TMP, $SERVER, $BASE;
    $port = 18000 + getmypid() % 1000;
    $BASE = "http://127.0.0.1:$port";
    $SERVER = proc_open(
        ['php', '-d', "auto_prepend_file=$TMP/prepend.php", '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$port", '-t', $ROOT],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes
    );
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

/** Request HTTP. $jar = nama "browser" (file cookie sendiri). $post boleh array bersarang. */
function http(string $method, string $path, string $jar, ?array $post = null): array
{
    global $BASE, $TMP;
    $cmd = 'curl -s -i -X ' . $method . ' -b ' . escapeshellarg("$TMP/$jar.jar") . ' -c ' . escapeshellarg("$TMP/$jar.jar");
    if ($post !== null) {
        $cmd .= ' --data ' . escapeshellarg(http_build_query($post));
    }
    $raw = shell_exec($cmd . ' ' . escapeshellarg($BASE . $path));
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

function web_login(string $jar, string $name, string $pin): array
{
    $form = http('GET', '/login.php', $jar);
    return http('POST', '/login.php', $jar, ['csrf' => csrf_of($form['body']), 'name' => $name, 'pin' => $pin]);
}

/** POST dengan token CSRF yang diambil dari halaman $page. */
function post_with_csrf(string $jar, string $page, array $data): array
{
    $data['csrf'] = csrf_of(http('GET', $page, $jar)['body']);
    return http('POST', $page, $jar, $data);
}

function finish_tests(): never
{
    global $SERVER, $TMP, $PASS, $FAIL;
    if ($SERVER) {
        proc_terminate($SERVER);
        proc_close($SERVER);
    }
    exec('rm -rf ' . escapeshellarg($TMP));
    echo "\nHasil: $PASS lolos, $FAIL gagal\n";
    exit($FAIL ? 1 : 0);
}
