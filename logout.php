<?php
require_once __DIR__ . '/auth.php';

// Logout hanya lewat POST + CSRF, supaya tidak bisa dipicu lewat link/gambar dari luar.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Gunakan tombol Keluar.');
}
csrf_check();
logout();
header('Location: login.php');
exit;
