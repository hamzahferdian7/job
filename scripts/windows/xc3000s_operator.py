#!/usr/bin/env python3
"""
Aplikasi operator XC3000S untuk Galeri Sisa Bahan Dashboard BCM.

Caption bisnis: aplikasi desktop ini membaca teks jendela XC3000S secara
read-only melalui pywinauto, menampilkan ukuran plat serta tombol yang terdeteksi,
menyimpan debug lokal, dan mengirim event idempoten ke webhook Dashboard BCM.
"""

from __future__ import annotations

import argparse
import base64
from collections import deque
from dataclasses import asdict, dataclass, field
from datetime import datetime, timezone
import hashlib
import io
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path
import queue
import re
import socket
import stat
import subprocess
import sys
import tempfile
import threading
import time
from typing import Any, Callable, Optional
from urllib.error import HTTPError, URLError
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit
from urllib.request import Request, urlopen


APP_NAME = "BCM Monitor XC3000S"
APP_VERSION = "2.2.0"
DEFAULT_CONFIG_NAME = "xc3000s.operator.json"
DEFAULT_TOKEN_NAME = ".xc3000s-webhook-token"
DEFAULT_WEBHOOK_URL = "https://job.barokahcncmadura.my.id/japi/material-remnants.php?webhook=1"
LEGACY_WEBHOOK_URL = "http://192.168.1.254:3003/japi/material-remnants.php?webhook=1"
LEGACY_WINDOW_TITLE_REGEX = r"XC3000|2DCutAhead|2\.4\.24720"
PREVIOUS_DEFAULT_WINDOW_TITLE_REGEX = LEGACY_WINDOW_TITLE_REGEX + r"|Normal\s+cutting"
VERSION_WINDOW_TITLE_REGEX = r"2[./\\_-]4[./\\_-]24720"
BROADCATCH_WINDOW_TITLE_REGEX = r"XC3000|2DCutAhead|" + VERSION_WINDOW_TITLE_REGEX + r"|Normal\s+cutting"
DEFAULT_WINDOW_TITLE_REGEX = r"2DCutAhead|" + VERSION_WINDOW_TITLE_REGEX + r"|Normal\s+cutting|Machine\s+Alarm"
OWN_WINDOW_TITLE_REGEX = re.compile(r"^(?:BCM\s+Monitor\s+XC3000S(?:\s+v[\w.\-]+)?|XC3000S\s+Monitor(?:\s+-\s+File\s+Explorer)?)$", re.IGNORECASE)
NON_XC_WINDOW_TITLE_REGEX = re.compile(
    r"(?:Notepad|File\s+Explorer|Windows\s+Explorer|Command\s+Prompt|PowerShell|cmd\.exe|pythonw?\.exe|"
    r"\.(?:log|txt|py|ps1|vbs|json)(?:\s+-|$))",
    re.IGNORECASE,
)
BUTTON_EVENTS = {"START", "CONTINUE", "PAUSE", "STOP", "CONTROL"}
IMPORTANT_EVENTS = {"FILE_LOADED", "SELECTION", "ESTIMATE", "START", "CONTINUE", "PAUSE", "STOP", "FINISH", "ALARM"}


def calculate_app_fingerprint() -> str:
    """Caption versi otomatis: hash source memastikan setiap perbaikan terdeteksi walau nomor versi lupa dinaikkan."""
    try:
        return hashlib.sha256(Path(__file__).read_bytes()).hexdigest()
    except OSError:
        return hashlib.sha256(APP_VERSION.encode("utf-8")).hexdigest()


APP_FINGERPRINT = calculate_app_fingerprint()


def configure_console_output() -> None:
    """Caption kompatibilitas: karakter diagnosis tidak boleh menjatuhkan proses pada console Windows lama."""
    for stream in (sys.stdout, sys.stderr):
        reconfigure = getattr(stream, "reconfigure", None)
        if not callable(reconfigure):
            continue
        try:
            reconfigure(errors="backslashreplace")
        except (OSError, ValueError):
            pass


def replace_path_with_retry(temporary: Path, target: Path, maximum_wait_seconds: float = 2.0) -> None:
    """Caption file Windows: penggantian atomik diulang saat pembaca sesaat mengunci target."""
    deadline = time.monotonic() + maximum_wait_seconds
    while True:
        try:
            temporary.replace(target)
            return
        except PermissionError:
            if time.monotonic() >= deadline:
                raise
            time.sleep(0.05)


def uia_window_is_available(window: Any) -> bool:
    """Caption koneksi UIA: wrapper Desktop diuji tanpa API exists milik WindowSpecification."""
    if window is None:
        return False
    try:
        handle = int(getattr(window, "handle", 0) or 0)
        if handle <= 0:
            return False
        # Caption wrapper hidup: pembacaan judul ringan sekaligus membuktikan
        # elemen UI Automation belum hilang atau diganti proses XC.
        window.window_text()
        return True
    except Exception:  # noqa: BLE001 - wrapper kedaluwarsa cukup memicu reconnect.
        return False


def xc_window_title_score(title: str, pattern: re.Pattern[str]) -> int:
    """Caption pemilihan XC: jendela laser diprioritaskan dan Explorer/monitor sendiri ditolak."""
    clean = title.strip()
    if (
        not clean
        or OWN_WINDOW_TITLE_REGEX.fullmatch(clean)
        or NON_XC_WINDOW_TITLE_REGEX.search(clean)
        or not pattern.search(clean)
    ):
        return -1
    score = 1
    if re.search(VERSION_WINDOW_TITLE_REGEX, clean, re.IGNORECASE):
        score += 1000
    if re.search(r"Normal\s+cutting", clean, re.IGNORECASE):
        score += 500
    if re.search(r"2DCutAhead", clean, re.IGNORECASE):
        score += 300
    if re.search(r"XC3000", clean, re.IGNORECASE):
        score += 100
    return score


def uia_window_area(window: Any) -> int:
    """Caption pemilihan jendela: area terbesar membedakan aplikasi utama dari panel canvas XC."""
    try:
        rectangle = window.rectangle()
        return max(0, int(rectangle.width())) * max(0, int(rectangle.height()))
    except Exception:  # noqa: BLE001 - area opsional, skor judul tetap tersedia.
        return 0


def select_xc_window_candidate(candidates: list[tuple[int, int, Any]]) -> Optional[tuple[int, int, Any]]:
    """Caption jendela utama: ukuran didahulukan agar panel canvas berjudul status tidak mengalahkan aplikasi XC penuh."""
    if not candidates:
        return None
    return max(candidates, key=lambda item: (item[1], item[0]))


def uia_window_process_id(window: Any) -> int:
    """Caption relasi proses: PID panel dipakai untuk menemukan jendela utama XC yang judulnya dapat berubah."""
    try:
        return max(0, int(window.process_id()))
    except Exception:  # noqa: BLE001 - beberapa wrapper hanya menyediakan PID lewat element_info.
        try:
            return max(0, int(window.element_info.process_id))
        except Exception:  # noqa: BLE001
            return 0


def select_largest_process_window(windows: list[Any]) -> Optional[Any]:
    """Caption jendela proses: wrapper terbesar dipilih tanpa fokus, klik, atau input ke aplikasi laser."""
    candidates = [window for window in windows if uia_window_is_available(window) and uia_window_area(window) > 0]
    return max(candidates, key=uia_window_area) if candidates else None


def source_file_from_window_title(title: str) -> str:
    """Caption relasi JO: nama DXF di title bar diambil sebelum suffix versi aplikasi XC."""
    match = re.search(r"(.+?\.dxf)(?:\s+-\s+2[./\\_-]4[./\\_-]24720(?:[.\w_-]*))?\s*$", str(title or ""), re.IGNORECASE)
    return match.group(1).strip() if match else ""


def machine_state_from_window_title(title: str) -> str:
    """Caption status title bar: Pause/Alarm memvalidasi log ketika kontrol custom belum terbaca."""
    clean = str(title or "").strip()
    if re.search(r"(?i)alarm", clean):
        return "ALARM"
    if re.search(r"(?i)pause\s+in\s+normal\s+cutting", clean):
        return "PAUSE"
    if re.search(r"(?i)normal\s+cutting", clean):
        return "SEDANG CUTTING"
    return ""


def progress_percent(value: Any, minimum: Any = 0, maximum: Any = 100) -> Optional[float]:
    """Caption progres XC: nilai UIA dinormalisasi menjadi 0–100 tanpa mengubah kontrol mesin."""
    try:
        current = float(str(value).strip().replace("%", "").replace(",", "."))
        lower = float(minimum)
        upper = float(maximum)
    except (TypeError, ValueError):
        return None
    if upper <= lower or current < lower or current > upper:
        return None
    return round((current - lower) * 100.0 / (upper - lower), 2)


def completed_object_count(total: int, percent: float, finished: bool = False) -> int:
    """Caption objek vektor: jumlah terproses diturunkan dari counter total dan progres asli XC."""
    safe_total = max(0, int(total or 0))
    if safe_total == 0:
        return 0
    if finished:
        return safe_total
    safe_percent = max(0.0, min(100.0, float(percent or 0)))
    return min(safe_total, int(safe_total * safe_percent / 100.0))


def duration_seconds(value: Any) -> Optional[int]:
    """Caption durasi XC: jam:menit:detik atau teks 11min25s diubah ke detik."""
    clean = str(value or "").strip().lower().replace(" ", "")
    if not clean:
        return None
    clock = re.fullmatch(r"(\d{1,3}):(\d{2}):(\d{2})(?:\.\d+)?s?", clean)
    if clock:
        hours, minutes, seconds = (int(part) for part in clock.groups())
        if minutes < 60 and seconds < 60:
            return hours * 3600 + minutes * 60 + seconds
        return None
    words = re.fullmatch(r"(?:(\d+(?:\.\d+)?)h)?(?:(\d+(?:\.\d+)?)min)?(?:(\d+(?:\.\d+)?)s)?", clean)
    if not words or not any(words.groups()):
        return None
    hours, minutes, seconds = (float(part or 0) for part in words.groups())
    return max(0, int(hours * 3600 + minutes * 60 + seconds))


def occurred_at_from_xc_log(line: str) -> str:
    """Caption waktu tombol: cap `(09/13 11:29:30.726)` dari log XC dipertahankan saat konteks lama dibaca ulang."""
    match = re.search(r"\((\d{2})/(\d{2})\s+(\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)\)", str(line or ""))
    now = datetime.now().astimezone()
    if not match:
        return now.isoformat()
    clock = match.group(3)
    time_format = "%H:%M:%S.%f" if "." in clock else "%H:%M:%S"
    try:
        parsed_time = datetime.strptime(clock, time_format).time()
        occurred = datetime(
            now.year,
            int(match.group(1)),
            int(match.group(2)),
            parsed_time.hour,
            parsed_time.minute,
            parsed_time.second,
            parsed_time.microsecond,
            tzinfo=now.tzinfo,
        )
        if occurred.timestamp() > now.timestamp() + 7 * 86400:
            occurred = occurred.replace(year=occurred.year - 1)
        return occurred.isoformat()
    except (TypeError, ValueError, OverflowError):
        return now.isoformat()


def completed_shape_count(
    total: int,
    percent: float,
    machine_state: str,
    visual_completed: int = 0,
    visual_pending: int = 0,
    visual_active: int = 0,
    confidence: float = 0.0,
) -> tuple[int, int, str, bool]:
    """Caption bentuk jadi: progres/log adalah sumber utama; warna canvas hanya pemeriksaan pendamping."""
    safe_total = max(0, int(total or 0))
    if safe_total == 0:
        return 0, 0, "", True
    safe_percent = max(0.0, min(100.0, float(percent or 0)))
    state = str(machine_state or "").upper()
    if safe_percent >= 99.5 or "SELESAI" in state or state == "FINISH":
        return safe_total, 0, "FINISH_LOG", False
    if safe_percent <= 0:
        active = 1 if visual_active and ("CUTTING" in state or state in {"RUNNING", "PAUSE"}) else 0
        return 0, active, "XC_PROGRESS", True

    progress_count = min(safe_total, int(safe_total * safe_percent / 100.0))
    classified = max(0, int(visual_completed)) + max(0, int(visual_pending)) + max(0, int(visual_active))
    tolerance = max(1, int(round(safe_total * 0.20)))
    if confidence >= 0.70 and classified == safe_total and abs(int(visual_completed) - progress_count) <= tolerance:
        completed = min(safe_total, max(0, int(visual_completed)))
        active = min(1, max(0, int(visual_active)), safe_total - completed)
        return completed, active, "XC_PROGRESS+CANVAS", True
    active = 1 if safe_percent < 100 and ("CUTTING" in state or state in {"RUNNING", "PAUSE"}) else 0
    return progress_count, min(active, safe_total - progress_count), "XC_PROGRESS_ESTIMATE", True


def _visual_pixel_kind(pixel: Any) -> str:
    """Caption warna canvas: hijau biasanya antre, kuning aktif, dan putih dapat menandai lintasan lewat."""
    red, green, blue = [int(part) for part in tuple(pixel)[:3]]
    if min(red, green, blue) > 135 and max(red, green, blue) - min(red, green, blue) < 65:
        return "WHITE"
    if red > 90 and green > 70 and blue < 100 and red > green * 0.65:
        return "YELLOW"
    if green > 75 and green > red * 1.35 and green > blue * 1.03:
        return "GREEN"
    return ""


