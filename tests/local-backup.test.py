"""Uji cadangan SQLite dan penolakan hasil parsial tanpa mengakses data produksi."""
import runpy
import sqlite3
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

run = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'tools/bcm-local-backup.py'))['run']


class LocalBackup(unittest.TestCase):
    def test_partial(self):
        """Transaksi WAL ikut tersalin dan basis yang hilang tetap menghasilkan kegagalan."""
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            db = sqlite3.connect(root / 'whatsapp.sqlite')
            self.addCleanup(db.close)
            db.execute('PRAGMA journal_mode=WAL')
            db.execute('CREATE TABLE pesan (id INTEGER)')
            db.execute('INSERT INTO pesan VALUES (123)')
            db.commit()
            sqlite3.connect(root / 'login-sessions.sqlite').close()
            with patch.dict(run.__globals__, ROOT=root, WA=root), \
                    patch('shutil.disk_usage') as usage, \
                    patch('subprocess.check_output', return_value=''):
                usage.return_value.free = 80 * 1024**3
                with self.assertRaisesRegex(SystemExit, 'Cashflow_BCM'):
                    run('db')
            snapshot, = (root / 'db').iterdir()
            subprocess.run(['sha256sum', '--quiet', '-c', 'SHA256SUMS'], cwd=snapshot, check=True)
            copy = sqlite3.connect(snapshot / 'data/whatsapp.sqlite')
            self.addCleanup(copy.close)
            self.assertEqual(copy.execute('SELECT id FROM pesan').fetchone(), (123,))
            (snapshot / 'data/cakupan.txt').write_text('rusak')
            result = subprocess.run(['sha256sum', '-c', 'SHA256SUMS'], cwd=snapshot, capture_output=True)
            self.assertNotEqual(result.returncode, 0)


if __name__ == '__main__':
    unittest.main()
