<?php
// Tes Tahap 5 (khusus CLI): php tests/test_tahap5.php
// Bagian A = 10 skenario uji wajib SPEC bagian 11, persis dengan angka di SPEC.
require __DIR__ . '/lib.php';

$pdo = setup_test_db();
require_once "$ROOT/admin_lib.php";
require_once "$ROOT/bet_lib.php";
require_once "$ROOT/settle_lib.php";

$future = date('Y-m-d H:i:s', time() + 86400);
$mk = function (string $title, array $labels, string $type = 'single') use ($future) {
    $id = create_question(['title' => $title, 'type' => $type, 'closes_at' => $future, 'min_bet' => 1000,
                           'options' => array_map(fn($l) => ['label' => $l], $labels)]);
    set_question_status($id, 'open');
    return $id;
};
$opt = function (int $q, string $label) use ($pdo): int {
    $s = $pdo->prepare('SELECT id FROM options WHERE question_id = ? AND label = ?');
    $s->execute([$q, $label]);
    return (int) $s->fetchColumn();
};
$bal = fn(...$ids) => array_map('get_balance', $ids);
$pts = fn(array $a) => implode(' / ', array_map('fmt_points', $a));

echo "=== A. SKENARIO UJI WAJIB (SPEC bagian 11) ===\n";

