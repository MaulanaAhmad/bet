<?php
// Panel admin: Pemain, Pelari, Pertanyaan.
// Pola: POST -> proses -> sukses: redirect + pesan (PRG); gagal: tampilkan ulang form beserta isian lama.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_lib.php';
require_once __DIR__ . '/settle_lib.php';
require_once __DIR__ . '/bet_lib.php';
require_once __DIR__ . '/layout.php';

$me   = require_admin();
$tabs = ['players' => 'Pemain', 'runners' => 'Pelari', 'questions' => 'Pertanyaan'];
$tab  = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'players';

$error = null;
$old   = [];   // isian form saat gagal
$failed_action = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    $str    = fn(string $k) => (string) ($_POST[$k] ?? '');
    try {
        switch ($action) {
            case 'player_create':
                create_player($str('name'), $str('pin'), $me['id']);
                $msg = 'Pemain "' . trim($str('name')) . '" dibuat dengan saldo awal ' . fmt_points(INITIAL_POINTS) . ' poin.';
                $tab = 'players';
                break;
            case 'player_rename':
                rename_player($id, $str('name'));
                $msg = 'Nama pemain diperbarui.';
                $tab = 'players';
                break;
            case 'player_pin':
                reset_pin($id, $str('pin'));
                $msg = 'PIN berhasil direset. Jangan lupa bagikan PIN baru ke pemainnya.';
                $tab = 'players';
                break;
            case 'player_bonus':
                $n = give_bonus((array) ($_POST['player_ids'] ?? []), $str('amount'), $str('note'), $me['id']);
                $msg = "Bonus " . fmt_points((int) $str('amount')) . " poin diberikan ke $n pemain.";
                $tab = 'players';
                break;
            case 'player_adjust':
                $new_balance = adjust_points($id, $str('amount'), $str('note'), $me['id']);
                $msg = 'Koreksi tercatat. Saldo sekarang ' . fmt_points($new_balance) . ' poin.';
                $tab = 'players';
                break;
            case 'runner_create':
                save_runner(null, $str('name'), $str('category'), $str('bib'));
                $msg = 'Pelari ditambahkan.';
                $tab = 'runners';
                break;
            case 'runner_update':
                save_runner($id, $str('name'), $str('category'), $str('bib'));
                $msg = 'Data pelari diperbarui.';
                $tab = 'runners';
                break;
            case 'runner_delete':
                delete_runner($id);
                $msg = 'Pelari dihapus.';
                $tab = 'runners';
                break;
            case 'question_create':
                create_question($_POST);
                $msg = 'Pertanyaan dibuat sebagai draft. Klik "Buka" kalau sudah siap.';
                $tab = 'questions';
                break;
            case 'question_update':
                update_question($id, $_POST);
                $msg = 'Pertanyaan diperbarui.';
                $tab = 'questions';
                break;
            case 'question_delete':
                delete_question($id);
                $msg = 'Pertanyaan draft dihapus.';
                $tab = 'questions';
                break;
            case 'question_status':
                set_question_status($id, $str('status'));
                $msg = ['open' => 'Pertanyaan dibuka untuk taruhan.', 'closed' => 'Pertanyaan ditutup.'][$str('status')] ?? 'Status diubah.';
                $tab = 'questions';
                break;
            case 'question_settle':
                $s = settle_question($id, (array) ($_POST['winners'] ?? []), $me['id'],
                                     ['bet_count' => $str('bet_count'), 'total_pool' => $str('total_pool')]);
                $msg = $s['mode'] === 'refund'
                    ? 'Settle selesai. Tidak ada yang memilih jawaban benar, ' . fmt_points($s['total_paid']) . ' poin dikembalikan ke semua pemain.'
                    : 'Settle selesai. ' . fmt_points($s['total_paid']) . ' poin dibayarkan ke pemenang'
                      . ($s['remainder'] ? ' (sisa pembulatan ' . fmt_points($s['remainder']) . ' poin).' : '.');
                $tab = 'questions';
                break;
            case 'question_void':
                $v = void_question($id, $str('reason'), $me['id']);
                $msg = 'Pertanyaan dibatalkan. ' . fmt_points($v['total_refund']) . ' poin dikembalikan (' . $v['bet_count'] . ' taruhan).';
                $tab = 'questions';
                break;
            default:
                throw new AppError('Aksi tidak dikenal.');
        }
        $_SESSION['flash'] = ['ok', $msg];
        header('Location: admin.php?tab=' . $tab);
        exit;
    } catch (AppError $e) {
        http_response_code(422);
        $error = $e->getMessage();
        $old   = $_POST;
        $failed_action = $action . ':' . $id;
        $tab   = str_starts_with($action, 'player') ? 'players'
               : (str_starts_with($action, 'runner') ? 'runners' : 'questions');
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ---- Helper tampilan
$sel  = fn($a, $b) => (string) $a === (string) $b ? 'selected' : '';
$dtl  = fn(?string $v) => $v ? str_replace(' ', 'T', substr($v, 0, 16)) : ''; // untuk input datetime-local
$val  = fn(string $action, int $id, string $key, $default = '') =>
        $failed_action === "$action:$id" ? (string) ($old[$key] ?? '') : (string) $default;
$status_label = [
    'draft' => ['Draft', 'bg-slate-200 text-slate-700'],
    'open' => ['Dibuka', 'bg-emerald-100 text-emerald-800'],
    'closed' => ['Ditutup', 'bg-amber-100 text-amber-800'],
    'settled' => ['Selesai', 'bg-sky-100 text-sky-800'],
    'void' => ['Dibatalkan', 'bg-red-100 text-red-700'],
];
$input = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-base bg-white';
$btn   = 'rounded-lg px-4 py-2 font-semibold text-sm';

$runners = list_runners();

/** Form pertanyaan lengkap (buat baru / edit draft). */
function question_form(array $v, string $action, int $id, array $runners, string $input, string $btn): void
{
    $options = $v['options'] ?: [];
    // Tambah 2 baris kosong di akhir untuk opsi tambahan.
    $options = array_values($options);
    $options[] = ['label' => '', 'runner_id' => null];
    $options[] = ['label' => '', 'runner_id' => null];
    ?>
    <form method="post" action="admin.php?tab=questions" class="space-y-3"
          x-data="{ extra: 0, base: <?= count($options) ?> }">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= e($action) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label class="block"><span class="text-sm font-medium">Judul</span>
            <input name="title" required maxlength="200" value="<?= e($v['title']) ?>" class="<?= $input ?>"></label>
        <div class="grid grid-cols-2 gap-3">
            <label class="block"><span class="text-sm font-medium">Tipe</span>
                <select name="type" class="<?= $input ?>">
                    <option value="single" <?= $v['type'] === 'single' ? 'selected' : '' ?>>Single (1 benar)</option>
                    <option value="multi" <?= $v['type'] === 'multi' ? 'selected' : '' ?>>Multi (bbrp benar)</option>
                </select></label>
            <label class="block"><span class="text-sm font-medium">Min. taruhan</span>
                <input name="min_bet" type="number" min="1" step="1" required value="<?= e($v['min_bet']) ?>" class="<?= $input ?>"></label>
        </div>
        <label class="block"><span class="text-sm font-medium">Waktu tutup (WIB)</span>
            <input name="closes_at" type="datetime-local" required value="<?= e($v['closes_at']) ?>" class="<?= $input ?>"></label>

        <div>
            <span class="text-sm font-medium">Opsi <span class="font-normal text-slate-500">(baris kosong diabaikan, minimal 2)</span></span>
            <div class="space-y-2 mt-1">
                <?php foreach ($options as $i => $o): ?>
                    <div class="flex gap-2">
                        <input name="options[<?= $i ?>][label]" value="<?= e($o['label']) ?>" placeholder="Label opsi"
                               maxlength="100" class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-base">
                        <select name="options[<?= $i ?>][runner_id]" class="w-28 rounded-lg border border-slate-300 px-1 py-2 text-sm bg-white">
                            <option value="">tanpa pelari</option>
                            <?php foreach ($runners as $r): ?>
                                <option value="<?= $r['id'] ?>" <?= (string) $o['runner_id'] === (string) $r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
                <template x-for="i in extra" :key="i">
                    <div class="flex gap-2">
                        <input :name="'options[' + (base + i) + '][label]'" placeholder="Label opsi" maxlength="100"
                               class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-base">
                    </div>
                </template>
            </div>
            <button type="button" @click="extra++" class="mt-2 text-sm text-emerald-700 underline">+ tambah baris opsi</button>
        </div>
        <button class="<?= $btn ?> bg-emerald-600 text-white w-full py-3">Simpan</button>
    </form>
    <?php
}

render_header('Panel Admin');
?>
<main class="max-w-2xl mx-auto px-4 py-6 space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-xl font-bold">Panel Admin</h1>
        <a href="index.php" class="text-sm underline">← Halaman pemain</a>
    </div>

    <nav class="grid grid-cols-3 gap-1 bg-white rounded-xl p-1 shadow">
        <?php foreach ($tabs as $key => $label): ?>
            <a href="admin.php?tab=<?= $key ?>"
               class="text-center py-2 rounded-lg text-sm font-semibold <?= $tab === $key ? 'bg-slate-800 text-white' : 'text-slate-600' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($flash): ?>
        <div class="rounded-lg p-3 text-sm bg-emerald-50 text-emerald-800" role="status"><?= e($flash[1]) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="rounded-lg p-3 text-sm bg-red-50 text-red-700" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

<?php if ($tab === 'players'): $players = get_all_balances();
    $history_id = (int) ($_GET['history'] ?? 0);
    $history_player = null;
    foreach ($players as $pp) { if ((int) $pp['id'] === $history_id) { $history_player = $pp; } }
    $type_cls = ['initial' => 'bg-slate-100', 'bet' => 'bg-slate-100', 'payout' => 'bg-emerald-100 text-emerald-800',
                 'refund' => 'bg-sky-100 text-sky-800', 'bonus' => 'bg-violet-100 text-violet-800', 'adjustment' => 'bg-amber-100 text-amber-800'];
?>
    <!-- ================================================= PEMAIN -->
    <?php if ($history_player): ?>
        <section class="bg-white rounded-2xl shadow p-4 ring-2 ring-sky-400" id="history">
            <div class="flex justify-between items-center mb-2">
                <h2 class="font-semibold">Riwayat poin: <?= e($history_player['name']) ?></h2>
                <a href="admin.php?tab=players" class="text-sm underline">Tutup</a>
            </div>
            <p class="text-sm mb-2">Saldo sekarang: <strong><?= fmt_points((int) $history_player['balance']) ?> poin</strong></p>
            <div class="divide-y text-sm">
                <?php foreach (point_history($history_id) as $t): ?>
                    <div class="py-2 flex justify-between gap-3">
                        <div class="min-w-0">
                            <span class="text-xs rounded px-1.5 py-0.5 <?= $type_cls[$t['type']] ?? '' ?>"><?= e($t['type_label']) ?></span>
                            <?php if ($t['desc'] !== $t['type_label']): ?><span class="text-slate-600 break-words"><?= e($t['desc']) ?></span><?php endif; ?>
                            <div class="text-xs text-slate-400"><?= e($t['created_at']) ?></div>
                        </div>
                        <div class="text-right shrink-0 tabular-nums">
                            <div class="font-semibold <?= $t['amount'] > 0 ? 'text-emerald-700' : 'text-red-600' ?>"><?= ($t['amount'] > 0 ? '+' : '') . fmt_points($t['amount']) ?></div>
                            <div class="text-xs text-slate-400">saldo <?= fmt_points($t['balance']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
    <section class="bg-white rounded-2xl shadow p-4">
        <h2 class="font-semibold mb-3">Tambah pemain</h2>
        <form method="post" action="admin.php?tab=players" class="grid grid-cols-[1fr_6rem] gap-2 items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="player_create">
            <label class="block"><span class="text-sm">Nama</span>
                <input name="name" required maxlength="50" value="<?= e($val('player_create', 0, 'name')) ?>" class="<?= $input ?>"></label>
            <label class="block"><span class="text-sm">PIN</span>
                <input name="pin" required inputmode="numeric" pattern="\d{4}" maxlength="4" placeholder="4 digit" class="<?= $input ?>"></label>
            <button class="<?= $btn ?> bg-emerald-600 text-white col-span-2 py-3">Tambah (saldo awal <?= fmt_points(INITIAL_POINTS) ?> poin)</button>
        </form>
    </section>

    <details class="bg-white rounded-2xl shadow p-4" <?= $failed_action === 'player_bonus:0' ? 'open' : '' ?>>
        <summary class="font-semibold cursor-pointer">🎁 Beri bonus poin</summary>
        <?php $chosen_ids = array_map('intval', (array) ($failed_action === 'player_bonus:0' ? ($old['player_ids'] ?? []) : [])); ?>
        <form method="post" action="admin.php?tab=players" class="mt-3 space-y-3" x-data>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="player_bonus">
            <div class="flex justify-between text-sm">
                <span class="font-medium">Penerima</span>
                <span class="space-x-3">
                    <button type="button" class="underline text-emerald-700" @click="$root.querySelectorAll('input[name=\'player_ids[]\']').forEach(c => c.checked = true)">Pilih semua</button>
                    <button type="button" class="underline text-slate-500" @click="$root.querySelectorAll('input[name=\'player_ids[]\']').forEach(c => c.checked = false)">Kosongkan</button>
                </span>
            </div>
            <div class="grid grid-cols-2 gap-2 max-h-64 overflow-y-auto">
                <?php foreach ($players as $p): ?>
                    <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-2 py-2 text-sm">
                        <input type="checkbox" name="player_ids[]" value="<?= (int) $p['id'] ?>" <?= in_array((int) $p['id'], $chosen_ids, true) ? 'checked' : '' ?> class="w-4 h-4 accent-violet-600">
                        <span class="truncate"><?= e($p['name']) ?><?= $p['is_admin'] ? ' (admin)' : '' ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="grid grid-cols-[7rem_1fr] gap-2">
                <label><span class="text-sm">Nominal</span>
                    <input name="amount" required inputmode="numeric" pattern="\d+" placeholder="10000" value="<?= e($val('player_bonus', 0, 'amount')) ?>" class="<?= $input ?>"></label>
                <label><span class="text-sm">Catatan (wajib)</span>
                    <input name="note" required maxlength="200" placeholder="Bonus hadir di garis finish" value="<?= e($val('player_bonus', 0, 'note')) ?>" class="<?= $input ?>"></label>
            </div>
            <button class="<?= $btn ?> bg-violet-600 text-white w-full py-3">Beri bonus</button>
        </form>
    </details>

    <section class="bg-white rounded-2xl shadow divide-y">
        <h2 class="font-semibold p-4">Daftar pemain (<?= count($players) ?>)</h2>
        <?php foreach ($players as $p): $pid = (int) $p['id']; ?>
            <details class="p-4" <?= str_ends_with((string) $failed_action, ":$pid") && str_starts_with((string) $failed_action, 'player_') ? 'open' : '' ?>>
                <summary class="flex justify-between items-center cursor-pointer list-none">
                    <span class="font-medium"><?= e($p['name']) ?>
                        <?php if ($p['is_admin']): ?><span class="ml-1 text-xs bg-slate-800 text-white rounded px-1.5 py-0.5">admin</span><?php endif; ?>
                    </span>
                    <span class="tabular-nums"><?= fmt_points((int) $p['balance']) ?> poin</span>
                </summary>
                <div class="grid sm:grid-cols-2 gap-3 mt-3">
                    <form method="post" action="admin.php?tab=players" class="flex gap-2 items-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="player_rename"><input type="hidden" name="id" value="<?= $pid ?>">
                        <label class="flex-1"><span class="text-xs text-slate-500">Ganti nama</span>
                            <input name="name" required maxlength="50" value="<?= e($val('player_rename', $pid, 'name', $p['name'])) ?>" class="<?= $input ?>"></label>
                        <button class="<?= $btn ?> bg-slate-200">Simpan</button>
                    </form>
                    <form method="post" action="admin.php?tab=players" class="flex gap-2 items-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="player_pin"><input type="hidden" name="id" value="<?= $pid ?>">
                        <label class="flex-1"><span class="text-xs text-slate-500">PIN baru</span>
                            <input name="pin" required inputmode="numeric" pattern="\d{4}" maxlength="4" placeholder="4 digit" class="<?= $input ?>"></label>
                        <button class="<?= $btn ?> bg-slate-200">Reset PIN</button>
                    </form>
                </div>
                <form method="post" action="admin.php?tab=players" class="grid grid-cols-[6rem_1fr_auto] gap-2 items-end mt-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="player_adjust"><input type="hidden" name="id" value="<?= $pid ?>">
                    <label><span class="text-xs text-slate-500">Koreksi (±)</span>
                        <input name="amount" required inputmode="text" pattern="-?\d+" placeholder="-5000" value="<?= e($val('player_adjust', $pid, 'amount')) ?>" class="<?= $input ?>"></label>
                    <label><span class="text-xs text-slate-500">Catatan (wajib)</span>
                        <input name="note" required maxlength="200" placeholder="Alasan koreksi" value="<?= e($val('player_adjust', $pid, 'note')) ?>" class="<?= $input ?>"></label>
                    <button class="<?= $btn ?> bg-amber-500 text-white">Simpan</button>
                </form>
                <a href="admin.php?tab=players&amp;history=<?= $pid ?>#history" class="inline-block mt-3 text-sm underline text-sky-700">Lihat riwayat poin →</a>
            </details>
        <?php endforeach; ?>
    </section>

<?php elseif ($tab === 'runners'): ?>
    <!-- ================================================= PELARI -->
    <section class="bg-white rounded-2xl shadow p-4">
        <h2 class="font-semibold mb-3">Tambah pelari</h2>
        <form method="post" action="admin.php?tab=runners" class="grid grid-cols-[1fr_5rem_5rem] gap-2 items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="runner_create">
            <label><span class="text-sm">Nama</span><input name="name" required maxlength="50" value="<?= e($val('runner_create', 0, 'name')) ?>" class="<?= $input ?>"></label>
            <label><span class="text-sm">Kategori</span><input name="category" maxlength="20" placeholder="10K" value="<?= e($val('runner_create', 0, 'category')) ?>" class="<?= $input ?>"></label>
            <label><span class="text-sm">No. dada</span><input name="bib" maxlength="20" value="<?= e($val('runner_create', 0, 'bib')) ?>" class="<?= $input ?>"></label>
            <button class="<?= $btn ?> bg-emerald-600 text-white col-span-3 py-3">Tambah pelari</button>
        </form>
    </section>

    <section class="bg-white rounded-2xl shadow divide-y">
        <h2 class="font-semibold p-4">Daftar pelari (<?= count($runners) ?>)</h2>
        <?php if (!$runners): ?><p class="p-4 text-sm text-slate-500">Belum ada pelari.</p><?php endif; ?>
        <?php foreach ($runners as $r): $rid = (int) $r['id']; ?>
            <details class="p-4" <?= $failed_action === "runner_update:$rid" || $failed_action === "runner_delete:$rid" ? 'open' : '' ?>>
                <summary class="flex justify-between cursor-pointer list-none">
                    <span class="font-medium"><?= e($r['name']) ?></span>
                    <span class="text-sm text-slate-500"><?= e($r['category'] ?? '-') ?><?= $r['bib'] ? ' · #' . e($r['bib']) : '' ?></span>
                </summary>
                <form method="post" action="admin.php?tab=runners" class="grid grid-cols-[1fr_5rem_5rem] gap-2 items-end mt-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="runner_update"><input type="hidden" name="id" value="<?= $rid ?>">
                    <input name="name" required maxlength="50" value="<?= e($val('runner_update', $rid, 'name', $r['name'])) ?>" class="<?= $input ?>">
                    <input name="category" maxlength="20" value="<?= e($val('runner_update', $rid, 'category', $r['category'])) ?>" class="<?= $input ?>">
                    <input name="bib" maxlength="20" value="<?= e($val('runner_update', $rid, 'bib', $r['bib'])) ?>" class="<?= $input ?>">
                    <button class="<?= $btn ?> bg-slate-200 col-span-3">Simpan perubahan</button>
                </form>
                <form method="post" action="admin.php?tab=runners" class="mt-2" onsubmit="return confirm('Hapus pelari ini?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="runner_delete"><input type="hidden" name="id" value="<?= $rid ?>">
                    <button class="text-sm text-red-600 underline">Hapus pelari</button>
                </form>
            </details>
        <?php endforeach; ?>
    </section>

<?php else:
    $questions  = list_questions();
    $categories = list_categories();
    $active     = (int) db()->query('SELECT COUNT(DISTINCT player_id) FROM bets')->fetchColumn();
    $last_close = db()->query('SELECT closes_at FROM questions ORDER BY id DESC LIMIT 1')->fetchColumn() ?: null;
    $logs       = settle_logs_by_question();

    // Isian awal form "buat pertanyaan": dari isian gagal, dari template, atau kosong.
    $tpl_error = null;
    $new = ['title' => '', 'type' => 'single', 'min_bet' => 1000, 'closes_at' => $dtl($last_close), 'options' => []];
    if ($failed_action === 'question_create:0') {
        $new = ['title' => $old['title'] ?? '', 'type' => $old['type'] ?? 'single', 'min_bet' => $old['min_bet'] ?? 1000,
                'closes_at' => $old['closes_at'] ?? '', 'options' => array_values((array) ($old['options'] ?? []))];
    } elseif (!empty($_GET['tpl'])) {
        try {
            $new = array_merge($new, build_template((string) $_GET['tpl'], $_GET));
        } catch (AppError $e) {
            $tpl_error = $e->getMessage();
        }
    }
    $create_open = $failed_action === 'question_create:0' || !empty($_GET['tpl']);
?>
    <!-- ================================================= PERTANYAAN -->
    <section class="grid grid-cols-3 gap-2 text-center">
        <div class="bg-white rounded-xl shadow p-3"><div class="text-xs text-slate-500">Pertanyaan dibuka</div>
            <div class="text-lg font-bold"><?= count(array_filter($questions, fn($q) => $q['status'] === 'open')) ?></div></div>
        <div class="bg-white rounded-xl shadow p-3"><div class="text-xs text-slate-500">Total pool</div>
            <div class="text-lg font-bold"><?= fmt_points(array_sum(array_column($questions, 'total_pool'))) ?></div></div>
        <div class="bg-white rounded-xl shadow p-3"><div class="text-xs text-slate-500">Pemain aktif</div>
            <div class="text-lg font-bold"><?= $active ?></div></div>
    </section>

    <details class="bg-white rounded-2xl shadow p-4" <?= $create_open ? 'open' : '' ?>>
        <summary class="font-semibold cursor-pointer">+ Buat pertanyaan</summary>

        <form method="get" action="admin.php" class="mt-3 p-3 bg-slate-50 rounded-xl space-y-2"
              x-data="{ tpl: '<?= e($_GET['tpl'] ?? 'first') ?>' }">
            <input type="hidden" name="tab" value="questions">
            <div class="text-sm font-medium">Template cepat (mengisi form di bawah, masih bisa diedit)</div>
            <select name="tpl" x-model="tpl" class="<?= $input ?>">
                <?php foreach (['first' => 'Finish pertama (per kategori)', 'top3' => 'Top 3 (tipe multi)', 'finish_dnf' => 'A finish atau DNF?',
                                'h2h' => 'A vs B (head-to-head)', 'over_under' => 'Over/Under waktu'] as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $sel($_GET['tpl'] ?? 'first', $k) ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
            <div x-show="tpl === 'first' || tpl === 'top3'">
                <select name="category" class="<?= $input ?>">
                    <option value="">Semua pelari</option>
                    <?php foreach ($categories as $c): ?><option value="<?= e($c) ?>" <?= $sel($_GET['category'] ?? '', $c) ?>>Kategori <?= e($c) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div x-show="tpl === 'finish_dnf' || tpl === 'h2h' || tpl === 'over_under'" class="grid grid-cols-2 gap-2">
                <select name="runner_a" class="<?= $input ?>">
                    <option value="">Pelari A</option>
                    <?php foreach ($runners as $r): ?><option value="<?= $r['id'] ?>" <?= $sel($_GET['runner_a'] ?? '', $r['id']) ?>><?= e($r['name']) ?></option><?php endforeach; ?>
                </select>
                <select name="runner_b" x-show="tpl === 'h2h'" class="<?= $input ?>">
                    <option value="">Pelari B</option>
                    <?php foreach ($runners as $r): ?><option value="<?= $r['id'] ?>" <?= $sel($_GET['runner_b'] ?? '', $r['id']) ?>><?= e($r['name']) ?></option><?php endforeach; ?>
                </select>
                <input name="time" x-show="tpl === 'over_under'" placeholder="mis. 3 jam" value="<?= e($_GET['time'] ?? '') ?>" class="<?= $input ?>">
            </div>
            <button class="<?= $btn ?> bg-slate-800 text-white w-full">Isi form dari template</button>
            <?php if ($tpl_error): ?><p class="text-sm text-red-600" role="alert"><?= e($tpl_error) ?></p><?php endif; ?>
        </form>

        <div class="mt-4"><?php question_form($new, 'question_create', 0, $runners, $input, $btn); ?></div>
    </details>

    <?php
    // ---------------- Panel input hasil + preview settle
    $settle_id = (int) ($_GET['settle'] ?? 0);
    if ($failed_action === 'question_settle:' . (int) ($old['id'] ?? 0)) {
        $settle_id = (int) $old['id'];
    }
    if ($settle_id):
        $sq = null;
        foreach ($questions as $qq) { if ((int) $qq['id'] === $settle_id) { $sq = $qq; } }
        $chosen = array_map('intval', (array) ($_GET['winners'] ?? ($old['winners'] ?? [])));
        $preview = null; $preview_error = null;
        if ($sq && $chosen && isset($_GET['preview'])) {
            try { $preview = compute_settlement(db(), $settle_id, $chosen); }
            catch (AppError $e) { $preview_error = $e->getMessage(); }
        }
    ?>
    <section class="bg-white rounded-2xl shadow p-4 space-y-3 ring-2 ring-sky-400" id="settle">
        <?php if (!$sq): ?>
            <p class="text-sm text-red-600">Pertanyaan tidak ditemukan.</p>
        <?php elseif ($sq['status'] !== 'closed'): ?>
            <p class="text-sm text-red-600">Input hasil hanya untuk pertanyaan berstatus "Ditutup".</p>
        <?php else: ?>
            <h2 class="font-semibold">Input hasil: <?= e($sq['title']) ?></h2>
            <form method="get" action="admin.php#settle" class="space-y-2">
                <input type="hidden" name="tab" value="questions"><input type="hidden" name="settle" value="<?= $settle_id ?>">
                <input type="hidden" name="preview" value="1">
                <p class="text-sm text-slate-600">Centang opsi yang <strong>benar</strong>.
                    <?= $sq['type'] === 'multi' ? 'Tipe multi: centang semua yang benar (mis. 3 untuk Top 3).'
                                                : 'Tipe single: centang satu. Lebih dari satu hanya jika hasil seri.' ?></p>
                <?php foreach ($sq['options'] as $o): ?>
                    <label class="flex items-center gap-3 rounded-lg border border-slate-200 px-3 py-2">
                        <input type="checkbox" name="winners[]" value="<?= (int) $o['id'] ?>" <?= in_array((int) $o['id'], $chosen, true) ? 'checked' : '' ?> class="w-5 h-5 accent-sky-600">
                        <span class="flex-1"><?= e($o['label']) ?></span>
                        <span class="text-sm text-slate-500 tabular-nums"><?= fmt_points((int) $o['stake']) ?></span>
                    </label>
                <?php endforeach; ?>
                <button class="<?= $btn ?> bg-sky-600 text-white w-full py-3">Lihat preview pembagian</button>
            </form>
            <?php if ($preview_error): ?><p class="text-sm text-red-600" role="alert"><?= e($preview_error) ?></p><?php endif; ?>

            <?php if ($preview): ?>
                <div class="border-t pt-3 space-y-3" data-testid="preview">
                    <h3 class="font-semibold">Preview pembagian</h3>
                    <?php if ($preview['multi_winner_single']): ?>
                        <p class="text-sm bg-amber-50 text-amber-800 rounded-lg p-3">⚠️ Pertanyaan tipe single dengan <?= count($preview['winner_ids']) ?> pemenang. Pastikan memang hasilnya seri.</p>
                    <?php endif; ?>
                    <dl class="grid grid-cols-2 gap-2 text-sm">
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Jawaban benar</dt><dd class="font-semibold"><?= e(implode(', ', $preview['winner_labels'])) ?></dd></div>
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Total pool</dt><dd class="font-semibold"><?= fmt_points($preview['total_pool']) ?></dd></div>
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Taruhan di jawaban benar</dt><dd class="font-semibold"><?= fmt_points($preview['winning_stake']) ?></dd></div>
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Multiplier</dt><dd class="font-semibold"><?= $preview['winning_stake'] ? '×' . number_format($preview['total_pool'] / $preview['winning_stake'], 2, ',', '.') : '-' ?></dd></div>
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Total dibayarkan</dt><dd class="font-semibold"><?= fmt_points($preview['total_paid']) ?></dd></div>
                        <div class="bg-slate-50 rounded p-2"><dt class="text-slate-500">Sisa pembulatan</dt><dd class="font-semibold"><?= fmt_points($preview['remainder']) ?></dd></div>
                    </dl>
                    <?php if ($preview['mode'] === 'refund'): ?>
                        <p class="text-sm bg-sky-50 text-sky-800 rounded-lg p-3">Tidak ada yang memilih jawaban benar. <strong>Semua taruhan akan dikembalikan.</strong></p>
                    <?php endif; ?>
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-slate-500"><th class="py-1">Pemain</th><th class="text-right">Pasang</th><th class="text-right"><?= $preview['mode'] === 'refund' ? 'Kembali' : 'Dapat' ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($preview['players'] as $pl): ?>
                            <tr class="border-t"><td class="py-1"><?= e($pl['player_name']) ?></td>
                                <td class="text-right tabular-nums"><?= fmt_points($pl['staked']) ?></td>
                                <td class="text-right tabular-nums font-semibold <?= $pl['credit'] > 0 ? 'text-emerald-700' : 'text-slate-400' ?>"><?= fmt_points($pl['credit']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (!$preview['players']): ?><tr><td colspan="3" class="py-2 text-slate-500">Tidak ada taruhan.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                    <form method="post" action="admin.php?tab=questions" onsubmit="return confirm('Settle bersifat FINAL dan tidak bisa dibatalkan. Lanjutkan?')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="question_settle"><input type="hidden" name="id" value="<?= $settle_id ?>">
                        <?php foreach ($preview['winner_ids'] as $wid): ?><input type="hidden" name="winners[]" value="<?= $wid ?>"><?php endforeach; ?>
                        <input type="hidden" name="bet_count" value="<?= $preview['bet_count'] ?>">
                        <input type="hidden" name="total_pool" value="<?= $preview['total_pool'] ?>">
                        <button class="<?= $btn ?> bg-emerald-600 text-white w-full py-3">Konfirmasi settle (final)</button>
                    </form>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <a href="admin.php?tab=questions" class="block text-center text-sm underline text-slate-600">Batal</a>
    </section>
    <?php endif; ?>

    <?php if (!$questions): ?><p class="text-sm text-slate-500 text-center">Belum ada pertanyaan.</p><?php endif; ?>
    <?php foreach ($questions as $q):
        $qid = (int) $q['id'];
        [$slabel, $scls] = $status_label[$q['status']];
        $past = $q['closes_at'] <= now();
        $is_failed = $failed_action !== null && str_ends_with($failed_action, ":$qid") && str_starts_with($failed_action, 'question_');
    ?>
        <article class="bg-white rounded-2xl shadow p-4 space-y-3" id="q<?= $qid ?>">
            <div class="flex justify-between gap-2">
                <h3 class="font-semibold"><?= e($q['title']) ?></h3>
                <span class="shrink-0 text-xs rounded-full px-2 py-1 h-fit <?= $scls ?>"><?= $slabel ?></span>
            </div>
            <div class="text-xs text-slate-500">
                <?= $q['type'] === 'multi' ? 'Multi' : 'Single' ?> · min <?= fmt_points((int) $q['min_bet']) ?> ·
                tutup <?= fmt_datetime($q['closes_at']) ?><?= $past && $q['status'] === 'open' ? ' <span class="text-amber-700 font-semibold">(sudah lewat, taruhan otomatis ditolak)</span>' : '' ?>
                · pool <?= fmt_points((int) $q['total_pool']) ?> (<?= (int) $q['bet_count'] ?> taruhan)
            </div>
            <ul class="text-sm space-y-1">
                <?php foreach ($q['options'] as $o): ?>
                    <li class="flex justify-between rounded px-2 py-1 <?= $o['is_winner'] ? 'bg-emerald-50 font-semibold text-emerald-800' : 'bg-slate-50' ?>">
                        <span><?= $o['is_winner'] ? '✓ ' : '' ?><?= e($o['label']) ?></span><span class="tabular-nums text-slate-500"><?= fmt_points((int) $o['stake']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if (isset($logs[$qid])): $lg = $logs[$qid]; ?>
                <div class="text-sm rounded-lg p-2 <?= $lg['action'] === 'void' ? 'bg-red-50 text-red-700' : 'bg-sky-50 text-sky-800' ?>">
                    <?php if ($lg['action'] === 'void'): ?>
                        Dibatalkan: <?= e($lg['note']) ?> · <?= fmt_points((int) $lg['total_paid']) ?> poin dikembalikan.
                    <?php elseif ($lg['action'] === 'refund'): ?>
                        <?= e($lg['note']) ?>. Tidak ada yang memilih jawaban benar, <?= fmt_points((int) $lg['total_paid']) ?> poin dikembalikan.
                    <?php else: ?>
                        <?= e($lg['note']) ?> · dibayar <?= fmt_points((int) $lg['total_paid']) ?> · sisa pembulatan <?= fmt_points((int) $lg['remainder']) ?>
                    <?php endif; ?>
                    <span class="text-xs opacity-75">(<?= fmt_datetime($lg['created_at']) ?>)</span>
                </div>
            <?php endif; ?>

            <div class="flex flex-wrap gap-2">
                <?php if ($q['status'] === 'closed'): ?>
                    <a href="admin.php?tab=questions&amp;settle=<?= $qid ?>#settle" class="<?= $btn ?> bg-sky-600 text-white">Input hasil</a>
                <?php endif; ?>
                <?php
                $transitions = ['draft' => [['open', 'Buka', 'bg-emerald-600 text-white']],
                                'open' => [['closed', 'Tutup', 'bg-amber-500 text-white']],
                                'closed' => $past ? [] : [['open', 'Buka lagi', 'bg-emerald-600 text-white']]];
                foreach ($transitions[$q['status']] ?? [] as [$to, $label, $cls]): ?>
                    <form method="post" action="admin.php?tab=questions">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="question_status"><input type="hidden" name="id" value="<?= $qid ?>">
                        <input type="hidden" name="status" value="<?= $to ?>">
                        <button class="<?= $btn ?> <?= $cls ?>"><?= $label ?></button>
                    </form>
                <?php endforeach; ?>
                <?php if ($q['status'] === 'draft'): ?>
                    <form method="post" action="admin.php?tab=questions" onsubmit="return confirm('Hapus pertanyaan draft ini?')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="question_delete"><input type="hidden" name="id" value="<?= $qid ?>">
                        <button class="<?= $btn ?> bg-red-50 text-red-700">Hapus</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($q['status'] === 'open'): ?>
                <p class="text-xs text-slate-500">Untuk input hasil, klik "Tutup" dulu.</p>
            <?php endif; ?>
            <?php if (in_array($q['status'], ['open', 'closed'], true)): ?>
                <details <?= $failed_action === "question_void:$qid" ? 'open' : '' ?>>
                    <summary class="text-sm text-red-600 underline cursor-pointer">Batalkan pertanyaan (void)</summary>
                    <form method="post" action="admin.php?tab=questions" class="mt-2 space-y-2"
                          onsubmit="return confirm('Batalkan pertanyaan ini? Semua taruhan dikembalikan dan tidak bisa diulang.')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="question_void"><input type="hidden" name="id" value="<?= $qid ?>">
                        <input name="reason" required maxlength="200" placeholder="Alasan, mis. race dibatalkan karena cuaca"
                               value="<?= e($val('question_void', $qid, 'reason')) ?>" class="<?= $input ?>">
                        <button class="<?= $btn ?> bg-red-600 text-white w-full">Batalkan & kembalikan semua taruhan</button>
                    </form>
                </details>
            <?php endif; ?>
            <?php if (in_array($q['status'], ['draft', 'open', 'closed'], true)): ?>
                <details <?= $is_failed && $failed_action !== "question_void:$qid" && $failed_action !== "question_settle:$qid" ? 'open' : '' ?>>
                    <summary class="text-sm text-slate-600 underline cursor-pointer">Edit</summary>
                    <div class="mt-3">
                    <?php if ($q['status'] === 'draft'):
                        $v = $is_failed && $failed_action === "question_update:$qid"
                            ? ['title' => $old['title'] ?? '', 'type' => $old['type'] ?? 'single', 'min_bet' => $old['min_bet'] ?? '',
                               'closes_at' => $old['closes_at'] ?? '', 'options' => array_values((array) ($old['options'] ?? []))]
                            : ['title' => $q['title'], 'type' => $q['type'], 'min_bet' => $q['min_bet'],
                               'closes_at' => $dtl($q['closes_at']), 'options' => $q['options']];
                        question_form($v, 'question_update', $qid, $runners, $input, $btn);
                    else: ?>
                        <p class="text-xs text-slate-500 mb-2">Sudah dibuka: hanya judul & waktu tutup yang bisa diubah. Opsi, tipe, dan min. taruhan terkunci.</p>
                        <form method="post" action="admin.php?tab=questions" class="space-y-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="question_update"><input type="hidden" name="id" value="<?= $qid ?>">
                            <input name="title" required maxlength="200" value="<?= e($val('question_update', $qid, 'title', $q['title'])) ?>" class="<?= $input ?>">
                            <input name="closes_at" type="datetime-local" required value="<?= e($val('question_update', $qid, 'closes_at', $dtl($q['closes_at']))) ?>" class="<?= $input ?>">
                            <button class="<?= $btn ?> bg-slate-200 w-full">Simpan</button>
                        </form>
                    <?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
</main>
<?php
render_footer();
