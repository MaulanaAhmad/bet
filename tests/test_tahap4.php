<?php
// Tes Tahap 4 (khusus CLI): php tests/test_tahap4.php
require __DIR__ . '/lib.php';

$pdo = setup_test_db();
require_once "$ROOT/admin_lib.php";
require_once "$ROOT/bet_lib.php";

$future = date('Y-m-d H:i:s', time() + 86400);
$p1 = create_player('P1', '1111');
$p2 = create_player('P2', '2222');
$p3 = create_player('P3', '3333');
$mk = function (string $title, array $labels, string $closes, int $min = 1000, string $type = 'single') {
    return create_question(['title' => $title, 'type' => $type, 'closes_at' => $closes, 'min_bet' => $min,
                            'options' => array_map(fn($l) => ['label' => $l], $labels)]);
};
$opt = function (int $q, string $label) use ($pdo): int {
    $s = $pdo->prepare('SELECT id FROM options WHERE question_id = ? AND label = ?');
    $s->execute([$q, $label]);
    return (int) $s->fetchColumn();
};

$q1 = $mk('Siapa finish pertama?', ['A', 'B', 'C'], $future);
set_question_status($q1, 'open');

echo "A. Taruhan valid (skenario SPEC 11 langkah 3)\n";
$b1 = place_bet($p1, $q1, $opt($q1, 'A'), 30000);
place_bet($p2, $q1, $opt($q1, 'B'), 50000);
place_bet($p3, $q1, $opt($q1, 'B'), '20000'); // string angka juga diterima
check('saldo P1 70.000, P2 50.000, P3 80.000',
    get_balance($p1) === 70000 && get_balance($p2) === 50000 && get_balance($p3) === 80000);
$pool = (int) $pdo->query("SELECT SUM(amount) FROM bets WHERE question_id = $q1")->fetchColumn();
check('pool = 100.000', $pool === 100000);
$tx = $pdo->query("SELECT * FROM point_transactions WHERE ref_bet_id = $b1")->fetch();
check('ledger: type bet, -30.000, ref_bet_id & ref_question_id terisi',
    $tx['type'] === 'bet' && (int) $tx['amount'] === -30000 && (int) $tx['ref_question_id'] === $q1);
check('tabel players tetap tanpa kolom saldo',
    !in_array('balance', $pdo->query('PRAGMA table_info(players)')->fetchAll(PDO::FETCH_COLUMN, 1), true));
place_bet($p1, $q1, $opt($q1, 'A'), 1000);
place_bet($p1, $q1, $opt($q1, 'C'), 1000);
check('boleh pasang berkali-kali, di opsi sama maupun beda', get_balance($p1) === 68000
    && (int) $pdo->query("SELECT COUNT(*) FROM bets WHERE player_id = $p1")->fetchColumn() === 3);

