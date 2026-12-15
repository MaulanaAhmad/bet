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
$mk = function (string $title, array $labels, string $closes, int $ticket = 20, string $type = 'single') {
    return create_question(['title' => $title, 'type' => $type, 'closes_at' => $closes, 'min_bet' => $ticket,
                            'options' => array_map(fn($l) => ['label' => $l], $labels)]);
};
$opt = function (int $q, string $label) use ($pdo): int {
    $s = $pdo->prepare('SELECT id FROM options WHERE question_id = ? AND label = ?');
    $s->execute([$q, $label]);
    return (int) $s->fetchColumn();
};
$nbets = fn(int $p) => (int) $pdo->query("SELECT COUNT(*) FROM bets WHERE player_id = $p")->fetchColumn();

$q1 = $mk('Siapa finish pertama?', ['A', 'B', 'C'], $future); // tiket 20 poin
set_question_status($q1, 'open');

echo "A. Pilih jawaban: tiket sama rata, skor mulai 0 dan boleh minus\n";
check('skor awal semua pemain 0', get_balance($p1) === 0 && get_balance($p2) === 0 && get_balance($p3) === 0);
$r1 = place_bet($p1, $q1, $opt($q1, 'A'));
place_bet($p2, $q1, $opt($q1, 'B'));
place_bet($p3, $q1, $opt($q1, 'B'));
check('tiket dipotong: P1/P2/P3 = -20 (skor boleh minus, tanpa "saldo tidak cukup")',
    get_balance($p1) === -20 && get_balance($p2) === -20 && get_balance($p3) === -20);
check('place_bet pertama: changed = false', $r1['changed'] === false);
$pool = (int) $pdo->query("SELECT SUM(amount) FROM bets WHERE question_id = $q1")->fetchColumn();
check('pool = 60 (3 x 20)', $pool === 60);
$tx = $pdo->query("SELECT * FROM point_transactions WHERE ref_bet_id = {$r1['bet_id']}")->fetch();
check('ledger: type bet, -20, ref_bet_id & ref_question_id terisi',
    $tx['type'] === 'bet' && (int) $tx['amount'] === -20 && (int) $tx['ref_question_id'] === $q1);
check('tabel players tetap tanpa kolom saldo',
    !in_array('balance', $pdo->query('PRAGMA table_info(players)')->fetchAll(PDO::FETCH_COLUMN, 1), true));

echo "B. Ganti pilihan (gratis, tetap 1 tebakan)\n";
$tx_before = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
$r = place_bet($p1, $q1, $opt($q1, 'C'));
check('ganti A -> C: changed = true, bet_id sama', $r['changed'] === true && $r['bet_id'] === $r1['bet_id']);
check('ganti pilihan tidak memotong poin lagi (P1 tetap -20)', get_balance($p1) === -20);
check('ganti pilihan tidak menambah transaksi ledger',
    (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn() === $tx_before);
check('P1 tetap 1 tebakan, sekarang di C', $nbets($p1) === 1
    && (int) $pdo->query("SELECT option_id FROM bets WHERE player_id = $p1")->fetchColumn() === $opt($q1, 'C'));
expect_error('pilih opsi yang sama lagi ditolak (tidak dobel)', fn() => place_bet($p1, $q1, $opt($q1, 'C')), 'sudah pilihanmu');
place_bet($p1, $q1, $opt($q1, 'A')); // kembali ke A untuk tes berikutnya
check('ganti balik ke A, masih 1 tebakan & -20', $nbets($p1) === 1 && get_balance($p1) === -20);

echo "C. Validasi (bagian 7 + skenario SPEC 11 langkah 9)\n";
$count_before = (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn();
$tx_before    = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
$q2 = $mk('Pertanyaan lain', ['X', 'Y'], $future);
expect_error('pertanyaan draft ditolak', fn() => place_bet($p3, $q2, $opt($q2, 'X')), 'tidak sedang dibuka');
set_question_status($q2, 'open');
expect_error('opsi milik pertanyaan lain ditolak', fn() => place_bet($p3, $q1, $opt($q2, 'X')), 'Pilihan tidak valid');
expect_error('opsi fiktif ditolak', fn() => place_bet($p3, $q1, 999999), 'Pilihan tidak valid');
expect_error('pertanyaan fiktif ditolak', fn() => place_bet($p3, 999999, $opt($q1, 'A')), 'tidak ditemukan');
set_question_status($q2, 'closed');
expect_error('pertanyaan closed ditolak', fn() => place_bet($p3, $q2, $opt($q2, 'X')), 'tidak sedang dibuka');

// closes_at lewat tapi status masih "open" (admin belum klik Tutup) -> tetap ditolak oleh waktu server
$q3 = $mk('Lewat waktu', ['Ya', 'Tidak'], $future);
set_question_status($q3, 'open');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 1), $q3]);
expect_error('setelah closes_at ditolak walau status masih open', fn() => place_bet($p3, $q3, $opt($q3, 'Ya')), 'sudah ditutup');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([now(), $q3]);
expect_error('tepat di detik closes_at juga ditolak (>=)', fn() => place_bet($p3, $q3, $opt($q3, 'Ya')), 'sudah ditutup');
// ganti pilihan setelah lewat waktu juga ditolak
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 1), $q1]);
expect_error('ganti pilihan setelah closes_at ditolak', fn() => place_bet($p2, $q1, $opt($q1, 'A')), 'sudah ditutup');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([$future, $q1]);

