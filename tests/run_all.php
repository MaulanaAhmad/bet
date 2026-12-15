<?php
// Jalankan semua tes sekaligus (khusus CLI): php tests/run_all.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$total_fail = 0;
foreach (glob(__DIR__ . '/test_tahap*.php') as $file) {
    exec('php ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    $last = end($out) ?: '(tidak ada output)';
    printf("%-20s %s\n", basename($file), $last);
    if ($code !== 0) {
        $total_fail++;
        foreach ($out as $line) {
            if (str_contains($line, '[GAGAL]')) {
                echo "    $line\n";
            }
        }
    }
    $out = [];
}
echo $total_fail ? "\n$total_fail file tes GAGAL\n" : "\nSemua tes lolos.\n";
exit($total_fail ? 1 : 0);
