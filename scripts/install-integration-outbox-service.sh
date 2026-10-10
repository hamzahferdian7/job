#!/usr/bin/env bash
set -euo pipefail

# Caption: unit dipasang dari repo agar worker runtime selalu mengikuti source yang diuji.
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
unit_dir="/home/barokah/.config/systemd/user"
unit_name="dashboard-integration-outbox.service"

# Caption izin: source web dapat dibaca www-data, sedangkan secret lokal tetap 0660.
install -d -m 0755 "$repo_dir/app" "$repo_dir/app/Integration" "$repo_dir/app/Http" "$unit_dir"
chmod 0644 \
  "$repo_dir/app/Integration/JobIntegrationOutbox.php" \
  "$repo_dir/app/Http/MutationIdempotencyStore.php" \
  "$repo_dir/tools/process-integration-outbox.php"
install -m 0644 "$repo_dir/systemd/$unit_name" "$unit_dir/$unit_name"

# Caption verifikasi: skema harus siap sebelum endpoint web mulai mengantrekan pekerjaan.
/usr/bin/php "$repo_dir/tools/process-integration-outbox.php" --ensure
systemctl --user daemon-reload
systemctl --user enable --now "$unit_name"
systemctl --user is-enabled "$unit_name"
systemctl --user is-active "$unit_name"

if ! loginctl show-user barokah -p Linger --value | grep -qx yes; then
  echo "WORKER BELUM AMAN: jalankan 'sudo loginctl enable-linger barokah', lalu ulangi installer." >&2
  exit 1
fi

echo "Worker integrasi terpasang dan aktif."
