#!/usr/bin/env python3
"""
Aplikasi Windows BCM Print Agent untuk printer USB kantor.

Caption bisnis: aplikasi ini mengambil snapshot dokumen dari antrean Dashboard
BCM, mencetaknya melalui Windows Print Spooler, lalu mengirim status proses dan
hasil kembali ke dashboard tanpa membuka port pada komputer kantor.
"""

from __future__ import annotations

import argparse
from dataclasses import dataclass
import hashlib
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path
import queue
import socket
import subprocess
import sys
import tempfile
import threading
import time
try:
    import tkinter as tk
    from tkinter import messagebox, ttk
except ImportError:  # Caption portabilitas tes: server Linux boleh menguji core tanpa antarmuka Windows.
    tk = None
    messagebox = None
    ttk = None
from typing import Any, Optional
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen


APP_NAME = "BCM Print Agent"
APP_VERSION = "1.3.2"
DEFAULT_CONFIG = "bcm-print-agent.json"
DEFAULT_TOKEN = ".bcm-print-agent-token"
DEFAULT_API_URL = "https://job.barokahcncmadura.my.id/japi/print-agent.php"
SPOOL_HEALTH_STABLE_SECONDS = 12
_INSTANCE_MUTEX_HANDLE: Optional[int] = None


def acquire_single_instance() -> bool:
    """Caption duplikasi: mutex Windows memastikan hanya satu worker dapat mengambil antrean pada satu komputer."""
    global _INSTANCE_MUTEX_HANDLE
    if os.name != "nt":
        return True
    import ctypes

    handle = ctypes.windll.kernel32.CreateMutexW(None, False, "Local\\BCMPrintAgentWorker")
    if not handle:
        return False
    if ctypes.windll.kernel32.GetLastError() == 183:
        ctypes.windll.kernel32.CloseHandle(handle)
        return False
    _INSTANCE_MUTEX_HANDLE = int(handle)
    return True


@dataclass
class AgentConfig:
    """Caption konfigurasi: seluruh opsi operasional dapat diubah tanpa menyunting source Python."""

    api_url: str = DEFAULT_API_URL
    agent_key: str = "printer-kantor"
    display_name: str = "Printer Kantor"
    token_file: str = DEFAULT_TOKEN
    printer_name: str = ""
    edge_path: str = ""
    sumatra_path: str = ""
    poll_interval_seconds: float = 3.0
    request_timeout_seconds: int = 25
    spool_timeout_seconds: int = 600
    keep_completed_files: bool = False

    @classmethod
    def load(cls, path: Path) -> "AgentConfig":
        """Caption startup: config JSON divalidasi agar salah ketik tampil sebagai error yang mudah ditelusuri."""
        raw = json.loads(path.read_text(encoding="utf-8")) if path.is_file() else {}
        if not isinstance(raw, dict):
            raise ValueError("Isi bcm-print-agent.json harus berupa object JSON.")
        values = {field: raw.get(field, getattr(cls(), field)) for field in cls.__dataclass_fields__}
        config = cls(**values)
        config.api_url = str(config.api_url).rstrip("?").strip()
        config.agent_key = str(config.agent_key).strip()
        config.poll_interval_seconds = max(1.0, float(config.poll_interval_seconds))
        config.request_timeout_seconds = max(5, int(config.request_timeout_seconds))
        config.spool_timeout_seconds = max(30, int(config.spool_timeout_seconds))
        if not config.api_url.lower().startswith("https://"):
            raise ValueError("api_url wajib HTTPS.")
        if not config.agent_key:
            raise ValueError("agent_key belum diisi.")
        return config


def configure_logging(data_dir: Path) -> logging.Logger:
    """Caption troubleshooting: log berotasi membatasi ukuran disk namun menyimpan riwayat error terakhir."""
    data_dir.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger("bcm-print-agent")
    logger.setLevel(logging.INFO)
    if not logger.handlers:
        handler = RotatingFileHandler(data_dir / "bcm-print-agent.log", maxBytes=2_000_000, backupCount=5, encoding="utf-8")
        handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
        logger.addHandler(handler)
    return logger


