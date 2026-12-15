<?php
// Tes Tahap 3 (khusus CLI): php tests/test_tahap3.php
require __DIR__ . '/lib.php';

$pdo = setup_test_db();
require_once "$ROOT/admin_lib.php";
$future = date('Y-m-d H:i:s', time() + 86400);
$past   = date('Y-m-d H:i:s', time() - 60);

echo "A. Pemain\n";
$p1 = create_player('Budi', '1111', 1);
check('pemain dibuat, saldo awal 100.000 (dari ledger)', get_balance($p1) === 100000);
$tx = $pdo->query("SELECT type, amount, created_by FROM point_transactions WHERE player_id = $p1")->fetchAll();
check('tepat 1 transaksi "initial" 100.000, created_by = admin',
    count($tx) === 1 && $tx[0]['type'] === 'initial' && (int) $tx[0]['amount'] === 100000 && (int) $tx[0]['created_by'] === 1);
expect_error('nama kembar (beda huruf) ditolak', fn() => create_player('BUDI', '2222'), 'sudah dipakai');
expect_error('PIN 3 digit ditolak', fn() => create_player('Citra', '123'), '4 digit');
expect_error('PIN huruf ditolak', fn() => create_player('Citra', 'abcd'), '4 digit');
expect_error('nama kosong ditolak', fn() => create_player('   ', '1234'), 'wajib');
check('pemain gagal tidak meninggalkan transaksi yatim',
    (int) $pdo->query('SELECT COUNT(*) FROM point_transactions')->fetchColumn() === 1);
reset_pin($p1, '9999');
$hash = $pdo->query("SELECT pin_hash FROM players WHERE id = $p1")->fetchColumn();
check('reset PIN: PIN baru berlaku, lama tidak', password_verify('9999', $hash) && !password_verify('1111', $hash));
expect_error('reset PIN 5 digit ditolak', fn() => reset_pin($p1, '12345'), '4 digit');
rename_player($p1, 'Budi S');
check('ganti nama pemain', $pdo->query("SELECT name FROM players WHERE id = $p1")->fetchColumn() === 'Budi S');
check('ganti nama tidak mengubah saldo', get_balance($p1) === 100000);
expect_error('ganti nama ke nama admin ditolak', fn() => rename_player($p1, 'admin'), 'sudah dipakai');
$p2 = create_player('Citra', '2222');
$all = get_all_balances();
check('get_all_balances: 3 akun, admin 0, pemain 100.000',
    count($all) === 3 && (int) array_column($all, 'balance', 'name')['Admin'] === 0
    && (int) array_column($all, 'balance', 'name')['Citra'] === 100000);

echo "B. Pelari\n";
$r = [];
foreach ([['Andi', '10K', '101'], ['Bayu', '10K', '102'], ['Cici', '10K', ''], ['Dodi', '21K', '201'], ['Eka', '21K', '']] as [$n, $c, $b]) {
    $r[$n] = save_runner(null, $n, $c, $b);
}
check('5 pelari tersimpan', count(list_runners()) === 5);
check('bib kosong disimpan NULL', $pdo->query("SELECT bib FROM runners WHERE id = {$r['Cici']}")->fetchColumn() === null);
save_runner($r['Eka'], 'Eka P', '21K', '202');
check('edit pelari', $pdo->query("SELECT name || '/' || bib FROM runners WHERE id = {$r['Eka']}")->fetchColumn() === 'Eka P/202');
check('daftar kategori: 10K, 21K', list_categories() === ['10K', '21K']);
expect_error('nama pelari kosong ditolak', fn() => save_runner(null, '', '10K', ''), 'wajib');

echo "C. Template\n";
$t = build_template('first', ['category' => '10K']);
check('Finish pertama 10K: judul + 3 opsi pelari 10K, single',
    $t['title'] === 'Siapa finish pertama kategori 10K?' && $t['type'] === 'single'
    && array_column($t['options'], 'label') === ['Andi', 'Bayu', 'Cici']
    && $t['options'][0]['runner_id'] === $r['Andi']);
