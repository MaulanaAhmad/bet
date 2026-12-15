<?php
// Konfigurasi aplikasi.
// Nilai pakai "defined() ||" supaya script tes bisa menimpanya (lewat auto_prepend_file)
// tanpa mengubah file ini.

// Akun admin yang dibuat oleh setup.php.
// WAJIB diisi sebelum membuka setup.php. PIN harus 4 digit angka.
// Setelah setup berhasil, PIN di sini boleh dikosongkan lagi (tidak dipakai untuk login;
// login memakai hash di database).
// Bisa juga diberikan lewat environment variable ADMIN_NAME / ADMIN_PIN (dipakai di Docker),
// sehingga PIN tidak perlu ditulis di file ini.
defined('ADMIN_NAME') || define('ADMIN_NAME', getenv('ADMIN_NAME') ?: 'Admin');
defined('ADMIN_PIN')  || define('ADMIN_PIN', getenv('ADMIN_PIN') ?: '');

// Lokasi file database SQLite.
defined('DB_PATH') || define('DB_PATH', __DIR__ . '/data/app.db');

// Saldo awal pemain (poin virtual gratis). Admin TIDAK mendapat saldo awal.
defined('INITIAL_POINTS') || define('INITIAL_POINTS', 0); // skor awal; 0 = mulai dari nol (menang +, kalah -)

defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Asia/Jakarta');
