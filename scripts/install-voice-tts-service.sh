#!/usr/bin/env bash
set -euo pipefail

# Caption instalasi: unit disalin dari repo agar pemulihan server dapat diulang dengan hasil sama.
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
unit_dir="/home/barokah/.config/systemd/user"
unit_name="dashboard-voice-tts.service"

# Caption izin: source worker boleh dibaca web server, sedangkan config rahasia tidak disentuh.
install -d -m 0755 "$repo_dir/app/Audio" "$unit_dir"
chmod 0644 \
  "$repo_dir/app/Audio/TtsAudioGenerator.php" \
  "$repo_dir/app/Audio/VoiceTtsQueue.php" \
  "$repo_dir/tools/process-voice-tts.php"
install -m 0644 "$repo_dir/systemd/$unit_name" "$unit_dir/$unit_name"

# Caption verifikasi: skema harus siap sebelum admin mengantrekan TTS pertama.
/usr/bin/php "$repo_dir/tools/process-voice-tts.php" --ensure
systemctl --user daemon-reload
systemctl --user enable --now "$unit_name"
systemctl --user is-enabled "$unit_name"
systemctl --user is-active "$unit_name"

if ! loginctl show-user barokah -p Linger --value | grep -qx yes; then
  echo "WORKER BELUM AMAN: jalankan 'sudo loginctl enable-linger barokah', lalu ulangi installer." >&2
  exit 1
fi

echo "Worker TTS terpasang dan aktif."
