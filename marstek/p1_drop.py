# --- file: marstek/p1_drop.py ---
"""B2i: detect Marstek idle-with-import (lost P1 / CT) from the observe poller.

Homepower cannot read a Marstek CT register. The symptom rule is:
SOC > 14%, |battery| <= 50 W, Homepower P1 import >= 100 W, held 4 minutes,
and only in Self Consumption (no force-charge / forced override).
"""
from __future__ import annotations

import json
import sqlite3
import time
from datetime import datetime
from typing import Any, Dict, Optional

from marstek import registers

SETTING_KEY = "marstek_p1_drop_json"  # app_settings JSON: state, times, count, dismissed
HOLD_SEC = 240
SOC_MIN_EXCL = 14.0
GRID_IMPORT_MIN_W = 100
HEARTBEAT_STALE_SEC = 30

STATE_IDLE = "idle"
STATE_ACTIVE = "active"
STATE_RESOLVED = "resolved"


def empty_record() -> Dict[str, Any]:
    """Fresh persisted incident record."""
    return {
        "state": STATE_IDLE,
        "detected_ts": 0,
        "restored_ts": 0,
        "fault_count": 0,
        "dismissed": False,
    }


def parse_record(raw: str) -> Dict[str, Any]:
    """Parse app_settings JSON. Bad or empty input becomes an empty record."""
    text = (raw or "").strip()
    if not text:
        return empty_record()
    try:
        data = json.loads(text)
    except ValueError:
        return empty_record()
    if not isinstance(data, dict):
        return empty_record()
    rec = empty_record()
    state = str(data.get("state") or STATE_IDLE)
    if state not in (STATE_IDLE, STATE_ACTIVE, STATE_RESOLVED):
        state = STATE_IDLE
    rec["state"] = state
    rec["detected_ts"] = _as_int(data.get("detected_ts"))
    rec["restored_ts"] = _as_int(data.get("restored_ts"))
    rec["fault_count"] = max(0, _as_int(data.get("fault_count")))
    rec["dismissed"] = bool(data.get("dismissed"))
    return rec


def _as_int(value: Any) -> int:
    """Best-effort int; 0 on failure."""
    try:
        return int(value)
    except (TypeError, ValueError):
        return 0


def fmt_ui_ts(ts: int) -> str:
    """Banner / log timestamp: DD/MM/YYYY HH:MM local."""
    if ts <= 0:
        return "--/--/---- --:--"
    return datetime.fromtimestamp(ts).strftime("%d/%m/%Y %H:%M")


def rule_matches(
    soc_pct: Optional[float],
    battery_w: Optional[int],
    grid_w: Optional[int],
) -> bool:
    """True when the locked B2i symptom thresholds all hold on this sample."""
    if soc_pct is None or battery_w is None or grid_w is None:
        return False
    if float(soc_pct) <= SOC_MIN_EXCL:
        return False
    if abs(int(battery_w)) > int(registers.HOLD_DEADBAND_W):
        return False
    if int(grid_w) < GRID_IMPORT_MIN_W:
        return False
    return True


def inputs_suppressed(
    *,
    marstek_active: bool,
    link_ok: bool,
    p1_w: Optional[int],
    battery_w: Optional[int],
    soc_pct: Optional[float],
    work_mode: Optional[int],
    force_open: bool,
    forced_state: bool,
    pause_active: bool,
) -> bool:
    """True when B2i must not raise or keep an active fault (B2i.10-B2i.12)."""
    if not marstek_active:
        return True
    if pause_active:
        return True
    if not link_ok:
        return True
    if p1_w is None or battery_w is None or soc_pct is None:
        return True
    if force_open or forced_state:
        return True
    # hold_open is folded into force_open by the poller (B2j.9: suppress during Hold).
    if work_mode != 1:
        return True
    return False


