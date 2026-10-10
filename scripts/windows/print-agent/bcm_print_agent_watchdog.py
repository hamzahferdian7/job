#!/usr/bin/env python3
"""
Watchdog tersembunyi untuk kontrol BCM Print Agent dari Dashboard.

Caption bisnis: proses kecil ini tetap hidup ketika jendela agent ditutup,
mengambil perintah admin melalui HTTPS keluar, lalu membangunkan atau
memperbarui agent tanpa membuka port pada komputer kantor.
"""

from __future__ import annotations

import argparse
import base64
import ctypes
import hashlib
import json
import logging
from logging.handlers import RotatingFileHandler
from pathlib import Path
import subprocess
import sys
import threading
import time
from typing import Any, Optional
from urllib.error import HTTPError, URLError
from urllib.parse import quote
from urllib.request import Request, urlopen


WATCHDOG_VERSION = "1.0.0"
UPDATE_FILES = ("bcm_print_agent.py", "bcm_print_agent_watchdog.py", "bcm_print_agent.ps1", "README.txt")
_MUTEX_HANDLE: Optional[int] = None


def acquire_single_instance() -> bool:
    """Caption proses tunggal: satu watchdog per akun Windows mencegah perintah admin dijalankan ganda."""
    global _MUTEX_HANDLE
    if sys.platform != "win32":
        return True
    handle = ctypes.windll.kernel32.CreateMutexW(None, False, "Local\\BCMPrintAgentWatchdog")
    if not handle:
        return False
    if ctypes.windll.kernel32.GetLastError() == 183:
        ctypes.windll.kernel32.CloseHandle(handle)
        return False
    _MUTEX_HANDLE = int(handle)
    return True


def configure_logging(data_dir: Path) -> logging.Logger:
    """Caption log watchdog: histori dibatasi agar kontrol jarak jauh tidak memenuhi disk komputer kantor."""
    data_dir.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger("bcm-print-agent-watchdog")
    logger.setLevel(logging.INFO)
    if not logger.handlers:
        handler = RotatingFileHandler(data_dir / "bcm-print-agent-watchdog.log", maxBytes=1_000_000, backupCount=3, encoding="utf-8")
        handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
        logger.addHandler(handler)
    return logger


def load_settings(config_path: Path) -> tuple[str, str, str]:
    """Caption konfigurasi: watchdog memakai endpoint, identitas, dan token yang sama tanpa menyalin secret ke tempat baru."""
    data = json.loads(config_path.read_text(encoding="utf-8"))
    api_url = str(data.get("api_url") or "").rstrip("?").strip()
    agent_key = str(data.get("agent_key") or "").strip()
    token_path = config_path.parent / str(data.get("token_file") or ".bcm-print-agent-token")
    token = token_path.read_text(encoding="utf-8").strip()
    if not api_url.lower().startswith("https://") or not agent_key or len(token) < 32:
        raise RuntimeError("Config/token watchdog tidak valid. Jalankan INSTALL DAN JALANKAN.bat.")
    return api_url, agent_key, token


def api_request(api_url: str, agent_key: str, token: str, action: str, payload: Optional[dict[str, Any]] = None) -> dict[str, Any]:
    """Caption API kontrol: token hanya dikirim lewat header dan respons wajib berbentuk JSON sukses."""
    separator = "&" if "?" in api_url else "?"
    body = json.dumps(payload or {}, ensure_ascii=False).encode("utf-8")
    request = Request(
        f"{api_url}{separator}agent=1&action={action}",
        data=body,
        method="POST",
        headers={
            "Accept": "application/json",
            "Content-Type": "application/json",
            "X-Print-Agent-Key": agent_key,
            "X-Print-Agent-Token": token,
            "User-Agent": f"BCM-Print-Agent-Watchdog/{WATCHDOG_VERSION}",
        },
    )
    try:
        with urlopen(request, timeout=25) as response:
            raw = response.read()
    except HTTPError as error:
        detail = error.read().decode("utf-8", errors="replace")[:500]
        raise RuntimeError(f"HTTP {error.code}: {detail}") from error
    except URLError as error:
        raise RuntimeError(f"Server tidak terhubung: {error.reason}") from error
    data = json.loads(raw.decode("utf-8"))
    if not isinstance(data, dict) or not data.get("success"):
        raise RuntimeError(str(data.get("message") if isinstance(data, dict) else "Respons watchdog tidak valid."))
    return data


def pythonw_executable() -> Path:
    """Caption runtime tersembunyi: executable windowless didahulukan agar wake tidak membuka CMD baru."""
    executable = Path(sys.executable)
    if executable.name.lower() == "python.exe":
        candidate = executable.with_name("pythonw.exe")
        if candidate.is_file():
            return candidate
    if executable.name.lower() == "py.exe":
        candidate = executable.with_name("pyw.exe")
        if candidate.is_file():
            return candidate
    return executable


def launch_agent(root: Path, config_path: Path) -> None:
    """Caption wake: mutex pada aplikasi utama membuat pemanggilan berulang tetap aman dari worker ganda."""
    agent_path = root / "bcm_print_agent.py"
    if not agent_path.is_file():
        raise RuntimeError("File bcm_print_agent.py tidak tersedia.")
    subprocess.Popen(
        [str(pythonw_executable()), str(agent_path), "--config", str(config_path), "--minimized"],
        cwd=str(root),
        close_fds=True,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
    )


