#!/usr/bin/env bash
set -u

# Jalankan pemeriksaan lokal dari checkout Dashboard Job yang dipilih.
if (( $# < 1 )); then
    printf 'Pemakaian: bash %s <root Dashboard Job> [file PHP/JS/shell/JSON ...]\n' "$0" >&2
    exit 2
fi

if ! cd -- "$1"; then
    exit 2
fi
shift

if [[ ! -f AGENTS.md || ! -f index.html || ! -f japi/jobs.php || ! -f tools/check-backup-contract.php ]]; then
    printf 'Direktori yang diberikan bukan root Dashboard Job BCM.\n' >&2
    exit 2
fi

# Laporkan kegagalan tanpa menghilangkan hasil pemeriksaan lainnya.
result=0
npm test || result=1
php tools/check-backup-contract.php || result=1

for file in "$@"; do
    if [[ "$file" != /* ]]; then
        file="./$file"
    fi

    case "$file" in
        *.php) php -l "$file" || result=1 ;;
        *.js|*.cjs|*.mjs) node --check "$file" || result=1 ;;
        *.sh) bash -n "$file" || result=1 ;;
        *.json) python3 -m json.tool "$file" >/dev/null || result=1 ;;
        *)
            printf 'Format lint belum didukung: %s\n' "$file" >&2
            result=1
            ;;
    esac
done

exit "$result"
