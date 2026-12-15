<?php
// Cek isi database (khusus CLI): php tests/check_db.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../db.php';

$pdo = db();

echo "== PRAGMA ==\n";
echo 'foreign_keys : ' . $pdo->query('PRAGMA foreign_keys')->fetchColumn() . "\n";
echo 'journal_mode : ' . $pdo->query('PRAGMA journal_mode')->fetchColumn() . "\n";

echo "\n== Tabel ==\n";
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    $n = $pdo->query('SELECT COUNT(*) FROM "' . $t . '"')->fetchColumn();
    echo str_pad($t, 20) . " {$n} baris\n";
}

echo "\n== Trigger ==\n";
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'trigger' ORDER BY name") as $r) {
    echo $r['name'] . "\n";
}

echo "\n== Pemain (saldo dihitung dari ledger) ==\n";
foreach ($pdo->query('SELECT id, name, is_admin, created_at FROM players ORDER BY id') as $p) {
    printf("#%d %-12s admin=%d saldo=%s poin  (dibuat %s)\n",
        $p['id'], $p['name'], $p['is_admin'], fmt_points(get_balance((int) $p['id'])), $p['created_at']);
}