$t = build_template('top3', ['category' => '']);
check('Top 3 semua pelari: tipe multi, 5 opsi', $t['type'] === 'multi' && count($t['options']) === 5);
$t = build_template('finish_dnf', ['runner_a' => $r['Andi']]);
check('Finish/DNF: opsi Ya/Tidak', array_column($t['options'], 'label') === ['Ya', 'Tidak'] && str_contains($t['title'], 'Andi'));
$t = build_template('h2h', ['runner_a' => $r['Andi'], 'runner_b' => $r['Dodi']]);
check('A vs B: 2 opsi dengan runner_id', array_column($t['options'], 'runner_id') === [$r['Andi'], $r['Dodi']]);
expect_error('A vs A ditolak', fn() => build_template('h2h', ['runner_a' => $r['Andi'], 'runner_b' => $r['Andi']]), 'berbeda');
$t = build_template('over_under', ['runner_a' => $r['Dodi'], 'time' => '3 jam']);
check('Over/Under: judul berisi waktu', $t['title'] === 'Apakah Dodi finish di bawah 3 jam?');
expect_error('Over/Under tanpa waktu ditolak', fn() => build_template('over_under', ['runner_a' => $r['Dodi']]), 'batas waktu');
expect_error('kategori dengan < 2 pelari ditolak', fn() => build_template('first', ['category' => '42K']), 'minimal 2');

echo "D. Pertanyaan\n";
$tpl = build_template('first', ['category' => '10K']);
$q1 = create_question($tpl + ['closes_at' => str_replace(' ', 'T', substr($future, 0, 16)), 'min_bet' => 1000]);
$row = $pdo->query("SELECT * FROM questions WHERE id = $q1")->fetch();
check('pertanyaan dibuat berstatus draft', $row['status'] === 'draft');
check('closes_at dari datetime-local dikonversi ke Y-m-d H:i:00', $row['closes_at'] === substr($future, 0, 16) . ':00');
check('3 opsi tersimpan', (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $q1")->fetchColumn() === 3);
$base = ['title' => 'Q', 'type' => 'single', 'closes_at' => $future, 'min_bet' => 1000];
expect_error('1 opsi saja ditolak', fn() => create_question($base + ['options' => [['label' => 'A'], ['label' => '']]]), 'minimal 2');
expect_error('opsi kembar ditolak', fn() => create_question($base + ['options' => [['label' => 'A'], ['label' => 'a']]]), 'lebih dari sekali');
expect_error('judul kosong ditolak', fn() => create_question(['title' => ''] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]), 'Judul');
expect_error('min_bet 0 ditolak', fn() => create_question(['min_bet' => 0] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]), 'Minimal taruhan');
expect_error('min_bet desimal ditolak', fn() => create_question(['min_bet' => '1.5'] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]), 'Minimal taruhan');
expect_error('waktu tutup ngawur ditolak', fn() => create_question(['closes_at' => '31-12-2026'] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]), 'Waktu tutup');
expect_error('tanggal 30 Februari ditolak', fn() => create_question(['closes_at' => '2027-02-30 10:00'] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]), 'Waktu tutup');
expect_error('runner_id fiktif ditolak', fn() => create_question($base + ['options' => [['label' => 'A', 'runner_id' => 999], ['label' => 'B']]]), 'Pelari');

// Edit draft: semua bisa diubah, opsi diganti
update_question($q1, ['title' => 'Juara 10K?', 'type' => 'multi', 'closes_at' => $future, 'min_bet' => 2000,
                      'options' => [['label' => 'Andi', 'runner_id' => $r['Andi']], ['label' => 'Bayu'], ['label' => 'Lainnya']]]);
$row = $pdo->query("SELECT * FROM questions WHERE id = $q1")->fetch();
$labels = $pdo->query("SELECT label FROM options WHERE question_id = $q1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check('edit draft: judul/tipe/min_bet/opsi berubah',
    $row['title'] === 'Juara 10K?' && $row['type'] === 'multi' && (int) $row['min_bet'] === 2000 && $labels === ['Andi', 'Bayu', 'Lainnya']);

