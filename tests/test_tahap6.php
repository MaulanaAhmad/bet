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

echo "A. Bonus (banyak pemain sekaligus)\n";
$n = give_bonus([$a, $b, $b], '5000', 'Bonus hadir di garis finish', 1);
check('bonus ke 2 pemain (id ganda diabaikan)', $n === 2 && get_balance($a) === 105000 && get_balance($b) === 105000);
$tx = $pdo->query("SELECT * FROM point_transactions WHERE type = 'bonus' AND player_id = $a")->fetch();
check('tercatat type bonus, catatan & created_by admin', $tx['note'] === 'Bonus hadir di garis finish' && (int) $tx['created_by'] === 1);
give_bonus([1], 20000, 'Modal admin ikut main', 1);
check('admin bisa diberi bonus untuk ikut bertaruh', get_balance(1) === 20000);
expect_error('bonus tanpa catatan ditolak', fn() => give_bonus([$a], 1000, '  ', 1), 'Catatan wajib');
expect_error('bonus tanpa penerima ditolak', fn() => give_bonus([], 1000, 'x', 1), 'minimal satu');
expect_error('bonus negatif ditolak', fn() => give_bonus([$a], '-1000', 'x', 1), 'positif');
expect_error('bonus 0 ditolak', fn() => give_bonus([$a], '0', 'x', 1), 'lebih dari 0');
expect_error('bonus "10.5" ditolak (bukan dibaca 105)', fn() => give_bonus([$a], '10.5', 'x', 1), 'bulat');
$cnt = (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE type = 'bonus'")->fetchColumn();
expect_error('bonus ke pemain fiktif ditolak...', fn() => give_bonus([$c, 9999], 1000, 'x', 1), 'tidak ditemukan');
check('... dan TIDAK ada yang terlanjur dapat (atomik)',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE type = 'bonus'")->fetchColumn() === $cnt && get_balance($c) === 100000);

echo "B. Koreksi (adjustment)\n";
check('koreksi negatif: saldo baru dikembalikan', adjust_points($c, '-30000', 'Salah settle pertanyaan X', 1) === 70000);
check('koreksi positif dengan tanda "+" (saldo 70.000 -> 71.000)', adjust_points($c, '+1000', 'Koreksi kecil', 1) === 71000);
expect_error('koreksi yang membuat saldo minus ditolak', fn() => adjust_points($c, -999999, 'x', 1), 'minus');
check('koreksi tepat sampai 0 boleh', adjust_points($d, -100000, 'Tes nol', 1) === 0);
expect_error('koreksi 0 ditolak', fn() => adjust_points($d, '0', 'x', 1), 'tidak boleh 0');
expect_error('koreksi tanpa catatan ditolak', fn() => adjust_points($d, 100, '', 1), 'Catatan wajib');
adjust_points($d, 100000, 'Kembalikan', 1);
check('tipe adjustment tercatat di ledger',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE type = 'adjustment'")->fetchColumn() >= 3);

echo "C. Leaderboard\n";
// Saat ini: Ani 105.000, Beni 105.000, Caca ~70-71rb, Dedi 100.000, admin 20.000
$lb = leaderboard();
check('admin TIDAK ikut leaderboard', !in_array('Admin', array_column($lb, 'name'), true) && count($lb) === 4);
check('urut saldo terbesar: 105.000, 105.000, 100.000, 71.000', array_column($lb, 'balance') === [105000, 105000, 100000, 71000]);
check('saldo sama -> peringkat sama (1, 1, 3, 4)', array_column($lb, 'rank') === [1, 1, 3, 4]);
check('peringkat 1: Ani & Beni', array_slice(array_column($lb, 'name'), 0, 2) === ['Ani', 'Beni']);

echo "D. Riwayat poin\n";
$q = create_question(['title' => 'Siapa finish pertama?', 'type' => 'single', 'closes_at' => $future, 'min_bet' => 1000,
                      'options' => [['label' => 'Andi'], ['label' => 'Bayu']]]);
set_question_status($q, 'open');
$opts = $pdo->query("SELECT id FROM options WHERE question_id = $q ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
place_bet($a, $q, (int) $opts[0], 10000);
place_bet($b, $q, (int) $opts[1], 30000);
set_question_status($q, 'closed');
settle_question($q, [(int) $opts[0]], 1);
$h = point_history($a);
check('riwayat Ani: 4 transaksi, terbaru dulu', count($h) === 4 && $h[0]['type'] === 'payout' && end($h)['type'] === 'initial');
check('label Indonesia: Menang / Tebakan / Bonus / Saldo awal',
    array_column($h, 'type_label') === ['Menang', 'Tebakan', 'Bonus', 'Saldo awal']);
check('keterangan tebakan = judul → pilihan', $h[1]['desc'] === 'Siapa finish pertama? → Andi');
check('keterangan menang = catatan payout', $h[0]['desc'] === 'Menang: Siapa finish pertama?');
check('saldo berjalan: 100.000 → 105.000 → 95.000 → 135.000',
    array_reverse(array_column($h, 'balance')) === [100000, 105000, 95000, 135000]);
check('saldo berjalan terakhir = saldo dari ledger', $h[0]['balance'] === get_balance($a));
check('riwayat hanya milik pemain itu', !in_array(-30000, array_column($h, 'amount'), true));

echo "E. Data halaman pemain\n";
$st = player_state(['id' => $b, 'name' => 'Beni', 'is_admin' => 0]);
check('state berisi leaderboard & history', isset($st['leaderboard'], $st['history']) && count($st['history']) === 3);
check('leaderboard setelah settle: Ani #1 (135.000)', $st['leaderboard'][0]['name'] === 'Ani' && $st['leaderboard'][0]['balance'] === 135000);

echo "F. Lewat web\n";
start_server();
web_login('admin', 'Admin', '1234');
web_login('beni', 'Beni', '2222');
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_bonus', 'player_ids' => [$c, $d], 'amount' => '2500', 'note' => 'Bonus foto bareng']);
check('bonus massal lewat form -> redirect', $r['code'] === 302);
$r = http('GET', '/admin.php?tab=players', 'admin');
check('pesan "Bonus 2.500 poin diberikan ke 2 pemain"', str_contains($r['body'], 'Bonus 2.500 poin diberikan ke 2 pemain'));
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_bonus', 'player_ids' => [$c], 'amount' => '1000', 'note' => '']);
check('bonus tanpa catatan lewat form -> 422, pilihan pemain tetap tercentang',
    $r['code'] === 422 && str_contains($r['body'], 'Catatan wajib') && str_contains($r['body'], 'value="' . $c . '" checked'));
$r = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_adjust', 'id' => $d, 'amount' => '-999999', 'note' => 'x']);
check('koreksi bikin minus lewat form -> 422', $r['code'] === 422 && str_contains($r['body'], 'saldo akan jadi minus'));
$r = http('GET', "/admin.php?tab=players&history=$a", 'admin');
check('admin melihat riwayat poin Ani', str_contains($r['body'], 'Riwayat poin: Ani') && str_contains($r['body'], 'Menang: Siapa finish pertama?'));
check('halaman admin tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
$r = http('POST', '/admin.php', 'beni', ['action' => 'player_bonus', 'player_ids' => [$b], 'amount' => '999999', 'note' => 'curang',
                                         'csrf' => csrf_of(http('GET', '/index.php', 'beni')['body'])]);
check('pemain biasa memberi bonus ke diri sendiri -> 403', $r['code'] === 403 && get_balance($b) === 75000);
$st = json_decode(http('GET', '/api.php?action=state', 'beni')['body'], true);
check('API state pemain berisi leaderboard (tanpa admin) & riwayat sendiri',
    count($st['leaderboard']) === 4 && count($st['history']) === 3 && !in_array('Admin', array_column($st['leaderboard'], 'name'), true));
$r = http('GET', '/index.php', 'beni');
check('index.php tanpa PHP warning', $r['code'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));

finish_tests();