echo "B. Validasi (bagian 7 + skenario SPEC 11 langkah 9)\n";
$count_before = (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn();
$tx_before    = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
expect_error('melebihi saldo ditolak', fn() => place_bet($p2, $q1, $opt($q1, 'A'), 50001), 'Saldo tidak cukup');
check('... saldo P2 tetap 50.000', get_balance($p2) === 50000);
place_bet($p2, $q1, $opt($q1, 'A'), 50000);
check('pasang tepat seluruh saldo boleh (P2 jadi 0)', get_balance($p2) === 0);
expect_error('saldo 0 lalu pasang lagi ditolak', fn() => place_bet($p2, $q1, $opt($q1, 'A'), 1000), 'Saldo tidak cukup');
expect_error('di bawah min_bet ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), 999), 'Minimal tebakan 1.000');
expect_error('nominal 0 ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), 0), 'lebih dari 0');
expect_error('nominal minus ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), -5000), 'lebih dari 0');
expect_error('nominal desimal (float) ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), 1500.5), 'bilangan bulat');
expect_error('nominal "1500.5" ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), '1500.5'), 'bilangan bulat');
expect_error('nominal "1e4" ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), '1e4'), 'bilangan bulat');
expect_error('nominal null ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), null), 'bilangan bulat');
expect_error('nominal raksasa ditolak', fn() => place_bet($p3, $q1, $opt($q1, 'A'), '99999999999999999999'), 'bilangan bulat');

$q2 = $mk('Pertanyaan lain', ['X', 'Y'], $future);
expect_error('pertanyaan draft ditolak', fn() => place_bet($p3, $q2, $opt($q2, 'X'), 1000), 'tidak sedang dibuka');
set_question_status($q2, 'open');
expect_error('opsi milik pertanyaan lain ditolak', fn() => place_bet($p3, $q1, $opt($q2, 'X'), 1000), 'Pilihan tidak valid');
expect_error('opsi fiktif ditolak', fn() => place_bet($p3, $q1, 999999, 1000), 'Pilihan tidak valid');
expect_error('pertanyaan fiktif ditolak', fn() => place_bet($p3, 999999, $opt($q1, 'A'), 1000), 'tidak ditemukan');
set_question_status($q2, 'closed');
expect_error('pertanyaan closed ditolak', fn() => place_bet($p3, $q2, $opt($q2, 'X'), 1000), 'tidak sedang dibuka');

// closes_at lewat tapi status masih "open" (admin belum klik Tutup) -> tetap ditolak oleh waktu server
$q3 = $mk('Lewat waktu', ['Ya', 'Tidak'], $future);
set_question_status($q3, 'open');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 1), $q3]);
expect_error('setelah closes_at ditolak walau status masih open', fn() => place_bet($p3, $q3, $opt($q3, 'Ya'), 1000), 'sudah ditutup');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([now(), $q3]);
expect_error('tepat di detik closes_at juga ditolak (>=)', fn() => place_bet($p3, $q3, $opt($q3, 'Ya'), 1000), 'sudah ditutup');

$count_after = (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn();
$tx_after    = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
check('semua taruhan yang ditolak tidak meninggalkan jejak di bets/ledger',
    $count_after === $count_before + 1 && $tx_after === $tx_before + 1); // +1 = taruhan "seluruh saldo" P2

echo "C. Klik ganda bersamaan (10 proses paralel)\n";
$p4 = create_player('P4', '4444'); // saldo 100.000; tiap proses pasang 30.000 -> maksimal 3 yang boleh lolos
$go = "$TMP/go";
$child = "$TMP/child.php";
file_put_contents($child, '<?php
require ' . var_export("$ROOT/bet_lib.php", true) . ';
while (!file_exists(' . var_export($go, true) . ')) { usleep(1000); } // tunggu aba-aba bersamaan
try { place_bet(' . $p4 . ', ' . $q1 . ', ' . $opt($q1, 'A') . ', 30000); echo "OK"; }
catch (AppError $e) { echo "TOLAK"; }
catch (Throwable $e) { echo "ERROR:" . $e->getMessage(); }');
$procs = [];
for ($i = 0; $i < 10; $i++) {
    $procs[] = proc_open(['php', '-d', "auto_prepend_file=$TMP/prepend.php", $child], [1 => ['pipe', 'w']], $pp);
    $pipes_list[] = $pp[1];
}
usleep(300000);
touch($go);
$results = [];
foreach ($procs as $i => $proc) {
    $results[] = stream_get_contents($pipes_list[$i]);
    proc_close($proc);
}
$ok = count(array_filter($results, fn($r) => $r === 'OK'));
$tolak = count(array_filter($results, fn($r) => $r === 'TOLAK'));
check("tepat 3 lolos, 7 ditolak (hasil: $ok lolos, $tolak ditolak)", $ok === 3 && $tolak === 7, implode(',', $results));
check('saldo P4 = 10.000, tidak pernah minus', get_balance($p4) === 10000);
check('jumlah bets P4 = jumlah transaksi bet P4 = 3',
    (int) $pdo->query("SELECT COUNT(*) FROM bets WHERE player_id = $p4")->fetchColumn() === 3
    && (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE player_id = $p4 AND type = 'bet'")->fetchColumn() === 3);
$mismatch = (int) $pdo->query(
    "SELECT COUNT(*) FROM bets b LEFT JOIN point_transactions t ON t.ref_bet_id = b.id AND t.type = 'bet'
     WHERE t.id IS NULL OR t.amount <> -b.amount")->fetchColumn();
check('setiap taruhan punya pasangan transaksi ledger yang cocok', $mismatch === 0);

echo "D. Data halaman pemain\n";
$state = player_state(['id' => $p1, 'name' => 'P1', 'is_admin' => 0]);
$titles = array_column($state['questions'], 'title');
check('draft tidak tampil, open/closed tampil', !in_array('Draft rahasia', $titles, true)
    && in_array('Siapa finish pertama?', $titles, true) && in_array('Pertanyaan lain', $titles, true));
$mk('Draft rahasia', ['1', '2'], $future);
$titles = array_column(player_questions($p1), 'title');
check('pertanyaan draft tidak pernah dikirim ke pemain', !in_array('Draft rahasia', $titles, true));
$byTitle = array_column(player_questions($p1), null, 'title');
check('phase: open / waiting (closed) / waiting (open tapi lewat waktu)',
    $byTitle['Siapa finish pertama?']['phase'] === 'open' && $byTitle['Pertanyaan lain']['phase'] === 'waiting'
    && $byTitle['Lewat waktu']['phase'] === 'waiting');
$qq = $byTitle['Siapa finish pertama?'];
$stakes = array_column($qq['options'], 'stake', 'label');
$mine   = array_column($qq['options'], 'my_stake', 'label');
check('total pool & total per opsi benar', $qq['total_pool'] === 242000
    && $stakes === ['A' => 171000, 'B' => 70000, 'C' => 1000]);
check('my_stake hanya milik P1 (A 31.000, B 0, C 1.000)', $mine === ['A' => 31000, 'B' => 0, 'C' => 1000]);
$ps = player_state(['id' => $p1, 'name' => 'P1', 'is_admin' => 0]);
$json = json_encode(['questions' => $ps['questions'], 'bets' => $ps['bets']]);
check('data pertanyaan & taruhan tidak berisi nama/ID pemain lain', !str_contains($json, '"P2"') && !str_contains($json, '"player_id"'));
$lb_keys = array_unique(array_merge(...array_map('array_keys', $ps['leaderboard'] ?? [[]])));
sort($lb_keys);
check('leaderboard hanya berisi peringkat/nama/saldo, tanpa data taruhan', $lb_keys === ['balance', 'id', 'name', 'rank']);
$bets = my_bets($p1);
check('taruhan saya: 3 taruhan, status "menunggu", terbaru dulu',
    count($bets) === 3 && array_unique(array_column($bets, 'status')) === ['menunggu'] && $bets[0]['option_label'] === 'C');

echo "E. Lewat web (HTTP + api.php)\n";
start_server();
$r = http('GET', '/api.php?action=state', 'anon');
check('API tanpa login -> 401 JSON', $r['code'] === 401 && json_decode($r['body'], true)['ok'] === false);
$qx = $mk('</script><script>alert(1)</script>', ['<img src=x onerror=alert(2)>', 'B'], $future);
set_question_status($qx, 'open');
web_login('p3', 'P3', '3333');
$r = http('GET', '/index.php', 'p3');
check('index.php tampil, saldo 80.000 tersisip di halaman', $r['code'] === 200 && str_contains($r['body'], '80.000')
    && str_contains($r['body'], 'window.INITIAL_STATE'));
check('judul/opsi berbahaya aman di JSON tersisip (tidak ada tag mentah)',
    !str_contains($r['body'], '</script><script>alert(1)') && !str_contains($r['body'], '<img src=x')
    && str_contains($r['body'], '\\u003C\\/script\\u003E'));
check('index.php tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
$token = csrf_of($r['body']);
$r = http('GET', '/api.php?action=state', 'p3');
$st = json_decode($r['body'], true);
check('GET state -> saldo 80.000 + daftar pertanyaan', $r['code'] === 200 && $st['balance'] === 80000 && count($st['questions']) >= 3);

$api_bet = function (string $jar, array $body, ?string $csrf) use (&$BASE, $TMP) {
    $cmd = 'curl -s -i -X POST -H "Content-Type: application/json"'
         . ($csrf !== null ? ' -H ' . escapeshellarg("X-CSRF-Token: $csrf") : '')
         . ' -b ' . escapeshellarg("$TMP/$jar.jar") . ' --data ' . escapeshellarg(json_encode($body))
         . ' ' . escapeshellarg($GLOBALS['BASE'] . '/api.php?action=bet');
    $raw = shell_exec($cmd);
    [$head, $b] = explode("\r\n\r\n", $raw, 2);
    preg_match('#HTTP/\S+ (\d+)#', $head, $m);
    return ['code' => (int) $m[1], 'json' => json_decode($b, true)];
};
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C'), 'amount' => 5000], null);
check('POST bet tanpa CSRF -> 400', $r['code'] === 400 && get_balance($p3) === 80000);
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C'), 'amount' => 5000], $token);
check('POST bet valid -> ok, saldo baru 75.000 ikut dikirim', $r['code'] === 200 && $r['json']['ok'] && $r['json']['balance'] === 75000);
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C'), 'amount' => 999999], $token);
check('POST bet melebihi saldo -> 422 + pesan', $r['code'] === 422 && str_contains($r['json']['error'], 'Saldo tidak cukup'));
$r = $api_bet('p3', ['question_id' => $q3, 'option_id' => $opt($q3, 'Ya'), 'amount' => 1000], $token);
check('POST bet setelah closes_at -> 422', $r['code'] === 422 && str_contains($r['json']['error'], 'sudah ditutup'));
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C'), 'amount' => '5000.5'], $token);
check('POST bet nominal desimal -> 422', $r['code'] === 422);
check('saldo P3 akhir 75.000 (dari ledger)', get_balance($p3) === 75000);
$r = http('GET', '/api.php?action=hapus', 'p3');
check('aksi API tak dikenal -> 404', $r['code'] === 404);

finish_tests();
