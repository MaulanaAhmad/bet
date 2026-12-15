<?php
// Tes Tahap 6 (khusus CLI): php tests/test_tahap6.php
require __DIR__ . '/lib.php';

$pdo = setup_test_db();
require_once "$ROOT/admin_lib.php";
require_once "$ROOT/bet_lib.php";
require_once "$ROOT/settle_lib.php";

$future = date('Y-m-d H:i:s', time() + 86400);
$a = create_player('Ani', '1111');
$b = create_player('Beni', '2222');
$c = create_player('Caca', '3333');
$d = create_player('Dedi', '4444');

echo "A. Bonus sudah dihapus\n";
check('fungsi give_bonus tidak ada lagi', !function_exists('give_bonus'));
// Skor mulai 0; koreksi dipakai untuk menyiapkan data tes
check('semua pemain mulai dari 0 poin', array_map('get_balance', [$a, $b, $c, $d]) === [0, 0, 0, 0]);
adjust_points($a, 5, 'Koreksi tes', 1);
adjust_points($b, 5, 'Koreksi tes', 1);
adjust_points(1, 20, 'Admin ikut main', 1);
check('admin bisa diberi poin lewat koreksi', get_balance(1) === 20);

echo "B. Koreksi (adjustment) - skor boleh minus\n";
check('koreksi negatif boleh sampai minus: 0 -> -30', adjust_points($c, '-30', 'Salah settle pertanyaan X', 1) === -30);
check('koreksi positif dengan tanda "+" (-30 -> -29)', adjust_points($c, '+1', 'Koreksi kecil', 1) === -29);
check('koreksi -100 lalu +100 kembali ke 0', adjust_points($d, -100, 'Tes', 1) === -100 && adjust_points($d, 100, 'Kembalikan', 1) === 0);
expect_error('koreksi 0 ditolak', fn() => adjust_points($d, '0', 'x', 1), 'tidak boleh 0');
expect_error('koreksi tanpa catatan ditolak', fn() => adjust_points($d, 100, '', 1), 'Catatan wajib');
expect_error('koreksi desimal ditolak', fn() => adjust_points($d, '10.5', 'x', 1), 'bilangan bulat');
check('tipe adjustment tercatat di ledger',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE type = 'adjustment'")->fetchColumn() === 7);

echo "C. Leaderboard\n";
// Saat ini: Ani 5, Beni 5, Dedi 0, Caca -29, admin 20
$lb = leaderboard();
check('admin TIDAK ikut leaderboard', !in_array('Admin', array_column($lb, 'name'), true) && count($lb) === 4);
check('urut skor terbesar, minus paling bawah: 5, 5, 0, -29', array_column($lb, 'balance') === [5, 5, 0, -29]);
check('skor sama -> peringkat sama (1, 1, 3, 4)', array_column($lb, 'rank') === [1, 1, 3, 4]);
check('peringkat 1: Ani & Beni', array_slice(array_column($lb, 'name'), 0, 2) === ['Ani', 'Beni']);

echo "D. Riwayat poin\n";
$q = create_question(['title' => 'Siapa finish pertama?', 'type' => 'single', 'closes_at' => $future, 'min_bet' => 10,
                      'options' => [['label' => 'Andi'], ['label' => 'Bayu']]]);
set_question_status($q, 'open');
$opts = $pdo->query("SELECT id FROM options WHERE question_id = $q ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
place_bet($a, $q, (int) $opts[0]);
place_bet($b, $q, (int) $opts[1]);
set_question_status($q, 'closed');
settle_question($q, [(int) $opts[0]], 1);
$h = point_history($a);
check('riwayat Ani: 3 transaksi, terbaru dulu', count($h) === 3 && $h[0]['type'] === 'payout' && end($h)['type'] === 'adjustment');
check('label Indonesia: Menang / Tebakan / Koreksi', array_column($h, 'type_label') === ['Menang', 'Tebakan', 'Koreksi']);
check('keterangan tebakan = judul → pilihan', $h[1]['desc'] === 'Siapa finish pertama? → Andi');
check('keterangan menang = catatan payout', $h[0]['desc'] === 'Menang: Siapa finish pertama?');
check('total berjalan: 5 → -5 → 15', array_reverse(array_column($h, 'balance')) === [5, -5, 15]);
check('total berjalan terakhir = skor dari ledger', $h[0]['balance'] === get_balance($a));
check('riwayat hanya milik pemain itu', count(array_filter($h, fn($t) => $t['desc'] === 'Siapa finish pertama? → Bayu')) === 0);

echo "E. Data halaman pemain\n";
$st = player_state(['id' => $b, 'name' => 'Beni', 'is_admin' => 0]);
check('state berisi leaderboard & history', isset($st['leaderboard'], $st['history']) && count($st['history']) === 2);
check('Beni kalah: skor 5 - 10 = -5', $st['balance'] === -5);
check('leaderboard setelah settle: Ani #1 (15)', $st['leaderboard'][0]['name'] === 'Ani' && $st['leaderboard'][0]['balance'] === 15);

echo "F. Lewat web\n";
start_server();
web_login('admin', 'Admin', '1234');
web_login('beni', 'Beni', '2222');
$r = http('GET', '/admin.php?tab=players', 'admin');
check('form bonus tidak tampil lagi di admin', !str_contains($r['body'], 'Beri bonus') && !str_contains($r['body'], 'player_bonus'));
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_bonus', 'player_ids' => [$c], 'amount' => '1000', 'note' => 'x']);
check('aksi bonus lewat POST ditolak (aksi tidak dikenal)', $r['code'] === 422 && str_contains($r['body'], 'Aksi tidak dikenal'));
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_adjust', 'id' => $d, 'amount' => '-50', 'note' => 'x']);
check('koreksi minus lewat form -> diterima, Dedi jadi -50', $r['code'] === 302 && get_balance($d) === -50);
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_adjust', 'id' => $d, 'amount' => 'abc', 'note' => 'x']);
check('koreksi bukan angka lewat form -> 422', $r['code'] === 422 && get_balance($d) === -50);
$r = http('GET', "/admin.php?tab=players&history=$a", 'admin');
check('admin melihat riwayat poin Ani', str_contains($r['body'], 'Riwayat poin: Ani') && str_contains($r['body'], 'Menang: Siapa finish pertama?'));
check('halaman admin tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
$r = http('POST', '/admin.php', 'beni', ['action' => 'player_adjust', 'id' => $b, 'amount' => '999999', 'note' => 'curang',
                                         'csrf' => csrf_of(http('GET', '/index.php', 'beni')['body'])]);
check('pemain biasa memberi koreksi ke diri sendiri -> 403', $r['code'] === 403 && get_balance($b) === -5);
$st = json_decode(http('GET', '/api.php?action=state', 'beni')['body'], true);
check('API state pemain berisi leaderboard (tanpa admin) & riwayat sendiri',
    count($st['leaderboard']) === 4 && count($st['history']) === 2 && !in_array('Admin', array_column($st['leaderboard'], 'name'), true));
$r = http('GET', '/index.php', 'beni');
check('index.php tanpa PHP warning', $r['code'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));

finish_tests();
