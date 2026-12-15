<?php
// SEMENTARA (Tahap 2): hanya proteksi admin. Isi lengkap dibuat di Tahap 3.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

$me = require_admin();

render_header('Panel Admin');
?>
<main class="max-w-md mx-auto px-4 py-6 space-y-4">
    <h1 class="text-xl font-bold">Panel Admin</h1>
    <p>Login sebagai <strong><?= e($me['name']) ?></strong> (admin).</p>
    <p class="text-sm text-slate-500">Kelola pemain, pelari, dan pertanyaan menyusul di Tahap 3.</p>
    <a href="index.php" class="underline text-sm">← Kembali</a>
</main>
<?php
render_footer();
