#!/usr/bin/env bash
set -euo pipefail

# Caption: hooksPath membuat aturan repo berlaku untuk semua commit lokal berikutnya.
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_dir"
git config core.hooksPath githooks
chmod +x githooks/pre-commit
php tools/check-backup-contract.php
echo "Git guardrail aktif melalui core.hooksPath=githooks."
