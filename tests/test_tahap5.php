<?php
// Tes Tahap 5 (khusus CLI): php tests/test_tahap5.php
// Bagian A = 10 skenario uji wajib SPEC bagian 11, persis dengan angka di SPEC.
require __DIR__ . '/lib.php';

$pdo = setup_test_db();
require_once "$ROOT/admin_lib.php";
require_once "$ROOT/bet_lib.php";
require_once "$ROOT/settle_lib.php";

$future = date('Y-m-d H:i:s', time() + 86400);
$mk = function (string $title, array $labels, string $type = 'single', int $ticket = 20) use ($future) {
    $id = create_question(['title' => $title, 'type' => $type, 'closes_at' => $future, 'min_bet' => $ticket,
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

// Skenario SPEC bagian 11 disesuaikan dengan sistem baru (disetujui user):
// tiket sama rata per pertanyaan, 1 tebakan per orang, skor mulai 0 dan boleh minus.
echo "=== A. SKENARIO UJI (SPEC bagian 11, versi tiket sama rata) ===\n";

echo "1. 3 pemain, skor awal masing-masing 0\n";
$p1 = create_player('P1', '1111');
$p2 = create_player('P2', '2222');
$p3 = create_player('P3', '3333');
check('skor P1/P2/P3 = 0 / 0 / 0 -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === [0, 0, 0]);

echo "2. Pertanyaan \"Siapa finish pertama?\" opsi A, B, C, tiket 20 poin\n";
$q = $mk('Siapa finish pertama?', ['A', 'B', 'C']);
check('pertanyaan dibuka dengan 3 opsi', (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $q")->fetchColumn() === 3);

echo "3. P1 pilih A, P2 pilih B, P3 pilih B\n";
place_bet($p1, $q, $opt($q, 'A'));
place_bet($p2, $q, $opt($q, 'B'));
place_bet($p3, $q, $opt($q, 'B'));
$pool = (int) $pdo->query("SELECT SUM(amount) FROM bets WHERE question_id = $q")->fetchColumn();
check('pool = 60 -> ' . fmt_points($pool), $pool === 60);
check('skor sementara -20 / -20 / -20', $bal($p1, $p2, $p3) === [-20, -20, -20]);

echo "4. Settle: B menang -> pool 60 dibagi rata ke P2 & P3 = 30 / 30, P1 0\n";
expect_error('(settle saat masih open ditolak, harus ditutup dulu)', fn() => settle_question($q, [$opt($q, 'B')], 1), 'Ditutup');
set_question_status($q, 'closed');
$preview = compute_settlement($pdo, $q, [$opt($q, 'B')]);
$s = settle_question($q, [$opt($q, 'B')], 1);
$credit = array_column($s['players'], 'credit', 'player_name');
check('P2 dapat 30 -> ' . fmt_points($credit['P2']), $credit['P2'] === 30);
check('P3 dapat 30 -> ' . fmt_points($credit['P3']), $credit['P3'] === 30);
check('P1 dapat 0 -> ' . fmt_points($credit['P1']), $credit['P1'] === 0);
check('P1 tidak mendapat transaksi payout sama sekali',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE player_id = $p1 AND type = 'payout'")->fetchColumn() === 0);
check('preview sama persis dengan hasil settle', $preview['players'] === $s['players'] && $preview['total_paid'] === $s['total_paid']);
$log = $pdo->query("SELECT * FROM settle_logs WHERE question_id = $q")->fetch();
check('settle_logs: dibayar 60, sisa 0', (int) $log['remainder'] === 0 && (int) $log['total_paid'] === 60);
check('status settled + settled_at terisi + B ditandai pemenang',
    $pdo->query("SELECT status FROM questions WHERE id = $q")->fetchColumn() === 'settled'
    && $pdo->query("SELECT settled_at FROM questions WHERE id = $q")->fetchColumn() !== null
    && $pdo->query("SELECT GROUP_CONCAT(label) FROM options WHERE question_id = $q AND is_winner = 1")->fetchColumn() === 'B');

echo "5. Skor akhir: P1 -20 (kalah), P2 +10, P3 +10 (menang); total 0\n";
check('skor P1 / P2 / P3 = -20 / 10 / 10 -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === [-20, 10, 10]);
check('jumlah skor semua pemain = 0 (poin hanya berpindah)', array_sum($bal($p1, $p2, $p3)) === 0);

echo "6. Coba settle lagi -> harus ditolak\n";
$tx_before = (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn();
expect_error('settle kedua (B lagi) ditolak', fn() => settle_question($q, [$opt($q, 'B')], 1), 'dua kali');
expect_error('settle kedua dengan pemenang lain (A) juga ditolak', fn() => settle_question($q, [$opt($q, 'A')], 1), 'dua kali');
check('tidak ada transaksi baru & skor tidak berubah',
    (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn() === $tx_before
    && $bal($p1, $p2, $p3) === [-20, 10, 10]);
check('pemenang tetap B (tidak tertimpa A)',
    $pdo->query("SELECT GROUP_CONCAT(label) FROM options WHERE question_id = $q AND is_winner = 1")->fetchColumn() === 'B');

echo "7. Pertanyaan lain: semua pilih A, C menang -> semua dikembalikan\n";
$before = $bal($p1, $p2, $p3);
$q7 = $mk('Pertanyaan 7', ['A', 'B', 'C']);
place_bet($p1, $q7, $opt($q7, 'A'));
place_bet($p2, $q7, $opt($q7, 'A'));
place_bet($p3, $q7, $opt($q7, 'A'));
check('skor turun 20 setelah memilih', $bal($p1, $p2, $p3) === [$before[0] - 20, $before[1] - 20, $before[2] - 20]);
set_question_status($q7, 'closed');
$s7 = settle_question($q7, [$opt($q7, 'C')], 1);
check('mode refund (tidak ada yang memilih C)', $s7['mode'] === 'refund' && $s7['winning_stake'] === 0);
check('skor kembali persis seperti sebelum menebak -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === $before);
check('3 transaksi refund, tidak ada payout',
    (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $q7 AND type = 'refund'")->fetchColumn() === 3
    && (int) $pdo->query("SELECT COUNT(*) FROM point_transactions WHERE ref_question_id = $q7 AND type = 'payout'")->fetchColumn() === 0);
check('settle_logs mencatat action = refund', $pdo->query("SELECT action FROM settle_logs WHERE question_id = $q7")->fetchColumn() === 'refund');
check('"Taruhan saya" P1 menampilkan status dikembalikan, net 0', my_bets($p1)[0]['status'] === 'dikembalikan' && my_bets($p1)[0]['net'] === 0);

echo "8. Tipe multi (Top 3) dengan 2 opsi pemenang -> pool dibagi rata ke semua yang benar\n";
$before = $bal($p1, $p2, $p3);
$q8 = $mk('Siapa masuk Top 3?', ['A', 'B', 'C', 'D'], 'multi');
place_bet($p1, $q8, $opt($q8, 'A'));
place_bet($p2, $q8, $opt($q8, 'B'));
place_bet($p3, $q8, $opt($q8, 'C'));
set_question_status($q8, 'closed');
$s8 = settle_question($q8, [$opt($q8, 'A'), $opt($q8, 'B'), $opt($q8, 'D')], 1);
$c8 = array_column($s8['bets'], 'credit', 'option');
check('pemenang A, B, D (D tanpa pemilih): pool 60, tiket di jawaban benar 40', $s8['winning_stake'] === 40 && $s8['total_pool'] === 60);
check('P1 (A) dan P2 (B) masing-masing dapat 30, P3 (C) 0', $c8 === ['A' => 30, 'B' => 30, 'C' => 0]);
check('skor: P1 +10, P2 +10, P3 -20 dibanding sebelumnya',
    $bal($p1, $p2, $p3) === [$before[0] + 10, $before[1] + 10, $before[2] - 20]);
check('A, B, D ditandai pemenang',
    $pdo->query("SELECT GROUP_CONCAT(label) FROM (SELECT label FROM options WHERE question_id = $q8 AND is_winner = 1 ORDER BY label)")->fetchColumn() === 'A,B,D');

echo "9. Skor minus tetap boleh menebak. Setelah closes_at -> ditolak\n";
$q9 = $mk('Pertanyaan 9', ['Ya', 'Tidak']);
check('(P1 sedang minus: ' . fmt_points(get_balance($p1)) . ')', get_balance($p1) < 0);
place_bet($p1, $q9, $opt($q9, 'Ya'));
check('P1 yang minus tetap bisa menebak (tanpa "saldo tidak cukup")',
    (int) $pdo->query("SELECT COUNT(*) FROM bets WHERE question_id = $q9 AND player_id = $p1")->fetchColumn() === 1);
$pdo->prepare('UPDATE questions SET closes_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 1), $q9]);
expect_error('menebak setelah closes_at ditolak', fn() => place_bet($p3, $q9, $opt($q9, 'Ya')), 'sudah ditutup');
expect_error('ganti pilihan setelah closes_at ditolak', fn() => place_bet($p1, $q9, $opt($q9, 'Tidak')), 'sudah ditutup');

echo "10. Void -> semua dikembalikan, skor kembali seperti sebelum menebak\n";
$before = $bal($p1, $p2, $p3);
$q10 = $mk('Pertanyaan 10', ['A', 'B']);
place_bet($p1, $q10, $opt($q10, 'A'));
place_bet($p2, $q10, $opt($q10, 'B'));
place_bet($p2, $q10, $opt($q10, 'A')); // ganti pilihan, tetap 1 tiket
place_bet($p3, $q10, $opt($q10, 'B'));
expect_error('(void tanpa alasan ditolak)', fn() => void_question($q10, '   ', 1), 'wajib');
$v = void_question($q10, 'Race dibatalkan karena cuaca', 1);
check('total refund 60 dari 3 tebakan', $v['total_refund'] === 60 && $v['bet_count'] === 3);
check('skor kembali persis seperti sebelum menebak -> ' . $pts($bal($p1, $p2, $p3)), $bal($p1, $p2, $p3) === $before);
check('status void; alasan tercatat di log & catatan refund',
    $pdo->query("SELECT status FROM questions WHERE id = $q10")->fetchColumn() === 'void'
    && $pdo->query("SELECT note FROM settle_logs WHERE question_id = $q10")->fetchColumn() === 'Race dibatalkan karena cuaca'
    && $pdo->query("SELECT note FROM point_transactions WHERE ref_question_id = $q10 AND type = 'refund' LIMIT 1")->fetchColumn() === 'Dibatalkan: Race dibatalkan karena cuaca');
expect_error('void kedua kali ditolak', fn() => void_question($q10, 'lagi', 1), 'sudah dibatalkan');
expect_error('void pertanyaan settled ditolak (final)', fn() => void_question($q, 'coba', 1), 'final');
expect_error('settle pertanyaan void ditolak', fn() => settle_question($q10, [$opt($q10, 'A')], 1), 'Ditutup');

echo "\n=== B. KASUS TEPI & INVARIAN ===\n";
// Pembulatan ke bawah: tiket 25, pool 75, 2 pemenang -> 37 + 37, sisa 1
$qr = $mk('Pembulatan', ['A', 'B'], 'single', 25);
place_bet($p1, $qr, $opt($qr, 'A'));
place_bet($p2, $qr, $opt($qr, 'A'));
place_bet($p3, $qr, $opt($qr, 'B'));
set_question_status($qr, 'closed');
$sr = settle_question($qr, [$opt($qr, 'A')], 1);
check('pool 75 dibagi 2: masing-masing 37 (dibulatkan ke bawah), sisa 1 tercatat',
    array_column($sr['players'], 'credit', 'player_name') === ['P1' => 37, 'P2' => 37, 'P3' => 0] && $sr['remainder'] === 1);

// Hasil seri di tipe single (2 pemenang)
$qs = $mk('Seri?', ['A', 'B', 'C']);
place_bet($p1, $qs, $opt($qs, 'A'));
place_bet($p2, $qs, $opt($qs, 'B'));
place_bet($p3, $qs, $opt($qs, 'C'));
set_question_status($qs, 'closed');
$pv = compute_settlement($pdo, $qs, [$opt($qs, 'A'), $opt($qs, 'B')]);
check('single dengan 2 pemenang: diberi tanda peringatan', $pv['multi_winner_single'] === true);
$ss = settle_question($qs, [$opt($qs, 'A'), $opt($qs, 'B')], 1);
check('seri dibagi rata: A 30, B 30, C 0', array_column($ss['bets'], 'credit', 'option') === ['A' => 30, 'B' => 30, 'C' => 0]);

// Sidik jari preview tidak cocok
$qf = $mk('Fingerprint', ['A', 'B']);
place_bet($p1, $qf, $opt($qf, 'A'));
place_bet($p2, $qf, $opt($qf, 'B'));
set_question_status($qf, 'closed');
$pv = compute_settlement($pdo, $qf, [$opt($qf, 'A')]);
set_question_status($qf, 'open');
place_bet($p3, $qf, $opt($qf, 'B')); // ada tebakan baru setelah preview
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
place_bet($p1, $qa, $opt($qa, 'A'));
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
place_bet($p1, $qc, $opt($qc, 'A'));
place_bet($p2, $qc, $opt($qc, 'B'));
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
// Total semua skor = poin awal (0) - sisa pembulatan - tiket yang masih menunggu
$players_total = (int) $pdo->query('SELECT COUNT(*) FROM players WHERE is_admin = 0')->fetchColumn() * INITIAL_POINTS;
$remainders = (int) $pdo->query('SELECT COALESCE(SUM(remainder), 0) FROM settle_logs')->fetchColumn();
$pending = (int) $pdo->query("SELECT COALESCE(SUM(b.amount), 0) FROM bets b JOIN questions q ON q.id = b.question_id
                               WHERE q.status IN ('open', 'closed')")->fetchColumn();
$ledger = (int) $pdo->query('SELECT SUM(amount) FROM point_transactions')->fetchColumn();
check("invarian ledger: $ledger = $players_total - $remainders (pembulatan) - $pending (menunggu)",
    $ledger === $players_total - $remainders - $pending);
check('my_bets: P2 di skenario 4 berstatus menang, bayaran 30, net +10',
    count(array_filter(my_bets($p2), fn($b) => $b['question_id'] === $q && $b['status'] === 'menang' && $b['payout'] === 30 && $b['net'] === 10)) === 1);
check('my_bets: P1 di skenario 4 berstatus kalah, net -20',
    count(array_filter(my_bets($p1), fn($b) => $b['question_id'] === $q && $b['status'] === 'kalah' && $b['net'] === -20)) === 1);

echo "\n=== C. LEWAT WEB ===\n";
start_server();
web_login('admin', 'Admin', '1234');
web_login('p1', 'P1', '1111');
$qw = $mk('Lewat web', ['Kiri', 'Kanan']);
place_bet($p1, $qw, $opt($qw, 'Kiri'));
place_bet($p2, $qw, $opt($qw, 'Kanan'));

$r = http('GET', "/admin.php?tab=questions&settle=$qw", 'admin');
check('input hasil untuk pertanyaan open -> ditolak dengan pesan', str_contains($r['body'], 'hanya untuk pertanyaan berstatus'));
set_question_status($qw, 'closed');
$r = http('GET', "/admin.php?tab=questions&settle=$qw&preview=1&winners[]=" . $opt($qw, 'Kiri'), 'admin');
check('preview tampil: pool 40, P1 dibayar 40 (×2,00)',
    str_contains($r['body'], 'data-testid="preview"') && str_contains($r['body'], '×2,00') && (bool) preg_match('/P1.*?>40</s', $r['body']));
check('preview tanpa PHP warning', !preg_match('/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?: /', $r['body']));
check('preview TIDAK mengubah apa pun', $pdo->query("SELECT status FROM questions WHERE id = $qw")->fetchColumn() === 'closed');
$data = ['action' => 'question_settle', 'id' => $qw, 'winners' => [$opt($qw, 'Kiri')], 'bet_count' => 2, 'total_pool' => 40];
$r = http('POST', '/admin.php?tab=questions', 'p1', $data + ['csrf' => csrf_of(http('GET', '/index.php', 'p1')['body'])]);
check('pemain biasa POST settle -> 403', $r['code'] === 403);
$r = post_with_csrf('admin', '/admin.php?tab=questions', $data);
check('admin konfirmasi settle -> redirect', $r['code'] === 302);
check('P1 menerima 40', (int) $pdo->query("SELECT amount FROM point_transactions WHERE ref_question_id = $qw AND type = 'payout'")->fetchColumn() === 40);
$r = http('GET', '/admin.php?tab=questions', 'admin');
check('pesan sukses + ringkasan settle tampil di kartu', str_contains($r['body'], 'Settle selesai') && str_contains($r['body'], 'Pemenang: Kiri'));
$r = post_with_csrf('admin', '/admin.php?tab=questions', $data);
check('konfirmasi kedua (klik ulang / tombol back) -> 422 ditolak', $r['code'] === 422 && str_contains($r['body'], 'dua kali'));
$st = json_decode(http('GET', '/api.php?action=state', 'p1')['body'], true);
$wb = array_values(array_filter($st['bets'], fn($b) => $b['question_id'] === $qw))[0];
check('halaman pemain: tebakan P1 berstatus "menang", net +20', $wb['status'] === 'menang' && $wb['payout'] === 40 && $wb['net'] === 20);

$qv = $mk('Void lewat web', ['A', 'B']);
place_bet($p1, $qv, $opt($qv, 'A'));
$r = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_void', 'id' => $qv, 'reason' => '']);
check('void tanpa alasan lewat web -> 422', $r['code'] === 422 && str_contains($r['body'], 'Alasan pembatalan wajib'));
$r = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_void', 'id' => $qv, 'reason' => 'Pelari tidak start']);
check('void dengan alasan -> redirect, P1 dapat refund', $r['code'] === 302
    && (int) $pdo->query("SELECT amount FROM point_transactions WHERE ref_question_id = $qv AND type = 'refund'")->fetchColumn() === 20);
$r = http('GET', '/admin.php?tab=questions', 'admin');
check('kartu menampilkan "Dibatalkan: Pelari tidak start"', str_contains($r['body'], 'Dibatalkan: Pelari tidak start'));

finish_tests();