echo "1. 3 pemain, masing-masing saldo 100.000\n";
$p1 = create_player('P1', '1111');
$p2 = create_player('P2', '2222');
$p3 = create_player('P3', '3333');
check('saldo P1/P2/P3 = 100.000 / 100.000 / 100.000 -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === [100000, 100000, 100000]);

echo "2. Pertanyaan \"Siapa finish pertama?\" opsi A, B, C\n";
$q = $mk('Siapa finish pertama?', ['A', 'B', 'C']);
check('pertanyaan dibuka dengan 3 opsi', (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $q")->fetchColumn() === 3);

echo "3. P1 30.000 di A, P2 50.000 di B, P3 20.000 di B\n";
place_bet($p1, $q, $opt($q, 'A'), 30000);
place_bet($p2, $q, $opt($q, 'B'), 50000);
place_bet($p3, $q, $opt($q, 'B'), 20000);
$pool = (int) $pdo->query("SELECT SUM(amount) FROM bets WHERE question_id = $q")->fetchColumn();
check('pool = 100.000 -> ' . fmt_points($pool), $pool === 100000);

echo "4. Settle: B menang -> P2 71.428, P3 28.571, P1 0\n";
expect_error('(settle saat masih open ditolak, harus ditutup dulu)', fn() => settle_question($q, [$opt($q, 'B')], 1), 'Ditutup');
set_question_status($q, 'closed');
$preview = compute_settlement($pdo, $q, [$opt($q, 'B')]);
$s = settle_question($q, [$opt($q, 'B')], 1);
$credit = array_column($s['players'], 'credit', 'player_name');
check('P2 dapat 71.428 -> ' . fmt_points($credit['P2']), $credit['P2'] === 71428);
check('P3 dapat 28.571 -> ' . fmt_points($credit['P3']), $credit['P3'] === 28571);
check('P1 dapat 0 -> ' . fmt_points($credit['P1']), $credit['P1'] === 0);
check('P1 tidak mendapat transaksi payout sama sekali',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE player_id = $p1 AND type = 'payout'")->fetchColumn() === 0);
check('preview sama persis dengan hasil settle', $preview['players'] === $s['players'] && $preview['total_paid'] === $s['total_paid']);
$log = $pdo->query("SELECT * FROM settle_logs WHERE question_id = $q")->fetch();
check('sisa pembulatan 1 poin tercatat di settle_logs (100.000 - 71.428 - 28.571)', (int) $log['remainder'] === 1 && (int) $log['total_paid'] === 99999);
check('status settled + settled_at terisi + B ditandai pemenang',
    $pdo->query("SELECT status FROM questions WHERE id = $q")->fetchColumn() === 'settled'
    && $pdo->query("SELECT settled_at FROM questions WHERE id = $q")->fetchColumn() !== null
    && $pdo->query("SELECT GROUP_CONCAT(label) FROM options WHERE question_id = $q AND is_winner = 1")->fetchColumn() === 'B');

echo "5. Saldo akhir: P1 70.000, P2 121.428, P3 108.571\n";
check('saldo P1 / P2 / P3 = 70.000 / 121.428 / 108.571 -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === [70000, 121428, 108571]);

echo "6. Coba settle lagi -> harus ditolak\n";
$tx_before = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
expect_error('settle kedua (B lagi) ditolak', fn() => settle_question($q, [$opt($q, 'B')], 1), 'dua kali');
expect_error('settle kedua dengan pemenang lain (A) juga ditolak', fn() => settle_question($q, [$opt($q, 'A')], 1), 'dua kali');
check('tidak ada transaksi baru & saldo tidak berubah',
    (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn() === $tx_before
    && $bal($p1, $p2, $p3) === [70000, 121428, 108571]);
check('pemenang tetap B (tidak tertimpa A)',
    $pdo->query("SELECT GROUP_CONCAT(label) FROM options WHERE question_id = $q AND is_winner = 1")->fetchColumn() === 'B');

echo "7. Pertanyaan lain: semua pasang di A, C menang -> semua refund\n";
$before = $bal($p1, $p2, $p3);
$q7 = $mk('Pertanyaan 7', ['A', 'B', 'C']);
place_bet($p1, $q7, $opt($q7, 'A'), 10000);
place_bet($p2, $q7, $opt($q7, 'A'), 20000);
place_bet($p3, $q7, $opt($q7, 'A'), 5000);
check('saldo turun setelah pasang', $bal($p1, $p2, $p3) === [$before[0] - 10000, $before[1] - 20000, $before[2] - 5000]);
set_question_status($q7, 'closed');
$s7 = settle_question($q7, [$opt($q7, 'C')], 1);
check('mode refund (tidak ada yang memilih C)', $s7['mode'] === 'refund' && $s7['winning_stake'] === 0);
check('saldo kembali persis seperti sebelum taruhan -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === $before);
check('3 transaksi refund, tidak ada payout',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $q7 AND type = 'refund'")->fetchColumn() === 3
    && (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $q7 AND type = 'payout'")->fetchColumn() === 0);
check('settle_logs mencatat action = refund', $pdo->query("SELECT action FROM settle_logs WHERE question_id = $q7")->fetchColumn() === 'refund');
check('"Taruhan saya" P1 menampilkan status dikembalikan', my_bets($p1)[0]['status'] === 'dikembalikan');

echo "8. Tipe multi (Top 3) dengan 2 opsi pemenang -> pembagian proporsional\n";
// Pool 100.000; pemenang A + B -> winning_stake = 10.000 + 20.000 = 30.000
$before = $bal($p1, $p2, $p3);
$q8 = $mk('Siapa masuk Top 3?', ['A', 'B', 'C', 'D'], 'multi');
place_bet($p1, $q8, $opt($q8, 'A'), 10000);
place_bet($p2, $q8, $opt($q8, 'B'), 20000);
place_bet($p3, $q8, $opt($q8, 'C'), 30000);
place_bet($p1, $q8, $opt($q8, 'D'), 40000);
set_question_status($q8, 'closed');
$s8 = settle_question($q8, [$opt($q8, 'A'), $opt($q8, 'B')], 1);
$c8 = array_column($s8['bets'], 'credit', 'option');
check('winning_stake = 30.000 (A+B digabung), pool = 100.000', $s8['winning_stake'] === 30000 && $s8['total_pool'] === 100000);
check('taruhan 10.000 di A dapat floor(10/30 x 100.000) = 33.333 -> ' . fmt_points($c8['A']), $c8['A'] === 33333);
check('taruhan 20.000 di B dapat floor(20/30 x 100.000) = 66.666 -> ' . fmt_points($c8['B']), $c8['B'] === 66666);
check('taruhan di C dan D dapat 0', $c8['C'] === 0 && $c8['D'] === 0);
check('sisa pembulatan 1 poin', $s8['remainder'] === 1);
check('saldo P1 / P2 / P3 sesuai -> ' . $pts($bal($p1, $p2, $p3)),
    $bal($p1, $p2, $p3) === [$before[0] - 50000 + 33333, $before[1] - 20000 + 66666, $before[2] - 30000]);
check('A dan B ditandai pemenang',
    $pdo->query("SELECT GROUP_CONCAT(label) FROM (SELECT label FROM options WHERE question_id = $q8 AND is_winner = 1 ORDER BY label)")->fetchColumn() === 'A,B');

echo "9. Melebihi saldo -> ditolak. Setelah closes_at -> ditolak\n";
$q9 = $mk('Pertanyaan 9', ['Ya', 'Tidak']);
expect_error('pasang melebihi saldo ditolak', fn() => place_bet($p3, $q9, $opt($q9, 'Ya'), get_balance($p3) + 1), 'Saldo tidak cukup');
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 1), $q9]);
expect_error('pasang setelah closes_at ditolak', fn() => place_bet($p3, $q9, $opt($q9, 'Ya'), 1000), 'sudah ditutup');

echo "10. Void -> semua refund, saldo kembali seperti sebelum taruhan\n";
$before = $bal($p1, $p2, $p3);
$q10 = $mk('Pertanyaan 10', ['A', 'B']);
place_bet($p1, $q10, $opt($q10, 'A'), 5000);
place_bet($p2, $q10, $opt($q10, 'B'), 7000);
place_bet($p2, $q10, $opt($q10, 'A'), 3000);
place_bet($p3, $q10, $opt($q10, 'B'), 1000);
expect_error('(void tanpa alasan ditolak)', fn() => void_question($q10, '   ', 1), 'wajib');
$v = void_question($q10, 'Race dibatalkan karena cuaca', 1);
check('total refund 16.000 dari 4 taruhan', $v['total_refund'] === 16000 && $v['bet_count'] === 4);
check('saldo kembali persis seperti sebelum taruhan -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === $before);
check('status void; alasan tercatat di log & catatan refund',
    $pdo->query("SELECT status FROM questions WHERE id = $q10")->fetchColumn() === 'void'
    && $pdo->query("SELECT note FROM settle_logs WHERE question_id = $q10")->fetchColumn() === 'Race dibatalkan karena cuaca'
    && $pdo->query("SELECT note FROM point_transactions WHERE ref_question_id = $q10 AND type = 'refund' LIMIT 1")->fetchColumn() === 'Dibatalkan: Race dibatalkan karena cuaca');
expect_error('void kedua kali ditolak', fn() => void_question($q10, 'lagi', 1), 'sudah dibatalkan');
expect_error('void pertanyaan settled ditolak (final)', fn() => void_question($q, 'coba', 1), 'final');
expect_error('settle pertanyaan void ditolak', fn() => settle_question($q10, [$opt($q10, 'A')], 1), 'Ditutup');

echo "\n=== B. KASUS TEPI & INVARIAN ===\n";
// Hasil seri di tipe single (2 pemenang)
$qs = $mk('Seri?', ['A', 'B', 'C']);
place_bet($p1, $qs, $opt($qs, 'A'), 1000);
place_bet($p2, $qs, $opt($qs, 'B'), 3000);
place_bet($p3, $qs, $opt($qs, 'C'), 6000);
set_question_status($qs, 'closed');
$pv = compute_settlement($pdo, $qs, [$opt($qs, 'A'), $opt($qs, 'B')]);
check('single dengan 2 pemenang: diberi tanda peringatan', $pv['multi_winner_single'] === true);
$ss = settle_question($qs, [$opt($qs, 'A'), $opt($qs, 'B')], 1);
check('seri dibagi proporsional: A 2.500, B 7.500', array_column($ss['bets'], 'credit', 'option') === ['A' => 2500, 'B' => 7500, 'C' => 0]);

// Sidik jari preview tidak cocok
$qf = $mk('Fingerprint', ['A', 'B']);
place_bet($p1, $qf, $opt($qf, 'A'), 1000);
place_bet($p2, $qf, $opt($qf, 'B'), 1000);
set_question_status($qf, 'closed');
$pv = compute_settlement($pdo, $qf, [$opt($qf, 'A')]);
set_question_status($qf, 'open');
place_bet($p3, $qf, $opt($qf, 'B'), 5000); // ada taruhan baru setelah preview
set_question_status($qf, 'closed');
expect_error('data berubah sejak preview -> settle ditolak',
    fn() => settle_question($qf, [$opt($qf, 'A')], 1, ['bet_count' => $pv['bet_count'], 'total_pool' => $pv['total_pool']]), 'berubah');
check('... dan pertanyaan tetap closed', $pdo->query("SELECT status FROM questions WHERE id = $qf")->fetchColumn() === 'closed');

expect_error('settle tanpa pemenang ditolak', fn() => settle_question($qf, [], 1), 'minimal satu');
expect_error('pemenang dari pertanyaan lain ditolak', fn() => settle_question($qf, [$opt($q, 'A')], 1), 'tidak valid');

// Pertanyaan tanpa taruhan sama sekali
$q0 = $mk('Kosong', ['A', 'B']);
set_question_status($q0, 'closed');
$s0 = settle_question($q0, [$opt($q0, 'A')], 1);
check('settle pertanyaan tanpa taruhan: aman, tidak ada transaksi', $s0['total_pool'] === 0 && $s0['bet_count'] === 0);

// Atomik: kalau gagal di tengah, tidak ada yang tersimpan
$qa = $mk('Atomik', ['A', 'B']);
place_bet($p1, $qa, $opt($qa, 'A'), 1000);
set_question_status($qa, 'closed');
$pdo->exec("CREATE TRIGGER gagal BEFORE INSERT ON settle_logs BEGIN SELECT RAISE(ABORT, 'simulasi gagal'); END;");
try { settle_question($qa, [$opt($qa, 'A')], 1); check('gagal di tengah melempar error', false); }
catch (PDOException $e) { check('gagal di tengah (simulasi) melempar error', str_contains($e->getMessage(), 'simulasi gagal')); }
$pdo->exec('DROP TRIGGER gagal');
check('... status tetap closed, tidak ada payout, is_winner tidak berubah (rollback total)',
    $pdo->query("SELECT status FROM questions WHERE id = $qa")->fetchColumn() === 'closed'
    && (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $qa AND type <> 'bet'")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $qa AND is_winner = 1")->fetchColumn() === 0);

// Settle bersamaan dari 2 proses: hanya satu yang boleh berhasil
$qc = $mk('Bersamaan', ['A', 'B']);
place_bet($p1, $qc, $opt($qc, 'A'), 2000);
place_bet($p2, $qc, $opt($qc, 'B'), 2000);
set_question_status($qc, 'closed');
$go = "$TMP/go";
file_put_contents("$TMP/child.php", '<?php
require ' . var_export("$ROOT/settle_lib.php", true) . ';
while (!file_exists(' . var_export($go, true) . ')) { usleep(1000); }
try { settle_question(' . $qc . ', [' . $opt($qc, 'A') . '], 1); echo "OK"; }
catch (AppError $e) { echo "TOLAK"; } catch (Throwable $e) { echo "ERROR:" . $e->getMessage(); }');
$procs = []; $outs = [];
for ($i = 0; $i < 5; $i++) {
    $procs[] = proc_open(['php', '-d', "auto_prepend_file=$TMP/prepend.php", "$TMP/child.php"], [1 => ['pipe', 'w']], $pp);
    $outs[] = $pp[1];
}
usleep(300000); touch($go);
$res = [];
foreach ($procs as $i => $pr) { $res[] = stream_get_contents($outs[$i]); proc_close($pr); }
check('5 settle bersamaan: tepat 1 berhasil, 4 ditolak (' . implode(',', $res) . ')',
    count(array_keys($res, 'OK')) === 1 && count(array_keys($res, 'TOLAK')) === 4);
check('... payout hanya dibayar sekali',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $qc AND type = 'payout'")->fetchColumn() === 1);

// Invarian: poin tidak tercipta dari udara.
// Total semua saldo = saldo awal - sisa pembulatan - taruhan yang masih menunggu
$players_total = (int) $pdo->query('SELECT COUNT(*) FROM players WHERE is_admin = 0')->fetchColumn() * INITIAL_POINTS;
$remainders = (int) $pdo->query('SELECT COALESCE(SUM(remainder), 0) FROM settle_logs')->fetchColumn();
$pending = (int) $pdo->query("SELECT COALESCE(SUM(b.amount), 0) FROM bets b JOIN questions q ON q.id = b.question_id
                               WHERE q.status IN ('open', 'closed')")->fetchColumn();
$ledger = (int) $pdo->query('SELECT SUM(amount) FROM point_transactions')->fetchColumn();
check("invarian ledger: $ledger = $players_total - $remainders (pembulatan) - $pending (menunggu)",
    $ledger === $players_total - $remainders - $pending);
$neg = (int) $pdo->query('SELECT COUNT(*) FROM (SELECT player_id, SUM(amount) s FROM point_transactions GROUP BY player_id HAVING s < 0)')->fetchColumn();
check('tidak ada satu pun pemain dengan saldo minus', $neg === 0);
check('my_bets: status menang +payout terbaca dari ledger',
    count(array_filter(my_bets($p2), fn($b) => $b['status'] === 'menang' && $b['payout'] === 71428)) === 1);
check('my_bets: status kalah untuk taruhan P1 di skenario 4',
    count(array_filter(my_bets($p1), fn($b) => $b['question_id'] === $q && $b['status'] === 'kalah')) === 1);

echo "\n=== C. LEWAT WEB ===\n";
start_server();
web_login('admin', 'Admin', '1234');
web_login('p1', 'P1', '1111');
$qw = $mk('Lewat web', ['Kiri', 'Kanan']);
place_bet($p1, $qw, $opt($qw, 'Kiri'), 4000);
place_bet($p2, $qw, $opt($qw, 'Kanan'), 6000);

$r = http('GET', "/admin.php?tab=questions&settle=$qw", 'admin');
check('input hasil untuk pertanyaan open -> ditolak dengan pesan', str_contains($r['body'], 'hanya untuk pertanyaan berstatus'));
set_question_status($qw, 'closed');
$r = http('GET', "/admin.php?tab=questions&settle=$qw&preview=1&winners[]=" . $opt($qw, 'Kiri'), 'admin');
check('preview tampil: pool 10.000, dibayar 10.000, multiplier x2,50',
    str_contains($r['body'], 'data-testid="preview"') && str_contains($r['body'], '×2,50') && str_contains($r['body'], '10.000'));
check('preview tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
check('preview TIDAK mengubah apa pun', $pdo->query("SELECT status FROM questions WHERE id = $qw")->fetchColumn() === 'closed');
$data = ['action' => 'question_settle', 'id' => $qw, 'winners' => [$opt($qw, 'Kiri')], 'bet_count' => 2, 'total_pool' => 10000];
$r = http('POST', '/admin.php?tab=questions', 'p1', $data + ['csrf' => csrf_of(http('GET', '/index.php', 'p1')['body'])]);
check('pemain biasa POST settle -> 403', $r['code'] === 403);
$r = post_with_csrf('admin', '/admin.php?tab=questions', $data);
check('admin konfirmasi settle -> redirect', $r['code'] === 302);
check('P1 menerima 10.000', (int) $pdo->query("SELECT amount FROM point_transactions WHERE ref_question_id = $qw AND type = 'payout'")->fetchColumn() === 10000);
$r = http('GET', '/admin.php?tab=questions', 'admin');
check('pesan sukses + ringkasan settle tampil di kartu', str_contains($r['body'], 'Settle selesai') && str_contains($r['body'], 'Pemenang: Kiri'));
$r = post_with_csrf('admin', '/admin.php?tab=questions', $data);
check('konfirmasi kedua (klik ulang / tombol back) -> 422 ditolak', $r['code'] === 422 && str_contains($r['body'], 'dua kali'));
$st = json_decode(http('GET', '/api.php?action=state', 'p1')['body'], true);
$wb = array_values(array_filter($st['bets'], fn($b) => $b['question_id'] === $qw))[0];
check('halaman pemain: taruhan P1 berstatus "menang" +10.000', $wb['status'] === 'menang' && $wb['payout'] === 10000);

$qv = $mk('Void lewat web', ['A', 'B']);
place_bet($p1, $qv, $opt($qv, 'A'), 2000);
$r = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_void', 'id' => $qv, 'reason' => '']);
check('void tanpa alasan lewat web -> 422', $r['code'] === 422 && str_contains($r['body'], 'Alasan pembatalan wajib'));
$r = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_void', 'id' => $qv, 'reason' => 'Pelari tidak start']);
check('void dengan alasan -> redirect, P1 dapat refund', $r['code'] === 302
    && (int) $pdo->query("SELECT amount FROM point_transactions WHERE ref_question_id = $qv AND type = 'refund'")->fetchColumn() === 2000);
$r = http('GET', '/admin.php?tab=questions', 'admin');
check('kartu menampilkan "Dibatalkan: Pelari tidak start"', str_contains($r['body'], 'Dibatalkan: Pelari tidak start'));

finish_tests();
