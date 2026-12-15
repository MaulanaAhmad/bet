# SPEC — Aplikasi Tebak-Tebakan Trail Run (Internal Kantor)

## 1. Ringkasan

Aplikasi web sederhana, sekali pakai, untuk permainan internal kantor: rekan-rekan menebak hasil event trail run yang diikuti beberapa rekan lain.

- **Poin virtual gratis.** Tidak ada uang asli yang masuk, keluar, atau ditukar. Setiap pemain mendapat saldo awal **100.000 poin** secara gratis.
- Poin ditampilkan dengan satuan **"poin"** (bukan "Rp") supaya tidak disalahpahami sebagai uang.
- Hadiah (jika ada) disediakan terpisah oleh kantor untuk peringkat leaderboard teratas; di luar cakupan aplikasi.
- Pengguna: ±10–50 pemain, 1 admin.

## 2. Keputusan yang Sudah Final

| Topik | Keputusan |
|---|---|
| Penutupan taruhan | H-1 sebelum race, diatur per pertanyaan lewat `closes_at` |
| Pelari ikut bertaruh? | **Tidak.** Pelari hanya data, tidak punya akun pemain |
| Input hasil | Manual oleh admin |
| Sistem bayaran | Pool / parimutuel (lihat bagian 6) |
| Saldo awal | 100.000 poin per pemain, gratis |
| Bonus poin | Admin bisa menambah poin manual (mis. bonus hadir di finish) |
| Login | Nama + PIN 4 digit, dibuat & dibagikan admin |

## 3. Stack

- **PHP 8.x native** (tanpa framework), PDO
- **SQLite** (satu file database)
- **Alpine.js + Tailwind CSS via CDN** (tanpa npm / build tool)
- Hosting: cPanel / shared hosting biasa
- Timezone: **Asia/Jakarta**
- Mobile-first: mayoritas pemain membuka dari HP

## 4. Struktur Folder

```
betting-lari/
├── index.php        → halaman pemain: saldo, daftar pertanyaan, taruhan saya, leaderboard
├── login.php        → login nama + PIN
├── logout.php
├── admin.php        → panel admin
├── api.php          → endpoint JSON (dipanggil Alpine.js)
├── db.php           → koneksi PDO SQLite, helper, fungsi saldo
├── auth.php         → session, cek login, cek admin, CSRF
├── setup.php        → buat tabel + akun admin (sekali jalan, lalu dikunci)
├── .htaccess        → blokir akses ke /data dan file sensitif
└── data/
    ├── .htaccess    → Deny from all
    └── app.db
```

Boleh disesuaikan bila ada alasan kuat, tapi tetap kecil dan sederhana.

## 5. Skema Database

Aktifkan `PRAGMA foreign_keys = ON` dan `PRAGMA journal_mode = WAL`.

### players
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| name | TEXT UNIQUE | nama tampilan |
| pin_hash | TEXT | `password_hash()` |
| is_admin | INTEGER | 0/1 |
| created_at | TEXT | |

### runners
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| name | TEXT | |
| category | TEXT | mis. "10K", "21K", opsional |
| bib | TEXT | nomor dada, opsional |

### questions
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| title | TEXT | mis. "Siapa finish pertama kategori 10K?" |
| type | TEXT | `single` (satu jawaban benar) / `multi` (beberapa benar, mis. Top 3) |
| status | TEXT | `draft` / `open` / `closed` / `settled` / `void` |
| closes_at | TEXT | waktu tutup (H-1) |
| min_bet | INTEGER | default 1.000 |
| created_at | TEXT | |
| settled_at | TEXT | nullable |

### options
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| question_id | INTEGER FK | |
| label | TEXT | mis. nama pelari, "Ya", "Tidak", "Di bawah 3 jam" |
| runner_id | INTEGER FK | nullable |
| is_winner | INTEGER | 0/1, diisi admin saat settle |

### bets
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| player_id | INTEGER FK | |
| question_id | INTEGER FK | |
| option_id | INTEGER FK | |
| amount | INTEGER | > 0 |
| created_at | TEXT | |

Pemain boleh memasang lebih dari satu kali, di pilihan yang sama maupun berbeda dalam satu pertanyaan.

### point_transactions (buku besar / ledger)
| kolom | tipe | catatan |
|---|---|---|
| id | INTEGER PK | |
| player_id | INTEGER FK | |
| amount | INTEGER | positif = masuk, negatif = keluar |
| type | TEXT | `initial` / `bet` / `payout` / `refund` / `bonus` / `adjustment` |
| ref_bet_id | INTEGER | nullable |
| ref_question_id | INTEGER | nullable |
| note | TEXT | mis. "Bonus hadir di garis finish" |
| created_by | INTEGER | id admin, nullable |
| created_at | TEXT | |

**Aturan penting:** saldo **tidak pernah disimpan** sebagai kolom. Saldo = `SUM(amount)` dari `point_transactions` milik pemain. Semua perubahan saldo wajib lewat insert transaksi. Tidak ada UPDATE/DELETE pada tabel ini.

## 6. Logika Pool (Parimutuel)

Untuk satu pertanyaan:

```
total_pool    = jumlah semua amount taruhan di pertanyaan itu
winning_stake = jumlah amount taruhan pada opsi dengan is_winner = 1
payout (per taruhan menang) = floor(amount / winning_stake * total_pool)
```

Contoh: pool 1.000, opsi A dipasangi 700, opsi B dipasangi 300. B menang. Taruhan 30 di B mendapat floor(30/300 × 1000) = 100.