def stop_agent(root: Path) -> None:
    """Caption update aman: hanya proses Python yang command line-nya menunjuk source agent lokal dihentikan."""
    target = str(root / "bcm_print_agent.py").replace("'", "''")
    script = (
        f"$target = '{target}'; "
        "Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | "
        "Where-Object { $_.CommandLine -and $_.CommandLine.Contains($target) } | "
        "ForEach-Object { Invoke-CimMethod -InputObject $_ -MethodName Terminate -ErrorAction SilentlyContinue | Out-Null }"
    )
    encoded = base64.b64encode(script.encode("utf-16le")).decode("ascii")
    subprocess.run(
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-EncodedCommand", encoded],
        capture_output=True,
        timeout=30,
        check=False,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
    )


def download_update_file(api_url: str, agent_key: str, token: str, name: str) -> bytes:
    """Caption integritas update: file autentik baru diterima setelah SHA-256 header cocok dengan isi unduhan."""
    separator = "&" if "?" in api_url else "?"
    url = f"{api_url}{separator}agent=1&action=update-file&name={quote(name)}"
    request = Request(url, method="GET", headers={
        "Accept": "application/octet-stream",
        "X-Print-Agent-Key": agent_key,
        "X-Print-Agent-Token": token,
        "User-Agent": f"BCM-Print-Agent-Watchdog/{WATCHDOG_VERSION}",
    })
    try:
        with urlopen(request, timeout=40) as response:
            contents = response.read()
            expected_hash = str(response.headers.get("X-File-SHA256") or "").lower()
    except HTTPError as error:
        detail = error.read().decode("utf-8", errors="replace")[:500]
        raise RuntimeError(f"Unduhan {name} gagal HTTP {error.code}: {detail}") from error
    except URLError as error:
        raise RuntimeError(f"Unduhan {name} gagal: {error.reason}") from error
    actual_hash = hashlib.sha256(contents).hexdigest()
    if not contents or len(expected_hash) != 64 or actual_hash != expected_hash:
        raise RuntimeError(f"Checksum pembaruan {name} tidak cocok.")
    return contents


def update_agent(root: Path, config_path: Path, api_url: str, agent_key: str, token: str) -> None:
    """Caption update atomik: semua file diverifikasi dahulu, agent dihentikan singkat, lalu selalu dibuka kembali."""
    downloads = {name: download_update_file(api_url, agent_key, token, name) for name in UPDATE_FILES}
    temporary_paths: dict[str, Path] = {}
    for name, contents in downloads.items():
        temporary = root / f".{name}.remote-update"
        temporary.write_bytes(contents)
        temporary_paths[name] = temporary
    stop_agent(root)
    try:
        for name, temporary in temporary_paths.items():
            temporary.replace(root / name)
    finally:
        for temporary in temporary_paths.values():
            temporary.unlink(missing_ok=True)
        launch_agent(root, config_path)


def run(config_path: Path, stop_event: threading.Event, logger: logging.Logger) -> None:
    """Caption loop kontrol: kegagalan jaringan dicatat lalu dicoba lagi tanpa mengubah status antrean cetak."""
    root = config_path.parent
    api_url, agent_key, token = load_settings(config_path)
    while not stop_event.is_set():
        try:
            response = api_request(api_url, agent_key, token, "command-poll", {"watchdog_version": WATCHDOG_VERSION})
            control = response.get("control") if isinstance(response.get("control"), dict) else {}
            command = str(control.get("command") or "").upper()
            if command in ("WAKE", "UPDATE"):
                success = True
                message = "Agent berhasil dibangunkan."
                try:
                    if command == "UPDATE":
                        update_agent(root, config_path, api_url, agent_key, token)
                        message = "Agent berhasil diperbarui dan dibuka kembali."
                    else:
                        launch_agent(root, config_path)
                except Exception as error:  # noqa: BLE001 - hasil eksekusi harus tetap dikirim kembali kepada admin.
                    success = False
                    message = str(error)
                    logger.exception("Perintah %s gagal", command)
                api_request(api_url, agent_key, token, "command-ack", {
                    "command": command,
                    "success": success,
                    "message": message,
                })
                logger.info("Perintah %s selesai: %s", command, message)
        except Exception as error:  # noqa: BLE001 - watchdog harus bertahan saat internet/server sementara putus.
            logger.warning("Polling kontrol gagal: %s", error)
        stop_event.wait(10)


def main() -> int:
    """Caption bootstrap: watchdog tidak memiliki jendela dan hanya memakai file lokal hasil installer resmi."""
    parser = argparse.ArgumentParser(description="BCM Print Agent Watchdog")
    parser.add_argument("--config", default="bcm-print-agent.json")
    args = parser.parse_args()
    config_path = Path(args.config).expanduser().resolve()
    logger = configure_logging(config_path.parent)
    if not acquire_single_instance():
        return 0
    stop_event = threading.Event()
    try:
        run(config_path, stop_event, logger)
        return 0
    except KeyboardInterrupt:
        stop_event.set()
        return 0
    except Exception as error:  # noqa: BLE001 - startup gagal harus tertulis di log untuk teknisi.
        logger.exception("Watchdog berhenti: %s", error)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
