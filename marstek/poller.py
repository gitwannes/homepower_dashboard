#!/usr/bin/env python3
# --- file: marstek/poller.py ---
"""B1 / B1c Marstek observe daemon: 1 s Modbus + 2 s P1 -> marstek_raw; minute snap for logger.

DSM (H2 / H3):
  Every 1m: /volume1/web/run_python.sh /volume1/web/logger.py -poll
  Every 1m: /volume1/web/marstek/watchdog.sh ensure
            (cold-start + restart if missing/stale HB file > 30s / orphans;
             empty marstek_ip = no start; no boot poller Task)
  CLI:      ./watchdog.sh status|start|stop|restart|ensure [-v]
  H3: health SoT = marstek/poller.heartbeat (not meter_history);
      sqlite locked/busy soft-fails (Ops5 .backup must not kill the daemon).
  H4: marstek_live_json / marstek_link_ok at most every 20 s or on meaningful change
      (SOC / battery W / power_state / link) so Ops5 .backup is not thrashed.
  H8: heartbeat file is written by a daemon thread (and at lock acquire) so a
      warehouse wait cannot age poller.heartbeat past the 30 s watchdog gate.

B1c: rich marstek_live_json for /marstek (pack energy, state, flows, daily counters).
B2b/B5: consumes marstek_intent force_charge (PHP UI) via Modbus write path from B2a.
B5: intent charge_w (500-2500); Pack %/h + max-discharge endurance in live JSON.
B6: marstek_samples_1s.solar_w from readings (~5 s); /marstek Live sliding graph.
B2d: charge-cycle open/close into marstek_charge_cycles (1 year retention).
B2f.3: forced-state record (app_settings marstek_forced_state) written BEFORE any forced write;
       a failed revert at goal keeps the intent open and retries (no silent completed).
B2f.5: startup reconcile of leftover forced state; SIGTERM/SIGINT revert Modbus state on exit.
       Watchdog failsafe (B2f.4) lives in failsafe_revert.py and reads the same record.
B2i: detect idle-with-import (lost Marstek P1 / CT) and persist banners + system_logs.
B2j: Hold intent (until-time or indefinite) via proven AC-idle write; B2i cancels modes.
"""
from __future__ import annotations

import json
import os
import signal
import sqlite3
import sys
import threading
import time
import traceback
import urllib.error
import urllib.request
from datetime import datetime
from typing import Any, Dict, List, Optional, Tuple

# Allow `python marstek/poller.py` from repo root or Synology web root.
_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

import site_config  # noqa: E402
from marstek import charge_cycles as msk_cycles  # noqa: E402
from marstek import control as msk_control  # noqa: E402
from marstek import p1_drop as msk_p1_drop  # noqa: E402
from marstek import registers  # noqa: E402
from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError  # noqa: E402
from marstek.schema import (  # noqa: E402
    ensure_raw_schema,
    ensure_warehouse_battery_schema,
    resolve_raw_db_path,
)

# Keep console ASCII-safe (Synology / Windows consoles).
_SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
LOCK_PATH = os.path.join(_SCRIPT_DIR, "poller.lock")
LOG_PATH = os.path.join(_SCRIPT_DIR, "poller.log")
# H3: watchdog health SoT (not meter_history.app_settings).
HEARTBEAT_PATH = os.path.join(_SCRIPT_DIR, "poller.heartbeat")
# B2f.7: maintenance pause flag written by `watchdog.sh pause <minutes>` (epoch expiry).
PAUSE_PATH = os.path.join(_SCRIPT_DIR, "watchdog.pause")
RAW_RETENTION_SEC = 30 * 24 * 3600
RAW_SOFT_CAP_BYTES = 2 * 1024 * 1024 * 1024  # 2 GiB
# B6 Live now graph needs near-1 s freshness; 20 s batch left a visible lag vs wall-clock axis.
BATCH_FLUSH_SEC = 1
HEARTBEAT_SEC = 5
PROBE_POLL_SEC = 1
# H4: warehouse live UI keys - not every Modbus tick (Ops5 .backup thrash).
LIVE_WAREHOUSE_SEC = 20.0
# Throttle repeated "database is locked" lines during Ops5 .backup windows.
_LOCK_LOG_INTERVAL_SEC = 60.0
_last_lock_log_ts = 0.0


def _log(msg: str) -> None:
    """Append one timestamped line to poller.log and echo the message to stdout.

    A failed file write is reported on stderr (ASCII) instead of being swallowed,
    so an unwritable log (permission / ownership / disk) cannot go silent unnoticed.
    """
    line = f"{datetime.now().strftime('%Y-%m-%d %H:%M:%S')} {msg}\n"
    try:
        with open(LOG_PATH, "a", encoding="ascii", errors="replace") as fh:
            fh.write(line)
            # Soft rotate ~2 MB
            if fh.tell() > 2_000_000:
                pass
    except OSError as exc:
        print(
            f"poller.log write failed ({LOG_PATH}): {exc}",
            file=sys.stderr,
            flush=True,
        )
    print(msg, flush=True)


def _is_db_locked(exc: BaseException) -> bool:
    """True for SQLite locked/busy that must not kill the observe loop (H3)."""
    import sqlite3

    if not isinstance(exc, sqlite3.OperationalError):
        return False
    msg = str(exc).lower()
    return "locked" in msg or "busy" in msg


def _log_db_locked(where: str, exc: BaseException) -> None:
    """Rate-limited locked/busy log (Ops5 can hold the warehouse for minutes)."""
    global _last_lock_log_ts
    now = time.time()
    if (now - _last_lock_log_ts) < _LOCK_LOG_INTERVAL_SEC:
        return
    _last_lock_log_ts = now
    _log(f"sqlite locked/busy at {where}: {exc} (soft-fail; loop continues)")


def _write_heartbeat_file() -> None:
    """Touch health SoT for watchdog (independent of meter_history locks)."""
    try:
        with open(HEARTBEAT_PATH, "w", encoding="ascii", errors="replace") as fh:
            fh.write(f"{int(time.time())}\n")
    except OSError as exc:
        _log(f"heartbeat file write failed: {exc}")


# H8: daemon thread keeps poller.heartbeat fresh while the main loop waits on
# meter_history (sqlite timeout=30). Watchdog STALE_SEC stays 30.
_HEARTBEAT_STOP = threading.Event()


def _heartbeat_thread_main() -> None:
    """Write poller.heartbeat every HEARTBEAT_SEC until process shutdown."""
    while not _HEARTBEAT_STOP.wait(HEARTBEAT_SEC):
        _write_heartbeat_file()


def _start_heartbeat_thread() -> None:
    """Write the first heartbeat now, then keep it fresh off the SQLite path."""
    _write_heartbeat_file()
    thread = threading.Thread(
        target=_heartbeat_thread_main,
        name="marstek-heartbeat",
        daemon=True,
    )
    thread.start()


def _live_warehouse_sig(
    sample: Optional[Dict[str, Any]], link_ok: bool
) -> Tuple[Any, ...]:
    """Signature for H4 on-change writes (SOC / battery W / power_state / link)."""
    if sample is None:
        return (link_ok, None, None, None)
    soc = sample.get("soc_pct")
    soc_r: Optional[float]
    try:
        soc_r = None if soc is None else round(float(soc), 1)
    except (TypeError, ValueError):
        soc_r = None
    batt_w = sample.get("ac_power_w")
    try:
        batt_i = None if batt_w is None else int(batt_w)
    except (TypeError, ValueError):
        batt_i = None
    return (link_ok, sample.get("power_state"), batt_i, soc_r)


