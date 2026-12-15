<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

if (current_player()) {
    header('Location: index.php');
    exit;
}

$error = null;
$selected = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $selected = (string) ($_POST['name'] ?? '');
    $error = attempt_login($selected, (string) ($_POST['pin'] ?? ''));
    if ($error === null) {
        header('Location: index.php');
        exit;
    }
}

// Dropdown berisi semua akun (termasuk admin), urut nama.
$names = db()->query('SELECT name FROM players ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);

render_header('Masuk');
?>
<main class="max-w-sm mx-auto px-4 pt-16">
    <h1 class="text-2xl font-bold text-center">🏃 Tebak Trail Run</h1>
    <p class="text-center text-sm text-slate-500 mt-1">Poin virtual gratis, bukan uang asli.</p>

    <form method="post" action="login.php" class="bg-white rounded-2xl shadow p-6 mt-8 space-y-4">
        <?= csrf_field() ?>

        <?php if ($error): ?>
            <div class="bg-red-50 text-red-700 text-sm rounded-lg p-3" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <label class="block">
            <span class="text-sm font-medium">Nama</span>
            <select name="name" required
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-3 text-base bg-white">
                <option value="">— pilih nama —</option>
                <?php foreach ($names as $n): ?>
                    <option value="<?= e($n) ?>" <?= strcasecmp($n, $selected) === 0 ? 'selected' : '' ?>><?= e($n) ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <label class="block">
            <span class="text-sm font-medium">PIN</span>
            <input type="password" name="pin" required inputmode="numeric" pattern="\d{4}" maxlength="4"
                   autocomplete="current-password" placeholder="4 digit"
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-3 text-base tracking-widest">
        </label>

        <button type="submit"
                class="w-full rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-semibold py-3">
            Masuk
        </button>
    </form>
</main>
<?php
render_footer();