echo "E. Status\n";
expect_error('draft -> closed ditolak', fn() => set_question_status($q1, 'closed'), 'tidak bisa diubah');
expect_error('draft -> settled ditolak (Tahap 5)', fn() => set_question_status($q1, 'settled'), 'tidak bisa diubah');
$q_past = create_question(['closes_at' => $past] + $base + ['options' => [['label' => 'A'], ['label' => 'B']]]);
expect_error('buka pertanyaan yang waktu tutupnya lewat ditolak', fn() => set_question_status($q_past, 'open'), 'sudah lewat');
set_question_status($q1, 'open');
check('draft -> open', $pdo->query("SELECT status FROM questions WHERE id = $q1")->fetchColumn() === 'open');
expect_error('open -> draft ditolak', fn() => set_question_status($q1, 'draft'), 'tidak bisa diubah');
expect_error('hapus pertanyaan open ditolak', fn() => delete_question($q1), 'draft');

// Taruhan langsung via SQL (fitur taruhan baru di Tahap 4), untuk tes penguncian
$opt = (int) $pdo->query("SELECT id FROM options WHERE question_id = $q1 ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO bets (player_id, question_id, option_id, amount, created_at) VALUES ($p1, $q1, $opt, 5000, '" . now() . "')");

$later = date('Y-m-d H:i:s', time() + 2 * 86400);
update_question($q1, ['title' => 'Juara 10K (revisi)?', 'type' => 'single', 'min_bet' => 1,
                      'closes_at' => $later, 'options' => [['label' => 'X'], ['label' => 'Y']]]);