def _should_write_live_warehouse(
    last_ts: float,
    last_sig: Optional[Tuple[Any, ...]],
    sample: Optional[Dict[str, Any]],
    link_ok: bool,
    now: float,
) -> Tuple[bool, Tuple[Any, ...]]:
    """True when 20 s elapsed or meaningful live fields changed (H4)."""
    sig = _live_warehouse_sig(sample, link_ok)
    if last_sig is None or sig != last_sig:
        return True, sig
    if (now - last_ts) >= LIVE_WAREHOUSE_SEC:
        return True, sig
    return False, sig


def _acquire_lock() -> Any:
    """Exclusive lockfile on the volume (PID only). Returns open fd or exits."""
    fd = open(LOCK_PATH, "w")
    try:
        if os.name == "nt":
            # Windows: best-effort single instance via exclusive create of sibling.
            fd.write(str(os.getpid()))
            fd.flush()
        else:
            import fcntl

            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            fd.write(str(os.getpid()))
            fd.flush()
    except (OSError, BlockingIOError):
        fd.close()
        print("marstek poller already running; exit.", flush=True)
        sys.exit(0)
    return fd


def _record_start(meter_db: str, reason: str) -> None:
    """Boot/start marker for /marstek (watchdog also writes on restart)."""
    now = str(int(time.time()))
    _set_setting(meter_db, "marstek_poller_last_restart_ts", now)
    _set_setting(meter_db, "marstek_poller_last_restart_reason", reason)


def _settings_bundle() -> Tuple[Dict[str, str], Dict[str, str], str]:
    """Load Settings from meter_history. Raises OperationalError if locked."""
    import sqlite3

    meter_db = site_config.resolve_db_path()
    conn = sqlite3.connect(meter_db, timeout=30)
    try:
        site_config.ensure_schema(conn)
        ensure_warehouse_battery_schema(conn)
        settings = site_config.load_settings(conn)
        stored = site_config.load_stored(conn)
    finally:
        conn.close()
    return settings, stored, meter_db


def _marstek_active(settings: Dict[str, str], stored: Dict[str, str]) -> bool:
    check = dict(settings)
    for key in site_config.INTEGRATION_ACTIVE_KEYS.values():
        if key not in stored:
            check.pop(key, None)
    return site_config.integration_active(check, "marstek")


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


def _latest_solar_w(meter_db: str) -> Optional[int]:
    """Last logger solar_power (W) from readings; None when absent."""
    import sqlite3

    try:
        conn = sqlite3.connect(meter_db, timeout=10)
        try:
            row = conn.execute(
                "SELECT solar_power FROM readings ORDER BY id DESC LIMIT 1"
            ).fetchone()
        finally:
            conn.close()
    except Exception:
        return None
    if row is None or row[0] is None:
        return None
    try:
        return int(row[0])
    except (TypeError, ValueError):
        return None


def _u32_energy(bucket: Dict[int, int], addr: int) -> Optional[float]:
    """Decode uint32 energy at addr/addr+1 when both regs present."""
    if addr not in bucket or (addr + 1) not in bucket:
        return None
    raw = registers.decode_u32(bucket[addr], bucket[addr + 1])
    return raw * registers.SCALE_ENERGY_KWH


def _set_setting(meter_db: str, key: str, value: str) -> bool:
    """Write app_settings. Soft-fails on locked/busy (H3). Returns False on skip."""
    import sqlite3

    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            site_config.ensure_schema(conn)
            with conn:
                conn.execute(
                    "INSERT INTO app_settings (key, value) VALUES (?, ?) "
                    "ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                    (key, value),
                )
        finally:
            conn.close()
        return True
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked(f"set_setting:{key}", exc)
            return False
        raise


def _get_setting(meter_db: str, key: str, strict: bool = False) -> str:
    """Read one app_settings value. strict=True re-raises locked/busy (no silent "")."""
    import sqlite3

    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            site_config.ensure_schema(conn)
            row = conn.execute(
                "SELECT value FROM app_settings WHERE key = ? LIMIT 1", (key,)
            ).fetchone()
            return "" if row is None or row[0] is None else str(row[0])
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc) and not strict:
            _log_db_locked(f"get_setting:{key}", exc)
            return ""
        raise


# B2f.3: app_settings key for the forced-state record. Written BEFORE any forced Modbus
# write; deleted only after a verified revert. Watchdog failsafe (B2f.4) and startup
# reconcile (B2f.5) use it to decide what to revert.
FORCED_STATE_KEY = "marstek_forced_state"


def _delete_setting(meter_db: str, key: str) -> bool:
    """Delete one app_settings row. Soft-fails on locked/busy; False = still present."""
    import sqlite3

    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            site_config.ensure_schema(conn)
            with conn:
                conn.execute("DELETE FROM app_settings WHERE key = ?", (key,))
        finally:
            conn.close()
        return True
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked(f"delete_setting:{key}", exc)
            return False
        raise


def _set_forced_state(
    meter_db: str, kind: str, intent_id: Optional[int], charge_w: Optional[int]
) -> bool:
    """Persist forced-state BEFORE a forced write. False = not persisted; skip the write."""
    record = {
        "kind": kind,
        "intent_id": intent_id,
        "charge_w": charge_w,
        "ts": int(time.time()),
        "pid": os.getpid(),
    }
    return _set_setting(meter_db, FORCED_STATE_KEY, json.dumps(record))


def _clear_forced_state(meter_db: str) -> bool:
    """Remove forced-state after a verified revert. False = still present (safe to retry)."""
    return _delete_setting(meter_db, FORCED_STATE_KEY)


def _get_forced_state(meter_db: str) -> Optional[Dict[str, Any]]:
    """Parsed forced-state record or None. Strict: raises on locked DB (no guessing)."""
    raw = _get_setting(meter_db, FORCED_STATE_KEY, strict=True).strip()
    if not raw:
        return None
    try:
        data = json.loads(raw)
    except ValueError:
        return {"kind": "unknown", "raw": raw}
    if isinstance(data, dict):
        return data
    return {"kind": "unknown", "raw": raw}


def _forced_state_present(meter_db: str) -> bool:
    """True when a forced-state record exists. Lock-safe: unknown counts as present (conservative)."""
    try:
        return bool(_get_setting(meter_db, FORCED_STATE_KEY, strict=True).strip())
    except sqlite3.OperationalError:
        return True


