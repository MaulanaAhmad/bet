<?php
// SEMENTARA (Tahap 2): halaman pemain sederhana. Isi lengkap dibuat di Tahap 4.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

$me = require_login();
$balance = get_balance($me['id']);

render_header('Beranda');
?>
<main class="max-w-md mx-auto px-4 py-6 space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-xl font-bold">Halo, <?= e($me['name']) ?></h1>
        <form method="post" action="logout.php">
            <?= csrf_field() ?>
            <button class="text-sm text-slate-600 underline">Keluar</button>
        </form>
    </div>

    <div class="bg-white rounded-2xl shadow p-5">
        <div class="text-sm text-slate-500">Saldo kamu</div>
        <div class="text-3xl font-bold" data-testid="balance"><?= fmt_points($balance) ?> poin</div>
    </div>

    <?php if ($me['is_admin']): ?>
        <a href="admin.php" class="block text-center rounded-lg bg-slate-800 text-white py-3 font-semibold">Panel Admin</a>
    <?php endif; ?>

    <p class="text-sm text-slate-500 text-center">Daftar pertanyaan menyusul di Tahap 4.</p>
</main>
<?php
render_footer();
