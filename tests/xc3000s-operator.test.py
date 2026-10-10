#!/usr/bin/env python3
"""Caption kontrak operator: core diuji lintas platform tanpa membuka UI atau mesin."""

from __future__ import annotations

import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time


# Caption kebersihan source: unit test tidak meninggalkan __pycache__ pada paket yang akan disalin operator.
sys.dont_write_bytecode = True


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "scripts" / "windows" / "xc3000s_operator.py"
SPEC = importlib.util.spec_from_file_location("xc3000s_operator", SOURCE)
assert SPEC and SPEC.loader
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)


def check(condition: bool, message: str) -> None:
    """Caption assertion: kegagalan menyebut kontrak bisnis yang rusak."""
    if not condition:
        raise AssertionError(message)


self_test_output = MODULE.run_parser_self_test()
check("FILE_LOADED" in self_test_output, "Self-test parser tidak berjalan.")
check(self_test_output.encode("cp1252") is not None, "Output self-test tidak aman untuk console Windows lama.")
check(MODULE.normalize_dimensions_cm(1200, 2400)[:2] == (120.0, 240.0), "Ukuran mm tidak menjadi cm.")
check(MODULE.normalize_dimensions_cm(120, 240, "cm")[:2] == (120.0, 240.0), "Ukuran cm berubah.")


class UiWrapperFixture:
    """Caption fixture UIA: Desktop.windows menghasilkan wrapper tanpa method exists."""

    handle = 101

    @staticmethod
    def window_text() -> str:
        return "Normal cutting"

    @staticmethod
    def process_id() -> int:
        return 4242

    @staticmethod
    def rectangle():
        class Rectangle:
            """Caption fixture ukuran: jendela utama harus mengalahkan panel canvas yang lebih kecil."""

            @staticmethod
            def width() -> int: return 675

            @staticmethod
            def height() -> int: return 1001

        return Rectangle()