def _read_sample(client: ModbusTcpClient) -> Dict[str, Any]:
    """One observe sample from Modbus; keys match marstek_samples_1s / diag / live JSON."""
    bucket: Dict[int, int] = {}
    for start, count, required in registers.READ_CHUNKS:
        try:
            regs = client.read_holding_registers(start, count)
        except ModbusTcpError:
            if required:
                raise
            continue
        for i, val in enumerate(regs):
            bucket[start + i] = val

    if registers.REG_AC_POWER_W not in bucket or registers.REG_SOC_PCT not in bucket:
        raise ModbusTcpError("Required AC power / SOC registers missing.")

    ac_raw = registers.decode_i16(bucket.get(registers.REG_AC_POWER_W, 0))
    dc_raw = registers.decode_i16(bucket.get(registers.REG_BATTERY_POWER_W, 0))
    ac_l6 = registers.ac_power_to_l6(ac_raw)
    dc_l6 = registers.ac_power_to_l6(dc_raw)

    soc_raw = registers.decode_u16(bucket.get(registers.REG_SOC_PCT, 0))
    soc = soc_raw * registers.SCALE_SOC

    batt_v = None
    if registers.REG_BATT_V in bucket:
        batt_v = registers.decode_u16(bucket[registers.REG_BATT_V]) * registers.SCALE_BATT_V
    batt_a = None
    if registers.REG_BATT_I in bucket:
        batt_a = registers.decode_i16(bucket[registers.REG_BATT_I]) * registers.SCALE_BATT_I

    capacity_raw = None
    if registers.REG_CAPACITY_KWH in bucket:
        capacity_raw = (
            registers.decode_u16(bucket[registers.REG_CAPACITY_KWH])
            * registers.SCALE_CAPACITY_KWH
        )
    capacity_kwh, capacity_source = registers.normalize_capacity_kwh(capacity_raw)
    energy = registers.pack_energy_from_soc(soc, capacity_kwh)

    chg = _u32_energy(bucket, registers.REG_TOTAL_CHG_KWH)
    dis = _u32_energy(bucket, registers.REG_TOTAL_DIS_KWH)
    daily_chg = _u32_energy(bucket, registers.REG_DAILY_CHG_KWH)
    daily_dis = _u32_energy(bucket, registers.REG_DAILY_DIS_KWH)
    monthly_chg = _u32_energy(bucket, registers.REG_MONTHLY_CHG_KWH)
    monthly_dis = _u32_energy(bucket, registers.REG_MONTHLY_DIS_KWH)

    # B2c.13: display RTE capped at 100%; flag when EMS lifetime counters invert.
    ems_counters_inconsistent = (
        chg is not None and dis is not None and float(dis) > float(chg)
    )
    rte_pct: Optional[float] = None
    if chg is not None and dis is not None and chg > 0:
        rte_pct = round(min(100.0, 100.0 * float(dis) / float(chg)), 1)

    # B4 / B2c.13b: lifetime round-trip loss (not still stored as usable above 12% floor).
    roundtrip_lost_kwh: Optional[float] = None
    usable_for_loss = energy.get("usable_kwh")
    if chg is not None and dis is not None and usable_for_loss is not None:
        roundtrip_lost_kwh = round(max(0.0, float(chg) - float(dis) - float(usable_for_loss)), 3)

    # B5: usable-SOC %/h and endurance at max discharge (2500 W).
    soc_rate = registers.soc_rate_pct_per_h(ac_l6, capacity_kwh)
    endurance_min = registers.max_discharge_endurance_minutes(energy.get("usable_kwh"), 2500.0)
    endurance_hhmm = msk_control.format_endurance_hhmm(endurance_min)

    cells: List[float] = []
    for i in range(registers.REG_CELL_COUNT):
        raw = bucket.get(registers.REG_CELL_MIN_V + i)
        if raw is None:
            continue
        cells.append(registers.decode_i16(raw) * registers.SCALE_CELL_V)
    cell_min = min(cells) if cells else None
    cell_max = max(cells) if cells else None
    cell_delta_v = None
    if cell_min is not None and cell_max is not None:
        cell_delta_v = round(cell_max - cell_min, 4)

    cycles = None
    if registers.REG_CYCLES in bucket:
        cycles = registers.decode_u16(bucket[registers.REG_CYCLES])

    fault: Optional[int] = None
    if registers.REG_FAULT_CODE is not None and registers.REG_FAULT_CODE in bucket:
        fault = registers.decode_u16(bucket[registers.REG_FAULT_CODE])

    inv_state = bucket.get(registers.REG_INV_STATE)
    work_mode = bucket.get(registers.REG_WORK_MODE)
    rs485_control = bucket.get(registers.REG_RS485_CONTROL)
    power_state = registers.power_state_l6(ac_l6, registers.HOLD_DEADBAND_W)

    return {
        "ac_power_w": ac_l6,
        "dc_power_w": dc_l6,
        "soc_pct": soc,
        "batt_v": batt_v,
        "batt_a": batt_a,
        "inv_state": inv_state,
        "work_mode": work_mode,
        "work_mode_label": registers.decode_work_mode(work_mode),
        "rs485_control": rs485_control,
        "fault_code": fault,
        "total_chg_kwh": chg,
        "total_dis_kwh": dis,
        "daily_chg_kwh": daily_chg,
        "daily_dis_kwh": daily_dis,
        "monthly_chg_kwh": monthly_chg,
        "monthly_dis_kwh": monthly_dis,
        "rte_pct": rte_pct,
        "ems_counters_inconsistent": ems_counters_inconsistent,
        "roundtrip_lost_kwh": roundtrip_lost_kwh,
        "soc_rate_pct_per_h": soc_rate,
        "max_discharge_w": 2500,
        "endurance_minutes": endurance_min,
        "endurance_hhmm": endurance_hhmm,
        "capacity_kwh": capacity_kwh,
        "capacity_source": capacity_source,
        "remaining_kwh": energy["remaining_kwh"],
        "usable_kwh": energy["usable_kwh"],
        "usable_pct": energy["usable_pct"],
        "headroom_kwh": energy["headroom_kwh"],
        "soc_floor_pct": registers.SOC_FLOOR_PCT,
        "power_state": power_state,
        "hold_deadband_w": registers.HOLD_DEADBAND_W,
        "cell_min_v": cell_min,
        "cell_max_v": cell_max,
        "cell_delta_v": cell_delta_v,
        "cycles": cycles,
        "temp_c": None,  # no stable temp register in provisional map
    }


def _build_live_payload(
    sample: Dict[str, Any],
    ts: int,
    p1_grid_w: Optional[int],
    solar_w: Optional[int],
) -> Dict[str, Any]:
    """Status-page JSON: Modbus sample + P1/solar flows (B1c)."""
    batt_w = sample.get("ac_power_w")
    house_w: Optional[int] = None
    imbalance_w: Optional[int] = None
    if p1_grid_w is not None and batt_w is not None:
        # House load (L6): solar + grid - battery. Solar null => treat as 0 for house,
        # but mark solar_missing so UI can show partial.
        sol = 0 if solar_w is None else int(solar_w)
        house_w = int(sol) + int(p1_grid_w) - int(batt_w)
        if solar_w is not None:
            imbalance_w = house_w  # derived house; no independent load meter
    payload = dict(sample)
    payload.update(
        {
            "ts": ts,
            "fault_label": registers.decode_fault(sample.get("fault_code")),
            "p1_grid_w": p1_grid_w,
            "solar_w": solar_w,
            "house_w": house_w,
            "imbalance_w": imbalance_w,
            "solar_missing": solar_w is None,
        }
    )
    return payload


def _flush_samples(raw_conn: Any, rows: List[Tuple[Any, ...]]) -> bool:
    """Flush 1 s rows. Soft-fails on locked/busy; returns False if rows not written."""
    import sqlite3

    if not rows:
        return True
    try:
        with raw_conn:
            raw_conn.executemany(
                """
                INSERT OR REPLACE INTO marstek_samples_1s (
                    ts, ac_power_w, dc_power_w, soc_pct, batt_v,
                    inv_state, work_mode, fault_code, p1_grid_w, solar_w
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                """,
                rows,
            )
        return True
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("flush_samples", exc)
            return False
        raise


def _write_diag(raw_conn: Any, ts: int, sample: Dict[str, Any]) -> None:
    import sqlite3

    try:
        with raw_conn:
            raw_conn.execute(
                """
                INSERT OR REPLACE INTO marstek_diag_60s (
                    ts, temp_c, total_chg_kwh, total_dis_kwh,
                    cell_min_v, cell_max_v, cycles
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
                """,
                (
                    ts,
                    sample.get("temp_c"),
                    sample.get("total_chg_kwh"),
                    sample.get("total_dis_kwh"),
                    sample.get("cell_min_v"),
                    sample.get("cell_max_v"),
                    sample.get("cycles"),
                ),
            )
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("write_diag", exc)
            return
        raise


def _write_minute_snap(
    meter_db: str,
    minute_ts: int,
    power_samples: List[int],
    last_soc: Optional[float],
    chg: Optional[float],
    dis: Optional[float],
) -> None:
    import sqlite3

    if not power_samples:
        return
    mean_w = sum(power_samples) / float(len(power_samples))
    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            ensure_warehouse_battery_schema(conn)
            with conn:
                conn.execute(
                    """
                    INSERT INTO marstek_minute_snap (
                        ts, battery_power_w, battery_soc_pct, battery_chg_kwh, battery_dis_kwh
                    ) VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT(ts) DO UPDATE SET
                        battery_power_w = excluded.battery_power_w,
                        battery_soc_pct = excluded.battery_soc_pct,
                        battery_chg_kwh = excluded.battery_chg_kwh,
                        battery_dis_kwh = excluded.battery_dis_kwh
                    """,
                    (minute_ts, mean_w, last_soc, chg, dis),
                )
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("write_minute_snap", exc)
            return
        raise


