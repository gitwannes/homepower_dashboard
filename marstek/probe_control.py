#!/usr/bin/env python3
# --- file: marstek/probe_control.py ---
"""B2a Marstek force-charge probe CLI (analysis corpus + write-map discovery).

Stop the poller first (watchdog.sh stop). Single Modbus owner only.

Usage (ASCII):
  /volume1/web/run_python.sh marstek/probe_control.py status
  /volume1/web/run_python.sh marstek/probe_control.py ladder
  /volume1/web/run_python.sh marstek/probe_control.py failsafe-arm
  /volume1/web/run_python.sh marstek/probe_control.py charge-soc --goal 50
  /volume1/web/run_python.sh marstek/probe_control.py revert
  /volume1/web/run_python.sh marstek/probe_control.py discharge --export-guard-w 50
  /volume1/web/run_python.sh marstek/probe_control.py hold --risk charge

B2f.1 discharge and B2j hold: refuse unless watchdog.sh pause covers the whole probe.
Run ./watchdog.sh pause <minutes> first, then resume after the probe.

Primary control path (community Venus E / Duravolt): RS485 enable + force
mode/charge setpoint (42000 / 42010 / 42020). Do not also drive 43000.
"""
from __future__ import annotations

import argparse
import json
import math
import os
import signal
import sqlite3
import sys
import threading
import time
import traceback
import urllib.request
from collections import deque
from typing import Any, Callable, Deque, Dict, List, Optional, Tuple

_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

import site_config  # noqa: E402
from marstek import registers  # noqa: E402
from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError  # noqa: E402
from marstek.probe_store import ProbeCapture  # noqa: E402

_SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
LOCK_PATH = os.path.join(_SCRIPT_DIR, "poller.lock")
HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "poller.heartbeat")

# Pass bar for commanded charge vs observed Battery W L6 (charge = positive).
_W_ABS_TOL = 250.0
_W_REL_TOL = 0.35

# Goal SOC bounds shared with B2b product locks.
_SOC_MIN = 40.0
_SOC_MAX = 95.0

# B2f.1 discharge probe (operator locks 2026-12-09, docs/todo/phaseB-battery.md).
# Steps are 500 / 1000 / 2000 W only (2500 W dropped: sauna not used in tests).
DISCHARGE_STEPS_W: Tuple[int, ...] = (500, 1000, 2000)
# Setpoint stays this far below measured house load (house = solar + grid - battery).
DISCHARGE_MARGIN_W = 100
# Setpoint changes (both directions) are limited to this many W per period.
DISCHARGE_RAMP_MAX_W = 500
DISCHARGE_RAMP_PERIOD_S = 10.0
# Start gate and abort floor (hardware floor is 12 %).
DISCHARGE_SOC_START_PCT = 25.0
DISCHARGE_SOC_ABORT_PCT = 20.0
# Without P1 the export guard is blind: abort after this many consecutive misses.
DISCHARGE_P1_FAIL_LIMIT = 3
# P1 reader thread refresh period. A value older than the stale limit counts as a miss.
P1_READER_PERIOD_S = 1.0
DISCHARGE_P1_STALE_S = 3.0
# Guard reads only the battery power block (30001+) and SOC (34002) on most ticks.
DISCHARGE_GUARD_CHUNKS: Tuple[Tuple[int, int, bool], ...] = tuple(
    c for c in registers.READ_CHUNKS if c[0] in (30001, 34002)
)
# One full probe read (logging) every this many ticks; the rest use the guard chunks.
DISCHARGE_FULL_READ_EVERY = 10
# Pre-flight: wait this long for a P1 value before refusing to arm.
DISCHARGE_GATE_P1_WAIT_S = 5.0
# The pause window must outlast the planned probe by this margin.
DISCHARGE_PAUSE_MARGIN_S = 120.0
# Setpoint is quantized to this step (cap jitter still moves it one step at a time).
DISCHARGE_QUANT_W = 50
# The hold timer runs while the setpoint is within this many W of the cap. A 50 W cap
# wobble (run 15) must not restart a 60 s hold. Safety is unaffected: the guard checks every tick.
DISCHARGE_HOLD_BAND_W = 100
# House-load estimate: rolling median over this window (s), and minimum samples before a cap decision.
# Rises use the median (noise filter); drops use the raw estimate, so a load drop is followed at once.
DISCHARGE_HOUSE_WINDOW_S = 20.0
DISCHARGE_HOUSE_MIN_SAMPLES = 5
# Extra time allowed per step beyond ramp + hold before the step aborts.
DISCHARGE_STEP_SLACK_S = 120.0

# Shared with poller.py / watchdog.sh / failsafe_revert.py (same keys, same meaning).
FORCED_STATE_KEY = "marstek_forced_state"
PAUSE_PATH = os.path.join(_SCRIPT_DIR, "watchdog.pause")
# B2f.1 liveness for the watchdog. The probe rewrites this file every tick while it holds forced
# discharge. During a pause, the watchdog reverts only when the file is missing or older than the
# stale limit (a live probe must never be reverted underneath). Keep in step with watchdog.sh.
DISCHARGE_HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "probe_discharge.heartbeat")
DISCHARGE_HEARTBEAT_STALE_S = 30.0

# B2j Hold probe: candidate AC-idle write. Pass bar is the B1c Hold deadband.
HOLD_HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "probe_hold.heartbeat")
HOLD_DEADBAND_W = float(registers.HOLD_DEADBAND_W)
# Native Self Consumption step-up is about 90 s; do not score that lag as Hold.
HOLD_SETTLE_S = 90.0
HOLD_DEFAULT_S = 180.0
HOLD_PAUSE_MARGIN_S = 120.0
HOLD_RISKS: Tuple[str, ...] = ("charge", "discharge")


def _modbus_connect_fail_lines(host: str, exc: OSError) -> List[str]:
    """ASCII operator lines for a failed Modbus TCP connect. No traceback."""
    lines: List[str] = [f"REFUSE: Modbus connect {host}:502 failed: {exc}"]
    err_no = getattr(exc, "errno", None)
    # 111 Linux, 61 macOS, 10061 Windows.
    if isinstance(exc, ConnectionRefusedError) or err_no in (111, 61, 10061):
        lines.append(
            "Venus accepts one Modbus TCP session. "
            "Stop the other probe (failsafe-arm / hold / ...) or the poller, then retry."
        )
    return lines


def _log(msg: str) -> None:
    """ASCII-safe console line, prefixed with a local timestamp like poller.log."""
    stamp = time.strftime("%Y-%m-%d %H:%M:%S")
    line = f"{stamp} {msg}"
    print(line.encode("ascii", "replace").decode("ascii"), flush=True)


def _poller_seems_running() -> Tuple[bool, str]:
    """Detect observe poller via heartbeat age and/or lock PID."""
    reasons: List[str] = []
    try:
        with open(HEARTBEAT_PATH, "r", encoding="ascii", errors="replace") as fh:
            raw = fh.read().strip()
        hb = int(float(raw))
        age = time.time() - hb
        if age <= 30.0:
            reasons.append(f"heartbeat age {age:.0f}s <= 30s")
    except (OSError, ValueError):
        pass
    try:
        with open(LOCK_PATH, "r", encoding="ascii", errors="replace") as fh:
            pid_s = fh.read().strip()
        pid = int(pid_s)
        if pid > 0:
            if os.name == "nt":
                reasons.append(f"lock PID {pid} present")
            else:
                try:
                    os.kill(pid, 0)
                    reasons.append(f"lock PID {pid} alive")
                except OSError:
                    pass
    except (OSError, ValueError):
        pass
    if reasons:
        return True, "; ".join(reasons)
    return False, ""