check(MODULE.uia_window_is_available(UiWrapperFixture()), "UIAWrapper valid tanpa exists dianggap putus.")
check(MODULE.uia_window_area(UiWrapperFixture()) == 675675, "Luas jendela XC tidak dapat dipakai memilih aplikasi utama.")
check(MODULE.uia_window_process_id(UiWrapperFixture()) == 4242, "PID panel XC tidak dapat dipakai mencari jendela induk.")
selected_window = MODULE.select_xc_window_candidate([
    (1501, 652 * 445, "panel-canvas"),
    (1001, 675 * 1001, "aplikasi-utama"),
])
check(selected_window and selected_window[2] == "aplikasi-utama", "Panel canvas kecil mengalahkan jendela XC utama.")
small_window = UiWrapperFixture()
small_window.rectangle = lambda: type("SmallRectangle", (), {"width": lambda self: 652, "height": lambda self: 445})()
main_window = UiWrapperFixture()
process_window = MODULE.select_largest_process_window([small_window, main_window])
check(process_window is main_window, "Jendela terbesar dalam proses XC tidak dipilih sebagai induk.")
check(not MODULE.uia_window_is_available(None), "Jendela kosong dianggap terhubung.")
title_pattern = MODULE.re.compile(MODULE.DEFAULT_WINDOW_TITLE_REGEX, MODULE.re.IGNORECASE)
check(MODULE.xc_window_title_score("XC3000S Monitor", title_pattern) < 0, "Folder Explorer monitor salah dianggap aplikasi laser.")
check(MODULE.xc_window_title_score("BCM Monitor XC3000S v2.1.0", title_pattern) < 0, "UI monitor sendiri salah dianggap aplikasi laser.")
check(MODULE.xc_window_title_score("xc3000s-agent.log - Notepad", title_pattern) < 0, "Log monitor di Notepad salah dianggap aplikasi laser.")
check(
    MODULE.xc_window_title_score("kanopi.dxf - 2.4.24720.25133", title_pattern) > 0,
    "Judul asli aplikasi laser tidak diprioritaskan.",
)
check(
    MODULE.source_file_from_window_title("JO-20260913-001 kanopi.dxf - 2.4.24720.25133") == "JO-20260913-001 kanopi.dxf",
    "Nama DXF title bar tidak dapat dipakai mencocokkan JO.",
)
check(MODULE.source_file_from_window_title("Pause in normal cutting") == "", "Status cutting salah dianggap nama file.")
check(MODULE.machine_state_from_window_title("Pause in normal cutting") == "PAUSE", "Title bar Pause tidak memvalidasi status mesin.")
check(MODULE.machine_state_from_window_title("Normal cutting") == "SEDANG CUTTING", "Title bar cutting tidak memvalidasi status mesin.")
health = MODULE.with_health_query("http://server/japi/material-remnants.php?webhook=1")
check("webhook=1" in health and "health=1" in health, "URL health webhook salah.")
heartbeat = MODULE.with_heartbeat_query("http://server/japi/material-remnants.php?webhook=1")
check("webhook=1" in heartbeat and "heartbeat=1" in heartbeat, "URL heartbeat webhook salah.")
capture = MODULE.with_capture_query("http://server/japi/material-remnants.php?webhook=1")
check("webhook=1" in capture and "capture=1" in capture, "URL tangkapan web salah.")
check(MODULE.progress_percent("32,33%") == 32.33, "Persentase progress XC tidak dinormalisasi.")
check(MODULE.completed_object_count(246, 32.33) == 79, "Jumlah objek terproses tidak mengikuti progress XC.")
check(MODULE.duration_seconds("00:08:21 s") == 501, "Waktu Processing XC tidak menjadi detik.")
check(MODULE.duration_seconds("11min25.621s") == 685, "Durasi gaya log XC tidak terbaca.")
check("T11:29:30.726" in MODULE.occurred_at_from_xc_log("(09/13 11:29:30.726)Pause in normal cutting"), "Waktu asli tombol pada log XC hilang.")
shape_progress = MODULE.completed_shape_count(10, 12.71, "SEDANG CUTTING", 0, 9, 1, 0.99)
check(shape_progress[:2] == (0, 1), "Hijau antre dan kuning aktif salah dianggap bentuk selesai.")
shape_fallback = MODULE.completed_shape_count(10, 60, "SEDANG CUTTING", 0, 10, 0, 0.99)
check(shape_fallback[0] == 6 and shape_fallback[2] == "XC_PROGRESS_ESTIMATE", "Progress XC tidak mengambil alih warna canvas yang tidak berubah.")
check(MODULE.completed_shape_count(10, 100, "SELESAI CUTTING")[0:4:3] == (10, False), "FINISH log tidak memastikan semua bentuk selesai.")


class NestingImageFixture:
    """Caption fixture canvas: dua hijau antre, satu kuning aktif, dan satu putih selesai."""

    size = (180, 120)

    def __init__(self, cutting: bool = False):
        self.cutting = cutting

    def convert(self, _mode: str) -> "NestingImageFixture":
        return self

    def getpixel(self, position: tuple[int, int]) -> tuple[int, int, int]:
        x, y = position
        states = ("PENDING", "PENDING", "ACTIVE", "COMPLETED") if self.cutting else ("PENDING",) * 4
        for center, state_name in zip((30, 70, 110, 150), states):
            if abs(x - center) <= 16 and 4 <= y <= 109:
                if state_name == "PENDING": return (20, 220, 40)
                if state_name == "ACTIVE": return (210, 170, 20)
                return (225, 225, 225)
        return (2, 8, 70)


visual_baseline = MODULE.analyze_nesting_shapes(NestingImageFixture())
check(visual_baseline.get("total") == 4, "Total bentuk nesting visual tidak terbaca.")
visual_counter = MODULE.analyze_nesting_shapes(NestingImageFixture(cutting=True), visual_baseline.get("boxes"))
check(visual_counter.get("total") == 4, "Posisi bentuk awal tidak dapat dipakai pada frame berikutnya.")
check(visual_counter.get("completed") == 1, "Bentuk putih selesai tidak terhitung.")
check(visual_counter.get("pending") == 2, "Bentuk hijau antre salah diklasifikasikan.")
check(visual_counter.get("active") == 1, "Bentuk kuning aktif tidak terhitung.")