$count_after = (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn();
$tx_after    = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
$p2opt = (int) $pdo->query("SELECT option_id FROM bets WHERE player_id = $p2")->fetchColumn();
check('semua yang ditolak tidak meninggalkan jejak di bets/ledger, pilihan P2 tetap B',
    $count_after === $count_before && $tx_after === $tx_before && $p2opt === $opt($q1, 'B'));

echo "D. Klik ganda bersamaan (10 proses paralel, pemain sama, pertanyaan sama)\n";
$p4 = create_player('P4', '4444');
$go = "$TMP/go";
$child = "$TMP/child.php";
file_put_contents($child, '<?php
require ' . var_export("$ROOT/bet_lib.php", true) . ';
while (!file_exists(' . var_export($go, true) . ')) { usleep(1000); } // tunggu aba-aba bersamaan
try { place_bet(' . $p4 . ', ' . $q1 . ', ' . $opt($q1, 'A') . '); echo "OK"; }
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
check("tepat 1 lolos, 9 ditolak \"sudah pilihanmu\" (hasil: $ok lolos, $tolak ditolak)", $ok === 1 && $tolak === 9, implode(',', $results));
check('P4: 1 tebakan, tiket terpotong sekali (-20)', $nbets($p4) === 1 && get_balance($p4) === -20
    && (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE player_id = $p4 AND type = 'bet'")->fetchColumn() === 1);
$mismatch = (int) $pdo->query(
    "SELECT COUNT(*) FROM bets b LEFT JOIN point_transactions t ON t.ref_bet_id = b.id AND t.type = 'bet'
     WHERE t.id IS NULL OR t.amount <> -b.amount")->fetchColumn();
check('setiap taruhan punya pasangan transaksi ledger yang cocok', $mismatch === 0);

echo "E. Data halaman pemain\n";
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
$pickers = array_column($qq['options'], 'pickers', 'label');
$mine    = array_column($qq['options'], 'my_stake', 'label');
check('tiket, pool & jumlah pemilih per opsi benar (A: P1+P4, B: P2+P3)', $qq['ticket'] === 20 && $qq['total_pool'] === 80
    && $pickers === ['A' => 2, 'B' => 2, 'C' => 0]);
check('pilihan P1 saja yang ditandai (A)', $mine === ['A' => 20, 'B' => 0, 'C' => 0]);
$ps = player_state(['id' => $p1, 'name' => 'P1', 'is_admin' => 0]);
$json = json_encode(['questions' => $ps['questions'], 'bets' => $ps['bets']]);
check('data pertanyaan & taruhan tidak berisi nama/ID pemain lain', !str_contains($json, '"P2"') && !str_contains($json, '"player_id"'));
$lb_keys = array_unique(array_merge(...array_map('array_keys', $ps['leaderboard'] ?? [[]])));
sort($lb_keys);
check('leaderboard hanya berisi peringkat/nama/saldo, tanpa data taruhan', $lb_keys === ['balance', 'id', 'name', 'rank']);
$bets = my_bets($p1);
check('taruhan saya: 1 tebakan di A, status "menunggu", net -20',
    count($bets) === 1 && $bets[0]['status'] === 'menunggu' && $bets[0]['option_label'] === 'A' && $bets[0]['net'] === -20);

echo "F. Lewat web (HTTP + api.php)\n";
start_server();
$r = http('GET', '/api.php?action=state', 'anon');
check('API tanpa login -> 401 JSON', $r['code'] === 401 && json_decode($r['body'], true)['ok'] === false);
$qx = $mk('</script><script>alert(1)</script>', ['<img src=x onerror=alert(2)>', 'B'], $future);
set_question_status($qx, 'open');
web_login('p3', 'P3', '3333');
$r = http('GET', '/index.php', 'p3');
check('index.php tampil, poin -20 tersisip di halaman', $r['code'] === 200 && str_contains($r['body'], '-20</span> poin')
    && str_contains($r['body'], 'window.INITIAL_STATE'));
check('judul/opsi berbahaya aman di JSON tersisip (tidak ada tag mentah)',
    !str_contains($r['body'], '</script><script>alert(1)') && !str_contains($r['body'], '<img src=x')
    && str_contains($r['body'], '\\u003C\\/script\\u003E'));
check('index.php tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
$token = csrf_of($r['body']);
$r = http('GET', '/api.php?action=state', 'p3');
$st = json_decode($r['body'], true);
check('GET state -> poin -20 + daftar pertanyaan', $r['code'] === 200 && $st['balance'] === -20 && count($st['questions']) >= 3);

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
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C')], null);
check('POST bet tanpa CSRF -> 400, pilihan tidak berubah', $r['code'] === 400 && get_balance($p3) === -20
    && (int) $pdo->query("SELECT option_id FROM bets WHERE player_id = $p3")->fetchColumn() === $opt($q1, 'B'));
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C')], $token);
check('POST ganti pilihan B -> C -> ok, pesan "Pilihan diganti", poin tetap -20',
    $r['code'] === 200 && $r['json']['ok'] && $r['json']['message'] === 'Pilihan diganti.' && $r['json']['balance'] === -20);
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => $opt($q1, 'C')], $token);
check('POST pilih opsi yang sama -> 422 "sudah pilihanmu"', $r['code'] === 422 && str_contains($r['json']['error'], 'sudah pilihanmu'));
$r = $api_bet('p3', ['question_id' => $qx, 'option_id' => $opt($qx, 'B')], $token);
check('POST tebakan baru -> ok, "berhasil dipasang", poin -40',
    $r['code'] === 200 && $r['json']['message'] === 'Tebakan berhasil dipasang.' && $r['json']['balance'] === -40);
$r = $api_bet('p3', ['question_id' => $q3, 'option_id' => $opt($q3, 'Ya')], $token);
check('POST bet setelah closes_at -> 422', $r['code'] === 422 && str_contains($r['json']['error'], 'sudah ditutup'));
$r = $api_bet('p3', ['question_id' => $q1, 'option_id' => 'abc'], $token);
check('POST option_id ngawur -> 422', $r['code'] === 422);
check('poin P3 akhir -40 (dari ledger)', get_balance($p3) === -40);
$r = http('GET', '/api.php?action=hapus', 'p3');
check('aksi API tak dikenal -> 404', $r['code'] === 404);

finish_tests();
