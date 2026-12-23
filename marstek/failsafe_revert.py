#!/usr/bin/env python3
# --- file: marstek/failsafe_revert.py ---
"""B2f.4 watchdog failsafe: revert Marstek forced state while the poller is dead or stale.

Called by watchdog.sh (ensure before a restart, and stop) only when app_settings
`marstek_forced_state` is set. Runs WITHOUT the poller process.

Steps: revert_self_consumption (force stop, setpoints 0, RS485 disable, work mode 1),
then read back 42010 (force mode) and 43000 (work mode) and print OK/FAIL.
On success the forced-state record is deleted, then leftover probe heartbeat
files (`probe_discharge.heartbeat`, `probe_hold.heartbeat`) are removed if present.
On any failure the record is kept, so the poller startup reconcile (B2f.5) retries.
The heartbeat is left in place on failure.

Output is plain ASCII on stdout; watchdog.sh appends it to poller.log.
Exit codes: 0 = nothing to do, or reverted; 1 = revert/readback failed (record kept);
2 = config or DB unavailable.
"""
from __future__ import annotations

import os
import sqlite3
import sys
from datetime import datetime
from typing import Dict, List, Optional

# Allow `python marstek/failsafe_revert.py` from repo root or Synology web root.
_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

import site_config  # noqa: E402
from marstek import control as msk_control  # noqa: E402
from marstek import registers  # noqa: E402
from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError  # noqa: E402

# Must match marstek/poller.py FORCED_STATE_KEY (B2f.3).
FORCED_STATE_KEY = "marstek_forced_state"
TAG = "[failsafe]"
BUSY_TIMEOUT_S = 10
# B2f.1: leftover after kill -9. Removed only after a successful failsafe clear.
_SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
DISCHARGE_HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "probe_discharge.heartbeat")
HOLD_HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "probe_hold.heartbeat")


def _stamp(msg: str) -> None:
    """One timestamped ASCII line on stdout (watchdog appends it to poller.log)."""
    print(f"{datetime.now().strftime('%Y-%m-%d %H:%M:%S')} {TAG} {msg}", flush=True)


def _read_forced_and_settings(meter_db: str) -> Optional[Dict[str, str]]:
    """Return {'forced': raw, 'marstek_ip': ..., 'marstek_unit_id': ...} or None when DB busy."""
    try:
        conn = sqlite3.connect(meter_db, timeout=BUSY_TIMEOUT_S)
        try:
            site_config.ensure_schema(conn)
            settings = site_config.load_settings(conn)
            row = conn.execute(
                "SELECT value FROM app_settings WHERE key = ? LIMIT 1", (FORCED_STATE_KEY,)
            ).fetchone()
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        _stamp(f"DB unavailable ({exc}); forced state not read")
        return None
    out: Dict[str, str] = {
        "forced": "" if row is None or row[0] is None else str(row[0]).strip(),
        "marstek_ip": (settings.get("marstek_ip") or "").strip(),
        "marstek_unit_id": (settings.get("marstek_unit_id") or "1").strip() or "1",
    }
    return out


def _unit_id(raw: str) -> int:
    """Same parsing as poller.py: default 1 on bad input."""
    try:
        return int(float(raw))
    except ValueError:
        return 1


def _clear_record(meter_db: str) -> bool:
    """Delete the forced-state record. False = DB busy; poller startup will reconcile."""
    try:
        conn = sqlite3.connect(meter_db, timeout=BUSY_TIMEOUT_S)
        try:
            with conn:
                conn.execute("DELETE FROM app_settings WHERE key = ?", (FORCED_STATE_KEY,))
        finally:
            conn.close()
        return True
    except sqlite3.OperationalError as exc:
        _stamp(f"WARN: could not clear forced state ({exc}); poller startup will reconcile")
        return False


def _remove_probe_heartbeat(path: str, label: str) -> None:
    """Remove one leftover probe heartbeat after a successful failsafe clear.

    Missing file is fine. A failed unlink is logged; the stale file is harmless.
    """
    try:
        os.remove(path)
        _stamp(f"removed leftover {label}")
    except FileNotFoundError:
        pass
    except OSError as exc:
        _stamp(f"WARN: could not remove {label} ({exc})")


def _remove_discharge_heartbeat() -> None:
    """Remove leftover discharge and Hold probe heartbeats after failsafe clear."""
    _remove_probe_heartbeat(DISCHARGE_HEARTBEAT_PATH, "probe_discharge.heartbeat")
    _remove_probe_heartbeat(HOLD_HEARTBEAT_PATH, "probe_hold.heartbeat")


def main() -> int:
    """Revert forced Modbus state when the record exists. Returns the process exit code."""
    meter_db = site_config.resolve_db_path()
    data = _read_forced_and_settings(meter_db)
    if data is None:
        return 2
    if not data["forced"]:
        _stamp("no forced state; nothing to do")
        return 0
    host = data["marstek_ip"]
    if not host:
        _stamp("forced state present but marstek_ip empty; cannot revert (record kept)")
        return 2
    unit_id = _unit_id(data["marstek_unit_id"])
    _stamp(f"forced state present ({data['forced']}); reverting via {host} unit={unit_id}")

    client = ModbusTcpClient(host, unit_id=unit_id, timeout_s=2.5)
    try:
        client.connect()
        msk_control.revert_self_consumption(client)
        mode_regs: List[int] = client.read_holding_registers(registers.REG_FORCE_MODE, 1)
        work_regs: List[int] = client.read_holding_registers(registers.REG_WORK_MODE, 1)
    except (ModbusTcpError, OSError) as exc:
        _stamp(f"FAIL revert: {exc}; forced state kept")
        return 1
    finally:
        client.close()

    force_mode = mode_regs[0] if mode_regs else None
    work_mode = work_regs[0] if work_regs else None
    if force_mode != registers.FORCE_MODE_STOP:
        _stamp(f"FAIL readback: force_mode 42010={force_mode} (expected 0); forced state kept")
        return 1
    if work_mode != 1:
        # Work-mode write is best-effort in revert_self_consumption; the force stop is the critical part.
        _stamp(f"WARN readback: work_mode 43000={work_mode} (expected 1)")
    _stamp(f"OK revert: force_mode 42010={force_mode} work_mode 43000={work_mode}")
    if _clear_record(meter_db):
        # Only after the record is gone. A failed clear keeps the heartbeat so a
        # later tick still sees stale heartbeat + record and retries.
        _remove_discharge_heartbeat()
    return 0


if __name__ == "__main__":
    sys.exit(main())