def _retention(raw_conn: Any, raw_path: str) -> None:
    import sqlite3

    cutoff = int(time.time()) - RAW_RETENTION_SEC
    # Soft cap: if file huge, tighten to 14 days.
    try:
        size = os.path.getsize(raw_path)
    except OSError:
        size = 0
    if size > RAW_SOFT_CAP_BYTES:
        cutoff = int(time.time()) - (14 * 24 * 3600)
        _set_setting(
            site_config.resolve_db_path(),
            "marstek_raw_size_warn",
            "1",
        )
        _log(f"raw DB over soft cap ({size} bytes); retention tightened to 14 days")
    else:
        _set_setting(site_config.resolve_db_path(), "marstek_raw_size_warn", "0")
    try:
        with raw_conn:
            raw_conn.execute("DELETE FROM marstek_samples_1s WHERE ts < ?", (cutoff,))
            raw_conn.execute("DELETE FROM marstek_diag_60s WHERE ts < ?", (cutoff,))
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("retention", exc)
            return
        raise


def _fetch_open_intent(
    meter_db: str, intent_type: str = "force_charge", strict: bool = False
) -> Optional[Dict[str, Any]]:
    """Latest row of intent_type in pending/active/cancel_requested.

    strict=True re-raises locked/busy instead of returning None, so a caller cannot
    mistake "DB busy" for "no open intent" (B2f.5 startup reconcile).
    """
    try:
        conn = sqlite3.connect(meter_db, timeout=10)
        try:
            ensure_warehouse_battery_schema(conn)
            row = conn.execute(
                """
                SELECT id, intent_type, target_soc_pct, status, created_at, applied_at,
                       charge_w, target_start_ts
                FROM marstek_intent
                WHERE intent_type = ?
                  AND status IN ('pending', 'active', 'cancel_requested')
                ORDER BY id DESC
                LIMIT 1
                """,
                (intent_type,),
            ).fetchone()
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc) and not strict:
            _log_db_locked("fetch_open_intent", exc)
            return None
        raise
    if row is None:
        return None
    return {
        "id": int(row[0]),
        "intent_type": str(row[1]),
        "target_soc_pct": None if row[2] is None else float(row[2]),
        "status": str(row[3]),
        "created_at": int(row[4]) if row[4] is not None else 0,
        "applied_at": None if row[5] is None else int(row[5]),
        "charge_w": None if row[6] is None else int(row[6]),
        "target_start_ts": None if row[7] is None else int(row[7]),
    }


def _fetch_intent_by_id(meter_db: str, intent_id: int) -> Optional[Dict[str, Any]]:
    """Any force_charge row by id (for cycle end-cause after complete/cancel)."""
    try:
        conn = sqlite3.connect(meter_db, timeout=10)
        try:
            ensure_warehouse_battery_schema(conn)
            row = conn.execute(
                """
                SELECT id, intent_type, target_soc_pct, status, created_at, applied_at, charge_w
                FROM marstek_intent
                WHERE id = ?
                LIMIT 1
                """,
                (int(intent_id),),
            ).fetchone()
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("fetch_intent_by_id", exc)
            return None
        raise
    if row is None:
        return None
    return {
        "id": int(row[0]),
        "intent_type": str(row[1]),
        "target_soc_pct": None if row[2] is None else float(row[2]),
        "status": str(row[3]),
        "created_at": int(row[4]) if row[4] is not None else 0,
        "applied_at": None if row[5] is None else int(row[5]),
        "charge_w": None if row[6] is None else int(row[6]),
    }


def _cycle_db_tick(
    meter_db: str,
    tracker: msk_cycles.CycleTracker,
    ts: int,
    sample: Dict[str, Any],
    p1_grid_w: Optional[int],
    force_ctx: Optional[Dict[str, Any]],
) -> None:
    """Advance B2d cycle state machine (soft-fail on warehouse lock)."""
    try:
        conn = sqlite3.connect(meter_db, timeout=10)
        try:
            ensure_warehouse_battery_schema(conn)
            with conn:
                tracker.on_sample(
                    conn,
                    ts=ts,
                    power_state=str(sample.get("power_state") or "Unknown"),
                    ac_power_w=(
                        None
                        if sample.get("ac_power_w") is None
                        else int(sample["ac_power_w"])
                    ),
                    p1_grid_w=p1_grid_w,
                    soc_pct=(
                        None
                        if sample.get("soc_pct") is None
                        else float(sample["soc_pct"])
                    ),
                    remaining_kwh=(
                        None
                        if sample.get("remaining_kwh") is None
                        else float(sample["remaining_kwh"])
                    ),
                    usable_kwh=(
                        None
                        if sample.get("usable_kwh") is None
                        else float(sample["usable_kwh"])
                    ),
                    force_intent=force_ctx,
                )
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("charge_cycle_tick", exc)
            return
        raise


def _cycle_startup(meter_db: str) -> None:
    """Abandon leftover open cycles + ensure schema (poller boot)."""
    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            ensure_warehouse_battery_schema(conn)
            with conn:
                msk_cycles.abandon_open_cycles(conn, int(time.time()), "poller_restart")
                deleted = msk_cycles.prune_old_cycles(conn)
                if deleted:
                    _log(f"charge_cycles pruned {deleted} rows older than 1 year")
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("charge_cycle_startup", exc)
            return
        raise


def _cycle_daily_prune(meter_db: str) -> None:
    try:
        conn = sqlite3.connect(meter_db, timeout=30)
        try:
            ensure_warehouse_battery_schema(conn)
            with conn:
                deleted = msk_cycles.prune_old_cycles(conn)
                if deleted:
                    _log(f"charge_cycles pruned {deleted} rows older than 1 year")
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("charge_cycle_prune", exc)
            return
        raise


def _set_intent_status(
    meter_db: str, intent_id: int, status: str, set_applied: bool = False
) -> None:
    try:
        conn = sqlite3.connect(meter_db, timeout=10)
        try:
            if set_applied:
                conn.execute(
                    """
                    UPDATE marstek_intent
                    SET status = ?, applied_at = ?
                    WHERE id = ?
                    """,
                    (status, int(time.time()), int(intent_id)),
                )
            else:
                conn.execute(
                    "UPDATE marstek_intent SET status = ? WHERE id = ?",
                    (status, int(intent_id)),
                )
            conn.commit()
        finally:
            conn.close()
    except sqlite3.OperationalError as exc:
        if _is_db_locked(exc):
            _log_db_locked("set_intent_status", exc)
            return
        raise