def analyze_nesting_shapes(image: Any, previous_boxes: Optional[list[Any]] = None) -> dict[str, Any]:
    """Caption penghitung bentuk: geometri dicari dari celah; warna tidak pernah menjadi bukti tunggal selesai."""
    converted = image.convert("RGB")
    width, height = converted.size
    if width < 120 or height < 100:
        return {}
    try:
        pixel_map = converted.load()
    except (AttributeError, TypeError):
        pixel_map = None

    def pixel_at(x: int, y: int) -> Any:
        """Caption performa: Pillow memakai akses piksel langsung; fixture tetap memakai getpixel."""
        return pixel_map[x, y] if pixel_map is not None else converted.getpixel((x, y))

    grid: list[bytearray] = []
    dark_rows: list[int] = []
    code = {"": 0, "WHITE": 1, "GREEN": 2, "YELLOW": 3}
    for y in range(height):
        row = bytearray()
        dark_count = 0
        for x in range(width):
            pixel = pixel_at(x, y)
            red, green, blue = [int(part) for part in tuple(pixel)[:3]]
            if red < 60 and green < 85 and blue < 145:
                dark_count += 1
            kind = _visual_pixel_kind(pixel)
            value = code[kind]
            row.append(value)
        grid.append(row)
        dark_rows.append(dark_count)

    def longest_run(flags: list[bool], bridge_gap: int = 0) -> tuple[int, int]:
        """Caption area canvas: toolbar dan panel log dibuang lewat bidang gelap terpanjang."""
        flags = list(flags)
        if bridge_gap > 0:
            index = 0
            while index < len(flags):
                if flags[index]:
                    index += 1
                    continue
                start = index
                while index < len(flags) and not flags[index]:
                    index += 1
                if start > 0 and index < len(flags) and index - start <= bridge_gap:
                    flags[start:index] = [True] * (index - start)
        best = (0, -1)
        start: Optional[int] = None
        for index, enabled in enumerate(flags + [False]):
            if enabled and start is None:
                start = index
            elif not enabled and start is not None:
                if index - start > best[1] - best[0] + 1:
                    best = (start, index - 1)
                start = None
        return best

    canvas_top, canvas_bottom = longest_run(
        [count >= width * 0.50 for count in dark_rows],
        max(12, int(height * 0.12)),
    )
    if canvas_bottom - canvas_top + 1 < max(80, int(height * 0.20)):
        canvas_top, canvas_bottom = 0, height - 1
    canvas_height = canvas_bottom - canvas_top + 1
    dark_columns: list[int] = []
    for x in range(width):
        count = 0
        for y in range(canvas_top, canvas_bottom + 1):
            red, green, blue = [int(part) for part in tuple(pixel_at(x, y))[:3]]
            if red < 60 and green < 85 and blue < 145:
                count += 1
        dark_columns.append(count)
    canvas_left, canvas_right = longest_run([count >= canvas_height * 0.45 for count in dark_columns])
    if canvas_right - canvas_left + 1 < max(100, int(width * 0.35)):
        canvas_left, canvas_right = 0, width - 1

    colored_x: list[int] = []
    colored_y: list[int] = []
    for y in range(canvas_top, canvas_bottom + 1):
        for x in range(canvas_left, canvas_right + 1):
            if grid[y][x] in {2, 3}:
                colored_x.append(x)
                colored_y.append(y)
    if not colored_x:
        return {}
    # Caption validasi zoom: bila geometri menyentuh batas viewport, seluruh
    # nesting belum terlihat sehingga jumlah bentuk tidak boleh ditebak.
    edge_margin = max(3, int(min(width, height) * 0.01))
    if (
        min(colored_x) <= edge_margin
        or max(colored_x) >= width - 1 - edge_margin
        or min(colored_y) <= edge_margin
        or max(colored_y) >= height - 1 - edge_margin
    ):
        return {}
    root = (min(colored_x), max(colored_x), min(colored_y), max(colored_y))

    def foreground_count(box: tuple[int, int, int, int]) -> int:
        left, right, top, bottom = box
        return sum(grid[y][x] > 0 for y in range(top, bottom + 1) for x in range(left, right + 1))

    def low_runs(values: list[int], threshold: int) -> list[tuple[int, int]]:
        raw: list[list[int]] = []
        for index, value in enumerate(values):
            if value <= threshold:
                if not raw or index - raw[-1][-1] > 1:
                    raw.append([index])
                else:
                    raw[-1].append(index)
        merged: list[list[int]] = []
        for group in raw:
            if merged and group[0] - merged[-1][-1] <= 5:
                merged[-1] = list(range(merged[-1][0], group[-1] + 1))
            else:
                merged.append(group)
        return [(group[0], group[-1]) for group in merged if len(group) >= 2]

    def split_children(box: tuple[int, int, int, int], axis: str) -> list[tuple[int, int, int, int]]:
        left, right, top, bottom = box
        if axis == "x":
            values = [sum(grid[y][x] > 0 for y in range(top, bottom + 1)) for x in range(left, right + 1)]
            perpendicular = bottom - top + 1
        else:
            values = [sum(grid[y][x] > 0 for x in range(left, right + 1)) for y in range(top, bottom + 1)]
            perpendicular = right - left + 1
        gaps = low_runs(values, max(1, int(perpendicular * 0.02)))
        spans: list[tuple[int, int]] = []
        start = 0
        for gap_start, gap_end in gaps:
            spans.append((start, gap_start - 1))
            start = gap_end + 1
        spans.append((start, len(values) - 1))
        children: list[tuple[int, int, int, int]] = []
        for span_start, span_end in spans:
            child = (left + span_start, left + span_end, top, bottom) if axis == "x" else (left, right, top + span_start, top + span_end)
            child_width = child[1] - child[0] + 1
            child_height = child[3] - child[2] + 1
            if child_width < 18 or child_height < 18:
                continue
            if foreground_count(child) < max(40, int(child_width * child_height * 0.008)):
                continue
            children.append(child)
        return children if len(children) >= 2 else []

    def segment(box: tuple[int, int, int, int], depth: int = 0) -> list[tuple[int, int, int, int]]:
        if depth >= 4:
            return [box]
        box_width = box[1] - box[0] + 1
        box_height = box[3] - box[2] + 1
        # Caption bentuk memanjang: setelah terpisah sebagai satu panel, motif
        # internal tidak boleh dipecah lagi menjadi beberapa produk palsu.
        if depth > 0 and max(box_width / box_height, box_height / box_width) >= 3.0:
            return [box]
        vertical = split_children(box, "x")
        horizontal = split_children(box, "y")
        choices = [children for children in (vertical, horizontal) if children]
        if not choices:
            return [box]
        chosen = max(choices, key=len)
        leaves: list[tuple[int, int, int, int]] = []
        for child in chosen:
            leaves.extend(segment(child, depth + 1))
        return leaves

    regions: list[tuple[int, int, int, int]] = []
    for saved in previous_boxes or []:
        if not isinstance(saved, (list, tuple)) or len(saved) != 4:
            continue
        try:
            left = max(0, min(width - 1, int(float(saved[0]) * width)))
            right = max(left, min(width - 1, int(float(saved[1]) * width)))
            top = max(0, min(height - 1, int(float(saved[2]) * height)))
            bottom = max(top, min(height - 1, int(float(saved[3]) * height)))
        except (TypeError, ValueError):
            continue
        regions.append((left, right, top, bottom))
    using_saved_regions = len(regions) >= 2
    if not using_saved_regions:
        regions = segment(root)
    shapes: list[dict[str, Any]] = []
    for left, right, top, bottom in regions:
        counts = [0, 0, 0, 0]
        for y in range(top, bottom + 1):
            for x in range(left, right + 1):
                counts[grid[y][x]] += 1
        white, green, yellow = counts[1], counts[2], counts[3]
        colored = white + green + yellow
        area = (right - left + 1) * (bottom - top + 1)
        if colored < max(60, int(area * 0.012)):
            state = "EMPTY"
        elif yellow >= max(25, int(colored * 0.04)):
            state = "ACTIVE"
        elif green > white * 1.25 and green >= max(40, int(area * 0.008)):
            state = "PENDING"
        elif white >= max(40, int(area * 0.008)):
            state = "COMPLETED"
        else:
            state = "UNKNOWN"
        shapes.append({"box": (left, right, top, bottom), "state": state})
    shapes = [shape for shape in shapes if shape["state"] != "EMPTY"]
    classified = [shape for shape in shapes if shape["state"] in {"PENDING", "ACTIVE", "COMPLETED"}]
    if len(classified) < 2:
        return {}
    confidence = round(min(0.99, (0.82 if using_saved_regions else 0.75) + 0.17 * len(classified) / len(shapes)), 2)
    return {
        "total": len(shapes),
        "completed": sum(shape["state"] == "COMPLETED" for shape in shapes),
        "active": sum(shape["state"] == "ACTIVE" for shape in shapes),
        "pending": sum(shape["state"] == "PENDING" for shape in shapes),
        "confidence": confidence,
        "centers": [round(((shape["box"][0] + shape["box"][1]) / 2.0) / width, 6) for shape in shapes],
        "boxes": [
            [
                round(shape["box"][0] / width, 6),
                round(shape["box"][1] / width, 6),
                round(shape["box"][2] / height, 6),
                round(shape["box"][3] / height, 6),
            ]
            for shape in shapes
        ],
    }