$row = $pdo->query("SELECT * FROM questions WHERE id = $q1")->fetch();
$labels = $pdo->query("SELECT label FROM options WHERE question_id = $q1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check('edit saat open: judul & waktu tutup berubah', $row['title'] === 'Juara 10K (revisi)?' && $row['closes_at'] === $later);
check('edit saat open: tipe, min_bet, opsi TETAP (terkunci)',
    $row['type'] === 'multi' && (int) $row['min_bet'] === 2000 && $labels === ['Andi', 'Bayu', 'Lainnya']);
check('taruhan tetap utuh', (int) $pdo->query("SELECT COUNT(*) FROM bets WHERE question_id = $q1")->fetchColumn() === 1);

set_question_status($q1, 'closed');
check('open -> closed', $pdo->query("SELECT status FROM questions WHERE id = $q1")->fetchColumn() === 'closed');
set_question_status($q1, 'open');
check('closed -> open (waktu tutup masih di depan)', $pdo->query("SELECT status FROM questions WHERE id = $q1")->fetchColumn() === 'open');
set_question_status($q1, 'closed');
update_question($q1, ['title' => 'Juara 10K (revisi)?', 'closes_at' => $past]);
expect_error('closed -> open ditolak kalau waktu tutup sudah lewat', fn() => set_question_status($q1, 'open'), 'sudah lewat');
$pdo->exec("UPDATE questions SET status = 'settled' WHERE id = $q1");
expect_error('edit pertanyaan settled ditolak', fn() => update_question($q1, ['title' => 'x', 'closes_at' => $future]), 'tidak bisa diubah');
expect_error('settled -> open ditolak', fn() => set_question_status($q1, 'open'), 'tidak bisa diubah');

echo "F. Hapus\n";
expect_error('hapus pelari yang dipakai opsi ditolak', fn() => delete_runner($r['Andi']), 'sudah dipakai');
$tmp_runner = save_runner(null, 'Sementara', '', '');
delete_runner($tmp_runner);
check('hapus pelari yang belum dipakai', (int) $pdo->query("SELECT COUNT(*) FROM runners WHERE id = $tmp_runner")->fetchColumn() === 0);
delete_question($q_past);
check('hapus pertanyaan draft + opsinya (cascade)',
    (int) $pdo->query("SELECT COUNT(*) FROM questions WHERE id = $q_past")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $q_past")->fetchColumn() === 0);

echo "G. Lewat web (HTTP)\n";
start_server();
web_login('admin', 'Admin', '1234');
web_login('budi', 'Budi S', '9999');

foreach (['players', 'runners', 'questions'] as $tab) {
    $res = http('GET', "/admin.php?tab=$tab", 'admin');
    check("tab $tab tampil (200) tanpa PHP warning/notice", $res['code'] === 200 && str_contains($res['body'], 'Panel Admin')
        && !preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:|(Warning|Notice|Deprecated): /', $res['body']));
}
$res = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_create', 'name' => 'Dewi', 'pin' => '4444']);
check('tambah pemain lewat form -> redirect', $res['code'] === 302 && str_contains($res['loc'], 'tab=players'));
$res = http('GET', '/admin.php?tab=players', 'admin');
check('pesan sukses + saldo Dewi 100.000 tampil',
    str_contains($res['body'], 'Pemain &quot;Dewi&quot; dibuat') && (bool) preg_match('/Dewi.*?100\.000 poin/s', $res['body']));
$res = http('GET', '/admin.php?tab=players', 'admin');
check('pesan sukses hanya muncul sekali', !str_contains($res['body'], 'dibuat dengan saldo awal'));
check('Dewi bisa login dengan PIN yang diketik admin', web_login('dewi', 'Dewi', '4444')['code'] === 302);

$res = post_with_csrf('admin', '/admin.php?tab=players', ['action' => 'player_create', 'name' => 'Eko', 'pin' => '12']);
check('PIN salah lewat form -> 422 + pesan error + nama tetap terisi',
    $res['code'] === 422 && str_contains($res['body'], 'PIN harus 4 digit') && str_contains($res['body'], 'value="Eko"'));
$res = http('POST', '/admin.php?tab=players', 'admin', ['action' => 'player_create', 'name' => 'Eko', 'pin' => '1234']);
check('POST admin tanpa CSRF -> 400', $res['code'] === 400);

$res = http('POST', '/admin.php', 'budi', ['csrf' => csrf_of(http('GET', '/index.php', 'budi')['body']),
                                          'action' => 'player_create', 'name' => 'Hacker', 'pin' => '1234']);
check('pemain biasa POST aksi admin (CSRF valid) -> 403', $res['code'] === 403);
check('... dan pemain "Hacker" tidak terbuat', (int) $pdo->query("SELECT COUNT(*) FROM players WHERE name = 'Hacker'")->fetchColumn() === 0);

$res = http('GET', "/admin.php?tab=questions&tpl=h2h&runner_a={$r['Andi']}&runner_b={$r['Bayu']}", 'admin');
check('template lewat web mengisi form', str_contains($res['body'], 'value="Andi vs Bayu: siapa finish lebih cepat?"'));
$res = http('GET', '/admin.php?tab=questions&tpl=first&category=42K', 'admin');
check('template gagal -> pesan error tampil', str_contains($res['body'], 'Butuh minimal 2 pelari di kategori 42K'));

$res = post_with_csrf('admin', '/admin.php?tab=questions', [
    'action' => 'question_create', 'title' => 'Siapa tercepat 21K?', 'type' => 'single', 'min_bet' => 1000,
    'closes_at' => str_replace(' ', 'T', substr($future, 0, 16)),
    'options' => [['label' => 'Dodi', 'runner_id' => $r['Dodi']], ['label' => 'Eka P', 'runner_id' => $r['Eka']], ['label' => '', 'runner_id' => '']],
]);
check('buat pertanyaan lewat form -> redirect', $res['code'] === 302);
$qw = (int) $pdo->query("SELECT id FROM questions WHERE title = 'Siapa tercepat 21K?'")->fetchColumn();
check('... tersimpan dengan 2 opsi (baris kosong diabaikan)',
    $qw > 0 && (int) $pdo->query("SELECT COUNT(*) FROM options WHERE question_id = $qw")->fetchColumn() === 2);
$res = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_status', 'id' => $qw, 'status' => 'open']);
check('buka pertanyaan lewat form', $res['code'] === 302 && $pdo->query("SELECT status FROM questions WHERE id = $qw")->fetchColumn() === 'open');
$res = post_with_csrf('admin', '/admin.php?tab=questions', ['action' => 'question_status', 'id' => $qw, 'status' => 'draft']);
check('open -> draft lewat form ditolak (422)', $res['code'] === 422 && str_contains($res['body'], 'tidak bisa diubah'));

$res = post_with_csrf('admin', '/admin.php?tab=runners', ['action' => 'runner_create', 'name' => '<b>XSS</b>', 'category' => '5K', 'bib' => '']);
$res = http('GET', '/admin.php?tab=runners', 'admin');
check('nama berisi HTML di-escape di halaman admin', !str_contains($res['body'], '<b>XSS</b>') && str_contains($res['body'], '&lt;b&gt;XSS&lt;/b&gt;'));

finish_tests();