def powershell_json(script: str, timeout: int = 20) -> Any:
    """Caption Windows: PowerShell mengakses printer dengan script UTF-16 terenkode agar nama printer aman."""
    import base64

    encoded = base64.b64encode(script.encode("utf-16le")).decode("ascii")
    result = subprocess.run(
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-EncodedCommand", encoded],
        capture_output=True,
        text=True,
        timeout=timeout,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError((result.stderr or result.stdout or "PowerShell printer gagal.").strip())
    output = result.stdout.strip().lstrip("\ufeff")
    return json.loads(output) if output else None


def windows_printers() -> tuple[list[str], str]:
    """Caption printer: nama dan default dibaca read-only dari Windows, bukan ditebak dari konfigurasi server."""
    data = powershell_json(
        "$rows = Get-CimInstance Win32_Printer | Select-Object Name,Default; "
        "$rows | ConvertTo-Json -Compress"
    )
    rows = data if isinstance(data, list) else ([data] if isinstance(data, dict) else [])
    names = sorted({str(row.get("Name", "")).strip() for row in rows if str(row.get("Name", "")).strip()})
    default = next((str(row.get("Name", "")).strip() for row in rows if row.get("Default")), "")
    return names, default


def print_jobs(printer_name: str) -> list[dict[str, Any]]:
    """Caption spooler: cmdlet modern dipakai bila ada, dengan fallback CIM untuk Windows edisi lama."""
    printer_literal = printer_name.replace("'", "''")
    data = powershell_json(
        "$rows = @(); "
        "if (Get-Command Get-PrintJob -ErrorAction SilentlyContinue) { "
        f"$rows = @(Get-PrintJob -PrinterName '{printer_literal}' -ErrorAction SilentlyContinue | "
        "Select-Object ID,DocumentName,@{Name='JobStatus';Expression={$_.JobStatus.ToString()}},SubmittedTime,TotalPages,PagesPrinted) "
        "} else { "
        f"$prefix = '{printer_literal},'; "
        "$rows = @(Get-CimInstance Win32_PrintJob -ErrorAction SilentlyContinue | "
        "Where-Object { $_.Name -and $_.Name.StartsWith($prefix, [System.StringComparison]::OrdinalIgnoreCase) } | "
        "Select-Object @{Name='ID';Expression={$_.JobId}},"
        "@{Name='DocumentName';Expression={$_.Document}},"
        "@{Name='JobStatus';Expression={(@($_.JobStatus,$_.Status) -join ' ')}},"
        "StatusMask,TotalPages,PagesPrinted,"
        "@{Name='SubmittedTime';Expression={$_.TimeSubmitted}}) "
        "}; $rows | ConvertTo-Json -Compress"
    )
    return data if isinstance(data, list) else ([data] if isinstance(data, dict) else [])


def printer_state(printer_name: str) -> dict[str, Any]:
    """Caption kondisi printer: Get-Printer, WMI, dan .NET digabung agar paper-out driver Epson ikut terbaca."""
    printer_literal = printer_name.replace("'", "''")
    data = powershell_json(
        f"$printerName = '{printer_literal}'; "
        "$printer = Get-CimInstance Win32_Printer -ErrorAction SilentlyContinue | "
        "Where-Object { $_.Name -eq $printerName } | Select-Object -First 1; "
        "$cmdletStatus = ''; "
        "try { $modernPrinter = Get-Printer -Name $printerName -ErrorAction Stop; "
        "$cmdletStatus = $modernPrinter.PrinterStatus.ToString() } catch {}; "
        "$queueStatus = ''; "
        "try { Add-Type -AssemblyName System.Printing -ErrorAction Stop; "
        "$server = New-Object System.Printing.LocalPrintServer; "
        "$queue = $server.GetPrintQueue($printerName); $queue.Refresh(); "
        "$queueStatus = $queue.QueueStatus.ToString() } catch {}; "
        "[pscustomobject]@{PrinterStatus=$printer.PrinterStatus;"
        "ExtendedPrinterStatus=$printer.ExtendedPrinterStatus;"
        "DetectedErrorState=$printer.DetectedErrorState;"
        "WorkOffline=$printer.WorkOffline;CmdletPrinterStatus=$cmdletStatus;QueueStatus=$queueStatus} | ConvertTo-Json -Compress"
    )
    return data if isinstance(data, dict) else {}


def printer_problem(state: dict[str, Any], jobs: list[dict[str, Any]]) -> str:
    """Caption terjemahan error: kode dan flag Windows diubah menjadi tindakan singkat berbahasa Indonesia."""
    texts = [str(state.get("QueueStatus") or ""), str(state.get("CmdletPrinterStatus") or "")]
    texts.extend(str(job.get("JobStatus") or "") for job in jobs)
    compact = "|".join(texts).lower().replace(" ", "").replace("_", "").replace("noerror", "")
    text_rules = [
        (("paperout", "outofpaper"), "Kertas habis atau salah dimasukkan."),
        (("paperjam", "jammed"), "Kertas macet di printer."),
        (("paperproblem",), "Printer mendeteksi masalah pada kertas."),
        (("dooropen",), "Penutup printer masih terbuka."),
        (("notoner",), "Tinta atau toner printer habis."),
        (("offline", "notavailable"), "Printer offline atau tidak tersedia."),
        (("paused", "stopped"), "Antrean printer sedang dijeda."),
        (("userintervention", "attention", "blocked"), "Printer memerlukan tindakan operator."),
        (("error",), "Windows melaporkan error pada printer."),
    ]
    for needles, message in text_rules:
        if any(needle in compact for needle in needles):
            return message

    def status_code(value: Any) -> int:
        """Caption kode WMI: nilai kosong/teks dari driver lama diperlakukan sebagai tidak diketahui."""
        try:
            return int(value)
        except (TypeError, ValueError):
            return 0

    detected = status_code(state.get("DetectedErrorState"))
    detected_messages = {
        3: "Kertas printer hampir habis.",
        4: "Kertas habis atau salah dimasukkan.",
        5: "Tinta atau toner printer hampir habis.",
        6: "Tinta atau toner printer habis.",
        7: "Penutup printer masih terbuka.",
        8: "Kertas macet di printer.",
        9: "Printer offline atau tidak tersedia.",
        10: "Printer memerlukan pemeriksaan atau servis.",
        11: "Penampung hasil printer penuh.",
    }
    if detected in detected_messages:
        return detected_messages[detected]
    if state.get("WorkOffline") in (True, 1, "true", "True"):
        return "Printer offline atau tidak tersedia."
    printer_status = status_code(state.get("PrinterStatus"))
    extended_status = status_code(state.get("ExtendedPrinterStatus"))
    if printer_status == 7 or extended_status in (7, 11):
        return "Printer offline atau tidak tersedia."
    if printer_status == 6 or extended_status in (6, 8, 9, 18):
        return "Printer berhenti atau memerlukan tindakan operator."
    return ""


def spool_completion_stability(queue_finished: bool, current_problem: str, stable_since: Optional[float], now: float) -> tuple[Optional[float], bool]:
    """Caption gerbang selesai: antrean kosong belum cukup sampai status printer sehat stabil melewati masa verifikasi."""
    if not queue_finished or current_problem:
        return None, False
    if stable_since is None:
        return now, False
    return stable_since, now - stable_since >= SPOOL_HEALTH_STABLE_SECONDS


def executable_candidates(configured: str, candidates: list[str]) -> Optional[Path]:
    """Caption dependency: lokasi khusus didahulukan lalu instalasi standar Windows diperiksa berurutan."""
    paths = [configured] if configured else []
    paths.extend(candidates)
    for value in paths:
        expanded = Path(os.path.expandvars(value))
        if expanded.is_file():
            return expanded
    return None


class DashboardClient:
    """Caption koneksi: semua request agent membawa identitas dan token perangkat yang terpisah dari akun pengguna."""

    def __init__(self, config: AgentConfig, token: str, logger: logging.Logger):
        self.config = config
        self.token = token
        self.logger = logger

    def request(self, action: str, method: str = "GET", payload: Optional[dict[str, Any]] = None, query: str = "") -> Any:
        separator = "&" if "?" in self.config.api_url else "?"
        url = f"{self.config.api_url}{separator}agent=1&action={action}{query}"
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8") if payload is not None else None
        request = Request(url, data=body, method=method, headers={
            "Accept": "application/json",
            "Content-Type": "application/json",
            "X-Print-Agent-Key": self.config.agent_key,
            "X-Print-Agent-Token": self.token,
            "User-Agent": f"{APP_NAME}/{APP_VERSION}",
        })
        try:
            with urlopen(request, timeout=self.config.request_timeout_seconds) as response:
                raw = response.read()
        except HTTPError as error:
            raw = error.read()
            try:
                message = json.loads(raw.decode("utf-8")).get("message") or json.loads(raw.decode("utf-8")).get("error")
            except (ValueError, UnicodeDecodeError):
                message = raw.decode("utf-8", errors="replace")[:500]
            raise RuntimeError(f"HTTP {error.code}: {message or error.reason}") from error
        except URLError as error:
            raise RuntimeError(f"Server tidak terhubung: {error.reason}") from error
        content_type = response.headers.get("Content-Type", "")
        if "application/json" in content_type:
            return json.loads(raw.decode("utf-8"))
        return raw

    def heartbeat(self, printers: list[str], default_printer: str, busy: bool, last_error: str = "", active_job_id: str = "") -> None:
        self.request("heartbeat", "POST", {
            "computer_name": socket.gethostname(),
            "app_version": APP_VERSION,
            "default_printer": default_printer,
            "printers": printers,
            "status": "BUSY" if busy else ("ERROR" if last_error else "IDLE"),
            "last_error": last_error,
            "active_job_id": active_job_id,
        })

    def presence(self, active_job_id: str = "") -> None:
        """Caption absen ringan: request lima-detik tidak mengirim ulang inventaris printer yang relatif besar."""
        self.request("presence", "POST", {"active_job_id": active_job_id})

    def disconnect(self) -> None:
        """Caption tutup normal: server tidak perlu menunggu timeout untuk menampilkan agent offline."""
        self.request("disconnect", "POST", {})

    def claim(self) -> Optional[dict[str, Any]]:
        response = self.request("claim", "POST", {})
        job = response.get("job") if isinstance(response, dict) else None
        return job if isinstance(job, dict) else None

    def document(self, public_id: str) -> tuple[bytes, str]:
        response = self.request("document", query="&id=" + public_id)
        if not isinstance(response, (bytes, bytearray)):
            raise RuntimeError("Server tidak mengirim dokumen HTML.")
        return bytes(response), hashlib.sha256(response).hexdigest()

    def status(self, public_id: str, status: str, message: str = "", agent_job_ref: str = "", printer_error: bool = False) -> None:
        self.request("status", "POST", {
            "id": public_id,
            "status": status,
            "message": message,
            "agent_job_ref": agent_job_ref,
            "printer_error": printer_error,
        })


class PrintWorker:
    """Caption worker: pekerjaan dijalankan berurutan sehingga satu printer tidak menerima job ganda bersamaan."""

    def __init__(self, config: AgentConfig, client: DashboardClient, data_dir: Path, logger: logging.Logger, ui_events: queue.Queue):
        self.config = config
        self.client = client
        self.data_dir = data_dir
        self.logger = logger
        self.ui_events = ui_events
        self.stop_event = threading.Event()
        self.pause_event = threading.Event()
        self.presence_lock = threading.Lock()
        self.busy = False
        self.last_error = ""
        self.printers: list[str] = []
        self.default_printer = ""
        self.pending_path = data_dir / "pending-status.json"
        self.active_job_id = ""

    def emit(self, kind: str, value: Any) -> None:
        """Caption thread UI: worker tidak menyentuh widget Tkinter secara langsung agar aplikasi tidak macet."""
        self.ui_events.put((kind, value))

    def refresh_printers(self) -> None:
        self.printers, self.default_printer = windows_printers()
        self.emit("printers", {"names": self.printers, "default": self.default_printer})

    def run_presence(self) -> None:
        """Caption absen mandiri: status hidup terkirim tiap detik walau render PDF atau spooler sedang sibuk."""
        while not self.stop_event.is_set():
            try:
                with self.presence_lock:
                    if self.stop_event.is_set():
                        break
                    self.client.presence(self.active_job_id)
            except Exception as error:  # noqa: BLE001 - gangguan absen dicatat tetapi tidak menggagalkan pekerjaan cetak.
                self.logger.warning("Absen agent gagal: %s", error)
            self.stop_event.wait(1)

    def save_pending(self, public_id: str, status: str, message: str, agent_job_ref: str) -> None:
        """Caption fail-safe: hasil cetak disimpan lokal bila internet putus agar tidak mengambil job baru secara ambigu."""
        temporary = self.pending_path.with_suffix(".tmp")
        temporary.write_text(json.dumps({
            "id": public_id,
            "status": status,
            "message": message,
            "agent_job_ref": agent_job_ref,
        }, ensure_ascii=False), encoding="utf-8")
        temporary.replace(self.pending_path)

    def flush_pending(self) -> bool:
        """Caption retry callback: status lokal harus tersinkron sebelum agent meminta antrean berikutnya."""
        if not self.pending_path.is_file():
            return True
        pending = json.loads(self.pending_path.read_text(encoding="utf-8"))
        try:
            self.client.status(str(pending["id"]), str(pending["status"]), str(pending.get("message", "")), str(pending.get("agent_job_ref", "")))
        except RuntimeError as error:
            if not str(error).startswith("HTTP 404:"):
                raise
            # Caption recovery orphan: server yang menyatakan ID tidak ada secara definitif tidak boleh membuat agent macet selamanya.
            orphan_path = self.data_dir / "orphan-status.json"
            self.pending_path.replace(orphan_path)
            self.logger.error("Callback orphan diarsipkan ke %s: %s", orphan_path, error)
            self.emit("error", "Status job lama sudah tidak ada di server; agent melanjutkan antrean baru.")
            return True
        self.pending_path.unlink(missing_ok=True)
        return True

    def selected_printer(self, job: dict[str, Any]) -> str:
        """Caption tujuan cetak: pilihan dashboard didahulukan, lalu config lokal, lalu printer default Windows."""
        requested = str(job.get("requested_printer") or "").strip()
        configured = str(self.config.printer_name or "").strip()
        printer = requested or configured or self.default_printer
        if not printer:
            raise RuntimeError("Windows belum memiliki printer default.")
        if self.printers and printer not in self.printers:
            raise RuntimeError(f"Printer '{printer}' tidak ditemukan di Windows.")
        return printer

    def edge_path(self) -> Path:
        """Caption render: Microsoft Edge bawaan Windows mengubah snapshot HTML menjadi PDF tanpa dialog pengguna."""
        edge = executable_candidates(self.config.edge_path, [
            r"%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe",
            r"%ProgramFiles%\Microsoft\Edge\Application\msedge.exe",
        ])
        if not edge:
            raise RuntimeError("Microsoft Edge tidak ditemukan.")
        return edge

    def sumatra_path(self) -> Path:
        """Caption cetak senyap: SumatraPDF dipakai hanya sebagai pengirim PDF ke printer pilihan Windows."""
        sumatra = executable_candidates(self.config.sumatra_path, [
            r"%ProgramFiles%\SumatraPDF\SumatraPDF.exe",
            r"%ProgramFiles(x86)%\SumatraPDF\SumatraPDF.exe",
            r"%LOCALAPPDATA%\SumatraPDF\SumatraPDF.exe",
        ])
        if not sumatra:
            raise RuntimeError("SumatraPDF belum terpasang. Jalankan ulang INSTALL DAN JALANKAN.bat.")
        return sumatra

    def render_pdf(self, html_path: Path, pdf_path: Path) -> None:
        """Caption PDF: file baru dianggap valid hanya jika Edge sukses dan PDF hasilnya benar-benar terbentuk."""
        command = [
            str(self.edge_path()),
            "--headless",
            "--disable-gpu",
            "--no-pdf-header-footer",
            "--print-to-pdf-no-header",
            f"--print-to-pdf={pdf_path}",
            html_path.as_uri(),
        ]
        result = subprocess.run(command, capture_output=True, text=True, timeout=90, check=False,
                                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
        if result.returncode != 0 or not pdf_path.is_file() or pdf_path.stat().st_size < 500:
            detail = (result.stderr or result.stdout or "PDF tidak terbentuk").strip()[-700:]
            raise RuntimeError(f"Edge gagal membuat PDF: {detail}")

    def send_to_printer(self, pdf_path: Path, printer: str, copies: int) -> tuple[str, set[int]]:
        """Caption spool: ID awal dicatat agar monitor hanya mengikuti pekerjaan yang baru dikirim agent ini."""
        before = {int(item.get("ID", -1)) for item in print_jobs(printer)}
        settings = f"{max(1, min(10, copies))}x"
        command = [str(self.sumatra_path()), "-print-to", printer, "-print-settings", settings, "-silent", str(pdf_path)]
        result = subprocess.run(command, capture_output=True, text=True, timeout=90, check=False,
                                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
        if result.returncode != 0:
            detail = (result.stderr or result.stdout or f"exit {result.returncode}").strip()[-700:]
            raise RuntimeError(f"SumatraPDF gagal mengirim ke printer: {detail}")
        return pdf_path.name, before

    def wait_spooler(self, printer: str, before_ids: set[int], expected_name: str) -> str:
        """Caption monitor: selesai hanya setelah antrean kosong dan printer stabil sehat agar paper-out tidak menjadi sukses palsu."""
        observed: set[int] = set()
        observe_deadline = time.monotonic() + 15
        deadline = time.monotonic() + self.config.spool_timeout_seconds
        next_heartbeat = time.monotonic()
        next_health_check = 0.0
        health_problem = ""
        reported_problem = ""
        completion_stable_since: Optional[float] = None
        while time.monotonic() < deadline and not self.stop_event.is_set():
            now = time.monotonic()
            if now >= next_heartbeat:
                self.client.heartbeat(self.printers, self.default_printer, True, active_job_id=self.active_job_id)
                next_heartbeat = now + 20
            jobs = print_jobs(printer)
            current_ids = {int(item.get("ID", -1)) for item in jobs}
            new_jobs = [item for item in jobs if int(item.get("ID", -1)) not in before_ids]
            observed.update(int(item.get("ID", -1)) for item in new_jobs)
            if now >= next_health_check:
                try:
                    health_problem = printer_problem(printer_state(printer), [])
                except Exception as error:  # noqa: BLE001 - kegagalan pembacaan tambahan tidak membatalkan monitor spooler utama.
                    self.logger.warning("Status perangkat %s tidak dapat dibaca: %s", printer, error)
                    health_problem = ""
                next_health_check = now + 2
            current_problem = printer_problem({}, new_jobs) or health_problem
            if current_problem != reported_problem:
                if current_problem:
                    warning = f"{printer}: {current_problem}"
                    self.logger.warning("Peringatan printer %s", warning)
                    self.emit("printer_error", warning)
                    self.client.status(self.active_job_id, "PRINTING", warning, expected_name, printer_error=True)
                    self.client.heartbeat(self.printers, self.default_printer, True, warning, self.active_job_id)
                elif reported_problem:
                    recovered = f"{printer} kembali siap. Proses cetak dilanjutkan."
                    self.logger.info(recovered)
                    self.emit("printer_ready", recovered)
                    self.client.status(self.active_job_id, "PRINTING", recovered, expected_name)
                    self.client.heartbeat(self.printers, self.default_printer, True, "", self.active_job_id)
                reported_problem = current_problem
            queue_finished = (bool(observed) and not (observed & current_ids)) or (not observed and now >= observe_deadline)
            previous_stable_since = completion_stable_since
            completion_stable_since, completion_ready = spool_completion_stability(
                queue_finished, current_problem, completion_stable_since, now
            )
            if completion_stable_since is not None and previous_stable_since is None:
                self.emit("job", "Memastikan status printer tetap siap…")
            if completion_ready:
                return f"Antrean Windows selesai dan printer tetap siap selama {SPOOL_HEALTH_STABLE_SECONDS} detik."
            time.sleep(1)
        if reported_problem:
            raise RuntimeError(f"{printer}: {reported_problem} Belum pulih sampai batas waktu cetak.")
        raise RuntimeError(f"Batas tunggu spooler {self.config.spool_timeout_seconds} detik terlewati untuk {expected_name}.")

    def process_job(self, job: dict[str, Any]) -> None:
        """Caption lifecycle: checksum, render, spool, dan callback wajib selesai berurutan sebelum mengambil job lain."""
        public_id = str(job.get("public_id", ""))
        title = str(job.get("document_title") or public_id)
        self.busy = True
        self.active_job_id = public_id
        self.last_error = ""
        self.emit("job", f"Menyiapkan {title}")
        job_dir = Path(tempfile.mkdtemp(prefix=f"bcm-print-{public_id[:8]}-", dir=self.data_dir))
        html_path = job_dir / "document.html"
        pdf_path = job_dir / "document.pdf"
        agent_ref = ""
        try:
            document, checksum = self.client.document(public_id)
            expected = str(job.get("document_sha256") or "")
            if expected and not hashlib.sha256(document).hexdigest() == expected:
                raise RuntimeError("Checksum dokumen dari server tidak cocok.")
            html_path.write_bytes(document)
            printer = self.selected_printer(job)
            self.client.heartbeat(self.printers, self.default_printer, True, active_job_id=public_id)
            self.emit("job", f"Membuat PDF {title}")
            self.render_pdf(html_path, pdf_path)
            self.client.status(public_id, "PRINTING", f"Mengirim ke {printer}.")
            self.emit("job", f"Mencetak {title} → {printer}")
            agent_ref, before_ids = self.send_to_printer(pdf_path, printer, int(job.get("copies") or 1))
            message = self.wait_spooler(printer, before_ids, agent_ref)
            self.save_pending(public_id, "COMPLETED", f"{message} Printer: {printer}.", agent_ref)
            self.flush_pending()
            self.emit("completed", title)
            self.logger.info("Selesai cetak %s ke %s (%s)", public_id, printer, checksum)
        except Exception as error:  # noqa: BLE001 - setiap kegagalan harus menjadi status merah, bukan menjatuhkan loop.
            self.last_error = str(error)
            self.logger.exception("Gagal memproses %s", public_id)
            try:
                self.save_pending(public_id, "FAILED", self.last_error, agent_ref)
                self.flush_pending()
            except Exception:  # noqa: BLE001 - pending lokal dipertahankan untuk loop berikutnya.
                self.logger.exception("Gagal melaporkan status FAILED")
            self.emit("error", f"{title}: {self.last_error}")
        finally:
            self.busy = False
            self.active_job_id = ""
            # Caption privasi lokal: callback pending cukup menyimpan status; dokumen pelanggan tetap dibuang.
            if not self.config.keep_completed_files:
                for child in (html_path, pdf_path):
                    child.unlink(missing_ok=True)
                try:
                    job_dir.rmdir()
                except OSError:
                    pass

    def run(self) -> None:
        """Caption loop utama: offline tidak menghapus antrean; agent mencoba lagi dengan jeda tetap dan indikator merah."""
        self.emit("status", "Menghubungkan server…")
        next_printer_refresh = 0.0
        next_full_heartbeat = 0.0
        while not self.stop_event.is_set():
            try:
                now = time.monotonic()
                # Caption performa Windows: enumerasi driver dan heartbeat lengkap cukup setiap 30 detik.
                if now >= next_printer_refresh:
                    self.refresh_printers()
                    next_printer_refresh = now + 30
                self.flush_pending()
                if now >= next_full_heartbeat:
                    self.client.heartbeat(self.printers, self.default_printer, self.busy, "", self.active_job_id)
                    next_full_heartbeat = now + 20
                self.last_error = ""
                self.emit("status", "TERHUBUNG")
                if not self.pause_event.is_set():
                    job = self.client.claim()
                    if job:
                        self.process_job(job)
                else:
                    self.emit("status", "DIJEDA")
            except Exception as error:  # noqa: BLE001 - koneksi akan dicoba lagi tanpa mengubah job server.
                self.last_error = str(error)
                self.logger.warning("Loop agent: %s", error)
                self.emit("status", "TERPUTUS")
                self.emit("error", self.last_error)
            self.stop_event.wait(self.config.poll_interval_seconds)
        try:
            # Caption urutan shutdown: kunci memastikan tidak ada absen terlambat yang mengubah status kembali menjadi online.
            with self.presence_lock:
                self.client.disconnect()
        except Exception as error:  # noqa: BLE001 - timeout server tetap menjadi fallback bila notifikasi tutup gagal.
            self.logger.warning("Notifikasi agent ditutup gagal: %s", error)


class AgentWindow:
    """Caption antarmuka: operator melihat status penting dalam jendela kecil yang hemat ruang kerja."""

    def __init__(self, worker: PrintWorker, logger: logging.Logger, minimized: bool = False):
        self.worker = worker
        self.logger = logger
        self.root = tk.Tk()
        self.root.title(f"{APP_NAME} v{APP_VERSION}")
        self.root.geometry("430x235")
        self.root.minsize(390, 210)
        self.status_var = tk.StringVar(value="MEMULAI")
        self.printer_var = tk.StringVar(value="Mendeteksi printer…")
        self.job_var = tk.StringVar(value="Belum ada pekerjaan")
        self.error_var = tk.StringVar(value="-")
        self.events: queue.Queue = worker.ui_events
        self._build()
        self.root.protocol("WM_DELETE_WINDOW", self.close)
        self.root.after(200, self.drain_events)
        if minimized:
            self.root.after(800, self.root.iconify)

    def _build(self) -> None:
        """Caption tata letak: status, printer, proses, dan empat kontrol dipadatkan tanpa kotak dekoratif besar."""
        frame = ttk.Frame(self.root, padding=12)
        frame.pack(fill="both", expand=True)

        header = ttk.Frame(frame)
        header.pack(fill="x")
        ttk.Label(header, text="BCM PRINT AGENT", font=("Segoe UI", 12, "bold")).pack(side="left")
        ttk.Label(header, textvariable=self.status_var, font=("Segoe UI", 10, "bold")).pack(side="right")
        ttk.Label(frame, textvariable=self.printer_var, font=("Segoe UI", 8), wraplength=402).pack(anchor="w", pady=(3, 8))
        ttk.Separator(frame, orient="horizontal").pack(fill="x", pady=(0, 7))
        ttk.Label(frame, text="PROSES CETAK", foreground="#64748b", font=("Segoe UI", 8, "bold")).pack(anchor="w")
        ttk.Label(frame, textvariable=self.job_var, font=("Segoe UI", 10, "bold"), wraplength=402).pack(anchor="w", pady=(2, 0))
        self.message_label = ttk.Label(frame, textvariable=self.error_var, foreground="#64748b", font=("Segoe UI", 8), wraplength=402)
        self.message_label.pack(anchor="w", pady=(3, 7))

        actions = ttk.Frame(frame)
        actions.pack(fill="x", side="bottom")
        self.pause_button = ttk.Button(actions, text="Jeda", width=8, command=self.toggle_pause)
        self.pause_button.pack(side="left")
        ttk.Button(actions, text="Printer", width=8, command=self.manual_refresh).pack(side="left", padx=(6, 0))
        ttk.Button(actions, text="Log", width=8, command=self.open_log).pack(side="left", padx=(6, 0))
        ttk.Button(actions, text="Tutup", width=8, command=self.close).pack(side="right")

    def toggle_pause(self) -> None:
        """Caption kontrol: jeda hanya menghentikan pengambilan baru dan tidak memutus job yang sedang mencetak."""
        if self.worker.pause_event.is_set():
            self.worker.pause_event.clear()
            self.pause_button.configure(text="Jeda")
            self.status_var.set("MENGHUBUNGKAN…")
        else:
            self.worker.pause_event.set()
            self.pause_button.configure(text="Lanjutkan")
            self.status_var.set("DIJEDA")

    def manual_refresh(self) -> None:
        """Caption refresh: deteksi printer dijalankan di thread agar tombol tidak membekukan jendela."""
        threading.Thread(target=self._refresh_background, daemon=True).start()

    def _refresh_background(self) -> None:
        try:
            self.worker.refresh_printers()
        except Exception as error:  # noqa: BLE001
            self.events.put(("error", str(error)))

    def open_log(self) -> None:
        """Caption log: Notepad membuka salinan log tanpa memberi aplikasi hak edit file lain."""
        subprocess.Popen(["notepad.exe", str(self.worker.data_dir / "bcm-print-agent.log")])

    def drain_events(self) -> None:
        """Caption realtime lokal: pesan worker diringkas menjadi status yang mudah dipahami operator."""
        try:
            while True:
                kind, value = self.events.get_nowait()
                if kind == "status":
                    self.status_var.set(str(value))
                elif kind == "printers":
                    names = value.get("names", [])
                    default = value.get("default", "")
                    self.printer_var.set(f"Default: {default or '-'} · Terdeteksi: {len(names)} printer")
                elif kind == "job":
                    self.job_var.set(str(value))
                    self.error_var.set("-")
                    self.message_label.configure(foreground="#64748b")
                elif kind == "printer_error":
                    self.status_var.set("PERIKSA PRINTER")
                    self.error_var.set(str(value))
                    self.message_label.configure(foreground="#b91c1c")
                elif kind == "printer_ready":
                    self.status_var.set("MENCETAK")
                    self.error_var.set(str(value))
                    self.message_label.configure(foreground="#15803d")
                elif kind == "completed":
                    self.status_var.set("TERHUBUNG")
                    self.job_var.set(f"SELESAI · {value}")
                    self.error_var.set("Proses cetak selesai. Silakan ambil di printer.")
                    self.message_label.configure(foreground="#15803d")
                elif kind == "error":
                    self.error_var.set(str(value))
                    self.message_label.configure(foreground="#b91c1c")
        except queue.Empty:
            pass
        self.root.after(250, self.drain_events)

    def close(self) -> None:
        """Caption shutdown: konfirmasi mencegah operator tidak sengaja mematikan layanan printer kantor."""
        if self.worker.busy:
            messagebox.showwarning(APP_NAME, "Cetak sedang berjalan. Tunggu sampai selesai sebelum keluar.")
            return
        if not messagebox.askyesno(APP_NAME, "Tutup BCM Print Agent? Dashboard tidak dapat mencetak saat aplikasi mati."):
            return
        self.worker.stop_event.set()
        self.root.destroy()

    def run(self) -> None:
        self.root.mainloop()


def main() -> int:
    """Caption bootstrap: path lokal dipakai untuk config, token, log, file pending, dan artefak sementara."""
    parser = argparse.ArgumentParser(description=APP_NAME)
    parser.add_argument("--config", default=DEFAULT_CONFIG)
    parser.add_argument("--minimized", action="store_true")
    parser.add_argument("--check", action="store_true", help="Periksa config, token, Edge, SumatraPDF, dan printer lalu keluar.")
    args = parser.parse_args()

    if not args.check and not acquire_single_instance():
        return 0

    base_dir = Path(__file__).resolve().parent
    config_path = Path(args.config)
    if not config_path.is_absolute():
        config_path = base_dir / config_path
    data_root = os.environ.get("LOCALAPPDATA") or os.environ.get("PROGRAMDATA") or str(base_dir)
    data_dir = Path(data_root) / "BCM Print Agent"
    logger = configure_logging(data_dir)
    try:
        config = AgentConfig.load(config_path)
        token_path = Path(config.token_file)
        if not token_path.is_absolute():
            token_path = base_dir / token_path
        token = token_path.read_text(encoding="utf-8").strip()
        if len(token) < 32:
            raise ValueError("Token BCM Print Agent belum terpasang.")
        client = DashboardClient(config, token, logger)
        events: queue.Queue = queue.Queue()
        worker = PrintWorker(config, client, data_dir, logger, events)
        printers, default_printer = windows_printers()
        worker.printers, worker.default_printer = printers, default_printer
        if not printers:
            raise RuntimeError("Windows belum mendeteksi printer. Hubungkan printer USB dan cetak Test Page terlebih dahulu.")
        if config.printer_name and config.printer_name not in printers:
            raise RuntimeError(f"Printer konfigurasi '{config.printer_name}' tidak ditemukan di Windows.")
        if not config.printer_name and not default_printer:
            raise RuntimeError("Windows belum memiliki printer default. Atur printer USB sebagai default lalu jalankan installer lagi.")
        worker.edge_path()
        worker.sumatra_path()
        if args.check:
            client.heartbeat(printers, default_printer, False)
            print(json.dumps({"ok": True, "printers": printers, "default_printer": default_printer}, ensure_ascii=False))
            return 0
        if tk is None:
            raise RuntimeError("Komponen Tkinter belum terpasang pada Python Windows.")
        presence_thread = threading.Thread(target=worker.run_presence, name="BCMPrintPresence", daemon=True)
        presence_thread.start()
        thread = threading.Thread(target=worker.run, name="BCMPrintWorker", daemon=True)
        thread.start()
        AgentWindow(worker, logger, minimized=args.minimized).run()
        thread.join(timeout=5)
        presence_thread.join(timeout=2)
        return 0
    except Exception as error:  # noqa: BLE001 - startup harus memberi pesan yang dapat dilakukan operator.
        logger.exception("Startup gagal")
        if args.check:
            print(json.dumps({"ok": False, "error": str(error)}, ensure_ascii=False))
        elif tk is not None and messagebox is not None:
            root = tk.Tk()
            root.withdraw()
            messagebox.showerror(APP_NAME, f"Aplikasi gagal dimulai:\n\n{error}\n\nPeriksa log di {data_dir}")
            root.destroy()
        else:
            print(f"{APP_NAME} gagal: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