def _load_settings() -> Tuple[Dict[str, str], str]:
    meter_db = site_config.resolve_db_path()
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        site_config.ensure_schema(conn)
        settings = site_config.load_settings(conn)
    finally:
        conn.close()
    return settings, meter_db


def _fetch_p1_w(p1_ip: str) -> Optional[int]:
    host = (p1_ip or "").strip()
    if not host:
        return None
    try:
        req = urllib.request.Request(f"http://{host}/api/v1/data")
        with urllib.request.urlopen(req, timeout=2.5) as resp:
            data = json.loads(resp.read().decode("utf-8"))
        if isinstance(data, dict) and "active_power_w" in data:
            return int(data["active_power_w"])
    except Exception:
        return None
    return None


def _ensure_connected(client: ModbusTcpClient) -> None:
    """Reconnect if a prior timeout closed the socket."""
    if client._sock is None:
        client.connect()


def _read_chunks(client: ModbusTcpClient, chunks: Tuple[Tuple[int, int, bool], ...]) -> Dict[int, int]:
    """Soft-fail read of (start, count, required) chunks into addr->raw map."""
    bucket: Dict[int, int] = {}
    for start, count, required in chunks:
        try:
            _ensure_connected(client)
            regs = client.read_holding_registers(start, count)
        except ModbusTcpError as exc:
            if required:
                raise
            _log(f"  soft-fail read {start}+{count}: {exc}")
            # Socket may be closed after timeout; reopen for next chunk.
            try:
                _ensure_connected(client)
            except (ModbusTcpError, OSError) as reconn_exc:
                _log(f"  reconnect after soft-fail failed: {reconn_exc}")
            continue
        for i, raw in enumerate(regs):
            bucket[start + i] = int(raw) & 0xFFFF
    return bucket


def _read_bucket(client: ModbusTcpClient) -> Dict[int, int]:
    """Full probe read plan (logging/analysis) into addr->raw map."""
    return _read_chunks(client, registers.PROBE_READ_CHUNKS)


def _decode(bucket: Dict[int, int], p1_grid_w: Optional[int]) -> Dict[str, Any]:
    ac_raw: Optional[float] = None
    batt_l6: Optional[float] = None
    if registers.REG_AC_POWER_W in bucket:
        ac_raw = float(registers.decode_i16(bucket[registers.REG_AC_POWER_W]))
        batt_l6 = float(registers.ac_power_to_l6(int(ac_raw)))
    soc: Optional[float] = None
    if registers.REG_SOC_PCT in bucket:
        soc = registers.decode_u16(bucket[registers.REG_SOC_PCT]) * registers.SCALE_SOC
    fault: Optional[int] = None
    if registers.REG_FAULT_CODE is not None and registers.REG_FAULT_CODE in bucket:
        fault = registers.decode_u16(bucket[registers.REG_FAULT_CODE])
    return {
        "soc_pct": soc,
        "battery_w_l6": batt_l6,
        "ac_raw_w": ac_raw,
        "work_mode": bucket.get(registers.REG_WORK_MODE),
        "rs485_control": bucket.get(registers.REG_RS485_CONTROL),
        "force_mode": bucket.get(registers.REG_FORCE_MODE),
        "force_charge_w": bucket.get(registers.REG_FORCE_CHARGE_W),
        "force_discharge_w": bucket.get(registers.REG_FORCE_DISCHARGE_W),
        "force_target_soc": bucket.get(registers.REG_FORCE_TARGET_SOC),
        "p1_grid_w": p1_grid_w,
        "fault_code": fault,
    }


def _charge_looks_ok(commanded_w: float, battery_w_l6: Optional[float]) -> Tuple[bool, str]:
    if battery_w_l6 is None:
        return False, "battery_w_l6 missing"
    # L6: charge positive.
    if commanded_w <= 0:
        ok = abs(float(battery_w_l6)) <= _W_ABS_TOL
        return ok, f"batt_l6={battery_w_l6:.0f}W vs cmd={commanded_w:.0f}W"
    lo = commanded_w * (1.0 - _W_REL_TOL) - _W_ABS_TOL
    # Allow some under-delivery; require clearly charging.
    if float(battery_w_l6) < max(100.0, lo * 0.5):
        return False, f"batt_l6={battery_w_l6:.0f}W too low for cmd={commanded_w:.0f}W"
    return True, f"batt_l6={battery_w_l6:.0f}W vs cmd={commanded_w:.0f}W"


class P1Reader:
    """B2f.1 latency fix: polls P1 in a background thread.

    The export guard reads the latest cached value, so a slow P1 fetch cannot delay
    the guard check. A value older than DISCHARGE_P1_STALE_S is reported as None.
    """

    def __init__(self, p1_ip: str, period_s: float = P1_READER_PERIOD_S) -> None:
        self._ip: str = p1_ip
        self._period: float = float(period_s)
        self._lock = threading.Lock()
        self._value: Optional[int] = None
        self._ts: float = 0.0
        self._halt = threading.Event()
        self._thread = threading.Thread(target=self._run, name="p1-reader", daemon=True)

    def start(self) -> None:
        self._thread.start()

    def stop(self) -> None:
        self._halt.set()
        # Bounded join: the HTTP fetch has its own 2.5 s timeout.
        self._thread.join(timeout=self._period + 5.0)

    def latest(self) -> Optional[int]:
        """Latest P1 watts, or None when unknown or stale."""
        with self._lock:
            if self._value is None or (time.time() - self._ts) > DISCHARGE_P1_STALE_S:
                return None
            return self._value

    def _run(self) -> None:
        while not self._halt.is_set():
            t0 = time.time()
            value = _fetch_p1_w(self._ip)
            with self._lock:
                self._value = value
                self._ts = time.time()
            wait_s = self._period - (time.time() - t0)
            if wait_s > 0:
                self._halt.wait(wait_s)