class P1DropDetector:
    """In-memory hold timer plus persisted active/resolved incident."""

    def __init__(self) -> None:
        self.record: Dict[str, Any] = empty_record()
        self.hold_started_ts: Optional[int] = None
        self._loaded = False

    def load(self, raw: str) -> None:
        """Replace memory from warehouse JSON (PHP dismiss is visible next tick)."""
        self.record = parse_record(raw)
        self._loaded = True

    def on_process_start(self, now_ts: int) -> Optional[str]:
        """Poller death is a stale heartbeat: restore an incident left active."""
        if self.record.get("state") == STATE_ACTIVE:
            return self._restore(now_ts)
        self.hold_started_ts = None
        return None

    def tick(
        self,
        now_ts: int,
        *,
        marstek_active: bool,
        link_ok: bool,
        p1_w: Optional[int],
        battery_w: Optional[int],
        soc_pct: Optional[float],
        work_mode: Optional[int],
        force_open: bool,
        forced_state: bool,
        pause_active: bool,
    ) -> Optional[str]:
        """Advance one sample. Returns 'detect', 'restore', or None."""
        suppressed = inputs_suppressed(
            marstek_active=marstek_active,
            link_ok=link_ok,
            p1_w=p1_w,
            battery_w=battery_w,
            soc_pct=soc_pct,
            work_mode=work_mode,
            force_open=force_open,
            forced_state=forced_state,
            pause_active=pause_active,
        )
        matching = (not suppressed) and rule_matches(soc_pct, battery_w, p1_w)
        state = str(self.record.get("state") or STATE_IDLE)

        if not matching:
            self.hold_started_ts = None
            if state == STATE_ACTIVE:
                return self._restore(now_ts)
            return None

        if state == STATE_ACTIVE:
            self.hold_started_ts = None
            return None

        if self.hold_started_ts is None:
            self.hold_started_ts = now_ts
            return None
        if (now_ts - int(self.hold_started_ts)) < HOLD_SEC:
            return None
        return self._detect(now_ts)

    def _detect(self, now_ts: int) -> str:
        """Raise a new fault after a continuous 4-minute hold."""
        count = max(0, _as_int(self.record.get("fault_count"))) + 1
        self.record["state"] = STATE_ACTIVE
        self.record["detected_ts"] = now_ts
        self.record["restored_ts"] = 0
        self.record["fault_count"] = count
        self.record["dismissed"] = False
        self.hold_started_ts = None
        return "detect"

    def _restore(self, now_ts: int) -> str:
        """Mark the active fault resolved. Count stays until the operator presses X."""
        self.record["state"] = STATE_RESOLVED
        self.record["restored_ts"] = now_ts
        self.record["dismissed"] = False
        self.hold_started_ts = None
        return "restore"

    def warn_message(self) -> str:
        """system_logs WARN text at detect."""
        n = _as_int(self.record.get("fault_count"))
        detected = fmt_ui_ts(_as_int(self.record.get("detected_ts")))
        return (
            "B2i battery idle while grid importing. "
            f"Detected {detected}. Faults: {n}."
        )

    def success_message(self) -> str:
        """system_logs SUCCESS text at restore."""
        n = _as_int(self.record.get("fault_count"))
        detected = fmt_ui_ts(_as_int(self.record.get("detected_ts")))
        restored = fmt_ui_ts(_as_int(self.record.get("restored_ts")))
        return (
            "B2i resolved. Battery idle while grid was importing. "
            f"Detected {detected}. Restored {restored}. Faults: {n}."
        )


def ensure_system_logs(conn: sqlite3.Connection) -> None:
    """Create system_logs if logger.py has not run yet on this warehouse."""
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS system_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            first_seen TEXT,
            last_seen TEXT,
            status TEXT,
            message TEXT,
            count INTEGER DEFAULT 1
        )
        """
    )
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_logs_last_seen ON system_logs(last_seen)"
    )


def write_system_log(meter_db: str, status: str, message: str) -> bool:
    """Insert one system_logs row. No streak: logger SUCCESS would break it."""
    now_str = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            ensure_system_logs(conn)
            with conn:
                conn.execute(
                    """
                    INSERT INTO system_logs
                        (first_seen, last_seen, status, message, count)
                    VALUES (?, ?, ?, ?, 1)
                    """,
                    (now_str, now_str, status, message),
                )
        finally:
            conn.close()
        return True
    except sqlite3.Error:
        return False


def dumps_record(record: Dict[str, Any]) -> str:
    """Stable JSON for app_settings."""
    return json.dumps(record, separators=(",", ":"), sort_keys=True)


def now_ts() -> int:
    """Local epoch seconds."""
    return int(time.time())
