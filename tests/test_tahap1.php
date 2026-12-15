<?php
// Tes Tahap 1 (khusus CLI): php tests/test_tahap1.php
// Memakai database sementara di folder temp, tidak menyentuh data/app.db.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root   = dirname(__DIR__);
$tmp    = sys_get_temp_dir() . '/bet_test_' . getmypid();
@mkdir($tmp, 0700, true);
$dbfile = "$tmp/app.db";
$pass = 0; $fail = 0;

function check(string $label, bool $ok): void
{
    global $pass, $fail;
    echo ($ok ? '  [OK]   ' : '  [GAGAL] ') . $label . "\n";
    $ok ? $pass++ : $fail++;
}

/** Jalankan setup.php dengan config tertentu (ditimpa lewat auto_prepend_file). */
function run_setup(string $pin, string $name = 'Admin'): array
{
    global $root, $tmp, $dbfile;
    $prepend = "$tmp/prepend.php";
    file_put_contents($prepend, '<?php define("DB_PATH", ' . var_export($dbfile, true) . '); '
        . 'define("ADMIN_PIN", ' . var_export($pin, true) . '); '
        . 'define("ADMIN_NAME", ' . var_export($name, true) . ');');
    $cmd = 'php -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg("$root/setup.php") . ' 2>&1';
    exec($cmd, $out, $code);
    return [$code, implode("\n", $out)];
}

echo "1. Setup dengan PIN tidak valid\n";
[$code, $out] = run_setup('12a');
check('ditolak (exit != 0)', $code !== 0);
check('pesan menyebut PIN 4 digit', str_contains($out, '4 digit'));
check('file DB tidak terbentuk', !file_exists($dbfile));

echo "2. Setup normal\n";
[$code, $out] = run_setup('1234', 'Admin');
check('berhasil (exit 0)', $code === 0);
check('file DB terbentuk', is_file($dbfile));

define('DB_PATH', $dbfile);
require_once "$root/db.php";
$pdo = db();

echo "3. Skema & PRAGMA\n";
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['players','runners','questions','options','bets','point_transactions','login_attempts','settle_logs'] as $t) {
    check("tabel $t ada", in_array($t, $tables, true));
}
check('foreign_keys = 1', (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1);
check('journal_mode = wal', $pdo->query('PRAGMA journal_mode')->fetchColumn() === 'wal');
$cols = $pdo->query('PRAGMA table_info(players)')->fetchAll(PDO::FETCH_COLUMN, 1);
check('players TIDAK punya kolom saldo', !array_filter($cols, fn($c) => preg_match('/balance|saldo|point/i', $c)));

echo "4. Akun admin\n";
$admin = $pdo->query('SELECT * FROM players WHERE is_admin = 1')->fetchAll();
check('tepat 1 admin', count($admin) === 1);
check('nama admin = Admin', ($admin[0]['name'] ?? '') === 'Admin');
check('PIN di-hash (bukan teks asli)', ($admin[0]['pin_hash'] ?? '') !== '1234');
check('password_verify(1234) benar', password_verify('1234', $admin[0]['pin_hash']));
check('password_verify(0000) salah', !password_verify('0000', $admin[0]['pin_hash']));
check('saldo admin = 0 (tanpa saldo awal)', get_balance((int) $admin[0]['id']) === 0);

echo "5. Setup kedua kali\n";
[$code, $out] = run_setup('5678');
check('ditolak (exit != 0)', $code !== 0);
check('pesan "database sudah ada"', str_contains($out, 'sudah ada'));
check('admin tetap 1 dan PIN lama tetap berlaku',
    (int) $pdo->query('SELECT COUNT(*) FROM players')->fetchColumn() === 1
    && password_verify('1234', $pdo->query('SELECT pin_hash FROM players')->fetchColumn()));

echo "6. Ledger: saldo dari SUM(amount), tidak bisa UPDATE/DELETE\n";
$pdo->exec("INSERT INTO players (name, pin_hash, created_at) VALUES ('Budi', 'x', '" . now() . "')");
$budi = (int) $pdo->lastInsertId();
add_transaction($pdo, $budi, 100000, 'initial', 'Saldo awal');
add_transaction($pdo, $budi, -30000, 'bet');
add_transaction($pdo, $budi, 5000, 'bonus', 'Bonus hadir');
check('saldo Budi = 75.000', get_balance($budi) === 75000);
try { $pdo->exec('UPDATE point_transactions SET amount = 999999'); check('UPDATE ditolak', false); }
catch (PDOException $ex) { check('UPDATE ditolak oleh trigger', str_contains($ex->getMessage(), 'ledger')); }
try { $pdo->exec('DELETE FROM point_transactions'); check('DELETE ditolak', false); }
catch (PDOException $ex) { check('DELETE ditolak oleh trigger', str_contains($ex->getMessage(), 'ledger')); }
check('saldo Budi tetap 75.000', get_balance($budi) === 75000);

echo "7. Constraint\n";
$expect_fail = function (string $label, string $sql) use ($pdo) {
    try { $pdo->exec($sql); check($label, false); } catch (PDOException $ex) { check($label, true); }
};
$expect_fail('tipe transaksi asing ditolak', "INSERT INTO point_transactions (player_id, amount, type, created_at) VALUES ($budi, 1, 'hadiah', 'x')");
$expect_fail('transaksi untuk pemain fiktif ditolak (FK)', "INSERT INTO point_transactions (player_id, amount, type, created_at) VALUES (999, 1, 'bonus', 'x')");
$expect_fail('status pertanyaan asing ditolak', "INSERT INTO questions (title, status, closes_at, created_at) VALUES ('Q', 'aneh', 'x', 'x')");
$expect_fail('nama pemain kembar (beda huruf besar/kecil) ditolak', "INSERT INTO players (name, pin_hash, created_at) VALUES ('budi', 'x', 'x')");
$pdo->exec("INSERT INTO questions (title, closes_at, created_at) VALUES ('Q', '2026-12-31 00:00:00', 'x')");
$q = (int) $pdo->lastInsertId();
check('default question: status draft, min_bet 1000',
    $pdo->query("SELECT status || '/' || min_bet FROM questions WHERE id = $q")->fetchColumn() === 'draft/1000');
$pdo->exec("INSERT INTO options (question_id, label) VALUES ($q, 'A')");
$opt = (int) $pdo->lastInsertId();
$expect_fail('taruhan amount 0 ditolak', "INSERT INTO bets (player_id, question_id, option_id, amount, created_at) VALUES ($budi, $q, $opt, 0, 'x')");

echo "8. Helper\n";
check('now() format Y-m-d H:i:s', (bool) preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', now()));
check('timezone Asia/Jakarta', date_default_timezone_get() === 'Asia/Jakarta');
check('e() escape HTML', e('<b>"x"</b>') === '&lt;b&gt;&quot;x&quot;&lt;/b&gt;');
check('fmt_points(121428) = 121.428', fmt_points(121428) === '121.428');

// Bersih-bersih
$pdo = null;
array_map('unlink', glob("$tmp/*"));
@rmdir($tmp);

echo "\nHasil: $pass lolos, $fail gagal\n";
exit($fail ? 1 : 0);