def _handle_force_charge_intent(
    meter_db: str,
    client: ModbusTcpClient,
    sample: Dict[str, Any],
    applied_intent_id: Optional[int],
    applied_charge_w: Optional[int],
) -> Tuple[Optional[int], Optional[int]]:
    """
    Apply / re-assert / complete / cancel force_charge.
    Returns (applied intent id, applied charge_w) or (None, None).
    """
    intent = _fetch_open_intent(meter_db)
    if intent is None:
        return None, None

    intent_id = int(intent["id"])
    status = str(intent["status"])
    goal = intent.get("target_soc_pct")
    raw_charge_w = intent.get("charge_w")
    want_w = msk_control.normalize_charge_w(raw_charge_w)
    if raw_charge_w is None:
        # PHP B5 INSERT should always set charge_w; null means pre-B5 row or schema lag.
        _log(
            f"force_charge id={intent_id} warning: charge_w NULL, "
            f"using default {want_w}W"
        )
    soc = sample.get("soc_pct")

    if status == "cancel_requested":
        try:
            msk_control.revert_self_consumption(client)
            _clear_forced_state(meter_db)
            _set_intent_status(meter_db, intent_id, "cancelled")
            _log(f"force_charge id={intent_id} cancelled -> Self Consumption")
        except ModbusTcpError as exc:
            _log(f"force_charge cancel revert failed id={intent_id}: {exc}")
        return None, None

    if status in ("pending", "active"):
        if goal is None:
            _set_intent_status(meter_db, intent_id, "failed")
            _log(f"force_charge id={intent_id} failed: missing target_soc_pct")
            try:
                msk_control.revert_self_consumption(client)
                _clear_forced_state(meter_db)
            except ModbusTcpError:
                # Record kept: startup reconcile / watchdog failsafe retries the revert.
                pass
            return None, None

        # Goal already reached (e.g. SOC rose before apply).
        if soc is not None and float(soc) >= float(goal):
            # B2f.3: revert FIRST, mark completed only after the revert is confirmed.
            # A failed revert keeps the intent open and the record set; the next tick retries.
            # (Previously the intent was marked completed even on revert failure: never retried.)
            if (
                applied_intent_id == intent_id
                or status == "active"
                or _forced_state_present(meter_db)
            ):
                try:
                    msk_control.revert_self_consumption(client)
                except ModbusTcpError as exc:
                    _log(
                        f"force_charge complete revert failed id={intent_id}: {exc} "
                        "(intent stays open; retry next tick)"
                    )
                    return applied_intent_id, applied_charge_w
            _clear_forced_state(meter_db)
            _set_intent_status(meter_db, intent_id, "completed", set_applied=True)
            _log(f"force_charge id={intent_id} completed soc={soc} goal={goal}")
            return None, None

        # Apply / re-apply after restart (B2b.8) or when charge_w changes (B5.3).
        need_apply = (
            applied_intent_id != intent_id
            or status == "pending"
            or applied_charge_w != want_w
        )
        if need_apply:
            # B2f.3: persist forced-state BEFORE the forced write. If it cannot be stored,
            # skip the write this tick (the intent stays pending and is retried).
            if not _set_forced_state(meter_db, "force_charge", intent_id, want_w):
                return applied_intent_id, applied_charge_w
            try:
                msk_control.apply_force_charge(client, want_w)
                _set_intent_status(meter_db, intent_id, "active", set_applied=True)
                _log(
                    f"force_charge id={intent_id} active "
                    f"{want_w}W (intent charge_w={intent.get('charge_w')}) "
                    f"goal={goal}% soc={soc}"
                )
                return intent_id, want_w
            except ModbusTcpError as exc:
                _log(f"force_charge apply failed id={intent_id}: {exc}")
                return applied_intent_id, applied_charge_w

        return intent_id, want_w

    return applied_intent_id, applied_charge_w


def _hold_until_expired(intent: Dict[str, Any], now_ts: int) -> bool:
    """True when a timed Hold has reached its until-time. Indefinite Hold never expires."""
    until = intent.get("target_start_ts")
    if until is None:
        return False
    try:
        return int(now_ts) >= int(until)
    except (TypeError, ValueError):
        return False


def _cancel_open_intent(meter_db: str, intent_type: str, reason: str) -> None:
    """Mark an open intent cancel_requested so the handler reverts on this or next tick."""
    intent = _fetch_open_intent(meter_db, intent_type, strict=False)
    if intent is None:
        return
    status = str(intent.get("status") or "")
    if status == "cancel_requested":
        return
    _set_intent_status(meter_db, int(intent["id"]), "cancel_requested")
    _log(f"{intent_type} id={intent['id']} cancel_requested ({reason})")


def _b2i_fault_active(detector: msk_p1_drop.P1DropDetector) -> bool:
    """True while the persisted B2i incident is active."""
    return str(detector.record.get("state") or "") == msk_p1_drop.STATE_ACTIVE


def _handle_hold_intent(
    meter_db: str,
    client: ModbusTcpClient,
    applied_intent_id: Optional[int],
) -> Optional[int]:
    """Apply / re-assert / expire / cancel a B2j Hold intent. Returns applied id or None."""
    intent = _fetch_open_intent(meter_db, "hold")
    if intent is None:
        return None

    intent_id = int(intent["id"])
    status = str(intent["status"])
    now_ts = int(time.time())

    if status == "cancel_requested" or _hold_until_expired(intent, now_ts):
        end_status = "cancelled" if status == "cancel_requested" else "completed"
        try:
            msk_control.revert_self_consumption(client)
            _clear_forced_state(meter_db)
            _set_intent_status(meter_db, intent_id, end_status)
            _log(f"hold id={intent_id} {end_status} -> Self Consumption")
        except ModbusTcpError as exc:
            _log(f"hold end revert failed id={intent_id}: {exc}")
            return applied_intent_id
        return None

    if status in ("pending", "active"):
        need_apply = applied_intent_id != intent_id or status == "pending"
        if need_apply:
            if not _set_forced_state(meter_db, "force_hold", intent_id, 0):
                return applied_intent_id
            try:
                msk_control.apply_hold(client)
                _set_intent_status(meter_db, intent_id, "active", set_applied=True)
                until = intent.get("target_start_ts")
                until_s = "indefinite" if until is None else str(int(until))
                _log(f"hold id={intent_id} active until={until_s}")
                return intent_id
            except ModbusTcpError as exc:
                _log(f"hold apply failed id={intent_id}: {exc}")
                return applied_intent_id
        return intent_id

    return applied_intent_id


def _handle_mode_intents(
    meter_db: str,
    client: ModbusTcpClient,
    sample: Dict[str, Any],
    applied_force_intent_id: Optional[int],
    applied_force_charge_w: Optional[int],
    applied_hold_intent_id: Optional[int],
) -> Tuple[Optional[int], Optional[int], Optional[int]]:
    """One tick of Force charge and Hold. A cancel finishes before the other mode applies."""
    force_now = _fetch_open_intent(meter_db)
    hold_now = _fetch_open_intent(meter_db, "hold")
    if (
        hold_now is not None
        and str(hold_now.get("status") or "") in ("pending", "active")
        and force_now is not None
        and str(force_now.get("status") or "") != "cancel_requested"
    ):
        _cancel_open_intent(meter_db, "force_charge", "hold open")
        force_now = _fetch_open_intent(meter_db)
    force_cancelling = (
        force_now is not None and str(force_now.get("status") or "") == "cancel_requested"
    )
    hold_cancelling = (
        hold_now is not None and str(hold_now.get("status") or "") == "cancel_requested"
    )

    if force_cancelling:
        applied_force_intent_id, applied_force_charge_w = _handle_force_charge_intent(
            meter_db,
            client,
            sample,
            applied_force_intent_id,
            applied_force_charge_w,
        )
        force_now = _fetch_open_intent(meter_db)

    if hold_cancelling or (hold_now is not None and force_now is None):
        applied_hold_intent_id = _handle_hold_intent(
            meter_db, client, applied_hold_intent_id
        )
        hold_now = _fetch_open_intent(meter_db, "hold")

    if hold_now is None and not force_cancelling:
        applied_force_intent_id, applied_force_charge_w = _handle_force_charge_intent(
            meter_db,
            client,
            sample,
            applied_force_intent_id,
            applied_force_charge_w,
        )
    elif hold_now is not None:
        applied_force_intent_id, applied_force_charge_w = None, None

    return applied_force_intent_id, applied_force_charge_w, applied_hold_intent_id


