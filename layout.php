<?php
// Kerangka HTML bersama (Tailwind + Alpine via CDN), mobile-first.

function render_header(string $title): void
{
    ?><!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · Tebak Trail Run</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>[x-cloak]{display:none !important}</style>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js"></script>
</head>
<body class="bg-slate-100 text-slate-800 min-h-screen">
<?php
}

function render_footer(): void
{
    ?>
</body>
</html>
<?php
}
