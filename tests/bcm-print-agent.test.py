#!/usr/bin/env python3
"""Tes unit BCM Print Agent tanpa membutuhkan Windows atau printer fisik."""

from __future__ import annotations

import importlib.util
import json
import logging
from pathlib import Path
import queue
import sys
import tempfile


ROOT = Path(__file__).resolve().parent.parent
SOURCE = ROOT / "scripts" / "windows" / "print-agent" / "bcm_print_agent.py"
SPEC = importlib.util.spec_from_file_location("bcm_print_agent", SOURCE)
assert SPEC and SPEC.loader
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)


def check(condition: bool, message: str) -> None:
    """Caption assertion: pesan kegagalan menunjukkan kontrak agent yang rusak."""
    if not condition:
        raise AssertionError(message)


class FakeClient:
    """Caption callback palsu: tes pending status tidak menghubungi Dashboard nyata."""

    def __init__(self) -> None:
        self.calls: list[tuple[str, str, str, str]] = []

    def status(self, public_id: str, status: str, message: str = "", agent_job_ref: str = "") -> None:
        self.calls.append((public_id, status, message, agent_job_ref))


class MissingJobClient:
    """Caption orphan palsu: HTTP 404 definitif harus membebaskan loop tanpa membuang bukti diagnosis."""

    def status(self, public_id: str, status: str, message: str = "", agent_job_ref: str = "") -> None:
        raise RuntimeError("HTTP 404: Antrean cetak tidak ditemukan.")


class PresenceClient:
    """Caption absen palsu: satu iterasi membawa job aktif lalu menghentikan loop tes."""

    def __init__(self) -> None:
        self.worker = None
        self.active_job_ids: list[str] = []

    def presence(self, active_job_id: str = "") -> None:
        self.active_job_ids.append(active_job_id)
        self.worker.stop_event.set()


with tempfile.TemporaryDirectory() as temporary:
    temp = Path(temporary)
    config_path = temp / "config.json"
    config_path.write_text(json.dumps({
        "api_url": "https://job.example.test/japi/print-agent.php",
        "agent_key": "printer-test",
        "poll_interval_seconds": 0,
        "spool_timeout_seconds": 1,
    }), encoding="utf-8")
    config = MODULE.AgentConfig.load(config_path)
    check(config.poll_interval_seconds == 1.0, "Interval polling minimum harus satu detik.")
    check(config.spool_timeout_seconds == 30, "Timeout spooler minimum harus 30 detik.")

    # Caption error printer: flag driver yang umum harus menghasilkan instruksi Dashboard yang konsisten.
    check(MODULE.printer_problem({"QueueStatus": "PaperOut"}, []) == "Kertas habis atau salah dimasukkan.", "Paper-out harus diterjemahkan.")
    check(MODULE.printer_problem({"CmdletPrinterStatus": "PaperOut"}, []) == "Kertas habis atau salah dimasukkan.", "Paper-out Get-Printer harus diterjemahkan.")
    check(MODULE.printer_problem({"DetectedErrorState": 8}, []) == "Kertas macet di printer.", "Kode paper-jam harus diterjemahkan.")
    check(MODULE.printer_problem({}, [{"JobStatus": "Offline, UserIntervention"}]) == "Printer offline atau tidak tersedia.", "Status offline job harus diterjemahkan.")
    check(MODULE.printer_problem({"QueueStatus": "Printing", "DetectedErrorState": 2}, []) == "", "Status normal tidak boleh menjadi error palsu.")
    check(MODULE.SPOOL_HEALTH_STABLE_SECONDS == 12, "Printer harus sehat stabil sebelum status selesai.")
    stable_since, ready = MODULE.spool_completion_stability(True, "", None, 100.0)
    check(stable_since == 100.0 and not ready, "Antrean kosong tidak boleh langsung dinyatakan selesai.")
    stable_since, ready = MODULE.spool_completion_stability(True, "", stable_since, 111.9)
    check(not ready, "Printer belum boleh selesai sebelum sehat stabil 12 detik.")
    stable_since, ready = MODULE.spool_completion_stability(True, "", stable_since, 112.0)
    check(ready, "Printer sehat stabil 12 detik harus dapat menyelesaikan proses.")
    stable_since, ready = MODULE.spool_completion_stability(True, "PaperOut", stable_since, 113.0)
    check(stable_since is None and not ready, "Paper-out harus mereset verifikasi selesai.")

    bad_path = temp / "bad.json"
    bad_path.write_text(json.dumps({"api_url": "http://tidak-aman.test", "agent_key": "x"}), encoding="utf-8")
    rejected = False
    try:
        MODULE.AgentConfig.load(bad_path)
    except ValueError:
        rejected = True
    check(rejected, "Endpoint non-HTTPS harus ditolak.")

    client = FakeClient()
    logger = logging.getLogger("bcm-print-agent-test")
    worker = MODULE.PrintWorker(config, client, temp, logger, queue.Queue())
    worker.printers = ["EPSON Kantor", "Microsoft Print to PDF"]
    worker.default_printer = "EPSON Kantor"
    check(worker.selected_printer({}) == "EPSON Kantor", "Default Windows harus dipakai ketika dashboard tidak memilih printer.")
    check(worker.selected_printer({"requested_printer": "Microsoft Print to PDF"}) == "Microsoft Print to PDF", "Pilihan dashboard harus didahulukan.")

    missing_rejected = False
    try:
        worker.selected_printer({"requested_printer": "Printer Hilang"})
    except RuntimeError:
        missing_rejected = True
    check(missing_rejected, "Printer yang tidak ada harus menghasilkan gagal, bukan sukses palsu.")

    worker.save_pending("a" * 32, "COMPLETED", "Selesai spooler", "document.pdf")
    check(worker.pending_path.is_file(), "Callback harus disimpan saat hasil belum tersinkron.")
    worker.flush_pending()
    check(not worker.pending_path.exists(), "Pending callback harus dihapus sesudah server menerima.")
    check(client.calls == [("a" * 32, "COMPLETED", "Selesai spooler", "document.pdf")], "Isi callback tidak boleh berubah saat retry.")

    orphan_worker = MODULE.PrintWorker(config, MissingJobClient(), temp, logger, queue.Queue())
    orphan_worker.save_pending("b" * 32, "FAILED", "Job lama", "document.pdf")
    orphan_worker.flush_pending()
    check(not orphan_worker.pending_path.exists() and (temp / "orphan-status.json").is_file(), "Callback 404 harus diarsipkan agar agent tidak macet.")

    presence_client = PresenceClient()
    presence_worker = MODULE.PrintWorker(config, presence_client, temp, logger, queue.Queue())
    presence_client.worker = presence_worker
    presence_worker.active_job_id = "c" * 32
    presence_worker.run_presence()
    check(presence_client.active_job_ids == ["c" * 32], "Absen ringan harus berjalan mandiri dan membawa ID job aktif.")

print("bcm-print-agent: config, routing printer, pending callback, dan absen ringan lulus")
