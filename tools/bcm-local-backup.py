#!/usr/bin/python3
"""Cadangan lokal tambahan server BCM. Tidak mengubah status pengiriman Drive."""
import datetime as dt
import os
import re
from contextlib import closing
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile

ROOT = Path('/var/backups/dashboard-bcm')
HOME = Path('/home/barokah')
WA = HOME / '.local/state/whatsapp-barokah-data'
REQUIRED = ('Dashboard_BCM', 'shop', 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp')


def databases(target):
    """Simpan semua basis yang tersedia meskipun satu aplikasi belum terpasang."""
    names = subprocess.check_output(['mysql', '-NBe', 'SHOW DATABASES'], text=True).splitlines()
    available = [name for name in REQUIRED if name in names]
    missing = set(REQUIRED) - set(available)
    if available:
        sql = target / 'job.sql'
        with sql.open('xb') as out:
            subprocess.run(['mysqldump', '--quick', '--single-transaction', '--no-tablespaces',
                            '--routines', '--events', '--triggers', '--hex-blob', '--databases',
                            *available], stdout=out, check=True)
        with sql.open('rb') as f:
            f.seek(-128, 2)
            if b'-- Dump completed on' not in f.read():
                raise RuntimeError('Dump tidak lengkap')
    # SQLite aktif memakai WAL. API backup membaca transaksi yang sudah disahkan.
    for name in ('whatsapp.sqlite', 'login-sessions.sqlite'):
        src = WA / name
        if not src.is_file():
            missing.add(name)
            continue
        with closing(sqlite3.connect(src.as_uri() + '?mode=ro', uri=True)) as origin, closing(sqlite3.connect(target / name)) as copy:
            origin.backup(copy)
            if copy.execute('PRAGMA integrity_check').fetchall() != [('ok',)]:
                raise RuntimeError('SQLite rusak')
        if name == 'whatsapp.sqlite':
            missing.discard('whatsapp')
    (target / 'cakupan.txt').write_text('MySQL ' + ', '.join(available) + '\nBelum tersedia ' + ', '.join(sorted(missing)) + '\n')
    return missing


def files(target, previous):
    """Pakai hard link untuk isi identik. Riwayat tetap utuh saat sumber dihapus."""
    job = Path('/srv/bcm-job')
    for name in ('designs', 'payment', 'audio', 'voice-messages'):
        if not (job / name).is_dir():
            raise FileNotFoundError(name)
    paths = [job, '/srv/bcm-mitra', HOME / 'fiber', HOME / 'cashflow-new', HOME / 'WhatsApp',
             HOME / '.config/bcm-mitra', HOME / '.config/whatsapp-barokah',
             *sorted((HOME / '.config/systemd/user').glob('whatsapp*')),
             WA / 'accounts.json', WA / 'job-stage-wa-events', WA / 'qc-status',
             '/etc/bcm-job-sse.env', '/etc/systemd/system/bcm-job-sse.service',
             *sorted(Path('/etc/php/8.5/fpm/pool.d').glob('*bcm*.conf')),
             *sorted(Path('/etc/nginx').glob('bcm-*.inc')),
             *sorted(Path('/etc/nginx').glob('bcm-*.conf')),
             '/etc/nginx/sites-available/bcm-job.conf', '/etc/nginx/sites-available/bcm-mitra.conf',
             HOME / '.cloudflared/job-bcm.yml', HOME / '.cloudflared/whatsapp-bcm.yml',
             '/etc/cloudflared/bcm-mitra.yml', '/usr/local/sbin/bcm-local-backup',
             *sorted(Path('/etc/systemd/system').glob('dashboard-backup-local*'))]
    # Hanya ambil kredensial tunnel aplikasi yang tercantum, tanpa mengikuti symlink.
    for config in [Path(path) for path in paths if str(path).endswith('.yml')]:
        ref = re.search(r'^credentials-file:\s*(/[^\s]+)$', config.read_text(), re.M)
        if not ref:
            raise RuntimeError('Referensi kredensial tunnel tidak ditemukan')
        key = Path(ref[1])
        if key.parent != config.parent or not re.fullmatch(r'[a-f0-9-]{36}\.json', key.name) or not key.is_file() or key.is_symlink():
            raise RuntimeError('Lokasi kredensial tunnel tidak valid')
        paths.append(key)
    cmd = ['rsync', '-aRc', '--no-devices', '--no-specials', '--exclude=/srv/bcm-job/backups/',
           '--exclude=/home/barokah/WhatsApp/node_modules/', '--exclude=/home/barokah/WhatsApp/.git/',
           '--exclude=/home/barokah/cashflow-new/.git/']
    if previous:
        cmd.append('--link-dest=' + str(previous))
    subprocess.run([*cmd, '--', *paths, str(target) + '/'], check=True)
    return set()


def run(kind):
    """Terbitkan hasil hanya sesudah verifikasi. Batas ruang mencegah disk penuh."""
    os.umask(0o077)
    root = ROOT / kind
    root.mkdir(parents=True, exist_ok=True)
    if shutil.disk_usage(root).free < 40 * 1024**3:
        raise RuntimeError('Sisa disk di bawah 40 GiB')
    last = max(root.glob('20*-*'), default=None)
    stamp = dt.datetime.now().strftime('%Y%m%d-%H%M%S')
    with tempfile.TemporaryDirectory(dir=root) as temp:
        work = Path(temp)
        data = work / 'data'
        data.mkdir()
        missing = databases(data) if kind == 'db' else files(data, last / 'data' if last else None)
        # Find meneruskan nama sebagai argumen terpisah agar spasi dan baris baru aman.
        with (work / 'SHA256SUMS').open('xb') as manifest:
            subprocess.run(['find', 'data', '-type', 'f', '-exec', 'sha256sum', '--', '{}', '+'],
                           cwd=work, stdout=manifest, check=True)
        subprocess.run(['sha256sum', '--quiet', '-c', 'SHA256SUMS'], cwd=work, check=True)
        work.rename(root / stamp)
    print(kind, stamp, 'checksum sesuai', flush=True)
    if missing:
        sys.exit('CAKUPAN BELUM LENGKAP ' + ', '.join(sorted(missing)))


if __name__ == '__main__':
    if sys.argv[1:] not in (['db'], ['files']):
        sys.exit('Pilih db atau files')
    run(sys.argv[1])