def _handle_probe_request(meter_db: str, client: Optional[ModbusTcpClient]) -> None:
    req = _get_setting(meter_db, "marstek_probe_request_ts").strip()
    if not req:
        return
    try:
        req_ts = int(float(req))
    except ValueError:
        return
    done = _get_setting(meter_db, "marstek_probe_done_ts").strip()
    try:
        done_ts = int(float(done)) if done else 0
    except ValueError:
        done_ts = 0
    if done_ts >= req_ts:
        return
    status = "fail"
    message = "Probe failed."
    try:
        if client is None:
            message = "Poller has no Modbus session."
        else:
            sample = _read_sample(client)
            status = "ok"
            message = (
                f"Marstek probe OK (SOC {sample.get('soc_pct')}%, "
                f"P={sample.get('ac_power_w')} W L6)."
            )
    except Exception as exc:
        status = "fail"
        message = f"Marstek probe error: {exc}"
    payload = json.dumps({"status": status, "message": message})
    _set_setting(meter_db, "marstek_probe_result_json", payload)
    _set_setting(meter_db, "marstek_probe_done_ts", str(int(time.time())))


def _maintenance_pause_active() -> bool:
    """B2f.7: True while a `watchdog.sh pause` flag holds an unexpired epoch. Missing/bad = not paused."""
    try:
        with open(PAUSE_PATH, "r", encoding="ascii", errors="replace") as fh:
            raw = fh.read().strip()
    except OSError:
        return False
    try:
        expires = int(raw)
    except ValueError:
        return False
    return time.time() < expires


class _StopRequested(BaseException):
    """SIGTERM / SIGINT unwind. BaseException so `except Exception` cannot swallow it (B2f.5)."""

    def __init__(self, signame: str) -> None:
        super().__init__(signame)
        self.signame: str = signame


def _on_stop_signal(signum: int, _frame: Any) -> None:
    """Signal handler: unwind run_forever so the finally block reverts Modbus state."""
    raise _StopRequested(signal.Signals(signum).name)


def _startup_reconcile(meter_db: str, client: ModbusTcpClient) -> None:
    """B2f.3 / B2f.5: decide what a (re)started poller does with leftover forced state.

    - Leftover force_discharge (record or open intent): revert, close intent as failed.
      A discharge never resumes after a restart.
    - Leftover force_hold probe (record, no open hold intent): revert. A Hold probe never resumes.
    - Open product hold intent: leave it; the hold handler resumes it unless the until-time passed.
    - No open force_charge: revert (idempotent, locked Q2), clear record.
    - Open force_charge: leave it; the intent handler resumes it, record kept.

    Raises ModbusTcpError on a failed revert (caller retries on the next read) and
    sqlite3.OperationalError when the DB is busy (strict reads: no decision on a locked DB).
    """
    state = _get_forced_state(meter_db)
    charge_open = _fetch_open_intent(meter_db, "force_charge", strict=True)
    discharge_open = _fetch_open_intent(meter_db, "force_discharge", strict=True)
    discharge_leftover = discharge_open is not None or (
        state is not None and state.get("kind") == "force_discharge"
    )
    hold_open = _fetch_open_intent(meter_db, "hold", strict=True)
    hold_probe_leftover = (
        state is not None
        and state.get("kind") == "force_hold"
        and hold_open is None
    )
    if discharge_leftover:
        msk_control.revert_self_consumption(client)
        if discharge_open is not None:
            _set_intent_status(meter_db, int(discharge_open["id"]), "failed")
        _clear_forced_state(meter_db)
        _log("startup: leftover force_discharge reverted to Self Consumption; intent closed failed")
        return
    if hold_probe_leftover:
        msk_control.revert_self_consumption(client)
        _clear_forced_state(meter_db)
        _log("startup: leftover force_hold probe reverted to Self Consumption")
        return
    if hold_open is not None:
        if _hold_until_expired(hold_open, int(time.time())):
            msk_control.revert_self_consumption(client)
            _set_intent_status(meter_db, int(hold_open["id"]), "completed")
            _clear_forced_state(meter_db)
            _log(
                f"startup: hold id={hold_open['id']} until-time already passed; "
                "reverted to Self Consumption"
            )
            return
        _log(
            f"startup: open hold id={hold_open['id']} resumes via intent handler; "
            "forced-state record re-set on re-apply"
        )
        return
    if charge_open is None:
        msk_control.revert_self_consumption(client)
        _clear_forced_state(meter_db)
        _log("startup: no open force_charge; reverted to Self Consumption (idempotent)")
        return
    # The record is re-set by the intent handler right before the re-apply (_set_forced_state),
    # so it may be absent here (e.g. the watchdog failsafe already deleted it).
    _log(
        f"startup: open force_charge id={charge_open['id']} resumes via intent handler; "
        "forced-state record re-set on re-apply"
    )


def _shutdown_revert(
    meter_db: str, client: Optional[ModbusTcpClient], applied_intent_id: Optional[int]
) -> None:
    """B2f.5: revert Modbus forced state on clean exit (SIGTERM / SIGINT / marstek_ip cleared).

    Best-effort and never raises. On failure the record is kept, so the watchdog
    failsafe (B2f.4) or the next poller start retries. Without a Modbus session
    (client None) the record is left for the failsafe.
    """
    if applied_intent_id is None and not _forced_state_present(meter_db):
        return
    if client is None:
        _log("shutdown: forced state present but no Modbus session; left for watchdog failsafe")
        return
    try:
        msk_control.revert_self_consumption(client)
        _clear_forced_state(meter_db)
        _log("shutdown: reverted to Self Consumption")
    except Exception as exc:
        _log(f"shutdown: revert failed ({exc}); forced state kept for watchdog failsafe")


def _p1_drop_persist(meter_db: str, detector: msk_p1_drop.P1DropDetector) -> None:
    """Write the B2i incident JSON. Soft-fail on locked warehouse."""
    _set_setting(meter_db, msk_p1_drop.SETTING_KEY, msk_p1_drop.dumps_record(detector.record))


def _p1_drop_reload(meter_db: str, detector: msk_p1_drop.P1DropDetector) -> None:
    """Reload so a /marstek X dismiss is visible on the next tick."""
    detector.load(_get_setting(meter_db, msk_p1_drop.SETTING_KEY))


def _p1_drop_apply_event(
    meter_db: str, detector: msk_p1_drop.P1DropDetector, event: Optional[str]
) -> None:
    """Persist + one system_logs row when detect or restore fires."""
    if event is None:
        return
    _p1_drop_persist(meter_db, detector)
    if event == "detect":
        msg = detector.warn_message()
        _log(msg)
        if not msk_p1_drop.write_system_log(meter_db, "WARN", msg):
            _log("B2i system_logs WARN write failed")
    elif event == "restore":
        msg = detector.success_message()
        _log(msg)
        if not msk_p1_drop.write_system_log(meter_db, "SUCCESS", msg):
            _log("B2i system_logs SUCCESS write failed")


def _p1_drop_tick(
    meter_db: str,
    detector: msk_p1_drop.P1DropDetector,
    *,
    marstek_active: bool,
    link_ok: bool,
    p1_w: Optional[int],
    sample: Optional[Dict[str, Any]],
    force_open: bool,
) -> None:
    """One B2i sample. Reload first so PHP dismiss is not overwritten."""
    _p1_drop_reload(meter_db, detector)
    battery_w: Optional[int] = None
    soc_pct: Optional[float] = None
    work_mode: Optional[int] = None
    if sample is not None:
        raw_w = sample.get("ac_power_w")
        raw_soc = sample.get("soc_pct")
        raw_mode = sample.get("work_mode")
        try:
            battery_w = None if raw_w is None else int(raw_w)
        except (TypeError, ValueError):
            battery_w = None
        try:
            soc_pct = None if raw_soc is None else float(raw_soc)
        except (TypeError, ValueError):
            soc_pct = None
        try:
            work_mode = None if raw_mode is None else int(raw_mode)
        except (TypeError, ValueError):
            work_mode = None
    event = detector.tick(
        int(time.time()),
        marstek_active=marstek_active,
        link_ok=link_ok,
        p1_w=p1_w,
        battery_w=battery_w,
        soc_pct=soc_pct,
        work_mode=work_mode,
        force_open=force_open,
        forced_state=_forced_state_present(meter_db),
        pause_active=_maintenance_pause_active(),
    )
    _p1_drop_apply_event(meter_db, detector, event)


