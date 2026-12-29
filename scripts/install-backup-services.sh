#!/usr/bin/env bash
set -euo pipefail

# Caption: pasang unit dari repo agar pembaruan aplikasi tidak membuat konfigurasi timer menyimpang.
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
unit_dir="/home/barokah/.config/systemd/user"

# Caption: PHP-FPM berjalan sebagai www-data; direktori mesin backup wajib dapat dilintasi tanpa membuka file secret.
install -d -m 0755 "$repo_dir/app" "$repo_dir/app/Backup"
chmod 0755 "$repo_dir/app" "$repo_dir/app/Backup"
php -r 'if (!extension_loaded("zip") || !extension_loaded("curl")) { fwrite(STDERR, "Pasang ekstensi PHP zip dan curl sebelum memperbarui timer backup.\n"); exit(1); }'
chmod 0644 \
  "$repo_dir/app/Backup/BackupZip.php" \
  "$repo_dir/app/Backup/OfficeBackupQueue.php" \
  "$repo_dir/app/Backup/OfficeBackupProducer.php" \
  "$repo_dir/app/Backup/BackupCatalog.php" \
  "$repo_dir/app/Backup/BackupSchedule.php" \
  "$repo_dir/app/Backup/BackupService.php" \
  "$repo_dir/app/Backup/GoogleDriveClient.php" \
  "$repo_dir/app/Backup/GoogleDriveOAuth.php"

install -d -m 0755 "$unit_dir"
for unit in "$repo_dir"/systemd/dashboard-backup*.service "$repo_dir"/systemd/dashboard-backup*.timer; do
  install -m 0644 "$unit" "$unit_dir/$(basename "$unit")"
done

systemctl --user daemon-reload
# Caption: media Fiber kini ditangani gateway incremental; timer API lama dipertahankan sebagai fallback manual saja.
systemctl --user disable --now dashboard-backup-dxf.timer >/dev/null 2>&1 || true
# Caption: scheduler per jenis diaktifkan sebelum timer tetap lama dihentikan agar tidak ada celah pencadangan.
systemctl --user enable --now dashboard-backup-scheduler.timer dashboard-backup-health.timer
systemctl --user is-enabled dashboard-backup-scheduler.timer dashboard-backup-health.timer
systemctl --user is-active dashboard-backup-scheduler.timer dashboard-backup-health.timer
systemctl --user disable --now dashboard-backup.timer dashboard-backup-light.timer >/dev/null 2>&1 || true

# Caption: perintah is-enabled/is-active menjadi verifikasi akhir yang fail-closed.
systemctl --user is-enabled dashboard-backup-scheduler.timer dashboard-backup-health.timer
systemctl --user is-active dashboard-backup-scheduler.timer dashboard-backup-health.timer

# Caption: linger wajib aktif agar timer user tetap hidup setelah reboot walau belum ada login interaktif.
if ! loginctl show-user barokah -p Linger --value | grep -qx yes; then
  echo "INSTALASI BELUM AMAN: jalankan 'sudo loginctl enable-linger barokah', lalu ulangi script ini." >&2
  exit 1
fi
echo "Service backup terpasang dan aktif."