@dataclass
class OperatorConfig:
    """Caption konfigurasi: pengaturan mesin tersimpan tanpa nilai token webhook."""

    webhook_url: str = DEFAULT_WEBHOOK_URL
    webhook_token_env: str = "BCM_GALERI_WEBHOOK_TOKEN"
    webhook_token_file: str = DEFAULT_TOKEN_NAME
    machine_name: str = field(default_factory=lambda: os.environ.get("COMPUTERNAME") or socket.gethostname() or "FIBER-XC3000S")
    window_title_regex: str = DEFAULT_WINDOW_TITLE_REGEX
    source_mode: str = "pywinauto"
    log_path: str = r"C:\RaytoolSoftware\2DCutAhead2.0\Logs\AheadLog.txt"
    poll_interval_ms: int = 800
    reconnect_delay_ms: int = 3000
    start_at_end: bool = True
    auto_start: bool = True
    auto_sync: bool = True
    capture_on_events: list[str] = field(default_factory=lambda: ["FILE_LOADED", "ESTIMATE", "FINISH"])
    live_capture_interval_seconds: int = 5
    job_order_pattern: str = r"(?i)(?:JO|JOB)[-_ ]?[A-Z0-9-]+"
    sheet_width_cm: float = 120.0
    sheet_height_cm: float = 240.0
    customer_name: str = ""
    job_order_number: str = ""
    material_owner: str = ""
    material_type: str = ""
    thickness_mm: float = 0.0

    @classmethod
    def load(cls, path: Path) -> "OperatorConfig":
        """Caption migrasi: field baru mendapat default sehingga update file Python tidak merusak config lama."""
        if not path.is_file():
            return cls()
        data = json.loads(path.read_text(encoding="utf-8-sig"))
        if not isinstance(data, dict):
            raise ValueError("Config operator harus berbentuk object JSON.")
        # Caption migrasi judul: konfigurasi bawaan lama ikut mengenali judul
        # "Normal cutting" tanpa menimpa pola custom milik operator.
        if data.get("window_title_regex") in {
            LEGACY_WINDOW_TITLE_REGEX,
            PREVIOUS_DEFAULT_WINDOW_TITLE_REGEX,
            BROADCATCH_WINDOW_TITLE_REGEX,
        }:
            data["window_title_regex"] = DEFAULT_WINDOW_TITLE_REGEX
        # Caption migrasi jaringan: alamat LAN lama dipindah ke HTTPS karena
        # log mesin membuktikan port 3003 timeout walau endpoint server sehat.
        if str(data.get("webhook_url") or "").strip() == LEGACY_WEBHOOK_URL:
            data["webhook_url"] = DEFAULT_WEBHOOK_URL
        if data.get("live_capture_interval_seconds") == 10:
            data["live_capture_interval_seconds"] = 5
        allowed = cls.__dataclass_fields__.keys()
        return cls(**{key: value for key, value in data.items() if key in allowed})

    def validate(self) -> None:
        """Caption fail-closed: monitor tidak dimulai bila tujuan atau mode sumber tidak sah."""
        parsed = urlsplit(self.webhook_url.strip())
        if parsed.scheme not in {"http", "https"} or not parsed.netloc:
            raise ValueError("URL webhook harus HTTP/HTTPS yang lengkap.")
        if self.source_mode not in {"pywinauto", "log_file", "hybrid"}:
            raise ValueError("Mode sumber harus pywinauto, log_file, atau hybrid.")
        if not self.window_title_regex.strip() and self.source_mode != "log_file":
            raise ValueError("Pola judul jendela wajib diisi untuk pywinauto.")
        re.compile(self.window_title_regex)
        re.compile(self.job_order_pattern)
        self.poll_interval_ms = max(250, min(10000, int(self.poll_interval_ms)))
        self.reconnect_delay_ms = max(500, min(30000, int(self.reconnect_delay_ms)))
        self.live_capture_interval_seconds = max(3, min(300, int(self.live_capture_interval_seconds)))
        self.sheet_width_cm = max(1.0, min(1000.0, float(self.sheet_width_cm)))
        self.sheet_height_cm = max(1.0, min(2000.0, float(self.sheet_height_cm)))
        self.thickness_mm = max(0.0, min(100.0, float(self.thickness_mm or 0)))

    def save(self, path: Path) -> None:
        """Caption atomik: config baru menggantikan file lama hanya setelah JSON lengkap tertulis."""
        self.validate()
        path.parent.mkdir(parents=True, exist_ok=True)
        temporary = path.with_suffix(path.suffix + ".tmp")
        temporary.write_text(json.dumps(asdict(self), ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        replace_path_with_retry(temporary, path)

    def token_path(self, base_directory: Path) -> Path:
        """Caption lokasi secret: path relatif selalu mengikuti folder aplikasi operator, bukan Fiber server."""
        configured = Path(self.webhook_token_file)
        return configured if configured.is_absolute() else base_directory / configured


@dataclass
class RuntimeState:
    """Caption state: satu sesi menghubungkan seluruh event dari plat yang sama."""

    current_file: str = ""
    cut_session_id: str = ""
    cutting_active: bool = False
    has_estimate: bool = False
    last_event_type: str = ""
    machine_state: str = "MENUNGGU"
    sheet_width_cm: float = 120.0
    sheet_height_cm: float = 240.0
    sequence: int = 0
    profile_text: str = ""
    selected_object_count: int = 0
    pierce_total: int = 0
    processing_percent: float = 0.0
    processing_source: str = ""
    processing_elapsed_seconds: int = 0
    completed_object_count: int = 0
    visual_part_total: int = 0
    visual_part_completed: int = 0
    visual_part_active: int = 0
    visual_part_pending: int = 0
    visual_counter_confidence: float = 0.0
    visual_part_centers: list[float] = field(default_factory=list)
    visual_part_boxes: list[list[float]] = field(default_factory=list)
    visual_color_completed: int = 0
    visual_color_pending: int = 0
    visual_color_active: int = 0
    shape_count_method: str = ""
    shape_count_estimated: bool = True
    last_control_action: str = ""
    last_control_at: str = ""
    control_history: list[dict[str, str]] = field(default_factory=list)
    xc_connected: bool = False
    connected_window_title: str = ""
    connected_window_width_px: int = 0
    connected_window_height_px: int = 0
    connected_window_process_id: int = 0
    connected_window_candidates: int = 0
    connected_window_strategy: str = ""

    @classmethod
    def load(cls, path: Path, config: OperatorConfig) -> "RuntimeState":
        """Caption pemulihan: state rusak diabaikan tanpa menghapus antrean webhook."""
        state = cls(sheet_width_cm=config.sheet_width_cm, sheet_height_cm=config.sheet_height_cm)
        if not path.is_file():
            return state
        try:
            raw = json.loads(path.read_text(encoding="utf-8-sig"))
            allowed = cls.__dataclass_fields__.keys()
            return cls(**{key: value for key, value in raw.items() if key in allowed})
        except (OSError, ValueError, TypeError):
            return state

    def save(self, path: Path) -> None:
        """Caption atomik: penghentian mendadak tidak boleh menghasilkan state setengah JSON."""
        path.parent.mkdir(parents=True, exist_ok=True)
        temporary = path.with_suffix(path.suffix + ".tmp")
        temporary.write_text(json.dumps(asdict(self), ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        replace_path_with_retry(temporary, path)

    def remember_control(self, action: str, occurred_at: str) -> None:
        """Caption histori tombol: urutan unik terakhir dipertahankan untuk audit ringkas di Dashboard."""
        clean_action = str(action or "").strip().upper()
        if clean_action not in {"START", "CONTINUE", "PAUSE", "STOP"}:
            return
        item = {"action": clean_action, "at": str(occurred_at or "")[:40]}
        if self.control_history and self.control_history[-1].get("action") == clean_action:
            self.control_history[-1] = item
        else:
            self.control_history.append(item)
            self.control_history = self.control_history[-12:]
        self.last_control_action = clean_action
        self.last_control_at = item["at"]

    def start_session(self, machine_name: str) -> None:
        """Caption identitas: sesi baru mencegah plat berikutnya menimpa kartu sebelumnya."""
        seed = f"{machine_name}|{self.current_file}|{datetime.now(timezone.utc).isoformat()}|{os.urandom(16).hex()}"
        self.cut_session_id = "xc:" + hashlib.sha256(seed.encode("utf-8")).hexdigest()[:56]
        self.cutting_active = False
        self.has_estimate = False
        self.selected_object_count = 0
        self.pierce_total = 0
        self.processing_percent = 0.0
        self.processing_source = ""
        self.processing_elapsed_seconds = 0
        self.completed_object_count = 0
        self.visual_part_total = 0
        self.visual_part_completed = 0
        self.visual_part_active = 0
        self.visual_part_pending = 0
        self.visual_counter_confidence = 0.0
        self.visual_part_centers = []
        self.visual_part_boxes = []
        self.visual_color_completed = 0
        self.visual_color_pending = 0
        self.visual_color_active = 0
        self.shape_count_method = ""
        self.shape_count_estimated = True
        self.last_control_action = ""
        self.last_control_at = ""
        self.control_history = []


def current_job_order(config: OperatorConfig, state: RuntimeState) -> str:
    """Caption relasi job: heartbeat memakai No. JO manual atau hasil ekstraksi nama file aktif."""
    configured = str(config.job_order_number or "").strip()
    if configured:
        return configured
    if state.current_file:
        match = re.search(config.job_order_pattern, state.current_file)
        if match:
            return match.group(0)
    return ""


@dataclass
class DetectedEvent:
    """Caption event: data mentah disimpan agar operator dan server dapat menelusuri salah deteksi."""

    event: str
    value: str
    raw_log: str
    source: str
    occurred_at: str = field(default_factory=lambda: datetime.now(timezone.utc).isoformat())
    event_id: str = ""
    preview_base64: str = ""
    preview_name: str = ""


def _number(value: str) -> float:
    """Caption angka: koma desimal diterima tanpa mengubah separator pasangan ukuran."""
    return float(value.strip().replace(",", "."))


def normalize_dimensions_cm(first: float, second: float, explicit_unit: str = "") -> tuple[float, float, str]:
    """Caption ukuran: log XC umumnya mm; UI selalu menampilkan lebar × panjang dalam cm."""
    unit = explicit_unit.lower().strip()
    divisor = 10.0 if unit == "mm" or (not unit and max(first, second) > 500) else 1.0
    values = sorted((round(first / divisor, 2), round(second / divisor, 2)))
    return values[0], values[1], "mm" if divisor == 10.0 else "cm"


class XCLogParser:
    """Caption parser: pola menggabungkan rev6 WinPy, AheadLog, dan ukuran plat umum XC3000S."""

    FILE_LOAD = re.compile(r"Identify\s+graphics\s*[:\s]*(.*)", re.IGNORECASE)
    SELECTION = re.compile(r"Have\s+select\s+(\d+)\s+object.*?Size[:\s]*([0-9]+(?:[.,][0-9]+)?)\s*[,，xX*]\s*([0-9]+(?:[.,][0-9]+)?)\s*(mm|cm)?", re.IGNORECASE)
    PLATE_SIZE = re.compile(r"(?:plate|sheet|board|workpiece)(?:\s+(?:size|dimension))?[^0-9]{0,20}([0-9]+(?:[.,][0-9]+)?)\s*[xX*，,]\s*([0-9]+(?:[.,][0-9]+)?)\s*(mm|cm)?", re.IGNORECASE)
    WIDTH_HEIGHT = re.compile(r"(?:width|lebar)\s*[:=]\s*([0-9]+(?:[.,][0-9]+)?)\s*(mm|cm)?.{0,40}?(?:height|length|panjang)\s*[:=]\s*([0-9]+(?:[.,][0-9]+)?)\s*(mm|cm)?", re.IGNORECASE)
    ESTIMATE = re.compile(r"Estimate Processing Time[:\s]*([0-9minsh.:]+).*?Estimated Cut Time[^0-9]*([0-9minsh.:]+)", re.IGNORECASE)
    BUTTON = re.compile(r"(Start|Pause|Stop|Back|Forward|Continue|Reusme|Resume|Blow)\s*->\s*Pressed", re.IGNORECASE)
    CONTROL_COMMAND = re.compile(
        r"(Start\s+record\s+to\s+kernel|Send\s+start\s+command|Pause\s+in\s+normal\s+cutting|"
        r"Send\s+a?\s*pause\s+command|Send\s+continue\s+command|Stop\s+in\s+normal\s+cutting|"
        r"Send\s+a?\s*stop\s+command)",
        re.IGNORECASE,
    )
    MACHINE_STATE = re.compile(r"(Auto|Manual|LookBack|Forward),(Running|Pause|Idle)", re.IGNORECASE)
    FINISH = re.compile(r"^(?!.*Estimate).*Cut(?:ting)?\s*[Tt]ime[:\s]*([0-9:minsh.]+)", re.IGNORECASE)
    ALARM = re.compile(r"(ALARM|Active:|alarm)", re.IGNORECASE)
    ALARM_CLEAR = re.compile(r"Cleared alarms", re.IGNORECASE)
    SAVE_PARAMS = re.compile(r"Save process parameters succeeded.*MID=(\d+).*TID=([0-9.]+)", re.IGNORECASE)
    PIERCE_INFO = re.compile(r"Pierce Number[:\s]*(\d+).*?Cutting length[:\s]*([0-9.]+).*?Total Length[:\s]*([0-9.]+)", re.IGNORECASE)
    STRUCTURED = re.compile(r"^\d{4}-\d{2}-\d{2}\|\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\|([A-Z_]+)\|(.*)$")

    def __init__(self, state: RuntimeState, machine_name: str):
        self.state = state
        self.machine_name = machine_name

    def _set_dimensions(self, first: str, second: str, unit: str = "") -> tuple[float, float]:
        width, height, _ = normalize_dimensions_cm(_number(first), _number(second), unit)
        self.state.sheet_width_cm = width
        self.state.sheet_height_cm = height
        return width, height

    def detect_dimensions(self, text: str) -> Optional[tuple[float, float]]:
        """Caption inspeksi: ukuran dapat dibaca dari label kontrol walau baris itu bukan event cutting."""
        match = self.PLATE_SIZE.search(text)
        if match:
            return self._set_dimensions(match.group(1), match.group(2), match.group(3) or "")
        match = self.WIDTH_HEIGHT.search(text)
        if match:
            unit = match.group(2) or match.group(4) or ""
            return self._set_dimensions(match.group(1), match.group(3), unit)
        return None

    def _control_event(self, button: str, clean: str, source: str) -> DetectedEvent:
        """Caption tombol XC: klik dan perintah kernel disatukan menjadi status yang dapat diaudit."""
        raw_button = button.upper()
        occurred_at = occurred_at_from_xc_log(clean)
        action = "CONTINUE" if raw_button in {"CONTINUE", "REUSME", "RESUME"} else raw_button
        self.state.remember_control(action, occurred_at)
        if raw_button in {"START", "CONTINUE", "REUSME", "RESUME"}:
            resumed = self.state.cutting_active or self.state.has_estimate
            self.state.cutting_active = True
            self.state.machine_state = "SEDANG CUTTING"
            event_name = "CONTINUE" if action == "CONTINUE" else "START"
            self.state.last_event_type = event_name
            return DetectedEvent(event_name, "RESUME" if resumed else "PRESSED", clean, source, occurred_at=occurred_at)
        if raw_button == "PAUSE":
            self.state.machine_state = "PAUSE"
            self.state.last_event_type = "PAUSE"
            return DetectedEvent("PAUSE", "PRESSED", clean, source, occurred_at=occurred_at)
        if raw_button == "STOP":
            self.state.cutting_active = False
            self.state.machine_state = "STOP"
            self.state.last_event_type = "STOP"
            return DetectedEvent("STOP", "PRESSED", clean, source, occurred_at=occurred_at)
        return DetectedEvent("CONTROL", f"{raw_button}_PRESSED", clean, source, occurred_at=occurred_at)

    def parse_line(self, line: str, source: str = "pywinauto") -> Optional[DetectedEvent]:
        """Caption lifecycle: ESTIMATE belum selesai; hanya FINISH menandai cutting rampung."""
        clean = line.strip()
        if len(clean) < 3:
            return None

        structured = self.STRUCTURED.match(clean)
        if structured:
            return self._handle_structured(structured.group(1), structured.group(2).strip(), clean, source)

        match = self.FILE_LOAD.search(clean)
        if match and match.group(1).strip():
            self.state.current_file = match.group(1).strip()
            self.state.start_session(self.machine_name)
            self.state.machine_state = "IDLE"
            self.state.last_event_type = "FILE_LOADED"
            return DetectedEvent("FILE_LOADED", self.state.current_file, clean, source)

        match = self.SELECTION.search(clean)
        if match:
            width, height = self._set_dimensions(match.group(2), match.group(3), match.group(4) or "")
            self.state.selected_object_count = max(0, int(match.group(1)))
            self.state.completed_object_count = completed_object_count(
                self.state.selected_object_count or self.state.pierce_total,
                self.state.processing_percent,
            )
            return DetectedEvent("SELECTION", f"{match.group(1)} objects, Size: {width:g}x{height:g} cm", clean, source)

        dimensions = self.detect_dimensions(clean)
        if dimensions:
            width, height = dimensions
            return DetectedEvent("SHEET_SIZE", f"{width:g}x{height:g} cm", clean, source)

        match = self.ESTIMATE.search(clean)
        if match:
            if not self.state.cut_session_id or self.state.last_event_type == "FINISH":
                self.state.start_session(self.machine_name)
            self.state.has_estimate = True
            self.state.last_event_type = "ESTIMATE"
            return DetectedEvent("ESTIMATE", f"Total: {match.group(1)}, Cut: {match.group(2)}", clean, source)

        match = self.PIERCE_INFO.search(clean)
        if match:
            self.state.pierce_total = max(0, int(match.group(1)))
            self.state.completed_object_count = completed_object_count(
                self.state.selected_object_count or self.state.pierce_total,
                self.state.processing_percent,
            )
            value = f"Pierce: {match.group(1)}, Cut: {match.group(2)}mm, Total: {match.group(3)}mm"
            return DetectedEvent("CUTTING_INFO", value, clean, source)

        match = self.BUTTON.search(clean)
        if match:
            return self._control_event(match.group(1), clean, source)

        match = self.CONTROL_COMMAND.search(clean)
        if match:
            phrase = match.group(1).lower()
            if "continue" in phrase:
                button = "CONTINUE"
            elif "pause" in phrase:
                button = "PAUSE"
            elif "stop" in phrase:
                button = "STOP"
            else:
                button = "START"
            return self._control_event(button, clean, source)

        if self.ALARM_CLEAR.search(clean):
            self.state.machine_state = "IDLE"
            self.state.last_event_type = "ALARM_CLEARED"
            return DetectedEvent("ALARM_CLEARED", "Alarms cleared", clean, source)
        if self.ALARM.search(clean):
            self.state.machine_state = "ALARM"
            self.state.last_event_type = "ALARM"
            return DetectedEvent("ALARM", clean[:500], clean, source)

        match = self.SAVE_PARAMS.search(clean)
        if match:
            self.state.profile_text = f"MID={match.group(1)}, TID={match.group(2)}"
            return DetectedEvent("PARAMS_SAVED", f"{match.group(1)},{match.group(2)}", clean, source)

        if "estimate" not in clean.lower():
            match = self.FINISH.search(clean)
            if match and (self.state.cutting_active or self.state.has_estimate):
                self.state.cutting_active = False
                self.state.machine_state = "SELESAI CUTTING"
                self.state.last_event_type = "FINISH"
                self.state.processing_percent = 100.0
                self.state.completed_object_count = completed_object_count(
                    self.state.selected_object_count or self.state.pierce_total,
                    100.0,
                    finished=True,
                )
                if self.state.visual_part_total:
                    self.state.visual_part_completed = self.state.visual_part_total
                    self.state.visual_part_active = 0
                    self.state.visual_part_pending = 0
                    self.state.shape_count_method = "FINISH_LOG"
                    self.state.shape_count_estimated = False
                return DetectedEvent("FINISH", f"Completed in {match.group(1)}", clean, source)

        match = self.MACHINE_STATE.search(clean)
        if match:
            value = f"{match.group(1)}_{match.group(2)}".upper()
            self.state.machine_state = value
            self.state.last_event_type = "MACHINE_STATE"
            return DetectedEvent("MACHINE_STATE", value, clean, source)
        return None

    def _handle_structured(self, event: str, value: str, raw: str, source: str) -> DetectedEvent:
        """Caption kompatibilitas: log.txt rev6 dapat dipakai tanpa parser Python lama tetap berjalan."""
        event = event.upper()
        if event == "FILE_LOADED":
            self.state.current_file = value
            self.state.start_session(self.machine_name)
            self.state.machine_state = "IDLE"
        elif event == "SELECTION":
            object_match = re.search(r"(\d+)\s+objects?", value, re.IGNORECASE)
            if object_match:
                self.state.selected_object_count = max(0, int(object_match.group(1)))
            match = re.search(r"Size:\s*([0-9.]+)\s*x\s*([0-9.]+)\s*(mm|cm)?", value, re.IGNORECASE)
            if match:
                self._set_dimensions(match.group(1), match.group(2), match.group(3) or "")
        elif event == "ESTIMATE":
            if not self.state.cut_session_id or self.state.last_event_type == "FINISH":
                self.state.start_session(self.machine_name)
            self.state.has_estimate = True
        elif event in {"START", "CONTINUE"}:
            self.state.cutting_active = True
            self.state.machine_state = "SEDANG CUTTING"
        elif event == "PAUSE":
            self.state.machine_state = "PAUSE"
        elif event == "STOP":
            self.state.cutting_active = False
            self.state.machine_state = "STOP"
        elif event == "ALARM":
            self.state.machine_state = "ALARM"
        elif event == "ALARM_CLEARED":
            self.state.machine_state = "IDLE"
        elif event == "FINISH":
            self.state.cutting_active = False
            self.state.machine_state = "SELESAI CUTTING"
            self.state.processing_percent = 100.0
            self.state.completed_object_count = completed_object_count(
                self.state.selected_object_count or self.state.pierce_total,
                100.0,
                finished=True,
            )
            if self.state.visual_part_total:
                self.state.visual_part_completed = self.state.visual_part_total
                self.state.visual_part_active = 0
                self.state.visual_part_pending = 0
                self.state.shape_count_method = "FINISH_LOG"
                self.state.shape_count_estimated = False
        detected = DetectedEvent(event, value, raw, source, occurred_at=occurred_at_from_xc_log(raw))
        if event in {"START", "CONTINUE", "PAUSE", "STOP", "CONTROL"}:
            action = event if event != "CONTROL" else value.replace("_PRESSED", "")
            self.state.remember_control(action, detected.occurred_at)
        self.state.last_event_type = event
        return detected


def read_webhook_token(config: OperatorConfig, base_directory: Path) -> str:
    """Caption secret: environment diprioritaskan dan nilai token tidak pernah masuk config/log."""
    token = os.environ.get(config.webhook_token_env, "").strip()
    if token:
        return token
    path = config.token_path(base_directory)
    return path.read_text(encoding="utf-8-sig").strip() if path.is_file() else ""


def write_webhook_token(config: OperatorConfig, base_directory: Path, token: str) -> Path:
    """Caption secret Windows: token ditulis terpisah dan ACL dibatasi ke akun operator aktif."""
    clean = token.strip()
    if len(clean) < 32:
        raise ValueError("Token webhook minimal 32 karakter.")
    path = config.token_path(base_directory)
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix(path.suffix + ".tmp")
    temporary.write_text(clean + "\n", encoding="utf-8")
    os.chmod(temporary, stat.S_IRUSR | stat.S_IWUSR)
    replace_path_with_retry(temporary, path)
    os.chmod(path, stat.S_IRUSR | stat.S_IWUSR)
    if os.name == "nt":
        username = os.environ.get("USERNAME", "").strip()
        if username:
            subprocess.run(
                ["icacls", str(path), "/inheritance:r", "/grant:r", f"{username}:(R,W)"],
                check=False,
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
            )
    return path


def with_health_query(url: str) -> str:
    """Caption health check: endpoint diperiksa tanpa membuat kartu atau event uji."""
    parts = urlsplit(url)
    query = dict(parse_qsl(parts.query, keep_blank_values=True))
    query["webhook"] = "1"
    query["health"] = "1"
    return urlunsplit((parts.scheme, parts.netloc, parts.path, urlencode(query), parts.fragment))


def with_heartbeat_query(url: str) -> str:
    """Caption heartbeat URL: presence memakai jalur webhook bertoken tanpa mencampuri event cutting."""
    parts = urlsplit(url)
    query = dict(parse_qsl(parts.query, keep_blank_values=True))
    query["webhook"] = "1"
    query["heartbeat"] = "1"
    return urlunsplit((parts.scheme, parts.netloc, parts.path, urlencode(query), parts.fragment))


def with_capture_query(url: str) -> str:
    """Caption tangkapan web: preview terbaru memakai endpoint terpisah agar tidak membuat kartu/event palsu."""
    parts = urlsplit(url)
    query = dict(parse_qsl(parts.query, keep_blank_values=True))
    query["webhook"] = "1"
    query["capture"] = "1"
    return urlunsplit((parts.scheme, parts.netloc, parts.path, urlencode(query), parts.fragment))


class WebhookClient:
    """Caption transport: seluruh request memakai timeout dan token hanya berada di header."""

    def __init__(self, config: OperatorConfig, base_directory: Path):
        self.config = config
        self.base_directory = base_directory

    def _request(self, url: str, method: str, payload: Optional[dict[str, Any]] = None) -> dict[str, Any]:
        token = read_webhook_token(self.config, self.base_directory)
        if len(token) < 32:
            raise RuntimeError("Token webhook belum tersedia atau terlalu pendek.")
        body = None if payload is None else json.dumps(payload, ensure_ascii=False).encode("utf-8")
        request = Request(
            url,
            data=body,
            method=method,
            headers={"X-Webhook-Token": token, "Content-Type": "application/json", "User-Agent": f"BCM-XC3000S/{APP_VERSION}"},
        )
        try:
            with urlopen(request, timeout=12) as response:
                decoded = json.loads(response.read().decode("utf-8"))
                if response.status < 200 or response.status >= 300 or not decoded.get("success"):
                    raise RuntimeError(f"Respons webhook tidak sukses (HTTP {response.status}).")
                return decoded
        except HTTPError as exc:
            detail = exc.read(500).decode("utf-8", errors="replace")
            raise RuntimeError(f"Webhook HTTP {exc.code}: {detail}") from exc
        except URLError as exc:
            raise RuntimeError(f"Webhook tidak terhubung: {exc.reason}") from exc

    def health(self) -> dict[str, Any]:
        return self._request(with_health_query(self.config.webhook_url), "GET")

    def send(self, payload: dict[str, Any]) -> dict[str, Any]:
        return self._request(self.config.webhook_url, "POST", payload)

    def heartbeat(self, payload: dict[str, Any]) -> dict[str, Any]:
        return self._request(with_heartbeat_query(self.config.webhook_url), "POST", payload)

    def capture(self, payload: dict[str, Any]) -> dict[str, Any]:
        """Caption transport gambar: hanya preview terbaru dikirim, tanpa menjadi event galeri."""
        return self._request(with_capture_query(self.config.webhook_url), "POST", payload)


class PendingStore:
    """Caption antrean offline: payload tanpa token bertahan sampai server mengonfirmasi sukses."""

    def __init__(self, directory: Path):
        self.directory = directory
        self.directory.mkdir(parents=True, exist_ok=True)

    def put(self, payload: dict[str, Any]) -> Path:
        event_id = str(payload["event_id"])
        target = self.directory / f"{event_id}.json"
        temporary = target.with_suffix(".json.tmp")
        temporary.write_text(json.dumps(payload, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        replace_path_with_retry(temporary, target)
        return target

    def items(self, limit: int = 20) -> list[Path]:
        return sorted(self.directory.glob("*.json"), key=lambda item: item.stat().st_mtime)[:limit]

    def count(self) -> int:
        return sum(1 for _ in self.directory.glob("*.json"))


class WebhookDispatcher(threading.Thread):
    """Caption worker: jaringan lambat tidak boleh membekukan pembacaan mesin atau UI operator."""

    def __init__(
        self,
        client: WebhookClient,
        pending: PendingStore,
        auto_sync: Callable[[], bool],
        notify: Callable[[dict[str, Any]], None],
        logger: logging.Logger,
    ):
        super().__init__(name="bcm-webhook", daemon=True)
        self.client = client
        self.pending = pending
        self.auto_sync = auto_sync
        self.notify = notify
        self.logger = logger
        self.outbox: queue.Queue[dict[str, Any]] = queue.Queue()
        self.stop_event = threading.Event()

    def submit(self, payload: dict[str, Any]) -> None:
        self.outbox.put(payload)

    def stop(self) -> None:
        self.stop_event.set()

    def _send_or_store(self, payload: dict[str, Any]) -> bool:
        if not self.auto_sync():
            self.pending.put(payload)
            self.notify({"type": "sync", "event_id": payload["event_id"], "status": "ANTRE", "message": "Sinkronisasi dimatikan"})
            return False
        try:
            response = self.client.send(payload)
            duplicate = bool(response.get("duplicate"))
            status = "DUPLIKAT" if duplicate else "TERKIRIM"
            self.notify({"type": "sync", "event_id": payload["event_id"], "status": status, "message": "Server menerima event"})
            return True
        except Exception as exc:  # noqa: BLE001 - kegagalan jaringan wajib masuk antrean, bukan mematikan worker.
            self.pending.put(payload)
            self.logger.warning("Webhook %s masuk antrean: %s", payload.get("event"), exc)
            self.notify({"type": "sync", "event_id": payload["event_id"], "status": "ANTRE", "message": str(exc)})
            return False

    def _flush_pending(self) -> None:
        if not self.auto_sync():
            return
        for item in self.pending.items(limit=10):
            try:
                payload = json.loads(item.read_text(encoding="utf-8-sig"))
                self.client.send(payload)
                item.unlink()
                self.notify({"type": "sync", "event_id": payload["event_id"], "status": "TERKIRIM", "message": "Retry berhasil"})
            except Exception as exc:  # noqa: BLE001 - file dipertahankan untuk retry berikutnya.
                self.logger.warning("Retry antrean tertunda: %s", exc)
                break

    def run(self) -> None:
        last_flush = 0.0
        while not self.stop_event.is_set():
            if time.monotonic() - last_flush >= 5:
                self._flush_pending()
                last_flush = time.monotonic()
                self.notify({"type": "queue", "count": self.pending.count()})
            try:
                payload = self.outbox.get(timeout=0.25)
            except queue.Empty:
                continue
            self._send_or_store(payload)
            self.notify({"type": "queue", "count": self.pending.count()})


class MachineHeartbeat(threading.Thread):
    """Caption presence: status mesin dikirim berkala tanpa membuat kartu atau memenuhi antrean event."""

    def __init__(
        self,
        client: WebhookClient,
        payload_factory: Callable[[], dict[str, Any]],
        notify: Callable[[dict[str, Any]], None],
        logger: logging.Logger,
    ):
        super().__init__(name="bcm-machine-heartbeat", daemon=True)
        self.client = client
        self.payload_factory = payload_factory
        self.notify = notify
        self.logger = logger
        self.stop_event = threading.Event()
        self.last_logged_error = ""
        self.last_error_log_at = 0.0

    def stop(self) -> None:
        self.stop_event.set()

    def run(self) -> None:
        while not self.stop_event.is_set():
            try:
                response = self.client.heartbeat(self.payload_factory())
                machine = response.get("machine") or {}
                self.notify({
                    "type": "server",
                    "status": "TERHUBUNG",
                    "detail": f"Dashboard menerima heartbeat {machine.get('status', 'IDLE')}",
                })
                self.last_logged_error = ""
            except Exception as exc:  # noqa: BLE001 - event cutting tetap ditampung worker terpisah saat heartbeat gagal.
                message = str(exc)
                self.notify({"type": "server", "status": "TERTUNDA", "detail": message})
                now = time.monotonic()
                if message != self.last_logged_error or now - self.last_error_log_at >= 60:
                    self.logger.warning("Heartbeat Dashboard tertunda: %s", message)
                    self.last_logged_error = message
                    self.last_error_log_at = now
            self.stop_event.wait(5)


class LatestCaptureDispatcher(threading.Thread):
    """Caption antrean preview: hanya frame terbaru dipertahankan agar jaringan lambat tidak menumpuk gambar."""

    def __init__(self, client: WebhookClient, notify: Callable[[dict[str, Any]], None], logger: logging.Logger):
        super().__init__(name="bcm-live-capture", daemon=True)
        self.client = client
        self.notify = notify
        self.logger = logger
        self.outbox: queue.Queue[dict[str, Any]] = queue.Queue(maxsize=1)
        self.stop_event = threading.Event()
        self.last_logged_error = ""
        self.last_error_log_at = 0.0

    def stop(self) -> None:
        self.stop_event.set()

    def submit(self, payload: dict[str, Any]) -> None:
        try:
            self.outbox.put_nowait(payload)
            return
        except queue.Full:
            pass
        try:
            self.outbox.get_nowait()
        except queue.Empty:
            pass
        try:
            self.outbox.put_nowait(payload)
        except queue.Full:
            pass

    def run(self) -> None:
        while not self.stop_event.is_set():
            try:
                payload = self.outbox.get(timeout=0.25)
            except queue.Empty:
                continue
            try:
                response = self.client.capture(payload)
                machine = response.get("machine") or {}
                self.notify({
                    "type": "capture",
                    "status": "TERKIRIM",
                    "captured_at": machine.get("preview_updated_at", ""),
                })
                self.last_logged_error = ""
            except Exception as exc:  # noqa: BLE001 - frame terbaru akan diganti/dicoba lagi pada interval berikutnya.
                message = str(exc)
                self.notify({"type": "capture", "status": "TERTUNDA", "detail": message})
                now = time.monotonic()
                if message != self.last_logged_error or now - self.last_error_log_at >= 60:
                    self.logger.warning("Preview web tertunda: %s", message)
                    self.last_logged_error = message
                    self.last_error_log_at = now


class XCMonitor(threading.Thread):
    """Caption monitor: pywinauto dan file log memakai parser tunggal agar status server konsisten."""

    def __init__(
        self,
        config: OperatorConfig,
        state: RuntimeState,
        state_path: Path,
        notify: Callable[[dict[str, Any]], None],
        dispatch: Callable[[dict[str, Any]], None],
        logger: logging.Logger,
        capture_dispatch: Optional[Callable[[dict[str, Any]], None]] = None,
    ):
        super().__init__(name="bcm-xc-monitor", daemon=True)
        self.config = config
        self.state = state
        self.state_path = state_path
        self.notify = notify
        self.dispatch = dispatch
        self.capture_dispatch = capture_dispatch
        self.logger = logger
        self.parser = XCLogParser(state, config.machine_name)
        self.stop_event = threading.Event()
        self.inspect_event = threading.Event()
        self._window: Any = None
        self._window_handle = 0
        self._control_cache: dict[int, str] = {}
        self._log_offset: Optional[int] = None
        self._recent: deque[tuple[str, float]] = deque(maxlen=300)
        self._last_dimension_scan = 0.0
        self._dimension_snapshot_hash = ""
        self._last_live_capture_at = 0.0
        self._last_live_capture_hash = ""
        self._last_live_capture_submit_at = 0.0
        self._last_progress_scan = 0.0
        self._last_progress_log_bucket = -1

    def stop(self) -> None:
        self.stop_event.set()

    def request_inspection(self) -> None:
        self.inspect_event.set()

    def _is_recent_duplicate(self, event: DetectedEvent) -> bool:
        """Caption hybrid: event sama dari pywinauto dan file log hanya dikirim sekali, klik berikutnya tetap boleh."""
        now = time.monotonic()
        fingerprint_source = event.event if event.event in BUTTON_EVENTS else f"{event.event}|{event.raw_log}"
        fingerprint = hashlib.sha256(fingerprint_source.encode("utf-8", errors="replace")).hexdigest()
        while self._recent and now - self._recent[0][1] > 2.0:
            self._recent.popleft()
        if any(saved == fingerprint for saved, _ in self._recent):
            return True
        self._recent.append((fingerprint, now))
        return False

    def _build_payload(self, event: DetectedEvent) -> dict[str, Any]:
        """Caption payload: ukuran hasil deteksi dan metadata job aktif ikut memperkaya kartu galeri."""
        if not self.state.cut_session_id:
            self.state.start_session(self.config.machine_name)
        self.state.sequence += 1
        seed = f"{self.config.machine_name}|{self.state.cut_session_id}|{self.state.sequence}|{event.event}|{event.raw_log}"
        event.event_id = hashlib.sha256(seed.encode("utf-8", errors="replace")).hexdigest()
        payload: dict[str, Any] = {
            "event_id": event.event_id,
            "event": event.event,
            "value": event.value,
            "raw_log": event.raw_log[:8000],
            "timestamp": event.occurred_at,
            "source": event.source,
            "machine_name": self.config.machine_name,
            "cut_session_id": self.state.cut_session_id,
            "external_key": self.state.cut_session_id,
            "source_file": self.state.current_file,
            "profile_text": self.state.profile_text,
            "machine_state": self.state.machine_state,
            "app_version": APP_VERSION,
            "sheet_width_cm": round(float(self.state.sheet_width_cm), 2),
            "sheet_height_cm": round(float(self.state.sheet_height_cm), 2),
            "usable_width_cm": round(float(self.state.sheet_width_cm), 2),
            "usable_height_cm": round(float(self.state.sheet_height_cm), 2),
            "processing_percent": self.state.processing_percent,
            "processing_source": self.state.processing_source,
            "processing_elapsed_seconds": self.state.processing_elapsed_seconds,
            "selected_object_count": self.state.selected_object_count,
            "pierce_total": self.state.pierce_total,
            "completed_object_count": self.state.completed_object_count,
            "visual_part_total": self.state.visual_part_total,
            "visual_part_completed": self.state.visual_part_completed,
            "visual_part_active": self.state.visual_part_active,
            "visual_part_pending": self.state.visual_part_pending,
            "visual_counter_confidence": self.state.visual_counter_confidence,
            "shape_count_method": self.state.shape_count_method,
            "shape_count_estimated": self.state.shape_count_estimated,
            "last_control_action": self.state.last_control_action,
            "last_control_at": self.state.last_control_at,
            "control_history": self.state.control_history[-12:],
            "xc_connected": self.state.xc_connected,
            "connected_window_title": self.state.connected_window_title,
            "connected_window_width_px": self.state.connected_window_width_px,
            "connected_window_height_px": self.state.connected_window_height_px,
            "connected_window_process_id": self.state.connected_window_process_id,
            "connected_window_candidates": self.state.connected_window_candidates,
            "connected_window_strategy": self.state.connected_window_strategy,
        }
        for key in ("customer_name", "job_order_number", "material_owner", "material_type"):
            value = str(getattr(self.config, key, "")).strip()
            if value:
                payload[key] = value
        if self.config.thickness_mm:
            payload["thickness_mm"] = self.config.thickness_mm
        if not payload.get("job_order_number"):
            detected_job_order = current_job_order(self.config, self.state)
            if detected_job_order:
                payload["job_order_number"] = detected_job_order
        if event.preview_base64:
            payload["preview_base64"] = event.preview_base64
            payload["preview_mime"] = "image/png"
            payload["preview_name"] = event.preview_name
        return payload

    def _handle_line(self, line: str, source: str) -> None:
        event = self.parser.parse_line(line, source)
        if not event or self._is_recent_duplicate(event):
            return
        if event.event in self.config.capture_on_events:
            self._capture_window(event)
        payload = self._build_payload(event)
        self.state.save(self.state_path)
        self.notify({
            "type": "event",
            "event_id": event.event_id,
            "event": event.event,
            "value": event.value,
            "source": source,
            "occurred_at": event.occurred_at,
            "width_cm": self.state.sheet_width_cm,
            "height_cm": self.state.sheet_height_cm,
            "machine_state": self.state.machine_state,
        })
        self.dispatch(payload)
        self.logger.info("Terdeteksi %s: %s", event.event, event.value)

    def _capture_window(self, event: DetectedEvent) -> None:
        """Caption screenshot: pywinauto hanya membaca piksel; tidak ada click/type_keys pada mesin."""
        if self._window is None:
            return
        try:
            image = self._window.capture_as_image()
            buffer = io.BytesIO()
            image.save(buffer, format="PNG")
            contents = buffer.getvalue()
            if len(contents) <= 8 * 1024 * 1024:
                event.preview_base64 = base64.b64encode(contents).decode("ascii")
                event.preview_name = f"{datetime.now():%Y%m%d-%H%M%S}-{event.event}.png"
        except Exception as exc:  # noqa: BLE001 - screenshot opsional, event harus tetap terkirim.
            self.logger.warning("Screenshot dilewati: %s", exc)

    def _notify_progress(self) -> None:
        """Caption counter lokal: snapshot status menerima jumlah bentuk dan objek tanpa membuat event palsu."""
        self.notify({
            "type": "progress",
            "processing_percent": self.state.processing_percent,
            "processing_source": self.state.processing_source,
            "processing_elapsed_seconds": self.state.processing_elapsed_seconds,
            "selected_object_count": self.state.selected_object_count,
            "pierce_total": self.state.pierce_total,
            "completed_object_count": self.state.completed_object_count,
            "visual_part_total": self.state.visual_part_total,
            "visual_part_completed": self.state.visual_part_completed,
            "visual_part_active": self.state.visual_part_active,
            "visual_part_pending": self.state.visual_part_pending,
            "visual_counter_confidence": self.state.visual_counter_confidence,
            "shape_count_method": self.state.shape_count_method,
            "shape_count_estimated": self.state.shape_count_estimated,
            "last_control_action": self.state.last_control_action,
            "last_control_at": self.state.last_control_at,
            "control_history": self.state.control_history[-12:],
            "xc_connected": self.state.xc_connected,
            "connected_window_title": self.state.connected_window_title,
            "connected_window_width_px": self.state.connected_window_width_px,
            "connected_window_height_px": self.state.connected_window_height_px,
            "connected_window_process_id": self.state.connected_window_process_id,
            "connected_window_candidates": self.state.connected_window_candidates,
            "connected_window_strategy": self.state.connected_window_strategy,
        })

    @staticmethod
    def _progress_from_control(control: Any) -> Optional[float]:
        """Caption UIA read-only: RangeValue/Value dibaca tanpa fokus, klik, atau perubahan nilai."""
        try:
            interface = control.iface_range_value
            value = progress_percent(interface.CurrentValue, interface.CurrentMinimum, interface.CurrentMaximum)
            if value is not None:
                return value
        except Exception:  # noqa: BLE001 - aplikasi XC dapat memakai progress bar custom.
            pass
        candidates: list[Any] = []
        try:
            candidates.append(control.window_text())
        except Exception:  # noqa: BLE001
            pass
        try:
            candidates.append(control.iface_value.CurrentValue)
        except Exception:  # noqa: BLE001
            pass
        for candidate in candidates:
            match = re.search(r"(?<!\d)(100|\d{1,2}(?:[.,]\d+)?)\s*%", str(candidate))
            if match:
                return progress_percent(match.group(1))
        return None

    def _poll_machine_progress(self) -> None:
        """Caption progres mesin: persen dan durasi Processing dibaca dari UIA tanpa klik/fokus."""
        now = time.monotonic()
        if self._window is None or now - self._last_progress_scan < 1.0:
            return
        self._last_progress_scan = now
        detected: Optional[float] = None
        detected_elapsed: Optional[int] = None
        try:
            for control in self._window.descendants(control_type="ProgressBar"):
                detected = self._progress_from_control(control)
                if detected is not None:
                    break
        except Exception:  # noqa: BLE001 - fallback teks tetap dicoba.
            pass
        try:
            controls = self._window.descendants(control_type="Text")
            labels: list[Any] = []
            percentages: list[tuple[float, Any]] = []
            elapsed_values: list[tuple[int, Any]] = []
            for control in controls[:500]:
                try:
                    text = (control.window_text() or "").strip()
                    rectangle = control.rectangle()
                except Exception:  # noqa: BLE001
                    continue
                if re.search(r"(?i)^Process(?:in(?:g)?)?(?:\s+(?:Progress|Status|Time))?\s*:?$", text):
                    labels.append(rectangle)
                match = re.search(r"(?<!\d)(100|\d{1,2}(?:[.,]\d+)?)\s*%", text)
                if match:
                    value = progress_percent(match.group(1))
                    if value is not None:
                        percentages.append((value, rectangle))
                seconds = duration_seconds(text)
                if seconds is not None and re.fullmatch(r"\d{1,3}:\d{2}:\d{2}(?:\.\d+)?s?", text.replace(" ", ""), re.IGNORECASE):
                    elapsed_values.append((seconds, rectangle))

            def nearest(candidates: list[tuple[Any, Any]]) -> Optional[Any]:
                """Caption pasangan label: ambil nilai Processing yang paling dekat secara posisi."""
                choices: list[tuple[float, Any]] = []
                for value, value_rectangle in candidates:
                    value_x = (value_rectangle.left + value_rectangle.right) / 2
                    value_y = (value_rectangle.top + value_rectangle.bottom) / 2
                    for label_rectangle in labels:
                        label_x = (label_rectangle.left + label_rectangle.right) / 2
                        label_y = (label_rectangle.top + label_rectangle.bottom) / 2
                        if label_x - 30 <= value_x <= label_x + 360 and abs(value_y - label_y) <= 45:
                            choices.append((abs(value_x - label_x) + abs(value_y - label_y) * 2, value))
                return min(choices, key=lambda choice: choice[0])[1] if choices else None

            if detected is None:
                detected = nearest(percentages)
            detected_elapsed = nearest(elapsed_values)
        except Exception:  # noqa: BLE001 - log tombol tetap mempertahankan status bila UIA custom.
            pass

        percent_changed = detected is not None and abs(detected - self.state.processing_percent) >= 0.01
        elapsed_changed = detected_elapsed is not None and detected_elapsed != self.state.processing_elapsed_seconds
        if not percent_changed and not elapsed_changed:
            return
        if detected is not None:
            self.state.processing_percent = detected
            self.state.processing_source = "XC_UIA"
        if detected_elapsed is not None:
            self.state.processing_elapsed_seconds = detected_elapsed
        total_objects = self.state.selected_object_count or self.state.pierce_total
        self.state.completed_object_count = completed_object_count(total_objects, self.state.processing_percent, self.state.processing_percent >= 100)
        if self.state.visual_part_total:
            completed, active, method, estimated = completed_shape_count(
                self.state.visual_part_total,
                self.state.processing_percent,
                self.state.machine_state,
                self.state.visual_color_completed,
                self.state.visual_color_pending,
                self.state.visual_color_active,
                self.state.visual_counter_confidence,
            )
            self.state.visual_part_completed = completed
            self.state.visual_part_active = active
            self.state.visual_part_pending = max(0, self.state.visual_part_total - completed - active)
            self.state.shape_count_method = method
            self.state.shape_count_estimated = estimated
        if 0 < self.state.processing_percent < 100 and self.state.machine_state not in {"PAUSE", "ALARM"}:
            self.state.machine_state = "SEDANG CUTTING"
            self.state.cutting_active = True
        self.state.save(self.state_path)
        self._notify_progress()
        bucket = int(self.state.processing_percent // 5)
        if bucket != self._last_progress_log_bucket:
            self.logger.info(
                "Progres XC terbaca %.2f%%, waktu %ss (%s/%s objek).",
                self.state.processing_percent,
                self.state.processing_elapsed_seconds,
                self.state.completed_object_count,
                total_objects or "?",
            )
            self._last_progress_log_bucket = bucket

    def _update_visual_counter(self, image: Any) -> None:
        """Caption counter nesting: total dibaca visual; selesai direkonsiliasi dengan progres dan log tombol XC."""
        result = analyze_nesting_shapes(image, self.state.visual_part_boxes)
        if not result or float(result.get("confidence") or 0) < 0.70:
            return
        detected_total = int(result["total"])
        if not self.state.cutting_active or detected_total >= self.state.visual_part_total:
            self.state.visual_part_total = detected_total
            self.state.visual_part_boxes = [list(box) for box in result.get("boxes") or []]
        total = self.state.visual_part_total or detected_total
        self.state.visual_color_completed = int(result.get("completed") or 0)
        self.state.visual_color_pending = int(result.get("pending") or 0)
        self.state.visual_color_active = int(result.get("active") or 0)
        completed, active, method, estimated = completed_shape_count(
            total,
            self.state.processing_percent,
            self.state.machine_state,
            self.state.visual_color_completed,
            self.state.visual_color_pending,
            self.state.visual_color_active,
            float(result.get("confidence") or 0),
        )
        self.state.visual_part_completed = completed
        self.state.visual_part_active = active
        self.state.visual_part_pending = max(0, total - completed - active)
        self.state.visual_counter_confidence = float(result["confidence"])
        self.state.visual_part_centers = list(result["centers"])
        self.state.shape_count_method = method
        self.state.shape_count_estimated = estimated
        self.state.save(self.state_path)
        self._notify_progress()

    def _capture_live_view(self) -> None:
        """Caption preview web: frame XC dikecilkan dan dikirim tanpa membuka atau mengubah fokus jendela mesin."""
        if self.capture_dispatch is None or self._window is None:
            return
        now = time.monotonic()
        if now - self._last_live_capture_at < self.config.live_capture_interval_seconds:
            return
        self._last_live_capture_at = now
        try:
            image = self._window.capture_as_image()
            self._update_visual_counter(image)
            image.thumbnail((1280, 1280))
            if image.mode != "RGB":
                image = image.convert("RGB")
            buffer = io.BytesIO()
            image.save(buffer, format="JPEG", quality=72, optimize=True)
            contents = buffer.getvalue()
            if not contents or len(contents) > 8 * 1024 * 1024:
                return
            digest = hashlib.sha256(contents).hexdigest()
            if digest == self._last_live_capture_hash and now - self._last_live_capture_submit_at < 60:
                return
            self._last_live_capture_hash = digest
            self._last_live_capture_submit_at = now
            self.capture_dispatch({
                "machine_name": self.config.machine_name,
                "machine_state": self.state.machine_state,
                "cut_session_id": self.state.cut_session_id,
                "external_key": self.state.cut_session_id,
                "source_file": self.state.current_file,
                "job_order_number": current_job_order(self.config, self.state),
                "last_event_type": self.state.last_event_type,
                "app_version": APP_VERSION,
                "processing_percent": self.state.processing_percent,
                "processing_source": self.state.processing_source,
                "processing_elapsed_seconds": self.state.processing_elapsed_seconds,
                "selected_object_count": self.state.selected_object_count,
                "pierce_total": self.state.pierce_total,
                "completed_object_count": self.state.completed_object_count,
                "visual_part_total": self.state.visual_part_total,
                "visual_part_completed": self.state.visual_part_completed,
                "visual_part_active": self.state.visual_part_active,
                "visual_part_pending": self.state.visual_part_pending,
                "visual_counter_confidence": self.state.visual_counter_confidence,
                "shape_count_method": self.state.shape_count_method,
                "shape_count_estimated": self.state.shape_count_estimated,
                "last_control_action": self.state.last_control_action,
                "last_control_at": self.state.last_control_at,
                "control_history": self.state.control_history[-12:],
                "xc_connected": self.state.xc_connected,
                "connected_window_title": self.state.connected_window_title,
                "connected_window_width_px": self.state.connected_window_width_px,
                "connected_window_height_px": self.state.connected_window_height_px,
                "connected_window_process_id": self.state.connected_window_process_id,
                "connected_window_candidates": self.state.connected_window_candidates,
                "connected_window_strategy": self.state.connected_window_strategy,
                "captured_at": datetime.now(timezone.utc).isoformat(),
                "preview_base64": base64.b64encode(contents).decode("ascii"),
                "preview_mime": "image/jpeg",
                "preview_name": "xc3000s-live.jpg",
            })
        except Exception as exc:  # noqa: BLE001 - kegagalan satu frame tidak menghentikan pembacaan event.
            self.logger.warning("Tangkapan web dilewati: %s", exc)

    def _connect_window(self) -> bool:
        """Caption koneksi: pencarian berbasis regex mendukung judul versi XC3000S yang berubah."""
        try:
            from pywinauto import Application, Desktop
        except ImportError as exc:
            self.notify({"type": "connection", "status": "DEPENDENSI KURANG", "detail": "pywinauto belum terpasang"})
            raise RuntimeError("pywinauto belum terpasang; jalankan install-xc3000s-ui.bat") from exc

        desktop = Desktop(backend="uia")
        pattern = re.compile(self.config.window_title_regex, re.IGNORECASE)
        candidates: list[tuple[int, int, Any]] = []
        for window in desktop.windows():
            try:
                title = window.window_text().strip()
                score = xc_window_title_score(title, pattern)
                if score >= 0:
                    candidates.append((score, uia_window_area(window), window))
            except Exception:  # noqa: BLE001 - kontrol Windows dapat hilang saat enumerasi.
                continue
        if not candidates:
            self._window = None
            self._window_handle = 0
            self.state.xc_connected = False
            self.state.connected_window_title = ""
            self.state.connected_window_width_px = 0
            self.state.connected_window_height_px = 0
            self.state.connected_window_process_id = 0
            self.state.connected_window_candidates = 0
            self.state.connected_window_strategy = "NOT_FOUND"
            self.state.save(self.state_path)
            self.notify({"type": "connection", "status": "MENUNGGU XC3000S", "detail": self.config.window_title_regex})
            return False
        selected = select_xc_window_candidate(candidates)
        if selected is None:
            return False
        self._window = selected[2]
        selected_area = selected[1]
        selected_score = selected[0]
        selected_strategy = "TITLE"
        process_id = uia_window_process_id(self._window)
        process_candidate_count = 0
        if process_id:
            try:
                application = Application(backend="uia").connect(process=process_id)
                process_windows = application.windows()
                process_candidate_count = len(process_windows)
                process_window = select_largest_process_window(process_windows)
                process_area = uia_window_area(process_window)
                if process_window is not None and process_area > selected_area:
                    self._window = process_window
                    selected_area = process_area
                    selected_strategy = "PROCESS_ROOT"
            except Exception as exc:  # noqa: BLE001 - kandidat judul tetap menjadi fallback read-only.
                self.logger.warning("Jendela induk proses XC tidak ditemukan, memakai kandidat judul: %s", exc)
        self._window_handle = int(self._window.handle)
        rectangle = self._window.rectangle()
        self.state.connected_window_title = (self._window.window_text() or "")[:255]
        self.state.connected_window_width_px = max(0, int(rectangle.width()))
        self.state.connected_window_height_px = max(0, int(rectangle.height()))
        self.state.connected_window_process_id = process_id
        self.state.connected_window_candidates = max(len(candidates), process_candidate_count)
        self.state.connected_window_strategy = selected_strategy
        self.state.xc_connected = True
        self.state.save(self.state_path)
        self._control_cache.clear()
        self.notify({"type": "connection", "status": "TERHUBUNG", "detail": self._window.window_text()})
        self.logger.info(
            "Terhubung ke jendela utama: %s (area=%s, skor=%s, kandidat=%s, PID=%s, strategi=%s).",
            self._window.window_text(),
            selected_area,
            selected_score,
            max(len(candidates), process_candidate_count),
            process_id,
            selected_strategy,
        )
        return True

    def _blocking_dialog_title(self) -> str:
        """Caption popup: pembacaan log dijeda saat dialog modal aktif seperti pada referensi WinPy rev6."""
        if os.name != "nt" or not self._window_handle:
            return ""
        try:
            import ctypes

            user32 = ctypes.windll.user32
            popup = user32.GetLastActivePopup(self._window_handle)
            if popup == self._window_handle or not user32.IsWindowVisible(popup):
                return ""
            length = user32.GetWindowTextLengthW(popup)
            buffer = ctypes.create_unicode_buffer(length + 1)
            user32.GetWindowTextW(popup, buffer, length + 1)
            return buffer.value.strip() or "Dialog XC3000S"
        except Exception:  # noqa: BLE001 - kegagalan inspeksi popup tidak boleh mematikan monitor.
            return ""

    def _poll_dimension_labels(self) -> None:
        """Caption dimensi kontrol: label statis XC ikut dibaca walau ukuran tidak tertulis di AheadLog."""
        now = time.monotonic()
        if self._window is None or now - self._last_dimension_scan < 5:
            return
        self._last_dimension_scan = now
        fragments: list[str] = []
        try:
            for control in self._window.descendants(control_type="Text")[:400]:
                text = (control.window_text() or "").strip()
                if text and re.search(r"(?i)(plate|sheet|board|workpiece|width|height|lebar|panjang|size|dimension|[0-9]+\s*[xX*，,]\s*[0-9]+)", text):
                    fragments.append(text[:200])
        except Exception:  # noqa: BLE001 - label statis hanya jalur tambahan.
            return
        snapshot = " | ".join(fragments)
        snapshot_hash = hashlib.sha256(snapshot.encode("utf-8", errors="replace")).hexdigest()
        if not snapshot or snapshot_hash == self._dimension_snapshot_hash:
            return
        self._dimension_snapshot_hash = snapshot_hash
        dimensions = self.parser.detect_dimensions(snapshot)
        if not dimensions:
            return
        width, height = dimensions
        self.notify({"type": "dimension", "width_cm": width, "height_cm": height})
        self.logger.info("Ukuran dari label UI XC: %g×%g cm", width, height)
        if self.state.current_file and self.state.last_event_type != "FINISH":
            self._handle_line(snapshot, "pywinauto_control")

    def _inspect_controls(self) -> None:
        """Caption debugging: daftar kontrol membantu mencari perubahan UI XC tanpa menebak selector."""
        if self._window is None:
            self.notify({"type": "controls", "items": [], "message": "Jendela XC3000S belum terhubung."})
            return
        items: list[dict[str, str]] = []
        try:
            for control in self._window.descendants()[:350]:
                try:
                    info = control.element_info
                    text = control.window_text().replace("\r", " ").replace("\n", " ").strip()
                    if text or info.control_type in {"Document", "Edit", "Button"}:
                        items.append({
                            "type": str(info.control_type or ""),
                            "name": text[:180],
                            "automation_id": str(info.automation_id or "")[:100],
                        })
                except Exception:  # noqa: BLE001 - satu kontrol rusak tidak membatalkan inspeksi.
                    continue
            self.notify({"type": "controls", "items": items, "message": f"{len(items)} kontrol terbaca."})
        except Exception as exc:  # noqa: BLE001
            self.notify({"type": "controls", "items": [], "message": str(exc)})

    def _poll_window(self) -> None:
        if not uia_window_is_available(self._window):
            self._window = None
            self._window_handle = 0
            if not self._connect_window():
                return
        try:
            window_title = self._window.window_text()
            source_file = source_file_from_window_title(window_title)
            if source_file and source_file.casefold() != self.state.current_file.casefold():
                self._handle_line(f"Identify graphics: {source_file}", "pywinauto_title")
            title_state = machine_state_from_window_title(window_title)
            if title_state and (
                title_state == "ALARM"
                or (self.state.machine_state != "ALARM" and self.state.last_event_type not in {"STOP", "FINISH"})
            ):
                self.state.machine_state = title_state
                self.state.cutting_active = title_state in {"SEDANG CUTTING", "PAUSE"}
        except Exception:  # noqa: BLE001 - judul Normal cutting boleh tidak membawa nama file.
            pass
        popup_title = self._blocking_dialog_title()
        if popup_title:
            self.notify({"type": "reader", "detail": f"Pembacaan dijeda: popup {popup_title}"})
            return
        try:
            controls = self._window.descendants(control_type="Document") + self._window.descendants(control_type="Edit")
            valid_controls = 0
            for control in controls:
                try:
                    rectangle = control.rectangle()
                    if rectangle.height() <= 40:
                        continue
                    valid_controls += 1
                    handle = int(control.handle)
                    current = control.window_text() or ""
                    previous = self._control_cache.get(handle)
                    if previous is None:
                        self._control_cache[handle] = current
                        if self.config.start_at_end:
                            # Caption pemulihan konteks: restart di tengah cutting
                            # membaca bagian akhir log tanpa mengirim ulang event.
                            for context_line in current.splitlines()[-300:]:
                                self.parser.parse_line(context_line, "pywinauto_context")
                            self.state.save(self.state_path)
                            self._notify_progress()
                            continue
                        new_text = current
                    elif current == previous:
                        continue
                    elif current.startswith(previous):
                        new_text = current[len(previous):]
                    else:
                        new_text = current
                    self._control_cache[handle] = current
                    for line in new_text.splitlines():
                        self._handle_line(line, "pywinauto")
                except Exception:  # noqa: BLE001 - kontrol dapat berubah handle saat popup/refresh.
                    continue
            self.notify({"type": "reader", "detail": f"pywinauto membaca {valid_controls} kontrol log"})
            self._poll_machine_progress()
            self._poll_dimension_labels()
            self._capture_live_view()
            if self.inspect_event.is_set():
                self.inspect_event.clear()
                self._inspect_controls()
        except Exception as exc:  # noqa: BLE001
            self.logger.warning("Koneksi jendela diulang: %s", exc)
            self._window = None
            self._window_handle = 0

    def _poll_log_file(self) -> None:
        path = Path(self.config.log_path)
        if not path.is_file():
            self.notify({"type": "reader", "detail": f"Menunggu file log: {path}"})
            return
        size = path.stat().st_size
        if self._log_offset is None:
            self._log_offset = size if self.config.start_at_end else 0
        if self._log_offset > size:
            self._log_offset = 0
        with path.open("rb") as stream:
            stream.seek(self._log_offset)
            contents = stream.read()
            self._log_offset = stream.tell()
        if contents:
            for line in contents.decode("utf-8", errors="replace").splitlines():
                self._handle_line(line, "log_file")
        self.notify({"type": "reader", "detail": f"File log aktif: {path.name}"})

    def run(self) -> None:
        self.notify({"type": "monitor", "status": "AKTIF"})
        while not self.stop_event.is_set():
            try:
                if self.config.source_mode in {"pywinauto", "hybrid"}:
                    self._poll_window()
                if self.config.source_mode in {"log_file", "hybrid"}:
                    self._poll_log_file()
            except Exception as exc:  # noqa: BLE001 - monitor harus bertahan untuk reconnect.
                self.logger.error("Loop monitor bermasalah: %s", exc)
                self.notify({"type": "connection", "status": "ERROR", "detail": str(exc)})
                self.stop_event.wait(self.config.reconnect_delay_ms / 1000)
                continue
            self.stop_event.wait(self.config.poll_interval_ms / 1000)
        self.notify({"type": "monitor", "status": "BERHENTI"})


class UiLogHandler(logging.Handler):
    """Caption log UI: pesan file dan layar berasal dari logger yang sama agar kronologi cocok."""

    def __init__(self, notify: Callable[[dict[str, Any]], None]):
        super().__init__()
        self.notify = notify

    def emit(self, record: logging.LogRecord) -> None:
        self.notify({"type": "log", "level": record.levelname, "message": self.format(record)})


def setup_logging(base_directory: Path, filename: str = "xc3000s-ui.log", logger_name: str = "bcm_xc3000s_ui") -> logging.Logger:
    """Caption rotasi: log debug dibatasi agar komputer mesin tidak kehabisan disk."""
    debug_directory = base_directory / "debug"
    debug_directory.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger(logger_name)
    logger.setLevel(logging.INFO)
    logger.handlers.clear()
    file_handler = RotatingFileHandler(debug_directory / filename, maxBytes=2_000_000, backupCount=5, encoding="utf-8")
    file_handler.setFormatter(logging.Formatter("%(asctime)s | %(levelname)s | %(message)s"))
    logger.addHandler(file_handler)
    return logger


def read_json_object(path: Path) -> dict[str, Any]:
    """Caption IPC lokal: file yang sedang diganti atomik dibaca aman tanpa menjatuhkan UI/agent."""
    try:
        value = json.loads(path.read_text(encoding="utf-8-sig"))
        return value if isinstance(value, dict) else {}
    except (OSError, ValueError, TypeError):
        return {}


def write_json_atomic(path: Path, value: dict[str, Any]) -> None:
    """Caption IPC atomik: UI tidak pernah membaca status atau perintah setengah tertulis."""
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix(path.suffix + f".tmp-{os.getpid()}")
    temporary.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    replace_path_with_retry(temporary, path)


def write_cli_result(path_value: Optional[str], success: bool, message: str) -> None:
    """Caption hasil tanpa console: pythonw mengembalikan diagnosis ke launcher melalui JSON atomik."""
    if not path_value:
        return
    write_json_atomic(Path(path_value).resolve(), {
        "success": success,
        "message": message,
        "app_version": APP_VERSION,
        "written_at": datetime.now(timezone.utc).isoformat(),
    })


def emit_cli_message(message: str, *, error: bool = False) -> None:
    """Caption kompatibilitas pythonw: output hanya dicetak bila stream console memang tersedia."""
    stream = sys.stderr if error else sys.stdout
    if stream is not None:
        print(message, file=stream)


def agent_status_path(base_directory: Path) -> Path:
    return base_directory / ".state" / "xc3000s-agent-status.json"


def agent_is_alive(base_directory: Path, maximum_age: float = 8.0) -> bool:
    """Caption heartbeat: UI menilai agent dari denyut lokal, bukan dari keberadaan PID lama."""
    status = read_json_object(agent_status_path(base_directory))
    try:
        heartbeat = float(status.get("heartbeat_epoch") or 0)
        pid = int(status.get("agent_pid") or 0)
    except (TypeError, ValueError):
        return False
    if pid and not process_is_running(pid):
        return False
    return bool(status.get("agent_running")) and heartbeat > 0 and time.time() - heartbeat <= maximum_age


def process_is_running(pid: int) -> bool:
    """Caption PID: upgrade hanya menyentuh proses agent yang masih tercatat, bukan menebak dari nama python.exe."""
    if pid <= 0:
        return False
    if pid == os.getpid():
        return True
    if os.name == "nt":
        try:
            import ctypes
            from ctypes import wintypes

            # Caption Win64: signature eksplisit mencegah HANDLE 64-bit terpotong
            # ketika launcher memeriksa apakah agent versi lama sudah berhenti.
            process_query_limited_information = 0x1000
            still_active = 259
            error_access_denied = 5
            kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
            kernel32.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
            kernel32.OpenProcess.restype = wintypes.HANDLE
            kernel32.GetExitCodeProcess.argtypes = [wintypes.HANDLE, ctypes.POINTER(wintypes.DWORD)]
            kernel32.GetExitCodeProcess.restype = wintypes.BOOL
            kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
            kernel32.CloseHandle.restype = wintypes.BOOL
            handle = kernel32.OpenProcess(process_query_limited_information, False, pid)
            if not handle:
                # Caption fail-closed: access denied berarti proses mungkin masih
                # hidup (misalnya agent lama elevated), sehingga tidak boleh
                # dianggap mati lalu digandakan.
                return ctypes.get_last_error() == error_access_denied
            try:
                exit_code = wintypes.DWORD()
                return bool(kernel32.GetExitCodeProcess(handle, ctypes.byref(exit_code))) and exit_code.value == still_active
            finally:
                kernel32.CloseHandle(handle)
        except Exception:  # noqa: BLE001 - kegagalan inspeksi PID harus memilih jalur aman/tidak menggandakan.
            return True
    proc_status = Path(f"/proc/{pid}/stat")
    if proc_status.is_file():
        try:
            fields = proc_status.read_text(encoding="ascii").split()
            if len(fields) > 2 and fields[2] == "Z":
                return False
        except OSError:
            pass
    try:
        os.kill(pid, 0)
        return True
    except ProcessLookupError:
        return False
    except PermissionError:
        return True


def lock_owner_pid(base_directory: Path) -> int:
    """Caption lock: PID pemilik membantu membedakan lock yatim dari agent lama yang masih hidup."""
    try:
        return int((base_directory / ".state" / "xc3000s-agent.lock").read_text(encoding="ascii").strip())
    except (OSError, TypeError, ValueError):
        return 0


def write_agent_command(base_directory: Path, command: str) -> Path:
    """Caption kontrol agent: UI mengirim file perintah kecil tanpa memerlukan port localhost tambahan."""
    command_id = f"{int(time.time() * 1000)}-{os.getpid()}-{os.urandom(4).hex()}"
    path = base_directory / ".state" / "commands" / f"{command_id}.json"
    write_json_atomic(path, {"id": command_id, "command": command, "created_at": datetime.now(timezone.utc).isoformat()})
    return path


def ensure_agent_running(base_directory: Path, config_path: Path) -> bool:
    """Caption upgrade fail-closed: agent lama wajib mati sebelum versi baru boleh mengambil lock."""
    status = read_json_object(agent_status_path(base_directory))
    if agent_is_alive(base_directory):
        if str(status.get("app_version") or "") == APP_VERSION and str(status.get("app_fingerprint") or "") == APP_FINGERPRINT:
            return False
        try:
            old_pid = int(status.get("agent_pid") or 0)
        except (TypeError, ValueError):
            old_pid = 0
        write_agent_command(base_directory, "stop_agent")
        deadline = time.time() + 20
        while time.time() < deadline and (agent_is_alive(base_directory) or process_is_running(old_pid)):
            time.sleep(0.2)
        if process_is_running(old_pid):
            raise RuntimeError(f"Agent lama PID {old_pid} belum berhenti; versi baru dibatalkan agar tidak bentrok.")

    owner_pid = lock_owner_pid(base_directory)
    if owner_pid and process_is_running(owner_pid):
        raise RuntimeError(f"Lock masih dimiliki agent PID {owner_pid}; versi baru tidak dijalankan bersamaan.")

    command = [
        sys.executable,
        str(Path(__file__).resolve()),
        "--agent",
        "--data-dir",
        str(base_directory),
        "--config",
        str(config_path),
    ]
    kwargs: dict[str, Any] = {
        "stdin": subprocess.DEVNULL,
        "stdout": subprocess.DEVNULL,
        "stderr": subprocess.DEVNULL,
        "close_fds": True,
    }
    if os.name == "nt":
        kwargs["creationflags"] = 0x00000008 | 0x00000200 | 0x08000000  # DETACHED_PROCESS | NEW_PROCESS_GROUP | NO_WINDOW
    process = subprocess.Popen(command, **kwargs)
    deadline = time.time() + 12
    while time.time() < deadline:
        current = read_json_object(agent_status_path(base_directory))
        if (agent_is_alive(base_directory)
            and str(current.get("app_version") or "") == APP_VERSION
            and str(current.get("app_fingerprint") or "") == APP_FINGERPRINT):
            return True
        if process.poll() is not None:
            break
        time.sleep(0.2)
    raise RuntimeError("Agent versi baru tidak menghasilkan heartbeat; periksa debug\\xc3000s-agent.log.")


class AgentRuntime:
    """Caption agent: monitoring, webhook, antrean, dan log tetap hidup walau seluruh jendela UI ditutup."""

    def __init__(self, base_directory: Path, config_path: Path):
        self.base_directory = base_directory
        self.config_path = config_path
        self.state_directory = base_directory / ".state"
        self.runtime_state_path = self.state_directory / "xc3000s-operator-state.json"
        self.status_path = agent_status_path(base_directory)
        self.lock_path = self.state_directory / "xc3000s-agent.lock"
        self.commands_directory = self.state_directory / "commands"
        self.events_path = base_directory / "debug" / "xc3000s-events.jsonl"
        self.logger = setup_logging(base_directory, "xc3000s-agent.log", "bcm_xc3000s_agent")
        self.config = OperatorConfig.load(config_path)
        self.config.validate()
        self.runtime_state = RuntimeState.load(self.runtime_state_path, self.config)
        self.pending = PendingStore(self.state_directory / "pending-ui")
        self.monitor: Optional[XCMonitor] = None
        self.dispatcher: Optional[WebhookDispatcher] = None
        self.machine_heartbeat: Optional[MachineHeartbeat] = None
        self.capture_dispatcher: Optional[LatestCaptureDispatcher] = None
        self.stop_requested = False
        self.lock_fd: Optional[int] = None
        self.status_lock = threading.Lock()
        previous = read_json_object(self.status_path)
        saved_events = previous.get("recent_events") or []
        if not isinstance(saved_events, list):
            saved_events = []
        self.recent_events: deque[dict[str, Any]] = deque(
            (event for event in saved_events if isinstance(event, dict)),
            maxlen=250,
        )
        self.status: dict[str, Any] = {
            "agent_running": True,
            "app_version": APP_VERSION,
            "app_fingerprint": APP_FINGERPRINT,
            "agent_pid": os.getpid(),
            "monitor_status": "MEMULAI",
            "connection_status": "BELUM TERHUBUNG",
            "connection_detail": "Agent background sedang dimulai",
            "reader_detail": "Belum membaca sumber",
            "server_status": "BELUM DICEK",
            "queue_count": self.pending.count(),
            "width_cm": self.runtime_state.sheet_width_cm,
            "height_cm": self.runtime_state.sheet_height_cm,
            "machine_state": self.runtime_state.machine_state,
            "last_button": str(previous.get("last_button") or "—"),
            "last_event": str(previous.get("last_event") or "Belum ada event"),
            "recent_events": list(self.recent_events),
            "controls": previous.get("controls") or [],
            "capture_status": str(previous.get("capture_status") or "BELUM ADA"),
            "last_capture_at": str(previous.get("last_capture_at") or ""),
            "processing_percent": self.runtime_state.processing_percent,
            "processing_source": self.runtime_state.processing_source,
            "processing_elapsed_seconds": self.runtime_state.processing_elapsed_seconds,
            "selected_object_count": self.runtime_state.selected_object_count,
            "pierce_total": self.runtime_state.pierce_total,
            "completed_object_count": self.runtime_state.completed_object_count,
            "visual_part_total": self.runtime_state.visual_part_total,
            "visual_part_completed": self.runtime_state.visual_part_completed,
            "visual_part_active": self.runtime_state.visual_part_active,
            "visual_part_pending": self.runtime_state.visual_part_pending,
            "visual_counter_confidence": self.runtime_state.visual_counter_confidence,
            "shape_count_method": self.runtime_state.shape_count_method,
            "shape_count_estimated": self.runtime_state.shape_count_estimated,
            "last_control_action": self.runtime_state.last_control_action,
            "last_control_at": self.runtime_state.last_control_at,
            "control_history": self.runtime_state.control_history[-12:],
            "xc_connected": self.runtime_state.xc_connected,
            "connected_window_title": self.runtime_state.connected_window_title,
            "connected_window_width_px": self.runtime_state.connected_window_width_px,
            "connected_window_height_px": self.runtime_state.connected_window_height_px,
            "connected_window_process_id": self.runtime_state.connected_window_process_id,
            "connected_window_candidates": self.runtime_state.connected_window_candidates,
            "connected_window_strategy": self.runtime_state.connected_window_strategy,
        }
        self.config_mtime = self._config_mtime()

    def _config_mtime(self) -> float:
        try:
            return self.config_path.stat().st_mtime
        except OSError:
            return 0.0

    def acquire_lock(self) -> bool:
        """Caption single instance: file lock mencegah dua agent mengirim event yang sama."""
        self.state_directory.mkdir(parents=True, exist_ok=True)
        if self.lock_path.exists():
            owner_pid = lock_owner_pid(self.base_directory)
            if owner_pid and process_is_running(owner_pid):
                return False
            if agent_is_alive(self.base_directory):
                return False
            try:
                self.lock_path.unlink()
            except OSError:
                return False
        try:
            self.lock_fd = os.open(str(self.lock_path), os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            os.write(self.lock_fd, str(os.getpid()).encode("ascii"))
            return True
        except FileExistsError:
            return False

    def release_lock(self) -> None:
        if self.lock_fd is not None:
            os.close(self.lock_fd)
            self.lock_fd = None
        try:
            self.lock_path.unlink()
        except OSError:
            pass

    def _append_event_log(self, event: dict[str, Any]) -> None:
        """Caption histori lokal: JSONL dibatasi 5 MB dan tidak pernah memuat token webhook."""
        self.events_path.parent.mkdir(parents=True, exist_ok=True)
        try:
            if self.events_path.is_file() and self.events_path.stat().st_size > 5_000_000:
                archive = self.events_path.with_suffix(".jsonl.1")
                if archive.exists():
                    archive.unlink()
                self.events_path.replace(archive)
            with self.events_path.open("a", encoding="utf-8") as stream:
                stream.write(json.dumps(event, ensure_ascii=False) + "\n")
        except OSError as exc:
            self.logger.warning("Histori event lokal gagal ditulis: %s", exc)

    def notify(self, message: dict[str, Any]) -> None:
        """Caption status bersama: callback thread diringkas menjadi snapshot yang dapat dibuka ulang UI kapan saja."""
        kind = message.get("type")
        with self.status_lock:
            if kind == "monitor":
                self.status["monitor_status"] = message.get("status", "")
            elif kind == "connection":
                self.status["connection_status"] = message.get("status", "")
                self.status["connection_detail"] = message.get("detail", "")
            elif kind == "reader":
                self.status["reader_detail"] = message.get("detail", "")
            elif kind == "queue":
                self.status["queue_count"] = int(message.get("count") or 0)
            elif kind == "server":
                self.status["server_status"] = message.get("status", "")
                self.status["connection_detail"] = message.get("detail", self.status.get("connection_detail", ""))
            elif kind == "capture":
                self.status["capture_status"] = message.get("status", "")
                if message.get("captured_at"):
                    self.status["last_capture_at"] = message.get("captured_at", "")
            elif kind == "controls":
                self.status["controls"] = message.get("items") or []
                self.status["controls_message"] = message.get("message", "")
            elif kind == "dimension":
                self.status["width_cm"] = float(message.get("width_cm") or 0)
                self.status["height_cm"] = float(message.get("height_cm") or 0)
            elif kind == "progress":
                for key in (
                    "processing_percent", "processing_source", "selected_object_count", "pierce_total",
                    "completed_object_count", "visual_part_total", "visual_part_completed",
                    "visual_part_active", "visual_part_pending", "visual_counter_confidence",
                    "processing_elapsed_seconds", "shape_count_method", "shape_count_estimated",
                    "last_control_action", "last_control_at", "control_history", "xc_connected",
                    "connected_window_title", "connected_window_width_px", "connected_window_height_px",
                    "connected_window_process_id", "connected_window_candidates", "connected_window_strategy",
                ):
                    self.status[key] = message.get(key, self.status.get(key))
            elif kind == "event":
                event = dict(message)
                event["sync"] = "MENUNGGU"
                event["local_time"] = datetime.now().strftime("%H:%M:%S")
                self.recent_events.append(event)
                self.status["width_cm"] = float(message.get("width_cm") or self.status.get("width_cm") or 0)
                self.status["height_cm"] = float(message.get("height_cm") or self.status.get("height_cm") or 0)
                self.status["machine_state"] = message.get("machine_state", "")
                self.status["last_event"] = f"{message.get('event', '')} — {message.get('value', '')}"
                if message.get("event") in BUTTON_EVENTS:
                    self.status["last_button"] = str(message.get("event") or message.get("value") or "—").replace("_PRESSED", "")
                self._append_event_log(event)
            elif kind == "sync":
                event_id = message.get("event_id")
                for event in reversed(self.recent_events):
                    if event.get("event_id") == event_id:
                        event["sync"] = message.get("status", "")
                        break
                self.status["server_status"] = "TERHUBUNG" if message.get("status") in {"TERKIRIM", "DUPLIKAT"} else "TERTUNDA"
                self._append_event_log({
                    "type": "sync",
                    "event_id": event_id,
                    "status": message.get("status", ""),
                    "message": message.get("message", ""),
                    "local_time": datetime.now().isoformat(timespec="seconds"),
                })
            self.status["recent_events"] = list(self.recent_events)

    def _write_status(self) -> None:
        with self.status_lock:
            snapshot = dict(self.status)
            snapshot["heartbeat_epoch"] = time.time()
            snapshot["updated_at"] = datetime.now(timezone.utc).isoformat()
        write_json_atomic(self.status_path, snapshot)

    def _stop_components(self) -> None:
        if self.machine_heartbeat:
            self.machine_heartbeat.stop()
        if self.monitor:
            self.monitor.stop()
        if self.dispatcher:
            self.dispatcher.stop()
        if self.capture_dispatcher:
            self.capture_dispatcher.stop()

        if self.machine_heartbeat:
            self.machine_heartbeat.join(timeout=3)
            self.machine_heartbeat = None
        if self.monitor:
            self.monitor.join(timeout=3)
            self.monitor = None
        if self.dispatcher:
            self.dispatcher.join(timeout=3)
            self.dispatcher = None
        if self.capture_dispatcher:
            self.capture_dispatcher.join(timeout=3)
            self.capture_dispatcher = None

    def _heartbeat_payload(self) -> dict[str, Any]:
        """Caption relasi Dashboard: heartbeat membawa status dan JO aktif tanpa gambar atau log mentah."""
        return {
            "machine_name": self.config.machine_name,
            "machine_state": self.runtime_state.machine_state,
            "cut_session_id": self.runtime_state.cut_session_id,
            "external_key": self.runtime_state.cut_session_id,
            "source_file": self.runtime_state.current_file,
            "job_order_number": current_job_order(self.config, self.runtime_state),
            "last_event_type": self.runtime_state.last_event_type,
            "app_version": APP_VERSION,
            "processing_percent": self.runtime_state.processing_percent,
            "processing_source": self.runtime_state.processing_source,
            "processing_elapsed_seconds": self.runtime_state.processing_elapsed_seconds,
            "selected_object_count": self.runtime_state.selected_object_count,
            "pierce_total": self.runtime_state.pierce_total,
            "completed_object_count": self.runtime_state.completed_object_count,
            "visual_part_total": self.runtime_state.visual_part_total,
            "visual_part_completed": self.runtime_state.visual_part_completed,
            "visual_part_active": self.runtime_state.visual_part_active,
            "visual_part_pending": self.runtime_state.visual_part_pending,
            "visual_counter_confidence": self.runtime_state.visual_counter_confidence,
            "shape_count_method": self.runtime_state.shape_count_method,
            "shape_count_estimated": self.runtime_state.shape_count_estimated,
            "last_control_action": self.runtime_state.last_control_action,
            "last_control_at": self.runtime_state.last_control_at,
            "control_history": self.runtime_state.control_history[-12:],
            "xc_connected": self.runtime_state.xc_connected,
            "connected_window_title": self.runtime_state.connected_window_title,
            "connected_window_width_px": self.runtime_state.connected_window_width_px,
            "connected_window_height_px": self.runtime_state.connected_window_height_px,
            "connected_window_process_id": self.runtime_state.connected_window_process_id,
            "connected_window_candidates": self.runtime_state.connected_window_candidates,
            "connected_window_strategy": self.runtime_state.connected_window_strategy,
        }

    def _start_components(self) -> None:
        """Caption restart aman: config baru diterapkan tanpa menghentikan proses agent atau menghapus antrean."""
        self._stop_components()
        self.config = OperatorConfig.load(self.config_path)
        self.config.validate()
        self.runtime_state = RuntimeState.load(self.runtime_state_path, self.config)
        client = WebhookClient(self.config, self.base_directory)
        self.dispatcher = WebhookDispatcher(client, self.pending, lambda: bool(self.config.auto_sync), self.notify, self.logger)
        self.dispatcher.start()
        self.capture_dispatcher = LatestCaptureDispatcher(client, self.notify, self.logger)
        self.capture_dispatcher.start()
        self.monitor = XCMonitor(
            self.config,
            self.runtime_state,
            self.runtime_state_path,
            self.notify,
            self.dispatcher.submit,
            self.logger,
            self.capture_dispatcher.submit,
        )
        self.monitor.start()
        self.machine_heartbeat = MachineHeartbeat(client, self._heartbeat_payload, self.notify, self.logger)
        self.machine_heartbeat.start()
        self.config_mtime = self._config_mtime()

    def _process_commands(self) -> None:
        self.commands_directory.mkdir(parents=True, exist_ok=True)
        for path in sorted(self.commands_directory.glob("*.json"))[:20]:
            command = str(read_json_object(path).get("command") or "")
            try:
                if command == "inspect_controls" and self.monitor:
                    self.monitor.request_inspection()
                elif command in {"restart", "reload"}:
                    self._start_components()
                elif command == "test_server":
                    try:
                        response = WebhookClient(self.config, self.base_directory).health()
                        self.notify({"type": "server", "status": "TERHUBUNG", "detail": response.get("machine_api", "Webhook siap")})
                    except Exception as exc:  # noqa: BLE001
                        self.notify({"type": "server", "status": "GAGAL", "detail": str(exc)})
                elif command == "stop_agent":
                    self.stop_requested = True
            finally:
                try:
                    path.unlink()
                except OSError:
                    pass

    def run(self) -> int:
        if not self.acquire_lock():
            return 0
        self.logger.info("Agent background v%s dimulai (PID %s).", APP_VERSION, os.getpid())
        try:
            self._start_components()
            self._write_status()
            while not self.stop_requested:
                self._process_commands()
                if self._config_mtime() != self.config_mtime:
                    self.logger.info("Perubahan config terdeteksi; komponen dimuat ulang.")
                    self._start_components()
                if self.monitor and not self.monitor.is_alive():
                    self.logger.warning("Thread monitor berhenti; agent memulai ulang otomatis.")
                    self._start_components()
                self._write_status()
                time.sleep(1)
            return 0
        except Exception as exc:  # noqa: BLE001 - fatal agent tetap dicatat lokal dan status merah.
            self.logger.exception("Agent background berhenti karena error: %s", exc)
            with self.status_lock:
                self.status["monitor_status"] = "ERROR"
                self.status["connection_detail"] = str(exc)
            return 2
        finally:
            self._stop_components()
            with self.status_lock:
                self.status["agent_running"] = False
                self.status["monitor_status"] = "BERHENTI"
            self._write_status()
            self.release_lock()
            self.logger.info("Agent background berhenti.")


class OperatorApp:
    """Caption UI: layar utama memprioritaskan ukuran, tombol mesin, koneksi, dan event terakhir."""

    def __init__(self, root: Any, tk_module: Any, ttk_module: Any, dialogs: dict[str, Any], base_directory: Path, config_path: Path):
        self.root = root
        self.tk = tk_module
        self.ttk = ttk_module
        self.messagebox = dialogs["messagebox"]
        self.filedialog = dialogs["filedialog"]
        self.base_directory = base_directory
        self.config_path = config_path
        self.state_path = base_directory / ".state" / "xc3000s-operator-state.json"
        self.config = OperatorConfig.load(config_path)
        self.config.validate()
        self.state = RuntimeState.load(self.state_path, self.config)
        self.ui_queue: queue.Queue[dict[str, Any]] = queue.Queue()
        self.logger = setup_logging(base_directory)
        self.logger.addHandler(UiLogHandler(self.notify))
        self.event_rows: dict[str, str] = {}
        self.agent_event_signature = ""
        self.agent_controls_signature = ""
        self.agent_log_position = 0
        self._build_variables()
        self._build_style()
        self._build_layout()
        self.root.protocol("WM_DELETE_WINDOW", self.close)
        self.root.after(100, self._drain_messages)
        self.root.after(250, self._poll_agent_status)
        self.root.after(500, self.start_monitor if self.config.auto_start else lambda: None)

    def notify(self, message: dict[str, Any]) -> None:
        self.ui_queue.put(message)

    def _build_variables(self) -> None:
        """Caption binding: config dapat diedit tanpa menaruh token ke variabel persisten."""
        tk = self.tk
        self.connection_var = tk.StringVar(value="BELUM TERHUBUNG")
        self.connection_detail_var = tk.StringVar(value="Agent background sedang diperiksa")
        self.monitor_var = tk.StringVar(value="MEMERIKSA AGENT")
        self.reader_var = tk.StringVar(value="Belum membaca sumber")
        self.server_var = tk.StringVar(value="BELUM DICEK")
        self.queue_var = tk.StringVar(value="0")
        self.width_var = tk.StringVar(value=f"{self.state.sheet_width_cm:g}")
        self.height_var = tk.StringVar(value=f"{self.state.sheet_height_cm:g}")
        self.machine_state_var = tk.StringVar(value=self.state.machine_state)
        self.last_button_var = tk.StringVar(value="—")
        self.last_event_var = tk.StringVar(value="Belum ada event")
        self.auto_sync_var = tk.BooleanVar(value=self.config.auto_sync)
        self.auto_sync_enabled = bool(self.config.auto_sync)
        self.settings: dict[str, Any] = {
            "webhook_url": tk.StringVar(value=self.config.webhook_url),
            "machine_name": tk.StringVar(value=self.config.machine_name),
            "window_title_regex": tk.StringVar(value=self.config.window_title_regex),
            "source_mode": tk.StringVar(value=self.config.source_mode),
            "log_path": tk.StringVar(value=self.config.log_path),
            "poll_interval_ms": tk.StringVar(value=str(self.config.poll_interval_ms)),
            "sheet_width_cm": tk.StringVar(value=f"{self.config.sheet_width_cm:g}"),
            "sheet_height_cm": tk.StringVar(value=f"{self.config.sheet_height_cm:g}"),
            "customer_name": tk.StringVar(value=self.config.customer_name),
            "job_order_number": tk.StringVar(value=self.config.job_order_number),
            "material_owner": tk.StringVar(value=self.config.material_owner),
            "material_type": tk.StringVar(value=self.config.material_type),
            "thickness_mm": tk.StringVar(value=f"{self.config.thickness_mm:g}" if self.config.thickness_mm else ""),
            "token": tk.StringVar(value=""),
        }

    def _build_style(self) -> None:
        """Caption visual: kontras tinggi memudahkan operator membaca status dari jarak mesin."""
        self.root.title(f"{APP_NAME} v{APP_VERSION}")
        self.root.geometry("1180x760")
        self.root.minsize(980, 650)
        self.root.configure(bg="#0b1220")
        style = self.ttk.Style(self.root)
        style.theme_use("clam")
        style.configure(".", background="#111827", foreground="#e5e7eb", fieldbackground="#0f172a", bordercolor="#334155")
        style.configure("TFrame", background="#111827")
        style.configure("Card.TFrame", background="#172033", relief="flat")
        style.configure("TLabel", background="#111827", foreground="#e5e7eb", font=("Segoe UI", 10))
        style.configure("Title.TLabel", background="#0b1220", foreground="#f8fafc", font=("Segoe UI Semibold", 18))
        style.configure("Dim.TLabel", background="#172033", foreground="#38bdf8", font=("Segoe UI Semibold", 34))
        style.configure("MachineMetric.TLabel", background="#172033", foreground="#38bdf8", font=("Segoe UI Semibold", 22))
        style.configure("ButtonMetric.TLabel", background="#172033", foreground="#38bdf8", font=("Segoe UI Semibold", 25))
        style.configure("Metric.TLabel", background="#172033", foreground="#94a3b8", font=("Segoe UI", 10))
        style.configure("State.TLabel", background="#172033", foreground="#fbbf24", font=("Segoe UI Semibold", 15))
        style.configure("TButton", padding=(12, 8), font=("Segoe UI Semibold", 10))
        style.configure("Primary.TButton", background="#0284c7", foreground="white")
        style.map("Primary.TButton", background=[("active", "#0369a1")])
        style.configure("Treeview", background="#0f172a", foreground="#e5e7eb", fieldbackground="#0f172a", rowheight=26)
        style.configure("Treeview.Heading", background="#1e293b", foreground="#f8fafc")
        style.configure("TNotebook", background="#0b1220", borderwidth=0)
        style.configure("TNotebook.Tab", background="#1e293b", foreground="#cbd5e1", padding=(14, 8))
        style.map("TNotebook.Tab", background=[("selected", "#0284c7")], foreground=[("selected", "white")])

    def _build_layout(self) -> None:
        """Caption susunan: operasi harian di tab Monitor; setting dan detail kontrol dipisah untuk troubleshooting."""
        tk, ttk = self.tk, self.ttk
        header = tk.Frame(self.root, bg="#0b1220", padx=18, pady=14)
        header.pack(fill="x")
        ttk.Label(header, text=APP_NAME, style="Title.TLabel").pack(side="left")
        tk.Label(header, textvariable=self.monitor_var, bg="#1e293b", fg="#7dd3fc", padx=12, pady=6, font=("Segoe UI Semibold", 9)).pack(side="right")

        notebook = ttk.Notebook(self.root)
        notebook.pack(fill="both", expand=True, padx=16, pady=(0, 16))
        monitor_tab = ttk.Frame(notebook, padding=12)
        settings_tab = ttk.Frame(notebook, padding=14)
        debug_tab = ttk.Frame(notebook, padding=12)
        notebook.add(monitor_tab, text="Monitor Mesin")
        notebook.add(settings_tab, text="Konfigurasi")
        notebook.add(debug_tab, text="Debug pywinauto")
        self._build_monitor_tab(monitor_tab)
        self._build_settings_tab(settings_tab)
        self._build_debug_tab(debug_tab)

    def _metric_card(self, parent: Any, title: str, variable: Any, unit: str, column: int, value_style: str = "Dim.TLabel") -> None:
        card = self.ttk.Frame(parent, style="Card.TFrame", padding=16)
        card.grid(row=0, column=column, sticky="nsew", padx=(0 if column == 0 else 6, 6 if column < 3 else 0))
        self.ttk.Label(card, text=title, style="Metric.TLabel").pack(anchor="w")
        line = self.ttk.Frame(card, style="Card.TFrame")
        line.pack(anchor="w", pady=(8, 0))
        self.ttk.Label(line, textvariable=variable, style=value_style).pack(side="left")
        self.ttk.Label(line, text=unit, style="Metric.TLabel").pack(side="left", padx=(6, 0), pady=(20, 0))

    def _build_monitor_tab(self, parent: Any) -> None:
        ttk = self.ttk
        metrics = ttk.Frame(parent)
        metrics.pack(fill="x")
        for column in range(4):
            metrics.columnconfigure(column, weight=1)
        self._metric_card(metrics, "LEBAR PLAT TERDETEKSI", self.width_var, "cm", 0)
        self._metric_card(metrics, "PANJANG PLAT TERDETEKSI", self.height_var, "cm", 1)
        self._metric_card(metrics, "STATUS MESIN", self.machine_state_var, "", 2, "MachineMetric.TLabel")
        self._metric_card(metrics, "TOMBOL TERAKHIR", self.last_button_var, "", 3, "ButtonMetric.TLabel")

        status = ttk.Frame(parent, style="Card.TFrame", padding=14)
        status.pack(fill="x", pady=12)
        ttk.Label(status, text="Koneksi XC:", style="Metric.TLabel").grid(row=0, column=0, sticky="w")
        ttk.Label(status, textvariable=self.connection_var, style="State.TLabel").grid(row=0, column=1, sticky="w", padx=(8, 24))
        ttk.Label(status, text="Server:", style="Metric.TLabel").grid(row=0, column=2, sticky="w")
        ttk.Label(status, textvariable=self.server_var, style="State.TLabel").grid(row=0, column=3, sticky="w", padx=(8, 24))
        ttk.Label(status, text="Antrean:", style="Metric.TLabel").grid(row=0, column=4, sticky="w")
        ttk.Label(status, textvariable=self.queue_var, style="State.TLabel").grid(row=0, column=5, sticky="w", padx=(8, 0))
        ttk.Label(status, textvariable=self.connection_detail_var).grid(row=1, column=0, columnspan=6, sticky="w", pady=(8, 0))
        ttk.Label(status, textvariable=self.reader_var, style="Metric.TLabel").grid(row=2, column=0, columnspan=6, sticky="w", pady=(3, 0))

        actions = ttk.Frame(parent)
        actions.pack(fill="x", pady=(0, 10))
        ttk.Button(actions, text="Pastikan Agent Aktif", style="Primary.TButton", command=self.start_monitor).pack(side="left")
        ttk.Button(actions, text="Restart Pembacaan", command=self.restart_monitor).pack(side="left", padx=6)
        ttk.Button(actions, text="Tes Koneksi Server", command=self.test_server).pack(side="left", padx=6)
        ttk.Button(actions, text="Pindai Kontrol XC", command=self.inspect_controls).pack(side="left", padx=6)
        ttk.Button(actions, text="Tes Parser Lokal", command=self.test_parser).pack(side="left", padx=6)
        ttk.Checkbutton(actions, text="Kirim webhook otomatis", variable=self.auto_sync_var, command=self.toggle_auto_sync).pack(side="right")

        ttk.Label(parent, textvariable=self.last_event_var).pack(fill="x", pady=(0, 6))
        columns = ("time", "event", "value", "source", "sync")
        self.event_tree = ttk.Treeview(parent, columns=columns, show="headings", height=12)
        headings = {"time": "Waktu", "event": "Event", "value": "Nilai terdeteksi", "source": "Sumber", "sync": "Sinkron"}
        widths = {"time": 90, "event": 125, "value": 560, "source": 100, "sync": 105}
        for name in columns:
            self.event_tree.heading(name, text=headings[name])
            self.event_tree.column(name, width=widths[name], anchor="w", stretch=name == "value")
        self.event_tree.pack(fill="both", expand=True)

    def _setting_row(self, parent: Any, row: int, label: str, key: str, *, secret: bool = False, browse: bool = False) -> None:
        ttk = self.ttk
        ttk.Label(parent, text=label).grid(row=row, column=0, sticky="w", pady=5)
        entry = ttk.Entry(parent, textvariable=self.settings[key], show="•" if secret else "")
        entry.grid(row=row, column=1, sticky="ew", padx=(12, 6), pady=5)
        if browse:
            ttk.Button(parent, text="Pilih…", command=self.browse_log).grid(row=row, column=2, sticky="ew", pady=5)

    def _build_settings_tab(self, parent: Any) -> None:
        ttk = self.ttk
        parent.columnconfigure(0, weight=1)
        machine = ttk.LabelFrame(parent, text="Koneksi mesin dan Dashboard", padding=12)
        machine.grid(row=0, column=0, sticky="ew")
        machine.columnconfigure(1, weight=1)
        self._setting_row(machine, 0, "URL webhook", "webhook_url")
        self._setting_row(machine, 1, "Nama mesin", "machine_name")
        self._setting_row(machine, 2, "Pola judul XC", "window_title_regex")
        ttk.Label(machine, text="Sumber pembacaan").grid(row=3, column=0, sticky="w", pady=5)
        ttk.Combobox(machine, textvariable=self.settings["source_mode"], values=("pywinauto", "log_file", "hybrid"), state="readonly").grid(row=3, column=1, sticky="ew", padx=(12, 6), pady=5)
        self._setting_row(machine, 4, "File log fallback", "log_path", browse=True)
        self._setting_row(machine, 5, "Interval baca (ms)", "poll_interval_ms")
        self._setting_row(machine, 6, "Token baru", "token", secret=True)
        ttk.Label(machine, text="Token dikosongkan bila tidak ingin mengganti token lokal.", style="Metric.TLabel").grid(row=7, column=1, sticky="w", padx=(12, 6))

        job = ttk.LabelFrame(parent, text="Data plat/job aktif (opsional, server tetap dapat melengkapi dari No. JO)", padding=12)
        job.grid(row=1, column=0, sticky="ew", pady=12)
        job.columnconfigure(1, weight=1)
        self._setting_row(job, 0, "Lebar standar (cm)", "sheet_width_cm")
        self._setting_row(job, 1, "Panjang standar (cm)", "sheet_height_cm")
        self._setting_row(job, 2, "Nama pelanggan", "customer_name")
        self._setting_row(job, 3, "No. JO", "job_order_number")
        self._setting_row(job, 4, "Bahan dari siapa", "material_owner")
        self._setting_row(job, 5, "Jenis material", "material_type")
        self._setting_row(job, 6, "Tebal (mm)", "thickness_mm")

        actions = ttk.Frame(parent)
        actions.grid(row=2, column=0, sticky="ew")
        ttk.Button(actions, text="Simpan Konfigurasi", style="Primary.TButton", command=self.save_settings).pack(side="left")
        ttk.Button(actions, text="Buka Folder Debug", command=self.open_debug_folder).pack(side="left", padx=8)
        ttk.Label(actions, text="Agent menerapkan perubahan otomatis; UI boleh ditutup.", style="Metric.TLabel").pack(side="left", padx=10)

    def _build_debug_tab(self, parent: Any) -> None:
        ttk, tk = self.ttk, self.tk
        pane = ttk.Panedwindow(parent, orient="vertical")
        pane.pack(fill="both", expand=True)
        controls_frame = ttk.LabelFrame(pane, text="Kontrol UI Automation yang terbaca", padding=8)
        log_frame = ttk.LabelFrame(pane, text="Log aplikasi", padding=8)
        pane.add(controls_frame, weight=2)
        pane.add(log_frame, weight=1)
        self.control_tree = ttk.Treeview(controls_frame, columns=("type", "name", "automation_id"), show="headings")
        for name, title, width in (("type", "Tipe", 120), ("name", "Teks/Nama", 620), ("automation_id", "Automation ID", 220)):
            self.control_tree.heading(name, text=title)
            self.control_tree.column(name, width=width, stretch=name == "name")
        self.control_tree.pack(fill="both", expand=True)
        self.log_text = tk.Text(log_frame, bg="#07111f", fg="#cbd5e1", insertbackground="white", relief="flat", height=9, wrap="word", font=("Consolas", 9))
        self.log_text.pack(fill="both", expand=True)
        self.log_text.configure(state="disabled")

    def _config_from_form(self) -> OperatorConfig:
        """Caption validasi UI: nilai baru dibangun utuh sebelum config aktif disentuh."""
        values = {key: var.get().strip() for key, var in self.settings.items() if key != "token"}
        updated = OperatorConfig(**asdict(self.config))
        for key in ("webhook_url", "machine_name", "window_title_regex", "source_mode", "log_path", "customer_name", "job_order_number", "material_owner", "material_type"):
            setattr(updated, key, values[key])
        updated.poll_interval_ms = int(values["poll_interval_ms"])
        updated.sheet_width_cm = _number(values["sheet_width_cm"])
        updated.sheet_height_cm = _number(values["sheet_height_cm"])
        updated.thickness_mm = _number(values["thickness_mm"]) if values["thickness_mm"] else 0.0
        updated.auto_sync = bool(self.auto_sync_var.get())
        updated.validate()
        return updated

    def save_settings(self) -> None:
        try:
            updated = self._config_from_form()
            token = self.settings["token"].get().strip()
            if token:
                write_webhook_token(updated, self.base_directory, token)
                self.settings["token"].set("")
            updated.save(self.config_path)
            self.config = updated
            self.width_var.set(f"{updated.sheet_width_cm:g}")
            self.height_var.set(f"{updated.sheet_height_cm:g}")
            ensure_agent_running(self.base_directory, self.config_path)
            write_agent_command(self.base_directory, "reload")
            self.messagebox.showinfo(APP_NAME, "Konfigurasi tersimpan dan dikirim ke agent background.")
            self.logger.info("Konfigurasi operator diperbarui; token tidak dicatat di log.")
        except Exception as exc:  # noqa: BLE001 - pesan validasi ditampilkan langsung ke operator.
            self.messagebox.showerror(APP_NAME, str(exc))

    def start_monitor(self) -> None:
        try:
            self.config = self._config_from_form()
            self.config.save(self.config_path)
            started = ensure_agent_running(self.base_directory, self.config_path)
            if not started:
                write_agent_command(self.base_directory, "reload")
            self.monitor_var.set("MEMULAI AGENT" if started else "AGENT AKTIF")
            self.logger.info("Agent background %s.", "dimulai" if started else "sudah aktif")
        except Exception as exc:  # noqa: BLE001
            self.messagebox.showerror(APP_NAME, str(exc))

    def restart_monitor(self) -> None:
        """Caption pemulihan UI: restart hanya mengulang pembaca/webhook di agent, bukan mematikan agent persisten."""
        try:
            ensure_agent_running(self.base_directory, self.config_path)
            write_agent_command(self.base_directory, "restart")
            self.monitor_var.set("RESTART PEMBACAAN")
            self.logger.info("Perintah restart pembacaan dikirim ke agent.")
        except Exception as exc:  # noqa: BLE001
            self.messagebox.showerror(APP_NAME, str(exc))

    def test_server(self) -> None:
        ensure_agent_running(self.base_directory, self.config_path)
        write_agent_command(self.base_directory, "test_server")
        self.server_var.set("MEMERIKSA")

    def inspect_controls(self) -> None:
        ensure_agent_running(self.base_directory, self.config_path)
        write_agent_command(self.base_directory, "inspect_controls")
        self._append_log("Perintah inspeksi kontrol dikirim ke agent background.")

    def test_parser(self) -> None:
        try:
            summary = run_parser_self_test()
            self.messagebox.showinfo(APP_NAME, summary)
            self.logger.info(summary)
        except Exception as exc:  # noqa: BLE001
            self.messagebox.showerror(APP_NAME, str(exc))

    def toggle_auto_sync(self) -> None:
        self.auto_sync_enabled = bool(self.auto_sync_var.get())
        self.config.auto_sync = self.auto_sync_enabled
        try:
            self.config.save(self.config_path)
            ensure_agent_running(self.base_directory, self.config_path)
            write_agent_command(self.base_directory, "reload")
        except Exception as exc:  # noqa: BLE001
            self.logger.error("Status sinkronisasi gagal disimpan: %s", exc)

    def browse_log(self) -> None:
        selected = self.filedialog.askopenfilename(title="Pilih AheadLog/log.txt", filetypes=(("Log/Text", "*.txt *.log"), ("Semua file", "*.*")))
        if selected:
            self.settings["log_path"].set(selected)

    def open_debug_folder(self) -> None:
        directory = self.base_directory / "debug"
        directory.mkdir(parents=True, exist_ok=True)
        try:
            if os.name == "nt":
                os.startfile(str(directory))  # type: ignore[attr-defined]
            elif sys.platform == "darwin":
                subprocess.Popen(["open", str(directory)])
            else:
                subprocess.Popen(["xdg-open", str(directory)])
        except Exception as exc:  # noqa: BLE001
            self.messagebox.showerror(APP_NAME, f"Folder debug: {directory}\n{exc}")

    def _append_log(self, text: str) -> None:
        self.log_text.configure(state="normal")
        self.log_text.insert("end", text + "\n")
        lines = int(self.log_text.index("end-1c").split(".")[0])
        if lines > 1000:
            self.log_text.delete("1.0", f"{lines - 800}.0")
        self.log_text.see("end")
        self.log_text.configure(state="disabled")

    def _handle_ui_message(self, message: dict[str, Any]) -> None:
        kind = message.get("type")
        if kind == "monitor":
            self.monitor_var.set(message["status"])
        elif kind == "connection":
            self.connection_var.set(message["status"])
            self.connection_detail_var.set(message.get("detail", ""))
        elif kind == "reader":
            self.reader_var.set(message.get("detail", ""))
        elif kind == "server":
            self.server_var.set(message["status"])
            self.connection_detail_var.set(message.get("detail", ""))
        elif kind == "queue":
            self.queue_var.set(str(message["count"]))
        elif kind == "event":
            self.width_var.set(f"{float(message['width_cm']):g}")
            self.height_var.set(f"{float(message['height_cm']):g}")
            self.machine_state_var.set(message["machine_state"])
            if message["event"] in BUTTON_EVENTS:
                self.last_button_var.set(message["value"].replace("_PRESSED", ""))
            self.last_event_var.set(f"Event terakhir: {message['event']} — {message['value']}")
            event_id = message["event_id"]
            item = self.event_tree.insert("", 0, values=(datetime.now().strftime("%H:%M:%S"), message["event"], message["value"], message["source"], "MENUNGGU"))
            self.event_rows[event_id] = item
            children = self.event_tree.get_children()
            for old in children[250:]:
                self.event_tree.delete(old)
        elif kind == "dimension":
            self.width_var.set(f"{float(message['width_cm']):g}")
            self.height_var.set(f"{float(message['height_cm']):g}")
        elif kind == "sync":
            item = self.event_rows.get(message["event_id"])
            if item and self.event_tree.exists(item):
                values = list(self.event_tree.item(item, "values"))
                values[4] = message["status"]
                self.event_tree.item(item, values=values)
            self.server_var.set("TERHUBUNG" if message["status"] in {"TERKIRIM", "DUPLIKAT"} else "TERTUNDA")
        elif kind == "controls":
            self.control_tree.delete(*self.control_tree.get_children())
            for item in message.get("items", []):
                self.control_tree.insert("", "end", values=(item["type"], item["name"], item["automation_id"]))
            self._append_log(message.get("message", "Inspeksi selesai."))
        elif kind == "log":
            self._append_log(message["message"])

    def _render_agent_events(self, events: list[dict[str, Any]]) -> None:
        """Caption histori UI: membuka ulang jendela memulihkan event terakhir dari agent, bukan mulai dari layar kosong."""
        signature = hashlib.sha256(json.dumps(events, ensure_ascii=False, sort_keys=True).encode("utf-8")).hexdigest()
        if signature == self.agent_event_signature:
            return
        self.agent_event_signature = signature
        self.event_tree.delete(*self.event_tree.get_children())
        for event in reversed(events[-250:]):
            occurred = str(event.get("local_time") or event.get("occurred_at") or "")
            if "T" in occurred:
                occurred = occurred.split("T", 1)[1][:8]
            self.event_tree.insert("", "end", values=(
                occurred[:8],
                event.get("event", ""),
                event.get("value", ""),
                event.get("source", ""),
                event.get("sync", ""),
            ))

    def _render_agent_controls(self, controls: list[dict[str, Any]]) -> None:
        signature = hashlib.sha256(json.dumps(controls, ensure_ascii=False, sort_keys=True).encode("utf-8")).hexdigest()
        if signature == self.agent_controls_signature:
            return
        self.agent_controls_signature = signature
        self.control_tree.delete(*self.control_tree.get_children())
        for item in controls:
            self.control_tree.insert("", "end", values=(item.get("type", ""), item.get("name", ""), item.get("automation_id", "")))

    def _poll_agent_log(self) -> None:
        """Caption troubleshooting: log agent tetap tersimpan saat UI tutup dan dilanjutkan dari posisi terakhir saat UI buka."""
        path = self.base_directory / "debug" / "xc3000s-agent.log"
        try:
            size = path.stat().st_size
            if self.agent_log_position > size:
                self.agent_log_position = 0
            if self.agent_log_position == 0 and size > 30000:
                self.agent_log_position = size - 30000
            with path.open("rb") as stream:
                stream.seek(self.agent_log_position)
                contents = stream.read()
                self.agent_log_position = stream.tell()
            for line in contents.decode("utf-8", errors="replace").splitlines():
                self._append_log(line)
        except OSError:
            pass

    def _poll_agent_status(self) -> None:
        """Caption UI terpisah: seluruh layar mengikuti heartbeat agent tanpa memiliki thread monitoring sendiri."""
        status = read_json_object(agent_status_path(self.base_directory))
        alive = agent_is_alive(self.base_directory)
        if alive:
            self.monitor_var.set("AGENT BACKGROUND AKTIF")
            self.connection_var.set(str(status.get("connection_status") or "MENUNGGU"))
            self.connection_detail_var.set(str(status.get("connection_detail") or ""))
            self.reader_var.set(str(status.get("reader_detail") or ""))
            self.server_var.set(str(status.get("server_status") or "BELUM DICEK"))
            self.queue_var.set(str(status.get("queue_count") or 0))
            self.width_var.set(f"{float(status.get('width_cm') or self.config.sheet_width_cm):g}")
            self.height_var.set(f"{float(status.get('height_cm') or self.config.sheet_height_cm):g}")
            self.machine_state_var.set(str(status.get("machine_state") or "MENUNGGU"))
            self.last_button_var.set(str(status.get("last_button") or "—"))
            self.last_event_var.set("Event terakhir: " + str(status.get("last_event") or "Belum ada event"))
            self._render_agent_events(status.get("recent_events") or [])
            self._render_agent_controls(status.get("controls") or [])
        else:
            self.monitor_var.set("AGENT OFFLINE — MEMULIHKAN")
            try:
                ensure_agent_running(self.base_directory, self.config_path)
            except Exception as exc:  # noqa: BLE001 - UI tetap terbuka agar pesan startup dapat dibaca.
                self.connection_detail_var.set(str(exc))
        self._poll_agent_log()
        self.root.after(1000, self._poll_agent_status)

    def _drain_messages(self) -> None:
        try:
            while True:
                self._handle_ui_message(self.ui_queue.get_nowait())
        except queue.Empty:
            pass
        self.root.after(100, self._drain_messages)

    def close(self) -> None:
        """Caption close aman: hanya jendela UI ditutup; agent, webhook, antrean, dan log tetap berjalan."""
        self.logger.info("UI ditutup; agent background tetap berjalan.")
        self.root.destroy()


def run_parser_self_test() -> str:
    """Caption self-test: parser, ukuran, lifecycle, config, dan antrean diuji tanpa mesin/jaringan."""
    config = OperatorConfig(machine_name="SELF-TEST")
    state = RuntimeState()
    parser = XCLogParser(state, config.machine_name)
    samples = [
        (r"Identify graphics: C:\Jobs\JO-TEST-001.dxf", "FILE_LOADED"),
        ("Have select 7 object. Size: 1200,2400 mm", "SELECTION"),
        ("Estimate Processing Time: 10min Estimated Cut Time: 8min", "ESTIMATE"),
        ("Start->Pressed", "START"),
        ("Pause->Pressed", "PAUSE"),
        ("Start->Pressed", "START"),
        ("Cutting Time: 8min", "FINISH"),
    ]
    detected = []
    for line, expected in samples:
        event = parser.parse_line(line, "self_test")
        if event is None or event.event != expected:
            raise AssertionError(f"Parser gagal: {line} seharusnya {expected}.")
        detected.append(event.event)
    if (state.sheet_width_cm, state.sheet_height_cm) != (120.0, 240.0):
        raise AssertionError("Normalisasi 1200×2400 mm menjadi 120×240 cm gagal.")
    if state.last_event_type != "FINISH" or state.cutting_active:
        raise AssertionError("Lifecycle parser tidak berakhir di FINISH.")
    with tempfile.TemporaryDirectory(prefix="bcm-xc-selftest-") as directory:
        base = Path(directory)
        config_path = base / DEFAULT_CONFIG_NAME
        config.save(config_path)
        if "webhook_token" in config_path.read_text(encoding="utf-8") and "webhook_token_file" not in config_path.read_text(encoding="utf-8"):
            raise AssertionError("Secret tidak boleh tersimpan di config.")
        pending = PendingStore(base / ".state" / "pending-ui")
        sample_payload = {"event_id": "a" * 64, "event": "FINISH"}
        pending.put(sample_payload)
        if pending.count() != 1 or json.loads(pending.items()[0].read_text(encoding="utf-8"))["event"] != "FINISH":
            raise AssertionError("Antrean offline gagal menyimpan event.")
    # Caption console lama: output self-test sengaja ASCII agar Windows dengan
    # code page 437/1252 tidak gagal hanya karena simbol dekoratif.
    return "Self-test OK: " + " -> ".join(detected) + "; ukuran 120x240 cm; antrean aman."


def check_config(config_path: Path, base_directory: Path) -> str:
    """Caption check-config: operator membuktikan URL dan token terbaca tanpa mengirim webhook."""
    config = OperatorConfig.load(config_path)
    config.validate()
    if len(read_webhook_token(config, base_directory)) < 32:
        raise RuntimeError("Token webhook belum tersedia atau terlalu pendek.")
    return f"Config OK: mode={config.source_mode}, mesin={config.machine_name}, URL={config.webhook_url}"


def run_ui(base_directory: Path, config_path: Path) -> int:
    """Caption startup: tkinter diimpor hanya untuk mode UI agar self-test tetap dapat berjalan di server Linux."""
    try:
        import tkinter as tk
        from tkinter import filedialog, messagebox, ttk
    except ImportError as exc:
        print("Tkinter tidak tersedia. Gunakan Python Windows resmi atau build EXE.", file=sys.stderr)
        print(str(exc), file=sys.stderr)
        return 2
    try:
        root = tk.Tk()
        OperatorApp(root, tk, ttk, {"messagebox": messagebox, "filedialog": filedialog}, base_directory, config_path)
        root.mainloop()
        return 0
    except Exception as exc:  # noqa: BLE001 - startup harus memberi pesan yang dapat ditindak operator.
        try:
            messagebox.showerror(APP_NAME, str(exc))
        except Exception:  # noqa: BLE001
            pass
        print(f"Startup gagal: {exc}", file=sys.stderr)
        return 2


def main(argv: Optional[list[str]] = None) -> int:
    """Caption CLI: self-test/check-config memudahkan troubleshooting tanpa membuka UI atau menyentuh mesin."""
    configure_console_output()
    parser = argparse.ArgumentParser(description=APP_NAME)
    parser.add_argument("--config", help="Lokasi xc3000s.operator.json")
    parser.add_argument("--self-test", action="store_true", help="Uji parser dan antrean tanpa mesin/webhook")
    parser.add_argument("--check-config", action="store_true", help="Validasi config dan token tanpa mengirim webhook")
    parser.add_argument("--test-server", action="store_true", help="Uji URL/token tanpa membuat kartu galeri")
    parser.add_argument("--agent", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--ensure-agent", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--result-file", help=argparse.SUPPRESS)
    parser.add_argument("--data-dir", help=argparse.SUPPRESS)
    parser.add_argument("--agent-status", action="store_true", help="Tampilkan status agent background untuk troubleshooting")
    args = parser.parse_args(argv)
    base_directory = Path(args.data_dir).resolve() if args.data_dir else Path(__file__).resolve().parent
    config_path = Path(args.config).resolve() if args.config else base_directory / DEFAULT_CONFIG_NAME
    try:
        if args.self_test:
            print(run_parser_self_test())
            return 0
        if args.check_config:
            print(check_config(config_path, base_directory))
            return 0
        if args.test_server:
            config = OperatorConfig.load(config_path)
            config.validate()
            response = WebhookClient(config, base_directory).health()
            print("Server OK: " + str(response.get("machine_api", "Webhook siap")))
            return 0
        if args.ensure_agent:
            started = ensure_agent_running(base_directory, config_path)
            message = "Agent versi baru aktif." if started else "Agent versi yang sama sudah aktif."
            write_cli_result(args.result_file, True, message)
            emit_cli_message(message)
            return 0
        if args.agent:
            return AgentRuntime(base_directory, config_path).run()
        if args.agent_status:
            status = read_json_object(agent_status_path(base_directory))
            status["heartbeat_alive"] = agent_is_alive(base_directory)
            print(json.dumps(status, ensure_ascii=False, indent=2))
            return 0 if status["heartbeat_alive"] else 1
        return run_ui(base_directory, config_path)
    except Exception as exc:  # noqa: BLE001 - CLI memakai exit non-zero untuk automation operator.
        message = f"ERROR: {exc}"
        write_cli_result(args.result_file, False, message)
        emit_cli_message(message, error=True)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
