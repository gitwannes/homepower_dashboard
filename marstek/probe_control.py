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

Primary control path (community Venus E / Duravolt): RS485 enable + force
mode/charge setpoint (42000 / 42010 / 42020). Do not also drive 43000.
"""
from __future__ import annotations

import argparse
import json
import os
import signal
import sqlite3
import sys
import time
import traceback
import urllib.request
from typing import Any, Dict, List, Optional, Tuple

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


def _log(msg: str) -> None:
    """ASCII-safe console line."""
    print(msg.encode("ascii", "replace").decode("ascii"), flush=True)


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


def _read_bucket(client: ModbusTcpClient) -> Dict[int, int]:
    """Soft-fail probe read plan into addr->raw map."""
    bucket: Dict[int, int] = {}
    for start, count, required in registers.PROBE_READ_CHUNKS:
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
        self.step = "init"
        self.commanded_w: Optional[float] = None
        self._stop = False
        self._reverted = False
        # Only auto-revert when this session actually armed force-charge writes.
        self._force_active = False

    def request_stop(self) -> None:
        self._stop = True

    def sample(self, step: Optional[str] = None) -> Dict[str, Any]:
        if step:
            self.step = step
        bucket = _read_bucket(self.client)
        p1 = _fetch_p1_w(self.p1_ip)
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
    sub.add_parser("revert", help="stop force + disable RS485 + self consumption")
    return p


def main(argv: Optional[List[str]] = None) -> int:
    args = build_parser().parse_args(argv)
    running, why = _poller_seems_running()
    if running and not args.force:
        _log(f"REFUSE: poller looks running ({why}). Stop it first, or pass --force.")
        _log("  ./marstek/watchdog.sh stop")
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
    try:
        client.connect()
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
