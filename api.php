<?php
// Endpoint JSON untuk halaman pemain (dipanggil Alpine.js).
//   GET  api.php?action=state                        -> saldo, pertanyaan, taruhan saya
//   POST api.php?action=bet  {question_id, option_id, amount}  (header X-CSRF-Token)
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/bet_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$me     = require_login(true);
$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET' && $action === 'state') {
        json_out(player_state($me));
    }

    if ($method === 'POST' && $action === 'bet') {
        if (!csrf_valid()) {
            json_out(['ok' => false, 'error' => 'Sesi kedaluwarsa. Muat ulang halaman.'], 400);
        }
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) {
            $in = $_POST;
        }
        $bet_id = place_bet(
            $me['id'],
            (int) ($in['question_id'] ?? 0),
            (int) ($in['option_id'] ?? 0),
            $in['amount'] ?? null
        );
        json_out(['ok' => true, 'bet_id' => $bet_id, 'message' => 'Tebakan berhasil dipasang.'] + player_state($me));
    }

    json_out(['ok' => false, 'error' => 'Permintaan tidak dikenal.'], 404);
} catch (AppError $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('api.php: ' . $e->getMessage());
    json_out(['ok' => false, 'error' => 'Terjadi kesalahan server. Coba lagi.'], 500);
}
