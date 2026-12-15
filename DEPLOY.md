# Panduan Deploy

## A. Server Linux dengan Docker (disarankan)

Semua perintah dijalankan lewat SSH di server.

### 1. Ambil kode & jalankan
```bash
git clone -b claude/zen-gauss-xsguuz https://github.com/MaulanaAhmad/bet.git
cd bet
docker compose up -d --build
```
Aplikasi berjalan di port **8080**. Kalau port 8080 sudah dipakai, ganti, mis.:
`PORT=8090 docker compose up -d --build`

### 2. Setup sekali (buat database + akun admin)
Ganti `1234` dengan PIN admin 4 digit pilihanmu:
```bash
docker compose exec -u www-data -e ADMIN_PIN=1234 web php setup.php
```
Harus muncul **"Setup berhasil"**. PIN tidak tersimpan di file mana pun.
(Nama admin default "Admin"; untuk nama lain tambahkan `-e ADMIN_NAME=Nama`.)

### 3. Cari alamat server & buka port
```bash
curl -4 -s ifconfig.me ; echo      # alamat IP publik server
sudo ufw status                    # kalau firewall aktif:
sudo ufw allow 8080/tcp
```
Kalau server dari penyedia cloud (mis. VPS), buka juga port 8080 di firewall panel penyedia.
Lalu buka `http://IP-SERVER:8080` di browser.

### 4. Cek keamanan
`http://IP-SERVER:8080/data/app.db` harus membalas **403**.

### Perintah berguna
| Keperluan | Perintah (di folder `bet`) |
|---|---|
| Lihat status | `docker compose ps` |
| Lihat log | `docker compose logs --tail 50` |
| Update aplikasi (data tetap aman) | `git pull && docker compose up -d --build` |
| Backup database | `docker compose cp web:/var/www/html/data/app.db ./backup-app.db` |
| Matikan | `docker compose down` |
| **Hapus semua data** (reset total!) | `docker compose down -v` |

Database tersimpan di volume Docker `bet_bet-data` dan **tidak hilang** saat container
dimatikan, di-update, atau server restart (container otomatis menyala lagi).

### HTTPS (opsional, sangat disarankan)
Tanpa HTTPS, PIN dikirim tanpa enkripsi. Kalau punya domain yang mengarah ke server,
HTTPS bisa dipasang dengan reverse proxy (mis. Caddy) + sertifikat Let's Encrypt gratis.

## B. Hosting biasa (cPanel / shared hosting)
1. Upload semua file **kecuali** `tests/`, `SPEC.md`, `Dockerfile`, `docker-compose.yml`, `docker/`.
2. Isi `ADMIN_PIN` di `config.php`, buka `setup.php` sekali, lalu kosongkan lagi PIN-nya.
3. Pastikan PHP 8.1+ dengan `pdo_sqlite`, dan folder `data/` bisa ditulis (755).
4. Cek `https://domain/folder/data/app.db` membalas 403/404.

## Menjalankan tes (butuh PHP CLI)
```bash
php tests/run_all.php
```