with tempfile.TemporaryDirectory(prefix="bcm-operator-test-") as temporary:
    base = Path(temporary)
    cli_result_path = base / "state" / "ensure-result.json"
    MODULE.write_cli_result(str(cli_result_path), True, "Agent tersembunyi aktif.")
    cli_result = MODULE.read_json_object(cli_result_path)
    check(cli_result.get("success") is True and cli_result.get("app_version") == MODULE.APP_VERSION, "Hasil pythonw tidak tersimpan atomik.")
    config_path = base / MODULE.DEFAULT_CONFIG_NAME
    config = MODULE.OperatorConfig(machine_name="TEST-XC", source_mode="log_file", job_order_pattern=r"JO-[A-Z0-9-]+")
    config.live_capture_interval_seconds = 1
    config.validate()
    check(config.live_capture_interval_seconds == 3, "Interval counter visual minimum tidak dibatasi.")
    config.save(config_path)
    token_value = "t" * 64
    MODULE.write_webhook_token(config, base, token_value)
    check(MODULE.read_webhook_token(config, base) == token_value, "Token lokal tidak terbaca.")
    config_json = config_path.read_text(encoding="utf-8")
    check(token_value not in config_json, "Nilai token bocor ke config JSON.")

    # Caption migrasi title bar: agent lama tetap menemukan XC saat judul berubah selama cutting.
    legacy_config_path = base / "legacy-title-config.json"
    legacy_config_path.write_text(
        json.dumps({"window_title_regex": MODULE.LEGACY_WINDOW_TITLE_REGEX}),
        encoding="utf-8",
    )
    migrated_config = MODULE.OperatorConfig.load(legacy_config_path)
    check(r"Normal\s+cutting" in migrated_config.window_title_regex, "Judul Normal cutting tidak masuk migrasi config lama.")
    for title in ("job.dxf - 2.4.24720.25133", "job.dxf - 2/4/24720/25133", r"job.dxf - 2\4\24720\25133"):
        check(MODULE.re.search(migrated_config.window_title_regex, title) is not None, f"Pemisah versi title bar tidak dikenali: {title}")

    broad_config_path = base / "broad-title-config.json"
    broad_config_path.write_text(json.dumps({"window_title_regex": MODULE.BROADCATCH_WINDOW_TITLE_REGEX}), encoding="utf-8")
    broad_config = MODULE.OperatorConfig.load(broad_config_path)
    check("XC3000|" not in broad_config.window_title_regex, "Pola lama yang terlalu luas tidak dimigrasikan.")

    legacy_webhook_config_path = base / "legacy-webhook-config.json"
    legacy_webhook_config_path.write_text(json.dumps({"webhook_url": MODULE.LEGACY_WEBHOOK_URL}), encoding="utf-8")
    migrated_webhook_config = MODULE.OperatorConfig.load(legacy_webhook_config_path)
    check(migrated_webhook_config.webhook_url == MODULE.DEFAULT_WEBHOOK_URL, "Endpoint LAN timeout tidak dimigrasikan ke HTTPS.")

    state = MODULE.RuntimeState(current_file=r"C:\Jobs\JO-TEST-99.dxf")
    state.start_session(config.machine_name)
    state.xc_connected = True
    state.sheet_width_cm = 118.5
    state.sheet_height_cm = 236.25
    logger = MODULE.logging.getLogger("bcm-operator-contract")
    logger.handlers.clear()
    logger.addHandler(MODULE.logging.NullHandler())
    monitor = MODULE.XCMonitor(config, state, base / "state.json", lambda _message: None, lambda _payload: None, logger)
    payload = monitor._build_payload(MODULE.DetectedEvent("SELECTION", "118.5x236.25 cm", "Size: 118.5x236.25 cm", "test"))
    check(payload["sheet_width_cm"] == 118.5 and payload["sheet_height_cm"] == 236.25, "Ukuran tidak masuk payload.")
    check(payload["job_order_number"] == "JO-TEST-99", "No. JO tidak terbaca dari nama file.")
    check(payload["machine_state"] == state.machine_state and payload["app_version"] == MODULE.APP_VERSION, "Status/version agent tidak masuk payload.")
    check(payload["xc_connected"] is True, "Status koneksi XC tidak masuk payload.")
    check(len(payload["event_id"]) == 64, "Event idempotensi bukan SHA-256.")
    check("token" not in json.dumps(payload).lower(), "Token bocor ke payload/antrean.")

    parser_state = MODULE.RuntimeState()
    parser = MODULE.XCLogParser(parser_state, "TEST-XC")
    parser.parse_line("Have select 246 object.Size:120.004,970.035", "fixture")
    parser.parse_line("Pierce Number:246, Cutting length:1767.347, Total Length:2515.388", "fixture")
    parser.parse_line("Start->Pressed", "fixture")
    parser.parse_line("Pause->Pressed", "fixture")
    parser.parse_line("Continue->Pressed", "fixture")
    parser_state.processing_percent = 32.33
    parser_state.completed_object_count = MODULE.completed_object_count(parser_state.pierce_total, parser_state.processing_percent)
    check(parser_state.selected_object_count == 246 and parser_state.pierce_total == 246, "Total object/piercing dari panah screenshot tidak tersimpan.")
    check(parser_state.completed_object_count == 79, "Counter objek selesai dari screenshot tidak terhitung.")
    check(parser_state.last_control_action == "CONTINUE" and parser_state.last_control_at, "Tombol terakhir pada log tidak tersimpan.")
    check([item["action"] for item in parser_state.control_history] == ["START", "PAUSE", "CONTINUE"], "Urutan aktivitas tombol tidak tersimpan.")

    # Caption proses terpisah: agent harus tetap hidup tanpa UI sampai menerima stop eksplisit.
    agent_config = MODULE.OperatorConfig(
        machine_name="TEST-AGENT",
        source_mode="log_file",
        log_path=str(base / "AheadLog.txt"),
        webhook_url="http://127.0.0.1:9/japi/material-remnants.php?webhook=1",
        auto_sync=False,
        poll_interval_ms=250,
    )
    (base / "AheadLog.txt").write_text("", encoding="utf-8")
    agent_config.save(config_path)
    environment = dict(os.environ)
    environment["PYTHONDONTWRITEBYTECODE"] = "1"
    process = subprocess.Popen(
        [sys.executable, str(SOURCE), "--agent", "--data-dir", str(base), "--config", str(config_path)],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        text=True,
        env=environment,
    )
    deadline = time.time() + 8
    first_heartbeat = 0.0
    while time.time() < deadline:
        status = MODULE.read_json_object(MODULE.agent_status_path(base))
        if MODULE.agent_is_alive(base):
            first_heartbeat = float(status["heartbeat_epoch"])
            break
        time.sleep(0.2)
    check(first_heartbeat > 0 and process.poll() is None, "Agent background tidak mulai.")
    time.sleep(1.3)
    status = MODULE.read_json_object(MODULE.agent_status_path(base))
    check(float(status.get("heartbeat_epoch") or 0) > first_heartbeat, "Heartbeat berhenti saat tidak ada UI.")
    check((base / "debug" / "xc3000s-agent.log").is_file(), "Log lokal agent tidak dibuat.")

    # Caption preview web: dispatcher menyampaikan frame tanpa membuat antrean gambar tak terbatas.
    class CaptureClientFixture:
        captured: dict[str, object] = {}

        def capture(self, payload: dict[str, object]) -> dict[str, object]:
            self.captured = payload
            return {"machine": {"preview_updated_at": "2026-09-13 10:00:00"}}

    capture_client = CaptureClientFixture()
    capture_notices: list[dict[str, object]] = []
    capture_dispatcher = MODULE.LatestCaptureDispatcher(capture_client, capture_notices.append, logger)
    capture_dispatcher.start()
    capture_dispatcher.submit({"machine_name": "TEST-XC", "preview_base64": "fixture"})
    capture_deadline = time.time() + 3
    while time.time() < capture_deadline and not capture_client.captured:
        time.sleep(0.05)
    capture_dispatcher.stop()
    capture_dispatcher.join(timeout=2)
    check(capture_client.captured.get("machine_name") == "TEST-XC", "Dispatcher preview tidak mengirim frame terbaru.")
    check(any(item.get("status") == "TERKIRIM" for item in capture_notices), "Status preview terkirim tidak tercatat.")

    # Caption aktivitas tanpa UI: event baru wajib tetap tercatat lokal dan masuk antrean webhook.
    with (base / "AheadLog.txt").open("a", encoding="utf-8") as stream:
        stream.write("Identify graphics: C:\\Jobs\\JO-BG-001.dxf\n")
        stream.write("Have select 3 object. Size: 1200,2400 mm\n")
        stream.write("Start->Pressed\n")
        stream.write("Cutting Time: 3min\n")
    event_deadline = time.time() + 8
    while time.time() < event_deadline:
        status = MODULE.read_json_object(MODULE.agent_status_path(base))
        if any(event.get("event") == "FINISH" for event in status.get("recent_events") or []):
            break
        time.sleep(0.2)
    check(any(event.get("event") == "FINISH" for event in status.get("recent_events") or []), "Aktivitas tanpa UI tidak masuk heartbeat.")
    event_history = (base / "debug" / "xc3000s-events.jsonl").read_text(encoding="utf-8")
    check('"event": "FINISH"' in event_history, "Aktivitas tanpa UI tidak tersimpan di histori lokal.")
    check('"status": "ANTRE"' in event_history, "Status antre webhook tidak masuk histori lokal.")
    check(len(list((base / ".state" / "pending-ui").glob("*.json"))) >= 4, "Aktivitas tanpa UI tidak masuk antrean webhook.")

    MODULE.write_agent_command(base, "stop_agent")
    try:
        process.wait(timeout=8)
    except subprocess.TimeoutExpired:
        process.kill()
        raise AssertionError("Agent tidak berhenti setelah perintah eksplisit.")
    check(process.returncode == 0, "Agent background berhenti dengan error.")
    check(not MODULE.agent_is_alive(base), "Status agent masih hidup setelah stop eksplisit.")

    # Caption upgrade: versi lama wajib berhenti dan melepas PID/lock sebelum versi baru mendapat heartbeat.
    old_source = base / "xc3000s_operator_old.py"
    old_source.write_text(
        SOURCE.read_text(encoding="utf-8") + "\n# Fixture fingerprint source lama.\n",
        encoding="utf-8",
    )
    old_process = subprocess.Popen(
        [sys.executable, str(old_source), "--agent", "--data-dir", str(base), "--config", str(config_path)],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        text=True,
        env=environment,
    )
    deadline = time.time() + 8
    old_pid = 0
    while time.time() < deadline:
        status = MODULE.read_json_object(MODULE.agent_status_path(base))
        if (MODULE.agent_is_alive(base)
            and status.get("app_version") == MODULE.APP_VERSION
            and status.get("app_fingerprint") != MODULE.APP_FINGERPRINT):
            old_pid = int(status["agent_pid"])
            break
        time.sleep(0.2)
    check(old_pid > 0, "Fixture agent versi lama tidak mulai.")
    check(MODULE.ensure_agent_running(base, config_path), "Upgrade tidak memulai agent versi baru.")
    old_process.wait(timeout=8)
    status = MODULE.read_json_object(MODULE.agent_status_path(base))
    new_pid = int(status.get("agent_pid") or 0)
    check(old_process.returncode == 0 and not MODULE.process_is_running(old_pid), "Agent lama masih hidup setelah upgrade.")
    check(
        new_pid > 0
        and new_pid != old_pid
        and status.get("app_version") == MODULE.APP_VERSION
        and status.get("app_fingerprint") == MODULE.APP_FINGERPRINT,
        "Agent baru tidak mengambil alih setelah agent lama mati.",
    )
    MODULE.write_agent_command(base, "stop_agent")
    deadline = time.time() + 10
    while time.time() < deadline and MODULE.process_is_running(new_pid):
        time.sleep(0.2)
    check(not MODULE.process_is_running(new_pid), "Agent baru fixture tidak berhenti setelah tes upgrade.")

print("xc3000s-operator: parser, secret, heartbeat, log, antrean, dan upgrade agent fail-closed lulus")
