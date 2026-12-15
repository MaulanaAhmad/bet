# Image untuk menjalankan aplikasi di server Linux dengan Docker.
# PHP 8.3 + Apache; ekstensi pdo_sqlite sudah termasuk di image resmi.
FROM php:8.3-apache

# Pengaturan PHP produksi (error tidak ditampilkan ke pengguna) + zona waktu
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'date.timezone = Asia/Jakarta\nexpose_php = Off\n' > "$PHP_INI_DIR/conf.d/app.ini"

COPY docker/apache-app.conf /etc/apache2/conf-enabled/zz-app.conf

# Kode aplikasi milik root (tidak bisa diubah oleh web server);
# hanya folder data/ yang bisa ditulis oleh www-data.
COPY . /var/www/html/
RUN rm -rf /var/www/html/docker \
 && mkdir -p /var/www/html/data \
 && chown -R www-data:www-data /var/www/html/data

# Database & session disimpan di volume supaya tidak hilang saat container dibuat ulang
VOLUME /var/www/html/data