class ProbeSession:
    """One connected probe session with capture + optional auto-revert."""

    def __init__(
        self,
        client: ModbusTcpClient,
        capture: ProbeCapture,
        p1_ip: str,
        interval_s: float,
        leave_forced: bool = False,
    ) -> None:
        self.client = client
        self.capture = capture
        self.p1_ip = p1_ip
        self.interval_s = max(0.2, float(interval_s))
        self.leave_forced = bool(leave_forced)
        # Optional P1 source (discharge uses the P1Reader cache). None = fetch inline.
        self.p1_source: Optional[Callable[[], Optional[int]]] = None
        self.step = "init"
        self.commanded_w: Optional[float] = None
        self._stop = False
        self._reverted = False
        # Only auto-revert when this session actually armed force-charge writes.
        self._force_active = False

    def request_stop(self) -> None:
        self._stop = True

    def sample(self, step: Optional[str] = None, fast: bool = False) -> Dict[str, Any]:
        """One sample. fast=True reads only the guard chunks (battery power, SOC)."""
        if step:
            self.step = step
        bucket = _read_chunks(self.client, DISCHARGE_GUARD_CHUNKS) if fast else _read_bucket(self.client)
        p1 = self.p1_source() if self.p1_source is not None else _fetch_p1_w(self.p1_ip)
        decoded = _decode(bucket, p1)
        self.capture.add_sample(self.step, self.commanded_w, decoded, bucket)
        return decoded

    def event(
        self,
        kind: str,
        detail: str = "",
        addr: Optional[int] = None,
        value: Optional[int] = None,
    ) -> None:
        self.capture.add_event(self.step, kind, detail, addr, value)
        extra = f" addr={addr} value={value}" if addr is not None else ""
        _log(f"[{self.step}] {kind}: {detail}{extra}")

    def write_reg(self, addr: int, value: int, detail: str) -> None:
        self.client.write_single_register(addr, value)
        self.event("write", detail, addr=addr, value=value)

    def enable_force_charge(self, watts: int) -> None:
        """RS485 on -> charge setpoint -> force charge mode."""
        w = max(0, min(2500, int(watts)))
        _ensure_connected(self.client)
        self.write_reg(
            registers.REG_RS485_CONTROL,
            registers.RS485_ENABLE,
            "RS485 enable 0x55AA",
        )
        self.write_reg(registers.REG_FORCE_CHARGE_W, w, f"force charge setpoint {w}W")
        self.write_reg(
            registers.REG_FORCE_MODE,
            registers.FORCE_MODE_CHARGE,
            "force mode charge",
        )
        self.commanded_w = float(w)
        self._force_active = True
        self._reverted = False

    def revert_self_consumption(self) -> None:
        """Stop force, clear setpoints, disable RS485 (Self Consumption path)."""
        if self._reverted:
            return
        self.step = "revert"
        try:
            _ensure_connected(self.client)
            self.write_reg(
                registers.REG_FORCE_MODE,
                registers.FORCE_MODE_STOP,
                "force mode stop",
            )
            self.write_reg(registers.REG_FORCE_CHARGE_W, 0, "force charge setpoint 0")
            self.write_reg(
                registers.REG_FORCE_DISCHARGE_W, 0, "force discharge setpoint 0"
            )
            self.write_reg(
                registers.REG_RS485_CONTROL,
                registers.RS485_DISABLE,
                "RS485 disable 0x55BB",
            )
            # Best-effort: also set user work mode to self consumption.
            try:
                self.write_reg(
                    registers.REG_WORK_MODE, 1, "work_mode self consumption"
                )
            except ModbusTcpError as exc:
                self.event("note", f"work_mode write skipped: {exc}")
            self.commanded_w = 0.0
            self._force_active = False
            self._reverted = True
            self.event("pass", "revert sequence written")
        except ModbusTcpError as exc:
            self.event("fail", f"revert failed: {exc}")
            raise

    def sample_for(self, duration_s: float, step: str) -> List[Dict[str, Any]]:
        self.step = step
        end = time.time() + max(0.0, float(duration_s))
        rows: List[Dict[str, Any]] = []
        while not self._stop and time.time() < end:
            t0 = time.time()
            rows.append(self.sample())
            sleep_for = self.interval_s - (time.time() - t0)
            if sleep_for > 0 and not self._stop:
                time.sleep(sleep_for)
        return rows

    def evaluate_charge_window(self, commanded_w: float, rows: List[Dict[str, Any]]) -> bool:
        if not rows:
            self.event("fail", "no samples in charge window")
            return False
        # Use last third of samples as steady-state.
        slice_rows = rows[max(0, len(rows) * 2 // 3) :]
        ok_n = 0
        details: List[str] = []
        for r in slice_rows:
            ok, msg = _charge_looks_ok(commanded_w, r.get("battery_w_l6"))
            details.append(msg)
            if ok:
                ok_n += 1
        ratio = ok_n / float(len(slice_rows))
        summary = details[-1] if details else "n/a"
        if ratio >= 0.5:
            self.event("pass", f"charge window ok ratio={ratio:.2f} {summary}")
            return True
        self.event("fail", f"charge window fail ratio={ratio:.2f} {summary}")
        return False


def _install_signals(session: ProbeSession) -> None:
    def _handler(signum: int, _frame: Any) -> None:
        _log(f"signal {signum} -> stop")
        session.request_stop()

    for sig in (signal.SIGINT, signal.SIGTERM):
        try:
            signal.signal(sig, _handler)
        except (ValueError, OSError):
            pass


def cmd_status(session: ProbeSession) -> int:
    session.step = "status"
    d = session.sample()
    session.event(
        "note",
        "snapshot soc={soc} batt_l6={batt} mode={mode} rs485={rs} force={fm}/{fcw}".format(
            soc=d.get("soc_pct"),
            batt=d.get("battery_w_l6"),
            mode=d.get("work_mode"),
            rs=d.get("rs485_control"),
            fm=d.get("force_mode"),
            fcw=d.get("force_charge_w"),
        ),
    )
    return 0


def cmd_ladder(session: ProbeSession, low_w: int, high_w: int, hold_s: float) -> int:
    """500W then 2000W charge windows + revert. No kill-test."""
    ok_all = True
    session.step = "baseline"
    session.event("note", "baseline samples")
    session.sample_for(min(5.0, hold_s), "baseline")

    for watts, label in ((low_w, "charge_low"), (high_w, "charge_high")):
        session.step = label
        session.event("note", f"enable force charge {watts}W")
        try:
            session.enable_force_charge(watts)
        except ModbusTcpError as exc:
            session.event("fail", f"enable failed: {exc}")
            ok_all = False
            break
        rows = session.sample_for(hold_s, label)
        if not session.evaluate_charge_window(float(watts), rows):
            ok_all = False
            # Still try high after low fail? Stop on first fail to limit grid draw.
            break

    try:
        session.revert_self_consumption()
        session.sample_for(5.0, "post_revert")
    except ModbusTcpError:
        ok_all = False
    return 0 if ok_all else 1


def cmd_failsafe_arm(session: ProbeSession, watts: int) -> int:
    """Charge and wait until killed; leave forced (no auto-revert) for Q1.3 watch."""
    session.leave_forced = True
    session.step = "failsafe_arm"
    session.event(
        "note",
        "failsafe-arm: charging; kill this process and watch Venus; then run revert",
    )
    session.enable_force_charge(watts)
    while not session._stop:
        t0 = time.time()
        session.sample()
        sleep_for = session.interval_s - (time.time() - t0)
        if sleep_for > 0 and not session._stop:
            time.sleep(sleep_for)
    session.event("note", "stopped without revert (leave_forced)")
    return 0


def cmd_charge_soc(session: ProbeSession, goal: float, watts: int, timeout_s: float) -> int:
    if goal < _SOC_MIN or goal > _SOC_MAX:
        session.event("fail", f"goal SOC {goal} outside {_SOC_MIN}-{_SOC_MAX}")
        return 2
    session.step = "charge_soc"
    d0 = session.sample()
    soc0 = d0.get("soc_pct")
    session.event("note", f"start soc={soc0} goal={goal} watts={watts}")
    if soc0 is not None and float(soc0) >= float(goal):
        session.event("pass", "already at/above goal")
        return 0
    session.enable_force_charge(watts)
    end = time.time() + timeout_s
    reached = False
    while not session._stop and time.time() < end:
        t0 = time.time()
        d = session.sample()
        soc = d.get("soc_pct")
        if soc is not None and float(soc) >= float(goal):
            reached = True
            session.event("pass", f"reached soc={soc}")
            break
        sleep_for = session.interval_s - (time.time() - t0)
        if sleep_for > 0 and not session._stop:
            time.sleep(sleep_for)
    try:
        session.revert_self_consumption()
        session.sample_for(5.0, "post_revert")
    except ModbusTcpError:
        return 1
    if not reached:
        session.event("fail", "timeout or stop before goal")
        return 1
    return 0


def cmd_revert(session: ProbeSession) -> int:
    session.revert_self_consumption()
    session.sample_for(5.0, "post_revert")
    return 0


# ---------------------------------------------------------------------------
# B2f.1 discharge probe: pure helpers (unit-testable, no I/O).
# ---------------------------------------------------------------------------
def house_load_w(solar_w: float, p1_grid_w: float, battery_w_l6: float) -> float:
    """Raw house-load estimate: house = solar + grid - battery.

    battery_w_l6 is L6 signed (charge positive), so a discharge (negative) adds to house load.
    """
    return float(solar_w) + float(p1_grid_w) - float(battery_w_l6)


class HouseLoadWindow:
    """Rolling median of the raw house-load estimate (B2f.1).

    Smooths cap jitter from solar staleness and P1 / battery read skew. Each sample is
    stamped with the time it was taken; samples older than window_s are dropped.
    """

    def __init__(self, window_s: float, min_samples: int) -> None:
        """Create an empty window; median() returns None until min_samples are held."""
        self._window_s: float = float(window_s)
        self._min_samples: int = int(min_samples)
        self._items: Deque[Tuple[float, float]] = deque()

    def add(self, ts: float, value_w: float) -> None:
        """Record one raw house-load sample taken at ts (epoch seconds)."""
        self._items.append((float(ts), float(value_w)))
        self._prune(float(ts))

    def median(self, now: float) -> Optional[float]:
        """Median of the samples inside the window, or None if too few are held."""
        self._prune(float(now))
        if len(self._items) < self._min_samples:
            return None
        vals: List[float] = sorted(v for _, v in self._items)
        n = len(vals)
        mid = n // 2
        if n % 2:
            return vals[mid]
        return (vals[mid - 1] + vals[mid]) / 2.0

    def _prune(self, now: float) -> None:
        """Drop samples older than the window."""
        cutoff = now - self._window_s
        while self._items and self._items[0][0] < cutoff:
            self._items.popleft()


def ramp_next_w(current_w: int, desired_w: int, max_delta_w: int) -> int:
    """Move current toward desired by at most max_delta_w, in either direction."""
    delta = int(desired_w) - int(current_w)
    if abs(delta) <= max_delta_w:
        return int(desired_w)
    return int(current_w) + (max_delta_w if delta > 0 else -max_delta_w)


def ramp_time_s(from_w: int, to_w: int) -> float:
    """Seconds needed to ramp between two setpoints at the configured limit."""
    if int(from_w) == int(to_w):
        return 0.0
    steps = math.ceil(abs(int(to_w) - int(from_w)) / float(DISCHARGE_RAMP_MAX_W))
    return float(steps) * DISCHARGE_RAMP_PERIOD_S


def plan_duration_s(steps_w: Tuple[int, ...], hold_s: float) -> float:
    """Planned probe length: ramp + hold per step, then ramp down to zero."""
    total = 0.0
    prev = 0
    for target in steps_w:
        total += ramp_time_s(prev, int(target)) + float(hold_s)
        prev = int(target)
    return total + ramp_time_s(prev, 0)


def export_breach(p1_grid_w: Optional[int], guard_w: int) -> bool:
    """Grid export is negative (P1 import positive). Breach when export exceeds guard_w."""
    return p1_grid_w is not None and int(p1_grid_w) < -int(guard_w)


def hold_sample_ok(battery_w_l6: Optional[float]) -> Tuple[bool, str]:
    """True when L6 battery W is inside the B1c Hold deadband."""
    if battery_w_l6 is None:
        return False, "battery_w_l6 missing"
    batt = float(battery_w_l6)
    ok = abs(batt) <= HOLD_DEADBAND_W
    return ok, f"batt_l6={batt:.0f}W deadband=+/-{HOLD_DEADBAND_W:.0f}W"


def evaluate_hold_window(rows: List[Dict[str, Any]]) -> Tuple[bool, str]:
    """Pass only when every scored sample is inside the Hold deadband."""
    if not rows:
        return False, "no scored samples in hold window"
    bad: List[str] = []
    for row in rows:
        ok, msg = hold_sample_ok(row.get("battery_w_l6"))
        if not ok:
            bad.append(msg)
    if bad:
        return False, f"hold window fail n={len(rows)} first={bad[0]}"
    last = rows[-1].get("battery_w_l6")
    return True, f"hold window ok n={len(rows)} last_batt_l6={last}W"


class _DischargeAbort(Exception):
    """Safety abort: the probe reverts to Self Consumption and logs the reason."""

    def __init__(self, reason: str) -> None:
        super().__init__(reason)
        self.reason: str = reason


# ---------------------------------------------------------------------------
# B2f.1 discharge probe: I/O helpers (pause flag, forced-state record, solar).
# ---------------------------------------------------------------------------
def _pause_expiry() -> float:
    """Epoch expiry from watchdog.pause, or 0.0 when no pause flag is set."""
    try:
        with open(PAUSE_PATH, "r", encoding="ascii", errors="replace") as fh:
            return float(int(fh.read().strip()))
    except (OSError, ValueError):
        return 0.0


def _forced_state_raw(meter_db: str) -> Optional[str]:
    """Raw marstek_forced_state value from app_settings, or None when absent."""
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        row = conn.execute(
            "SELECT value FROM app_settings WHERE key = ?", (FORCED_STATE_KEY,)
        ).fetchone()
    finally:
        conn.close()
    return None if row is None else str(row[0])


def _write_forced_hold_record(meter_db: str) -> None:
    """Persist kind=force_hold BEFORE the first Hold write.

    A crash after this point is reverted by watchdog failsafe or poller startup.
    """
    record: Dict[str, Any] = {
        "kind": "force_hold",
        "intent_id": None,
        "charge_w": 0,
        "discharge_w": 0,
        "ts": int(time.time()),
        "pid": os.getpid(),
    }
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        with conn:
            conn.execute(
                "INSERT INTO app_settings (key, value) VALUES (?, ?) "
                "ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                (FORCED_STATE_KEY, json.dumps(record)),
            )
    finally:
        conn.close()


def _write_forced_discharge_record(meter_db: str, discharge_w: int) -> None:
    """Persist kind=force_discharge BEFORE the first discharge write.

    A crash after this point is reverted by watchdog failsafe or poller startup reconcile.
    """
    record: Dict[str, Any] = {
        "kind": "force_discharge",
        "intent_id": None,
        "charge_w": None,
        "discharge_w": int(discharge_w),
        "ts": int(time.time()),
        "pid": os.getpid(),
    }
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        with conn:
            conn.execute(
                "INSERT INTO app_settings (key, value) VALUES (?, ?) "
                "ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                (FORCED_STATE_KEY, json.dumps(record)),
            )
    finally:
        conn.close()


def _clear_forced_state_db(meter_db: str) -> None:
    """Delete the forced-state record. Call only after a verified revert."""
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        with conn:
            conn.execute("DELETE FROM app_settings WHERE key = ?", (FORCED_STATE_KEY,))
    finally:
        conn.close()


def _latest_solar_w(meter_db: str) -> int:
    """Latest logger solar_power (W), same source as poller._latest_solar_w.

    Missing solar counts as 0 (poller parity). A low house estimate lowers the
    cap, so this errs toward less discharge, not more export.
    """
    conn = sqlite3.connect(meter_db, timeout=10)
    try:
        row = conn.execute(
            "SELECT solar_power FROM readings ORDER BY id DESC LIMIT 1"
        ).fetchone()
    finally:
        conn.close()
    if row is None or row[0] is None:
        return 0
    return int(row[0])


# ---------------------------------------------------------------------------
# B2f.1 discharge probe: stepped run.
# ---------------------------------------------------------------------------
def _write_probe_heartbeat(path: str, now: float) -> None:
    """Write a probe heartbeat ("<epoch> <pid>") atomically. OSError propagates to the caller."""
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="ascii") as fh:
        fh.write(f"{now:.3f} {os.getpid()}\n")
    os.replace(tmp, path)


def _remove_probe_heartbeat(path: str) -> None:
    """Remove a probe heartbeat once that probe is done. Missing file means no live probe."""
    try:
        os.remove(path)
    except FileNotFoundError:
        pass
    except OSError as exc:
        _log(f"WARN: could not remove probe heartbeat {path}: {exc}")


def _write_discharge_heartbeat(now: float) -> None:
    """Write the discharge-probe heartbeat. OSError propagates to the caller."""
    _write_probe_heartbeat(DISCHARGE_HEARTBEAT_PATH, now)


def _remove_discharge_heartbeat() -> None:
    """Remove the discharge heartbeat once the probe is done."""
    _remove_probe_heartbeat(DISCHARGE_HEARTBEAT_PATH)


def _write_hold_heartbeat(now: float) -> None:
    """Write the Hold-probe heartbeat. OSError propagates to the caller."""
    _write_probe_heartbeat(HOLD_HEARTBEAT_PATH, now)


def _remove_hold_heartbeat() -> None:
    """Remove the Hold heartbeat once the probe is done."""
    _remove_probe_heartbeat(HOLD_HEARTBEAT_PATH)


def _discharge_step(
    session: ProbeSession,
    meter_db: str,
    target_w: int,
    hold_s: float,
    guard_w: int,
    pause_end: float,
    state: Dict[str, Any],
) -> bool:
    """Ramp the setpoint toward min(target, cap), then hold it.

    The cap uses the rolling median for rises and the raw estimate for drops (state["house"]).
    The hold timer runs while the setpoint is within DISCHARGE_HOLD_BAND_W of the cap.
    Returns True when the step completed. For target > 0, returns False when the
    cap leaves no headroom (desired 0), so the caller skips that step. For
    target 0 (ramp-down), returns True once the setpoint reaches 0.
    Raises _DischargeAbort on any safety condition.
    """
    session.step = f"discharge_{target_w}W"
    budget_s = ramp_time_s(int(state["sp"]), int(target_w)) + hold_s + DISCHARGE_STEP_SLACK_S
    deadline = time.time() + budget_s
    hold_started: Optional[float] = None
    p1_misses = 0
    step_t0 = time.time()
    ticks = 0
    while True:
        now = time.time()
        ticks += 1
        if session._stop:
            raise _DischargeAbort("stop requested")
        if pause_end and now >= pause_end:
            raise _DischargeAbort("maintenance pause expired during probe")
        if now > deadline:
            raise _DischargeAbort(f"step {target_w}W exceeded its time budget")
        # Liveness for the watchdog. A failed write aborts: the watchdog must not guess.
        try:
            _write_discharge_heartbeat(now)
        except OSError as exc:
            raise _DischargeAbort(f"heartbeat write failed: {exc}")

        # Full read on tick 1 and every DISCHARGE_FULL_READ_EVERY ticks; guard chunks otherwise.
        full_tick = (ticks % DISCHARGE_FULL_READ_EVERY) == 1
        d = session.sample(fast=not full_tick)
        soc = d.get("soc_pct")
        if soc is None:
            raise _DischargeAbort("SOC unknown")
        if float(soc) <= DISCHARGE_SOC_ABORT_PCT:
            raise _DischargeAbort(f"SOC {soc} at or below abort floor {DISCHARGE_SOC_ABORT_PCT}")

        p1 = d.get("p1_grid_w")
        if p1 is None:
            p1_misses += 1
            if p1_misses >= DISCHARGE_P1_FAIL_LIMIT:
                raise _DischargeAbort("P1 unreadable; export guard blind")
        else:
            p1_misses = 0
        if export_breach(p1, guard_w):
            raise _DischargeAbort(f"export breach: P1 {p1} W beyond guard {guard_w} W")

        current = int(state["sp"])
        desired = current
        known = False
        if p1 is not None and d.get("battery_w_l6") is not None:
            try:
                solar = _latest_solar_w(meter_db)
            except sqlite3.Error as exc:
                raise _DischargeAbort(f"solar read failed: {exc}")
            house_w = house_load_w(float(solar), float(p1), float(d["battery_w_l6"]))
            window: HouseLoadWindow = state["house"]
            window.add(now, house_w)
            smoothed = window.median(now)
            if smoothed is not None:
                # Drops follow the raw estimate (min), so a load drop lowers the cap at once.
                # Rises need the rolling median to confirm, so one noisy sample cannot raise it.
                cap = min(house_w, smoothed) - DISCHARGE_MARGIN_W
                quant = int(math.floor(cap / DISCHARGE_QUANT_W)) * DISCHARGE_QUANT_W
                desired = max(0, min(int(target_w), quant))
                known = True

        if desired != current and (now - float(state["last_change"])) >= DISCHARGE_RAMP_PERIOD_S:
            new_sp = ramp_next_w(current, desired, DISCHARGE_RAMP_MAX_W)
            session.write_reg(
                registers.REG_FORCE_DISCHARGE_W,
                new_sp,
                f"discharge setpoint {new_sp}W (step {target_w}W, cap-desired {desired}W)",
            )
            state["sp"] = new_sp
            state["last_change"] = now
            # Commanded power uses L6 sign: discharge is negative.
            session.commanded_w = -float(new_sp)

        sp_now = int(state["sp"])
        if known and desired <= 0:
            # No headroom: the setpoint must be exactly 0 (no band near zero, or a skipped
            # step could leave residual discharge). Ramp-down (target 0) completes here.
            if sp_now == desired:
                return int(target_w) <= 0
            hold_started = None
        elif known and abs(sp_now - desired) <= DISCHARGE_HOLD_BAND_W:
            # Hold timer runs inside the band; cap wobble within the band does not restart it.
            if hold_started is None:
                hold_started = now
            if now - hold_started >= hold_s:
                state["capped"] = desired < int(target_w)
                # Average loop time: shows whether Modbus reads still dominate the guard latency.
                state["loop_avg_s"] = (time.time() - step_t0) / float(max(1, ticks))
                return True
        else:
            # Outside the band, or no decision this tick (P1 / battery / window not ready).
            hold_started = None
        # Sleep only the rest of the period, so the tick costs max(interval, read time).
        wait_s = session.interval_s - (time.time() - now)
        if wait_s > 0:
            time.sleep(wait_s)


def _revert_and_verify_discharge(session: ProbeSession, meter_db: str) -> bool:
    """Revert to Self Consumption, read back, clear the record only when verified."""
    session.step = "discharge_revert"
    try:
        session.revert_self_consumption()
    except ModbusTcpError as exc:
        session.event("fail", f"revert write failed: {exc}; forced-state record kept")
        return False
    try:
        bucket = _read_bucket(session.client)
    except (ModbusTcpError, OSError) as exc:
        session.event("fail", f"readback failed: {exc}; forced-state record kept")
        return False
    checks: Dict[str, Tuple[Optional[int], int]] = {
        "42010 force_mode": (bucket.get(registers.REG_FORCE_MODE), registers.FORCE_MODE_STOP),
        "42021 discharge_w": (bucket.get(registers.REG_FORCE_DISCHARGE_W), 0),
        "42000 rs485": (bucket.get(registers.REG_RS485_CONTROL), registers.RS485_DISABLE),
        "43000 work_mode": (bucket.get(registers.REG_WORK_MODE), 1),
    }
    bad = [f"{name}={got} (want {want})" for name, (got, want) in checks.items() if got != want]
    if bad:
        session.event("fail", "readback mismatch: " + "; ".join(bad) + "; forced-state record kept")
        return False
    _clear_forced_state_db(meter_db)
    session.event("pass", "revert verified; forced-state record cleared")
    return True


def cmd_discharge(
    session: ProbeSession,
    meter_db: str,
    steps_w: Tuple[int, ...],
    hold_s: float,
    guard_w: int,
    pause_end: float,
) -> int:
    """Stepped forced discharge: ramp limit, house-load cap, export guard (B2f.1).

    Abort paths revert immediately (no ramp-down). Normal end ramps down to 0, then reverts.
    """
    session.step = "discharge_gate"
    d0 = session.sample()
    soc0 = d0.get("soc_pct")
    if soc0 is None or float(soc0) < DISCHARGE_SOC_START_PCT:
        session.event("fail", f"start gate: soc={soc0} below {DISCHARGE_SOC_START_PCT}%")
        return 2
    # Pre-flight (no writes yet): refuse if the grid already exports beyond the guard.
    # A run that aborts at setpoint 0 would otherwise look like a discharge failure.
    p1_pre: Optional[int] = None
    waits = int(DISCHARGE_GATE_P1_WAIT_S / 0.5)
    for _ in range(max(1, waits)):
        p1_pre = session.sample(fast=True).get("p1_grid_w")
        if p1_pre is not None:
            break
        time.sleep(0.5)
    if p1_pre is None:
        session.event("fail", "start gate: no P1 value; export guard cannot run")
        return 2
    if export_breach(p1_pre, guard_w):
        session.event(
            "fail",
            f"start gate: export already beyond guard before arming (P1 {p1_pre} W, guard {guard_w} W)",
        )
        return 2
    if _forced_state_raw(meter_db) is not None:
        session.event(
            "fail",
            "forced-state record already present; let failsafe or startup clear it first",
        )
        return 2

    # Heartbeat before the record, so the watchdog never sees a record without a live probe.
    try:
        _write_discharge_heartbeat(time.time())
    except OSError as exc:
        session.event("fail", f"heartbeat write failed before arming: {exc}")
        return 2
    # Record first: any crash after this point is reverted by failsafe or startup reconcile.
    _write_forced_discharge_record(meter_db, 0)
    session.event("note", "forced-state record written (force_discharge) before first write")
    session._force_active = True
    state: Dict[str, Any] = {
        "sp": 0,
        "last_change": time.time() - DISCHARGE_RAMP_PERIOD_S,
        "capped": False,
        # One window per run, so the median carries across steps.
        "house": HouseLoadWindow(DISCHARGE_HOUSE_WINDOW_S, DISCHARGE_HOUSE_MIN_SAMPLES),
    }
    outcome = 1
    try:
        session.step = "discharge_arm"
        session.write_reg(registers.REG_RS485_CONTROL, registers.RS485_ENABLE, "RS485 enable 0x55AA")
        session.write_reg(registers.REG_FORCE_DISCHARGE_W, 0, "discharge setpoint 0W")
        session.write_reg(
            registers.REG_FORCE_MODE, registers.FORCE_MODE_DISCHARGE, "force mode discharge"
        )
        for target in steps_w:
            session.event("note", f"step target {target}W hold {hold_s:.0f}s")
            if not _discharge_step(
                session, meter_db, int(target), hold_s, guard_w, pause_end, state
            ):
                session.event("note", f"step {target}W skipped: cap leaves no headroom")
                continue
            session.event(
                "pass",
                f"step {target}W held (setpoint {state['sp']}W, capped={state['capped']}, "
                f"loop_avg={state['loop_avg_s']:.2f}s)",
            )
        # Normal end: ramp down to zero, then revert.
        _discharge_step(session, meter_db, 0, 0.0, guard_w, pause_end, state)
        outcome = 0
    except _DischargeAbort as abort:
        session.event("fail", f"abort: {abort.reason}")
    except ModbusTcpError as exc:
        session.event("fail", f"modbus error: {exc}")

    revert_ok = _revert_and_verify_discharge(session, meter_db)
    # Removed after the revert. If the revert failed, the record stays and the missing heartbeat
    # lets the watchdog failsafe retry during the pause.
    _remove_discharge_heartbeat()
    return outcome if revert_ok else 1


def _hold_readback_armed(bucket: Dict[int, int]) -> Tuple[bool, str]:
    """Candidate Hold write must leave RS485 enabled and force mode at stop."""
    checks: Dict[str, Tuple[Optional[int], int]] = {
        "42000 rs485": (bucket.get(registers.REG_RS485_CONTROL), registers.RS485_ENABLE),
        "42010 force_mode": (bucket.get(registers.REG_FORCE_MODE), registers.FORCE_MODE_STOP),
        "42020 charge_w": (bucket.get(registers.REG_FORCE_CHARGE_W), 0),
        "42021 discharge_w": (bucket.get(registers.REG_FORCE_DISCHARGE_W), 0),
    }
    bad = [f"{name}={got} (want {want})" for name, (got, want) in checks.items() if got != want]
    if bad:
        return False, "hold arm readback mismatch: " + "; ".join(bad)
    return True, "hold arm readback ok"


def _revert_and_verify_hold(session: ProbeSession, meter_db: str) -> bool:
    """Revert to Self Consumption, read back, clear the Hold record only when verified."""
    session.step = "hold_revert"
    try:
        session.revert_self_consumption()
    except ModbusTcpError as exc:
        session.event("fail", f"revert write failed: {exc}; forced-state record kept")
        return False
    try:
        bucket = _read_bucket(session.client)
    except (ModbusTcpError, OSError) as exc:
        session.event("fail", f"readback failed: {exc}; forced-state record kept")
        return False
    checks: Dict[str, Tuple[Optional[int], int]] = {
        "42010 force_mode": (bucket.get(registers.REG_FORCE_MODE), registers.FORCE_MODE_STOP),
        "42021 discharge_w": (bucket.get(registers.REG_FORCE_DISCHARGE_W), 0),
        "42000 rs485": (bucket.get(registers.REG_RS485_CONTROL), registers.RS485_DISABLE),
        "43000 work_mode": (bucket.get(registers.REG_WORK_MODE), 1),
    }
    bad = [f"{name}={got} (want {want})" for name, (got, want) in checks.items() if got != want]
    if bad:
        session.event("fail", "readback mismatch: " + "; ".join(bad) + "; forced-state record kept")
        return False
    _clear_forced_state_db(meter_db)
    session.event("pass", "revert verified; forced-state record cleared")
    return True


def cmd_hold(
    session: ProbeSession,
    meter_db: str,
    risk: str,
    hold_s: float,
    pause_end: float,
) -> int:
    """B2j candidate Hold: RS485 enable + setpoints 0 + 42010=0, then score |battery|."""
    session.step = "hold_gate"
    baseline = session.sample()
    session.event(
        "note",
        "baseline risk={risk} soc={soc} batt_l6={batt} p1={p1} rs485={rs} force={fm}".format(
            risk=risk,
            soc=baseline.get("soc_pct"),
            batt=baseline.get("battery_w_l6"),
            p1=baseline.get("p1_grid_w"),
            rs=baseline.get("rs485_control"),
            fm=baseline.get("force_mode"),
        ),
    )
    if _forced_state_raw(meter_db) is not None:
        session.event(
            "fail",
            "forced-state record already present; let failsafe or startup clear it first",
        )
        return 2

    try:
        _write_hold_heartbeat(time.time())
    except OSError as exc:
        session.event("fail", f"heartbeat write failed before arming: {exc}")
        _remove_hold_heartbeat()
        return 2
    _write_forced_hold_record(meter_db)
    session.event("note", "forced-state record written (force_hold) before first write")
    session._force_active = True
    outcome = 1
    try:
        session.step = "hold_arm"
        session.write_reg(registers.REG_RS485_CONTROL, registers.RS485_ENABLE, "RS485 enable 0x55AA")
        session.write_reg(registers.REG_FORCE_CHARGE_W, 0, "force charge setpoint 0")
        session.write_reg(registers.REG_FORCE_DISCHARGE_W, 0, "force discharge setpoint 0")
        session.write_reg(registers.REG_FORCE_MODE, registers.FORCE_MODE_STOP, "force mode stop")
        session.commanded_w = 0.0
        armed = _read_bucket(session.client)
        ok_arm, arm_msg = _hold_readback_armed(armed)
        if not ok_arm:
            session.event("fail", arm_msg)
        else:
            session.event("pass", arm_msg)
            session.step = "hold_settle"
            settle_end = time.time() + HOLD_SETTLE_S
            score_end = time.time() + float(hold_s)
            scored: List[Dict[str, Any]] = []
            aborted = False
            while not session._stop and time.time() < score_end:
                if time.time() >= pause_end:
                    session.event("fail", "maintenance pause expired during Hold probe")
                    aborted = True
                    break
                try:
                    _write_hold_heartbeat(time.time())
                except OSError as exc:
                    session.event("fail", f"heartbeat write failed: {exc}")
                    aborted = True
                    break
                row = session.sample()
                now = time.time()
                if now >= settle_end:
                    session.step = "hold_score"
                    scored.append(row)
                sleep_for = session.interval_s
                if sleep_for > 0 and not session._stop:
                    time.sleep(sleep_for)
            if session._stop:
                session.event("fail", "Hold probe stopped before the window finished")
            elif aborted:
                pass
            else:
                ok_win, win_msg = evaluate_hold_window(scored)
                session.event("pass" if ok_win else "fail", win_msg)
                if ok_win:
                    outcome = 0
                    session.event(
                        "note",
                        f"risk={risk} run passed. Full B2j.4 PASS still needs the other risk run.",
                    )
    except ModbusTcpError as exc:
        session.event("fail", f"modbus error: {exc}")

    revert_ok = _revert_and_verify_hold(session, meter_db)
    _remove_hold_heartbeat()
    return outcome if revert_ok else 1


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(
        prog="probe_control.py",
        description="B2a Marstek force-charge probe (Modbus write + analysis capture)",
    )
    p.add_argument(
        "--interval",
        type=float,
        default=1.0,
        help="sample interval seconds (default 1.0; min ~0.2)",
    )
    p.add_argument(
        "--force",
        action="store_true",
        help="run even if poller heartbeat/lock looks live (unsafe)",
    )
    p.add_argument(
        "--hold-s",
        type=float,
        default=45.0,
        help="ladder charge hold seconds per step (default 45)",
    )
    p.add_argument("--low-w", type=int, default=500, help="ladder low charge W")
    p.add_argument("--high-w", type=int, default=2000, help="ladder high charge W")
    p.add_argument(
        "--timeout-s",
        type=float,
        default=3600.0,
        help="charge-soc max seconds (default 3600)",
    )
    sub = p.add_subparsers(dest="cmd", required=True)

    sub.add_parser("status", help="one baseline sample into capture")
    sub.add_parser("ladder", help="500W then 2000W charge + revert")
    sub.add_parser(
        "failsafe-arm",
        help="charge at low W until Ctrl+C/kill; leave forced (no revert)",
    )
    p_soc = sub.add_parser("charge-soc", help="charge at 2000W until goal SOC then revert")
    p_soc.add_argument(
        "--goal",
        type=float,
        required=True,
        help=f"goal SOC percent ({_SOC_MIN}-{_SOC_MAX})",
    )
    p_soc.add_argument("--watts", type=int, default=2000, help="charge watts (default 2000)")
    p_dis = sub.add_parser(
        "discharge",
        help="B2f.1 stepped discharge 500/1000/2000W, house-load capped, export guard",
    )
    p_dis.add_argument(
        "--export-guard-w",
        type=int,
        required=True,
        help="abort when grid export exceeds this many W (positive; 0 = any export aborts)",
    )
    p_dis.add_argument(
        "--discharge-hold-s",
        type=float,
        default=60.0,
        help="hold seconds at each step setpoint (default 60)",
    )
    p_hold = sub.add_parser(
        "hold",
        help="B2j candidate Hold: RS485 enable + 42010=0, score |battery| <= 50 W",
    )
    p_hold.add_argument(
        "--risk",
        required=True,
        choices=HOLD_RISKS,
        help="charge = sun / would-charge interval; discharge = house-load interval",
    )
    p_hold.add_argument(
        "--hold-probe-s",
        dest="hold_probe_s",
        type=float,
        default=HOLD_DEFAULT_S,
        help=f"Hold window seconds including {HOLD_SETTLE_S:.0f}s settle (default {HOLD_DEFAULT_S:.0f})",
    )
    sub.add_parser("revert", help="stop force + disable RS485 + self consumption")
    return p


def main(argv: Optional[List[str]] = None) -> int:
    args = build_parser().parse_args(argv)
    if args.cmd == "discharge":
        if args.force:
            _log("REFUSE: discharge does not accept --force; pause the poller instead.")
            return 2
        if int(args.export_guard_w) < 0:
            _log("REFUSE: --export-guard-w must be >= 0")
            return 2
    if args.cmd == "hold":
        if args.force:
            _log("REFUSE: hold does not accept --force; pause the poller instead.")
            return 2
        if float(args.hold_probe_s) <= HOLD_SETTLE_S:
            _log(
                f"REFUSE: --hold-probe-s must be > {HOLD_SETTLE_S:.0f}s settle "
                f"(got {float(args.hold_probe_s):.0f}s)"
            )
            return 2
    running, why = _poller_seems_running()
    if running and not args.force:
        _log(f"REFUSE: poller looks running ({why}). Stop it first, or pass --force.")
        _log("  ./marstek/watchdog.sh stop")
        return 2
    if args.cmd == "discharge":
        # The pause must outlast the whole probe so DSM ensure cannot restart the poller mid-run.
        remaining = _pause_expiry() - time.time()
        need = plan_duration_s(DISCHARGE_STEPS_W, float(args.discharge_hold_s))
        need += DISCHARGE_PAUSE_MARGIN_S
        if remaining < need:
            _log(
                f"REFUSE: maintenance pause has {max(0.0, remaining):.0f}s left; "
                f"discharge needs {need:.0f}s."
            )
            _log("  ./marstek/watchdog.sh pause <minutes>  (then probe, then ./marstek/watchdog.sh resume)")
            return 2
    if args.cmd == "hold":
        remaining = _pause_expiry() - time.time()
        need = float(args.hold_probe_s) + HOLD_PAUSE_MARGIN_S
        if remaining < need:
            _log(
                f"REFUSE: maintenance pause has {max(0.0, remaining):.0f}s left; "
                f"hold needs {need:.0f}s."
            )
            _log("  ./marstek/watchdog.sh pause <minutes>  (then probe, then ./marstek/watchdog.sh resume)")
            return 2

    settings, meter_db = _load_settings()
    host = (settings.get("marstek_ip") or "").strip()
    if not host:
        _log("REFUSE: marstek_ip empty in Settings")
        return 2
    try:
        unit_id = int(float((settings.get("marstek_unit_id") or "1").strip() or "1"))
    except ValueError:
        unit_id = 1
    p1_ip = (settings.get("p1_ip") or "").strip()
    if args.cmd == "discharge" and not p1_ip:
        _log("REFUSE: p1_ip empty in Settings; the export guard needs P1.")
        return 2

    capture = ProbeCapture(meter_db, _SCRIPT_DIR)
    run_id, export_dir = capture.start_run(
        host=host,
        unit_id=unit_id,
        cli_argv=list(sys.argv if argv is None else ["probe_control.py"] + list(argv)),
        interval_s=float(args.interval),
        notes=f"cmd={args.cmd}",
    )
    _log(f"probe run_id={run_id}")
    _log(f"db={capture.db_path}")
    _log(f"export={export_dir}")

    client = ModbusTcpClient(host, unit_id=unit_id, timeout_s=3.0)
    leave = args.cmd == "failsafe-arm"
    session = ProbeSession(
        client, capture, p1_ip, float(args.interval), leave_forced=leave
    )
    _install_signals(session)

    overall = "fail"
    kill_result = ""
    rc = 1
    p1_reader: Optional[P1Reader] = None
    try:
        try:
            client.connect()
        except OSError as exc:
            for line in _modbus_connect_fail_lines(host, exc):
                _log(line)
            capture.add_event("init", "fail", f"modbus connect failed: {exc}")
            if args.cmd == "status":
                _log("status failed: no control writes (no auto-revert)")
            overall = "error"
            rc = 2
            return rc
        capture.add_event("init", "note", f"connected {host}:502 unit={unit_id}")
        _log(f"connected {host}:502 unit={unit_id}")

        if args.cmd == "status":
            rc = cmd_status(session)
        elif args.cmd == "ladder":
            rc = cmd_ladder(session, int(args.low_w), int(args.high_w), float(args.hold_s))
        elif args.cmd == "failsafe-arm":
            rc = cmd_failsafe_arm(session, int(args.low_w))
            kill_result = "left_forced_on_exit"
        elif args.cmd == "charge-soc":
            rc = cmd_charge_soc(
                session, float(args.goal), int(args.watts), float(args.timeout_s)
            )
        elif args.cmd == "hold":
            rc = cmd_hold(
                session,
                meter_db,
                str(args.risk),
                float(args.hold_probe_s),
                _pause_expiry(),
            )
        elif args.cmd == "discharge":
            # P1 is polled in its own thread so the export guard never waits on the HTTP fetch.
            p1_reader = P1Reader(p1_ip)
            p1_reader.start()
            session.p1_source = p1_reader.latest
            rc = cmd_discharge(
                session,
                meter_db,
                DISCHARGE_STEPS_W,
                float(args.discharge_hold_s),
                int(args.export_guard_w),
                _pause_expiry(),
            )
        elif args.cmd == "revert":
            rc = cmd_revert(session)
        else:
            _log(f"unknown cmd {args.cmd}")
            rc = 2

        # Auto-revert only if this session armed force-charge (never on status).
        if (
            session._force_active
            and not session.leave_forced
            and not session._reverted
            and args.cmd != "status"
        ):
            try:
                session.revert_self_consumption()
            except ModbusTcpError as exc:
                _log(f"auto-revert failed: {exc}")
                rc = 1

        overall = "pass" if rc == 0 else ("fail" if rc == 1 else "error")
    except OSError as exc:
        for line in _modbus_connect_fail_lines(host, exc):
            _log(line)
        capture.add_event(session.step, "fail", f"modbus connect failed: {exc}")
        if session._force_active and not session.leave_forced:
            try:
                session.revert_self_consumption()
            except Exception as rev_exc:
                _log(f"revert after error failed: {rev_exc}")
        elif args.cmd == "status":
            _log("status failed: no control writes (no auto-revert)")
        overall = "error"
        rc = 1
    except Exception as exc:
        _log(f"ERROR: {exc}")
        traceback.print_exc()
        capture.add_event(session.step, "fail", f"exception: {exc}")
        # Never write control regs on read-only status; only unwind if we armed charge.
        if session._force_active and not session.leave_forced:
            try:
                session.revert_self_consumption()
            except Exception as rev_exc:
                _log(f"revert after error failed: {rev_exc}")
        elif args.cmd == "status":
            _log("status failed: no control writes (no auto-revert)")
        overall = "error"
        rc = 1
    finally:
        if p1_reader is not None:
            p1_reader.stop()
        try:
            client.close()
        except Exception:
            pass
        capture.finish_run(overall, kill_test_result=kill_result)
        _log(f"done status={overall} rc={rc}")
        _log(f"analyze: {export_dir}")
        _log(f"sqlite: {capture.db_path}")
    return rc


if __name__ == "__main__":
    sys.exit(main())
