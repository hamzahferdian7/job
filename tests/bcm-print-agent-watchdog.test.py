#!/usr/bin/env python3
"""Tes watchdog Print Agent tanpa jaringan, Windows, atau printer fisik."""

from __future__ import annotations

import hashlib
import importlib.util
import json
from pathlib import Path
import sys
import tempfile


ROOT = Path(__file__).resolve().parent.parent
SOURCE = ROOT / "scripts" / "windows" / "print-agent" / "bcm_print_agent_watchdog.py"
SPEC = importlib.util.spec_from_file_location("bcm_print_agent_watchdog", SOURCE)
assert SPEC and SPEC.loader
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)


def check(condition: bool, message: str) -> None:
    """Caption assertion: kegagalan menunjuk kontrak watchdog yang tidak aman."""
    if not condition:
        raise AssertionError(message)


class FakeResponse:
    """Caption respons update: header checksum dan isi biner diuji tanpa menghubungi server."""

    def __init__(self, contents: bytes, checksum: str):
        self.contents = contents
        self.headers = {"X-File-SHA256": checksum}

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc, traceback):
        return False

    def read(self) -> bytes:
        return self.contents


with tempfile.TemporaryDirectory() as temporary:
    root = Path(temporary)
    token = "a" * 64
    (root / ".bcm-print-agent-token").write_text(token, encoding="utf-8")
    config_path = root / "bcm-print-agent.json"
    config_path.write_text(json.dumps({
        "api_url": "https://job.example.test/japi/print-agent.php",
        "agent_key": "printer-test",
        "token_file": ".bcm-print-agent-token",
    }), encoding="utf-8")
    api_url, agent_key, loaded_token = MODULE.load_settings(config_path)
    check(api_url.startswith("https://") and agent_key == "printer-test" and loaded_token == token, "Config HTTPS/token harus terbaca.")
    check("bcm-print-agent.json" not in MODULE.UPDATE_FILES and ".bcm-print-agent-token" not in MODULE.UPDATE_FILES, "Remote update tidak boleh menimpa config atau token.")

    contents = b"print('update aman')\n"
    original_urlopen = MODULE.urlopen
    MODULE.urlopen = lambda request, timeout=0: FakeResponse(contents, hashlib.sha256(contents).hexdigest())
    check(MODULE.download_update_file(api_url, agent_key, token, "bcm_print_agent.py") == contents, "Unduhan dengan checksum benar harus diterima.")
    MODULE.urlopen = lambda request, timeout=0: FakeResponse(contents, "0" * 64)
    rejected = False
    try:
        MODULE.download_update_file(api_url, agent_key, token, "bcm_print_agent.py")
    except RuntimeError:
        rejected = True
    check(rejected, "Checksum pembaruan yang salah harus ditolak.")
    MODULE.urlopen = original_urlopen

    original_download = MODULE.download_update_file
    original_stop = MODULE.stop_agent
    original_launch = MODULE.launch_agent
    calls: list[str] = []
    MODULE.download_update_file = lambda api, key, secret, name: f"baru:{name}".encode("utf-8")
    MODULE.stop_agent = lambda target: calls.append("stop")
    MODULE.launch_agent = lambda target, config: calls.append("launch")
    MODULE.update_agent(root, config_path, api_url, agent_key, token)
    check(calls == ["stop", "launch"], "Update harus menghentikan lalu selalu membuka agent.")
    check(all((root / name).read_bytes() == f"baru:{name}".encode("utf-8") for name in MODULE.UPDATE_FILES), "Semua artefak update harus diganti.")
    MODULE.download_update_file = original_download
    MODULE.stop_agent = original_stop
    MODULE.launch_agent = original_launch

print("bcm-print-agent-watchdog: config, checksum, dan update atomik lulus")