def run_forever() -> None:
    import sqlite3

    # H8: take the lock and start the heartbeat before any warehouse wait.
    # Watchdog start-grace then sees a live lock pid with a fresh heartbeat,
    # even if _settings_bundle() sits on sqlite timeout=30.
    lock_fd = _acquire_lock()
    _start_heartbeat_thread()
    _log(
        "marstek poller starting "
        f"(force_charge W {msk_control.FORCE_CHARGE_W_MIN}-"
        f"{msk_control.FORCE_CHARGE_W_MAX} step {msk_control.FORCE_CHARGE_W_STEP})"
    )

    # Q1.9: empty IP = no start (same gate as watchdog.sh).
    settings, stored, meter_db = _settings_bundle()
    if not (settings.get("marstek_ip") or "").strip():
        print("marstek_ip empty; poller not starting.", flush=True)
        sys.exit(0)

    # B2f.7: a maintenance pause (probe / kill test window) keeps the poller from starting.
    if _maintenance_pause_active():
        print("marstek maintenance pause active; poller not starting.", flush=True)
        sys.exit(0)
    start_reason = (os.environ.get("MARSTEK_START_REASON") or "boot_or_direct_start").strip()
    _record_start(meter_db, start_reason)
    raw_path = resolve_raw_db_path(meter_db)
    raw_conn = sqlite3.connect(raw_path, timeout=30)
    ensure_raw_schema(raw_conn)

    client: Optional[ModbusTcpClient] = None
    pending: List[Tuple[Any, ...]] = []
    last_flush = time.time()
    last_heartbeat = 0.0
    last_live_warehouse_ts = 0.0
    last_live_warehouse_sig: Optional[Tuple[Any, ...]] = None
    last_diag_minute = -1
    last_retention_day = ""
    minute_powers: List[int] = []
    minute_soc: Optional[float] = None
    minute_chg: Optional[float] = None
    minute_dis: Optional[float] = None
    current_minute = -1
    p1_cache: Optional[int] = None
    p1_last_fetch = 0.0
    solar_cache: Optional[int] = None
    solar_last_fetch = 0.0
    link_ok = False
    stop = False
    # B2f.5: startup reconcile runs once per process, after the first good Modbus read.
    startup_reconciled = False
    # B2b/B5: which force_charge intent id + watts we have applied in this process.
    applied_force_intent_id: Optional[int] = None
    applied_force_charge_w: Optional[int] = None
    applied_hold_intent_id: Optional[int] = None
    # B2d: charge-cycle tracker (durable rows in meter_history).
    cycle_tracker = msk_cycles.CycleTracker()
    _cycle_startup(meter_db)
    last_force_intent_id: Optional[int] = None
    last_force_intent_status: Optional[str] = None
    # B2i: idle-with-import detector. Hold timer is in-memory; incident is persisted.
    p1_drop = msk_p1_drop.P1DropDetector()
    _p1_drop_reload(meter_db, p1_drop)
    start_event = p1_drop.on_process_start(int(time.time()))
    _p1_drop_apply_event(meter_db, p1_drop, start_event)

    # B2f.5: SIGTERM/SIGINT unwind through the finally block (Modbus revert on exit).
    signal.signal(signal.SIGTERM, _on_stop_signal)
    signal.signal(signal.SIGINT, _on_stop_signal)
    try:
        while not stop:
            try:
                while True:
                    loop_start = time.time()
                    # H8 belt: main loop still stamps heartbeat; the daemon thread
                    # is what keeps it fresh across a warehouse wait.
                    now = time.time()
                    if (now - last_heartbeat) >= HEARTBEAT_SEC:
                        _write_heartbeat_file()
                        last_heartbeat = now

                    # H3: warehouse lock must not stop Modbus or file heartbeat.
                    try:
                        settings, stored, meter_db = _settings_bundle()
                    except sqlite3.OperationalError as exc:
                        if _is_db_locked(exc):
                            _log_db_locked("settings_bundle", exc)
                        else:
                            raise

                    ip = (settings.get("marstek_ip") or "").strip()
                    if not ip:
                        # IP cleared in Settings: stop so watchdog will not keep a zombie loop.
                        _log("marstek_ip cleared; poller exiting")
                        stop = True
                        break

                    if not _marstek_active(settings, stored):
                        # Configured but inactive: keep file heartbeat, no Modbus spam.
                        if client is not None:
                            client.close()
                            client = None
                        _p1_drop_tick(
                            meter_db,
                            p1_drop,
                            marstek_active=False,
                            link_ok=False,
                            p1_w=None,
                            sample=None,
                            force_open=False,
                        )
                        time.sleep(5)
                        continue

                    host = (settings.get("marstek_ip") or "").strip()
                    try:
                        unit_id = int(
                            float((settings.get("marstek_unit_id") or "1").strip() or "1")
                        )
                    except ValueError:
                        unit_id = 1
                    p1_ip = (settings.get("p1_ip") or "").strip()

                    if client is None or client.host != host or client.unit_id != unit_id:
                        if client is not None:
                            client.close()
                        client = ModbusTcpClient(host, unit_id=unit_id, timeout_s=2.5)
                        try:
                            client.connect()
                            link_ok = True
                            _log(f"Modbus connected {host}:502 unit={unit_id}")
                        except OSError as exc:
                            link_ok = False
                            _log(f"Modbus connect failed: {exc}")
                            client.close()
                            client = None
                            now_fail = time.time()
                            do_w, sig_w = _should_write_live_warehouse(
                                last_live_warehouse_ts,
                                last_live_warehouse_sig,
                                None,
                                False,
                                now_fail,
                            )
                            if do_w:
                                _set_setting(meter_db, "marstek_link_ok", "0")
                                last_live_warehouse_ts = now_fail
                                last_live_warehouse_sig = sig_w
                            _p1_drop_tick(
                                meter_db,
                                p1_drop,
                                marstek_active=True,
                                link_ok=False,
                                p1_w=p1_cache,
                                sample=None,
                                force_open=False,
                            )
                            time.sleep(5)
                            continue

                    now = time.time()
                    ts = int(now)
                    minute_floor = ts - (ts % 60)

                    # B6: P1 every 1 s (was 2 s) so Live grid jumps like HomeWizard.
                    if p1_ip and (now - p1_last_fetch) >= 1.0:
                        p1_cache = _fetch_p1_w(p1_ip)
                        p1_last_fetch = now

                    # Latest logger solar every 5 s (SMA/WebBox via readings).
                    if (now - solar_last_fetch) >= 5.0:
                        solar_cache = _latest_solar_w(meter_db)
                        solar_last_fetch = now

                    try:
                        assert client is not None
                        sample = _read_sample(client)
                        if not startup_reconciled:
                            # B2f.3/B2f.5: ModbusTcpError / sqlite busy retry on next pass.
                            _startup_reconcile(meter_db, client)
                            startup_reconciled = True
                        link_ok = True
                        live = _build_live_payload(sample, ts, p1_cache, solar_cache)
                        do_live, live_sig = _should_write_live_warehouse(
                            last_live_warehouse_ts,
                            last_live_warehouse_sig,
                            sample,
                            True,
                            now,
                        )
                        if do_live:
                            _set_setting(meter_db, "marstek_link_ok", "1")
                            _set_setting(
                                meter_db, "marstek_live_json", json.dumps(live)
                            )
                            last_live_warehouse_ts = now
                            last_live_warehouse_sig = live_sig
                    except (ModbusTcpError, OSError) as exc:
                        link_ok = False
                        _log(f"Modbus read failed: {exc}")
                        now_fail = time.time()
                        do_w, sig_w = _should_write_live_warehouse(
                            last_live_warehouse_ts,
                            last_live_warehouse_sig,
                            None,
                            False,
                            now_fail,
                        )
                        if do_w:
                            _set_setting(meter_db, "marstek_link_ok", "0")
                            last_live_warehouse_ts = now_fail
                            last_live_warehouse_sig = sig_w
                        _p1_drop_tick(
                            meter_db,
                            p1_drop,
                            marstek_active=True,
                            link_ok=False,
                            p1_w=p1_cache,
                            sample=None,
                            force_open=False,
                        )
                        try:
                            if client is not None:
                                client.close()
                        except Exception:
                            pass
                        client = None
                        time.sleep(2)
                        continue

                    # B6: hold last P1 (~2 s fetch) and solar (~5 s) on every 1 s row
                    # so the Live graph can draw continuous lines (no null gaps).
                    pending.append(
                        (
                            ts,
                            sample.get("ac_power_w"),
                            sample.get("dc_power_w"),
                            sample.get("soc_pct"),
                            sample.get("batt_v"),
                            sample.get("inv_state"),
                            sample.get("work_mode"),
                            sample.get("fault_code"),
                            p1_cache,
                            solar_cache,
                        )
                    )

                    if current_minute < 0:
                        current_minute = minute_floor
                    if minute_floor != current_minute:
                        _write_minute_snap(
                            meter_db,
                            current_minute,
                            minute_powers,
                            minute_soc,
                            minute_chg,
                            minute_dis,
                        )
                        minute_powers = []
                        minute_soc = None
                        minute_chg = None
                        minute_dis = None
                        current_minute = minute_floor

                    if sample.get("ac_power_w") is not None:
                        minute_powers.append(int(sample["ac_power_w"]))
                    if sample.get("soc_pct") is not None:
                        minute_soc = float(sample["soc_pct"])
                    if sample.get("total_chg_kwh") is not None:
                        minute_chg = float(sample["total_chg_kwh"])
                    if sample.get("total_dis_kwh") is not None:
                        minute_dis = float(sample["total_dis_kwh"])

                    if ts // 60 != last_diag_minute:
                        _write_diag(raw_conn, ts, sample)
                        last_diag_minute = ts // 60

                    if (now - last_flush) >= BATCH_FLUSH_SEC or len(pending) >= 40:
                        if _flush_samples(raw_conn, pending):
                            pending = []
                            last_flush = now
                        # else keep pending and retry next flush window

                    _handle_probe_request(meter_db, client)

                    # B2j.10: an active B2i fault cancels Hold / Force and stays Native.
                    _p1_drop_reload(meter_db, p1_drop)
                    if _b2i_fault_active(p1_drop):
                        _cancel_open_intent(meter_db, "hold", "B2i active")
                        _cancel_open_intent(meter_db, "force_charge", "B2i active")

                    # B2b/B5: force_charge intent (PHP /marstek) - sole writer in this process.
                    # Finish a force cancel before Hold applies, otherwise cancel revert undoes Hold.
                    force_before = _fetch_open_intent(meter_db)
                    if force_before is None and last_force_intent_id is not None:
                        force_before = _fetch_intent_by_id(
                            meter_db, last_force_intent_id
                        )
                    try:
                        applied_force_intent_id, applied_force_charge_w, applied_hold_intent_id = (
                            _handle_mode_intents(
                                meter_db,
                                client,
                                sample,
                                applied_force_intent_id,
                                applied_force_charge_w,
                                applied_hold_intent_id,
                            )
                        )
                    except Exception as intent_exc:
                        if _is_db_locked(intent_exc):
                            _log_db_locked("mode_intents", intent_exc)
                        else:
                            _log(f"mode intent handler: {intent_exc}")

                    force_after = _fetch_open_intent(meter_db)
                    force_ctx: Optional[Dict[str, Any]] = None
                    if force_after is not None:
                        force_ctx = dict(force_after)
                        last_force_intent_id = int(force_after["id"])
                        last_force_intent_status = str(force_after["status"])
                    elif force_before is not None and cycle_tracker.open is not None:
                        # Intent just left open set while a charge cycle is still open:
                        # keep terminal status only until this cycle closes (do not
                        # poison later Native cycles with a stale goal/cancel hint).
                        terminal = _fetch_intent_by_id(
                            meter_db, int(force_before["id"])
                        )
                        force_ctx = dict(terminal) if terminal else dict(force_before)
                        st = str((force_ctx or {}).get("status") or "")
                        if st == "completed":
                            force_ctx["cycle_end_hint"] = "goal"
                        elif st == "cancelled":
                            force_ctx["cycle_end_hint"] = "cancel"
                        elif st == "failed":
                            force_ctx["cycle_end_hint"] = "fault"
                        last_force_intent_id = int(force_before["id"])
                        last_force_intent_status = st
                    else:
                        last_force_intent_id = None
                        last_force_intent_status = None

                    try:
                        _cycle_db_tick(
                            meter_db,
                            cycle_tracker,
                            ts,
                            sample,
                            p1_cache,
                            force_ctx,
                        )
                    except Exception as cycle_exc:
                        if _is_db_locked(cycle_exc):
                            _log_db_locked("charge_cycle", cycle_exc)
                        else:
                            _log(f"charge_cycle handler: {cycle_exc}")

                    # B2i: after force-charge handling so an open intent suppresses.
                    try:
                        _p1_drop_tick(
                            meter_db,
                            p1_drop,
                            marstek_active=True,
                            link_ok=True,
                            p1_w=p1_cache,
                            sample=sample,
                            force_open=(
                                _fetch_open_intent(meter_db) is not None
                                or _fetch_open_intent(meter_db, "hold") is not None
                            ),
                        )
                    except Exception as drop_exc:
                        if _is_db_locked(drop_exc):
                            _log_db_locked("p1_drop", drop_exc)
                        else:
                            _log(f"B2i detect handler: {drop_exc}")

                    day_key = datetime.now().strftime("%Y-%m-%d")
                    if day_key != last_retention_day:
                        if _flush_samples(raw_conn, pending):
                            pending = []
                        _retention(raw_conn, raw_path)
                        _cycle_daily_prune(meter_db)
                        last_retention_day = day_key

                    # Aim for ~1 s tick
                    elapsed = time.time() - loop_start
                    sleep_for = max(0.05, 1.0 - elapsed)
                    time.sleep(sleep_for)
            except _StopRequested as stop_exc:
                _log(f"marstek poller stopped ({stop_exc.signame})")
                stop = True
            except KeyboardInterrupt:
                _log("marstek poller stopped (KeyboardInterrupt)")
                stop = True
            except Exception as exc:
                # H3 belt: any escaped locked/busy restarts the inner loop.
                if _is_db_locked(exc):
                    _log(
                        "marstek poller sqlite locked (escaped); soft-restart loop:\n"
                        + traceback.format_exc()
                    )
                    _write_heartbeat_file()
                    time.sleep(2)
                    continue
                _log("marstek poller fatal:\n" + traceback.format_exc())
                raise
    finally:
        _HEARTBEAT_STOP.set()
        if pending:
            try:
                _flush_samples(raw_conn, pending)
            except Exception:
                pass
        # B2f.5: clean exit reverts forced Modbus state (no-op when nothing is forced).
        _shutdown_revert(
            meter_db,
            client,
            applied_force_intent_id if applied_force_intent_id is not None else applied_hold_intent_id,
        )
        if client is not None:
            client.close()
        try:
            raw_conn.close()
        except Exception:
            pass
        try:
            lock_fd.close()
        except Exception:
            pass


if __name__ == "__main__":
    run_forever()
