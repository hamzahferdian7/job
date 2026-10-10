#!/usr/bin/env bash
set -euo pipefail

# Caption hak akses: konfigurasi FPM wajib dipasang root karena memengaruhi semua request web Dashboard.
if [[ "$(id -u)" -ne 0 ]]; then
  echo "Jalankan dengan sudo: sudo bash /home/barokah/job/scripts/install-dashboard-php-fpm.sh" >&2
  exit 1
fi

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
source_file="$repo_dir/config/php-fpm-dashboard.conf"
target_file="/etc/php/8.3/fpm/pool.d/zz-dashboard-bcm.conf"

# Caption instalasi atomik: file sumber terversi disalin tanpa mengubah www.conf bawaan distribusi.
install -m 0644 "$source_file" "$target_file"
/usr/sbin/php-fpm8.3 -t
systemctl reload php8.3-fpm.service
systemctl is-active php8.3-fpm.service

echo "PHP-FPM Dashboard aktif: maksimum 8 worker dan slowlog 2 detik."