Aturan khusus:
- **Tidak ada yang memasang di opsi pemenang** (`winning_stake = 0`): semua taruhan dikembalikan (`refund`).
- **Pertanyaan dibatalkan** (`void`, mis. race batal / pelari tidak start): semua taruhan dikembalikan.
- **Tipe `multi`** (Top 3, dsb.): semua opsi pemenang digabung dalam `winning_stake`, pool dibagi proporsional ke semua taruhan pemenang.
- Sisa pembulatan (floor) dibiarkan hilang; catat totalnya di log settle.
- Settle harus **atomik** (dalam satu DB transaction) dan **tidak bisa dijalankan dua kali** (cek status).

### Perkiraan bayaran (live)
Di halaman pemain, tampilkan estimasi multiplier tiap opsi: `total_pool / stake_opsi` (mis. "×3,3"), dengan catatan bahwa angka masih bisa berubah sampai pertanyaan ditutup.

## 7. Aturan Validasi Taruhan

Taruhan ditolak jika:
- pemain belum login (admin boleh ikut bertaruh seperti pemain biasa)
- status pertanyaan bukan `open`
- waktu server ≥ `closes_at` (cek di server, jangan hanya di UI)
- `amount` < `min_bet`, bukan bilangan bulat positif
- `amount` > saldo pemain saat ini
- opsi bukan milik pertanyaan tersebut

Insert `bets` + insert `point_transactions` (type `bet`, amount negatif) dalam **satu DB transaction**, dengan pengecekan saldo di dalamnya (hindari double-submit membuat saldo minus).

## 8. Fitur

### Pemain
- Login nama + PIN
- Lihat saldo saat ini
- Daftar pertanyaan aktif: judul, waktu tutup (countdown), opsi, total pool, estimasi multiplier
- Pasang taruhan (modal: pilih opsi, input nominal, tombol cepat 5rb/10rb/25rb/semua)
- "Taruhan saya": daftar taruhan + status (menunggu / menang +X / kalah / dikembalikan)
- Riwayat poin (dari ledger)
- Leaderboard: peringkat berdasarkan saldo

### Admin
- Kelola pemain: tambah, reset PIN, lihat saldo. Saat pemain dibuat → otomatis transaksi `initial` 100.000
- Kelola pelari
- Kelola pertanyaan & opsi; template cepat:
  - "Finish pertama" (opsi = semua pelari di kategori)
  - "A finish atau DNF?" (Ya/Tidak)
  - "A vs B" (head-to-head)
  - "Top 3" (tipe multi)
  - "Over/Under waktu" (Ya/Tidak)
- Ubah status: draft → open → closed
- Input hasil (centang opsi pemenang) → preview pembagian → konfirmasi settle
- Void pertanyaan → refund otomatis
- Bonus / koreksi poin manual dengan catatan wajib
- Ringkasan: total pool per pertanyaan, jumlah pemain aktif

## 9. Keamanan (cukup untuk aplikasi internal)

- PIN di-hash (`password_hash` / `password_verify`), batasi percobaan login (mis. 5 kali → jeda 1 menit)
- Session PHP, `session_regenerate_id` saat login
- Token CSRF di setiap POST
- Semua query pakai prepared statement
- Escape output (`htmlspecialchars`)
- Folder `data/` tidak bisa diakses dari browser
- `setup.php` menolak jalan jika database sudah ada
- Halaman admin hanya untuk `is_admin = 1`

## 10. Tahapan Pengerjaan (dengan checkpoint)

Kerjakan bertahap. **Berhenti di setiap checkpoint**, jelaskan apa yang dibuat dan cara mengetesnya, lalu tunggu konfirmasi sebelum lanjut.

1. **Fondasi** — `db.php`, `setup.php`, skema tabel, akun admin. ✅ Checkpoint: database terbentuk, bisa dicek isinya.
2. **Auth** — login/logout, session, CSRF, proteksi admin. ✅ Checkpoint.
3. **Admin dasar** — kelola pemain (+saldo awal otomatis), pelari, pertanyaan & opsi. ✅ Checkpoint.
4. **Taruhan** — halaman pemain, pasang taruhan, validasi, saldo dari ledger. ✅ Checkpoint.
5. **Settle** — input hasil, preview, pembagian pool, refund, void. ✅ Checkpoint: jalankan skenario uji bagian 11.
6. **Polish** — leaderboard, riwayat poin, estimasi multiplier, tampilan mobile, bonus manual. ✅ Checkpoint akhir.

## 11. Skenario Uji Wajib

Sediakan cara mudah menjalankan skenario ini (script `test.php` di CLI atau data dummy):

1. 3 pemain, masing-masing saldo 100.000.
2. Pertanyaan "Siapa finish pertama?" opsi A, B, C.
3. P1 pasang 30.000 di A, P2 pasang 50.000 di B, P3 pasang 20.000 di B. Pool = 100.000.
4. Settle: B menang → P2 dapat 71.428, P3 dapat 28.571 (floor), P1 dapat 0.
5. Cek saldo akhir: P1 70.000, P2 121.428, P3 108.571.
6. Coba settle lagi → harus ditolak.
7. Pertanyaan lain: semua pasang di A, tapi C menang → semua refund.
8. Pertanyaan tipe multi (Top 3) dengan 2 opsi pemenang → pembagian proporsional benar.
9. Pasang taruhan melebihi saldo → ditolak. Pasang setelah `closes_at` → ditolak.
10. Void pertanyaan → semua refund, saldo kembali seperti sebelum taruhan.

## 12. Di Luar Cakupan

- Uang asli dalam bentuk apa pun (top-up, penarikan, penukaran poin ke uang)
- Integrasi SSO / database kantor
- Live tracking otomatis dari panitia
- Notifikasi WhatsApp / email
