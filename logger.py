#!/usr/bin/env python3
# --- file: logger.py ---
import urllib.request
import urllib.error
import ssl
import socket
import json
import sqlite3
import hashlib
import os
import sys
import fcntl
from datetime import datetime

import site_config
from phase_power import (
    compute_phase_powers,
    ensure_readings_solar_phase_columns,
    solar_phases_if_complete,
)
from marstek.schema import ensure_warehouse_battery_schema

# Allow both cron (www-data) and personal user to access created database
os.umask(0)

# Database path matches site_config (Synology: beside the app; else /var/log/p1 or /dev/shm).
DB_FILE = site_config.resolve_db_path()


def ensure_readings_probe_indexes(conn: sqlite3.Connection) -> None:
    """W4c: partial indexes for SELECT 1 FROM readings WHERE col IS NOT NULL LIMIT 1."""
    cols = {str(info[1]) for info in conn.execute("PRAGMA table_info(readings)")}
    stmts = []
    if {"power_l1_w", "power_l2_w", "power_l3_w"} <= cols:
        stmts.append(
            "CREATE INDEX IF NOT EXISTS idx_readings_p1_phases_nn "
            "ON readings(timestamp) WHERE power_l1_w IS NOT NULL "
            "AND power_l2_w IS NOT NULL AND power_l3_w IS NOT NULL"
        )
    if "wind_speed" in cols:
        stmts.append(
            "CREATE INDEX IF NOT EXISTS idx_readings_wind_nn "
            "ON readings(timestamp) WHERE wind_speed IS NOT NULL"
        )
    if "temp_module" in cols:
        stmts.append(
            "CREATE INDEX IF NOT EXISTS idx_readings_temp_module_nn "
            "ON readings(timestamp) WHERE temp_module IS NOT NULL"
        )
    if "solar_radiation" in cols:
        stmts.append(
            "CREATE INDEX IF NOT EXISTS idx_readings_solar_rad_nn "
            "ON readings(timestamp) WHERE solar_radiation IS NOT NULL"
        )
    if "gas" in cols:
        stmts.append(
            "CREATE INDEX IF NOT EXISTS idx_readings_gas_nn "
            "ON readings(timestamp) WHERE gas IS NOT NULL"
        )
    for sql in stmts:
        conn.execute(sql)


def init_db():
    """Initializes SQLite tables and handles schema migrations."""
    conn = sqlite3.connect(DB_FILE, timeout=10)
    with conn:
        # Enable WAL mode for high concurrency between logger writes and web reads
        conn.execute("PRAGMA journal_mode=WAL")

        # 1-Minute Hot Telemetry Table
        conn.execute("""
            CREATE TABLE IF NOT EXISTS readings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                timestamp TEXT UNIQUE,
                active_power INTEGER,
                solar_power INTEGER DEFAULT 0,
                import_t1 REAL,
                import_t2 REAL,
                export_t1 REAL,
                export_t2 REAL,
                total_import REAL,
                total_export REAL,
                capacity_peak_w INTEGER,
                solar_total_kwh REAL,
                solar_radiation REAL,
                temp_module REAL,
                wind_speed REAL,
                gas REAL,
                water REAL,
                power_l1_w INTEGER,
                power_l2_w INTEGER,
                power_l3_w INTEGER,
                solar_l1_w INTEGER,
                solar_l2_w INTEGER,
                solar_l3_w INTEGER
            )
        """)
        conn.execute("CREATE INDEX IF NOT EXISTS idx_readings_timestamp ON readings(timestamp)")

        # A16: per-phase W on existing DBs (CREATE IF NOT EXISTS does not add columns).
        reading_cols = {
            str(info[1]) for info in conn.execute("PRAGMA table_info(readings)")
        }
        for col in ("power_l1_w", "power_l2_w", "power_l3_w"):
            if col not in reading_cols:
                conn.execute(f"ALTER TABLE readings ADD COLUMN {col} INTEGER")
        # W4b: 3-phase PV W when the inverter publishes all three phases.
        ensure_readings_solar_phase_columns(conn)
        # W4c: partial indexes so existence probes (LIMIT 1) do not scan readings.
        ensure_readings_probe_indexes(conn)
        # B1: battery columns + minute snap + intent tables.
        ensure_warehouse_battery_schema(conn)

        # 5-Minute Weather & SensorBox History (Permanent 17-year archive)
        conn.execute("""
            CREATE TABLE IF NOT EXISTS sensorbox_history_5min (
                timestamp TEXT PRIMARY KEY,
                radiation_wm2 REAL,
                temp_module_c REAL,
                temp_ambient_c REAL,
                wind_speed_ms REAL
            )
        """)

        # 5-Minute Inverter Telemetry History (Composite PK handles multiple inverters)
        conn.execute("""
            CREATE TABLE IF NOT EXISTS inverter_history_5min (
                timestamp TEXT,
                device_serial TEXT,
                pac_w REAL,
                etotal_kwh REAL,
                string_a_w REAL,
                string_a_v REAL,
                string_a_a REAL,
                string_b_w REAL,
                string_b_v REAL,
                string_b_a REAL,
                grid_voltage_v REAL,
                grid_freq_hz REAL,
                PRIMARY KEY (timestamp, device_serial)
            )
        """)
        conn.execute("CREATE INDEX IF NOT EXISTS idx_inv_ts ON inverter_history_5min(timestamp)")

        # System Logs (Streak Counter)
        conn.execute("""
            CREATE TABLE IF NOT EXISTS system_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                first_seen TEXT,
                last_seen TEXT,
                status TEXT,
                message TEXT,
                count INTEGER DEFAULT 1
            )
        """)
        conn.execute("CREATE INDEX IF NOT EXISTS idx_logs_last_seen ON system_logs(last_seen)")

        # Latest State Snapshot (Read by index.php)
        conn.execute("""
            CREATE TABLE IF NOT EXISTS latest_state (
                id INTEGER PRIMARY KEY,
                updated_at TEXT,
                data_json TEXT
            )
        """)

    try:
        os.chmod(DB_FILE, 0o666)
    except OSError:
        pass
    return conn

def log_event(status, message):
    """Logs deduplicated event streaks to system_logs."""
    try:
        conn = init_db()
        now_str = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        with conn:
            cur = conn.cursor()
            cur.execute("SELECT id, status, message, count FROM system_logs ORDER BY id DESC LIMIT 1")
            last_row = cur.fetchone()

            if last_row and last_row[1] == status and last_row[2] == message:
                cur.execute("UPDATE system_logs SET last_seen = ?, count = count + 1 WHERE id = ?", (now_str, last_row[0]))
            else:
                cur.execute("INSERT INTO system_logs (first_seen, last_seen, status, message, count) VALUES (?, ?, ?, ?, 1)",
                            (now_str, now_str, status, message))
        conn.close()
    except Exception as e:
        sys.stderr.write(f"Database logging failure: {e}\n")


def store_fatal_error(message):
    """Saves fatal errors into latest_state for index.php to display exclusively."""
    try:
        conn = init_db()
        now_str = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        with conn:
            conn.execute("""
                INSERT INTO latest_state (id, updated_at, data_json)
                VALUES (1, ?, ?)
                ON CONFLICT(id) DO UPDATE SET updated_at=excluded.updated_at, data_json=excluded.data_json
            """, (now_str, json.dumps({'fatal_error': message})))
        conn.close()
    except Exception:
        pass


def fetch_p1(ip):
    """Queries P1 meter via HTTP GET."""
    req = urllib.request.Request(f"http://{ip}/api/v1/data")
    with urllib.request.urlopen(req, timeout=5) as response:
        raw = response.read().decode('utf-8')
        return json.loads(raw)


def extract_sma_val(device_dict, key):
    reg = device_dict.get(key)
    if not reg or not isinstance(reg, dict):
        return None
    channel = next(iter(reg.values()), [])
    if channel and isinstance(channel, list) and len(channel) > 0:
        val = channel[0].get("val")
        if val is not None and isinstance(val, (int, float)):
            return val
    return None


def fetch_sma(ip, user, password, last_state):
    """Queries SMA inverter via HTTPS WebConnect. Returns (data_dict, alert_string)."""
    last_sma = (last_state.get('sma_data') or {})
    state = {
        'status': 'Offline',
        'device_id': last_sma.get('device_id', 'SMA Inverter'),
        'current_w': 0,
        'today_kwh': last_sma.get('today_kwh'),
        'total_kwh': last_sma.get('total_kwh'),
        'phase_l1_w': None,
        'phase_l2_w': None,
        'phase_l3_w': None,
    }

    if not user or not password:
        return None, "SMA Inverter Error: Missing SMA_USER or SMA_PASSWORD in .env."

    ctx = ssl._create_unverified_context()
    # SMA WebConnect has no free-text username. The settings "sma_user" value only
    # selects login right: "istl" / "installer" -> installer; anything else -> "usr"
    # (user). Empty defaults to usr at the call site. Not exposed on the Settings UI.
    user_right = "istl" if user.lower() in ("istl", "installer") else "usr"
    sid = None

    try:
        req = urllib.request.Request(
            f"https://{ip}/dyn/login.json",
            data=json.dumps({"right": user_right, "pass": password}).encode("utf-8"),
            headers={"Content-Type": "application/json"}
        )
        with urllib.request.urlopen(req, context=ctx, timeout=5) as resp:
            login_res = json.loads(resp.read().decode("utf-8"))
            sid = login_res.get("result", {}).get("sid")
            err_code = login_res.get("err")

        if not sid:
            if err_code == 401 or login_res.get("result") is None:
                return None, "SMA Inverter Error: Authentication failed (HTTP 401). Check SMA_USER and SMA_PASSWORD in .env."
            elif err_code == 503:
                return state, None  # Session busy
            return None, f"SMA Inverter Error: Inverter rejected login (Code {err_code})."

        # Total Pac / DC / yield, plus Sofie-verified GridMs.W.phsA/B/C keys.
        keys = [
            "6100_40263F00",
            "6100_0046C200",
            "6400_00262200",
            "6400_00260100",
            "6100_40464000",
            "6100_40464100",
            "6100_40464200",
        ]
        val_req = urllib.request.Request(
            f"https://{ip}/dyn/getValues.json?sid={sid}",
            data=json.dumps({"destDev": [], "keys": keys}).encode("utf-8"),
            headers={"Content-Type": "application/json"}
        )
        with urllib.request.urlopen(val_req, context=ctx, timeout=5) as resp:
            val_res = json.loads(resp.read().decode("utf-8"))

        result = val_res.get("result", {})
        if result:
            dev_id = next(iter(result.keys()), None)
            dev_data = result.get(dev_id, {})
            if dev_id:
                state['device_id'] = dev_id

            ac_power = extract_sma_val(dev_data, "6100_40263F00")
            dc_power = extract_sma_val(dev_data, "6100_0046C200")
            today = extract_sma_val(dev_data, "6400_00262200")
            total = extract_sma_val(dev_data, "6400_00260100")

            current_w = ac_power if ac_power is not None else (dc_power if dc_power is not None else 0)
            if current_w < 0:
                current_w = 0

            state['status'] = 'Online'
            state['current_w'] = int(current_w)
            # W4b R5: store phase W only when all three SMA keys return a value.
            p1, p2, p3 = solar_phases_if_complete(
                extract_sma_val(dev_data, "6100_40464000"),
                extract_sma_val(dev_data, "6100_40464100"),
                extract_sma_val(dev_data, "6100_40464200"),
            )
            state['phase_l1_w'] = p1
            state['phase_l2_w'] = p2
            state['phase_l3_w'] = p3
            if today is not None:
                state['today_kwh'] = today / 1000.0
            if total is not None:
                state['total_kwh'] = (total / 1000.0) if total > 500000 else total

        return state, None

    except (urllib.error.URLError, socket.timeout):
        return state, None  # Graceful offline / sleep at night
    except Exception:
        return state, None
    finally:
        if sid:
            try:
                out_req = urllib.request.Request(
                    f"https://{ip}/dyn/logout.json?sid={sid}",
                    data=b"{}", headers={"Content-Type": "application/json"}
                )
                with urllib.request.urlopen(out_req, context=ctx, timeout=3):
                    pass
            except Exception:
                pass


def rpc_webbox(ip, proc, params=None, passwd=None):
    """Executes a JSON-RPC request to Sunny WebBox."""
    req_body = {
        "version": "1.0",
        "proc": proc,
        "id": "1",
        "format": "JSON"
    }
    if passwd is not None:
        req_body["passwd"] = passwd
    if params is not None:
        req_body["params"] = params

    post_data = ("RPC=" + json.dumps(req_body)).encode('utf-8')
    url = f"http://{ip}/rpc"
    req = urllib.request.Request(
        url,
        data=post_data,
        headers={
            "Content-Type": "application/x-www-form-urlencoded",
            "Accept": "application/json"
        }
    )
    with urllib.request.urlopen(req, timeout=5) as resp:
        return json.loads(resp.read().decode('utf-8'))


def _webbox_phase_slot(meta, cname):
    """Return 0/1/2 when a WebBox channel looks like L1/L2/L3 AC power."""
    blob = ((meta or "") + " " + (cname or "")).lower()
    powerish = (
        "pac" in blob
        or "pwr" in blob
        or "watt" in blob
        or "power" in blob
        or "leistung" in blob
        or "gridms.w" in blob
    )
    if not powerish:
        return None
    if "phsa" in blob or "phase a" in blob or "phase l1" in blob or "pac l1" in blob:
        return 0
    if "phsb" in blob or "phase b" in blob or "phase l2" in blob or "pac l2" in blob:
        return 1
    if "phsc" in blob or "phase c" in blob or "phase l3" in blob or "pac l3" in blob:
        return 2
    return None


def fetch_webbox(ip, password, last_state):
    """
    Queries Sunny WebBox gateway via JSON-RPC.
    Retrieves connected inverters, SensorBox environmental metrics, and plant totals.
    Returns: (state_dict, alert_string)
    """
    last_wb = (last_state.get('webbox_data') or {})
    state = {
        'status': 'Offline',
        'ip': ip,
        'name': last_wb.get('name', 'Sunny WebBox'),
        'current_w': 0,
        'today_kwh': last_wb.get('today_kwh'),
        'total_kwh': last_wb.get('total_kwh'),
        'devices': last_wb.get('devices', []),
        'sensorbox': last_wb.get('sensorbox', None),
        'phase_l1_w': None,
        'phase_l2_w': None,
        'phase_l3_w': None,
    }

    if not password:
        return None, "Sunny WebBox Error: Missing SUNNYWEBBOX_PASSWORD in .env."

    md5_pass = hashlib.md5(password.encode('utf-8')).hexdigest()

    def rpc_call(proc, params=None):
        req_body = {
            "version": "1.0",
            "proc": proc,
            "id": "1",
            "format": "JSON",
            "passwd": md5_pass
        }
        if params is not None:
            req_body["params"] = params

        post_data = ("RPC=" + json.dumps(req_body)).encode('utf-8')
        url = f"http://{ip}/rpc"
        req = urllib.request.Request(
            url,
            data=post_data,
            headers={
                "Content-Type": "application/x-www-form-urlencoded",
                "Accept": "application/json"
            }
        )
        with urllib.request.urlopen(req, timeout=5) as resp:
            return json.loads(resp.read().decode('utf-8'))

    try:
        # Step 1: Discover all bus-connected devices
        dev_res = rpc_call("GetDevices")
        if "error" in dev_res:
            err = dev_res["error"]
            err_msg = err.get("message", "Authentication or RPC error")
            return None, f"Sunny WebBox Error: {err_msg}. Check SUNNYWEBBOX_PASSWORD in .env."

        dev_list = dev_res.get("result", {}).get("devices", [])
        if not dev_list:
            state['status'] = 'Online'
            return state, None

        # Step 2: Fetch Plant Overview (Gateway-level memory for Today and Lifetime totals)
        plant_today = None
        plant_total = None
        plant_power = None
        try:
            p_res = rpc_call("GetPlantOverview")
            for item in p_res.get("result", {}).get("overview", []):
                meta = (item.get("meta") or "").lower()
                val = item.get("value")
                unit = (item.get("unit") or "").lower()
                try:
                    fval = float(str(val).replace(',', '.'))
                    if 'mwh' in unit:
                        fval *= 1000.0
                    elif unit == 'wh':
                        fval /= 1000.0
                except (ValueError, TypeError):
                    continue

                if 'gripwr' in meta or 'pwr' in meta:
                    plant_power = max(0.0, fval)
                elif 'tdy' in meta or 'today' in meta or 'heute' in meta:
                    plant_today = fval
                elif 'tot' in meta or 'total' in meta or 'gesamt' in meta:
                    plant_total = fval
        except Exception:
            pass

        # Step 3: Fetch process data for individual devices
        device_keys = [d["key"] for d in dev_list if "key" in d]
        proc_params = {"devices": [{"key": k} for k in device_keys]}
        proc_res = rpc_call("GetProcessData", params=proc_params)

        if "error" in proc_res:
            err = proc_res["error"]
            err_msg = err.get("message", "Error reading process data")
            return None, f"Sunny WebBox Error: {err_msg}."

        res_devices = proc_res.get("result", {}).get("devices", [])

        total_inv_w = 0.0
        total_inv_today = 0.0
        total_inv_total = 0.0
        inverter_found = False
        # W4b: sum inverter phase W only when every contributing inverter has all three.
        phase_sum = [0.0, 0.0, 0.0]
        phase_inverters = 0
        phase_complete = True
        parsed_devices = []
        sensorbox_obj = None

        for d in res_devices:
            d_key = d.get("key", "")
            d_name = d.get("name") or d_key
            channels = d.get("channels", [])

            # Identify if device is a SensorBox
            is_sensor = d_key.startswith("SENS") or any(
                any(x in (c.get("meta") or "").lower() or x in (c.get("name") or "").lower()
                    for x in ['radiation', 'solirr', 'tmpmdul', 'mdul', 'tmpmod', 'wndspd', 'wind'])
                for c in channels
            )

            if is_sensor:
                # Missing channels stay None (NULL in readings) - never invent 0.
                # Live SensorBox has no ambient / gust channels in this parser.
                s_rad = None
                s_mod = None
                s_wnd = None
                for c in channels:
                    meta = (c.get("meta") or "").lower()
                    cname = (c.get("name") or "").lower()
                    raw_val = c.get("value")
                    try:
                        fval = float(str(raw_val).replace(',', '.'))
                    except (ValueError, TypeError):
                        continue

                    # Solar Radiation (W/m²)
                    if 'intsolirr' in meta or ('solirr' in meta and 'ext' not in meta) or ('rad' in meta and 'ext' not in meta):
                        s_rad = fval
                    elif 'extsolirr' in meta and s_rad is None:
                        s_rad = fval

                    # Module Temperature (°C) - matches 'TmpMdul C'
                    elif 'mdul' in meta or 'modul' in meta or 'module' in cname or 'tmpmdul' in meta:
                        s_mod = fval

                    # Wind Speed (m/s)
                    elif 'wnd' in meta or 'wind' in meta or 'vel' in meta:
                        s_wnd = fval

                sensorbox_obj = {
                    'key': d_key,
                    'name': d_name,
                    'radiation': s_rad,
                    'temp_module': s_mod,
                    'wind_speed': s_wnd,
                }
                summary_bits = []
                if s_rad is not None:
                    summary_bits.append(f"{s_rad:,.0f} W/m²")
                if s_mod is not None:
                    summary_bits.append(f"{s_mod:.1f} °C")
                if s_wnd is not None:
                    summary_bits.append(f"{s_wnd:.1f} m/s")
                parsed_devices.append({
                    'key': d_key,
                    'name': d_name,
                    'type': 'sensor',
                    'summary': " · ".join(summary_bits) if summary_bits else "SensorBox",
                })

            else:
                # Inverter Device
                p_w = 0.0
                today_k = None
                total_k = None

                inv_phase = [None, None, None]
                for c in channels:
                    meta = (c.get("meta") or "").lower()
                    cname = (c.get("name") or "").lower()
                    unit = (c.get("unit") or "").lower()
                    raw_val = c.get("value")
                    try:
                        fval = float(str(raw_val).replace(',', '.'))
                    except (ValueError, TypeError):
                        continue

                    slot = _webbox_phase_slot(meta, cname)
                    if slot is not None:
                        if 'kw' in unit:
                            fval *= 1000.0
                        inv_phase[slot] = max(0.0, fval)
                        continue

                    # 1. AC Active Power (Pac)
                    if 'pac' in meta or 'pwr' in meta or 'power' in cname or 'leistung' in cname:
                        if 'kw' in unit:
                            fval *= 1000.0
                        p_w = max(0.0, fval)

                    # 2. Today Yield (if inverter reports channel directly)
                    elif any(x in meta for x in ['etoday', 'e-today', 'egytdy', 'heute']) or 'today' in cname:
                        if 'mwh' in unit:
                            fval *= 1000.0
                        elif unit == 'wh':
                            fval /= 1000.0
                        today_k = fval

                    # 3. Energy Total (E-Total ONLY - exclude h-Total and operating hours)
                    elif ('e-tot' in meta or 'etot' in meta or 'egytot' in meta) or (
                        'tot' in meta and 'h-tot' not in meta and 'h_' not in meta and 'hour' not in cname
                    ):
                        if 'mwh' in unit:
                            fval *= 1000.0
                        elif unit == 'wh':
                            fval /= 1000.0
                        total_k = fval

                inverter_found = True
                total_inv_w += p_w
                if inv_phase[0] is not None and inv_phase[1] is not None and inv_phase[2] is not None:
                    phase_sum[0] += inv_phase[0]
                    phase_sum[1] += inv_phase[1]
                    phase_sum[2] += inv_phase[2]
                    phase_inverters += 1
                else:
                    phase_complete = False

                # Fallback to plant overview values if inverter channels were empty (night standby)
                dev_today = today_k if today_k is not None else (plant_today if plant_today is not None else 0.0)
                dev_total = total_k if total_k is not None else (plant_total if plant_total is not None else 0.0)

                total_inv_today += dev_today
                total_inv_total += dev_total

                parsed_devices.append({
                    'key': d_key,
                    'name': d_name,
                    'type': 'inverter',
                    'power_w': int(p_w),
                    'today_kwh': dev_today,
                    'total_kwh': dev_total
                })

        state['status'] = 'Online'
        state['devices'] = parsed_devices
        state['sensorbox'] = sensorbox_obj

        if inverter_found:
            state['current_w'] = int(total_inv_w)
            state['today_kwh'] = total_inv_today if total_inv_today > 0 else plant_today
            state['total_kwh'] = total_inv_total if total_inv_total > 0 else plant_total
            if phase_complete and phase_inverters > 0:
                sp1, sp2, sp3 = solar_phases_if_complete(
                    phase_sum[0], phase_sum[1], phase_sum[2]
                )
                state['phase_l1_w'] = sp1
                state['phase_l2_w'] = sp2
                state['phase_l3_w'] = sp3
        elif plant_power is not None:
            state['current_w'] = int(plant_power)
            state['today_kwh'] = plant_today
            state['total_kwh'] = plant_total

        return state, None

    except (urllib.error.URLError, socket.timeout):
        return state, None  # Graceful offline / night standby
    except Exception:
        return state, None

def run_poll():
    """Master polling pipeline enforcing fatal P1 hierarchy and addon solar processing."""
    # Prevent concurrent runs from stacking processes if network or DB stalls
    try:
        lock_fd = open('/tmp/p1_logger.lock', 'w')
        fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except (IOError, BlockingIOError):
        sys.exit(0)

    try:
        conn = init_db()
        site_config.ensure_schema(conn)
        settings = site_config.load_settings(conn)

        # P1 address + A15 active flags come from the Settings page (app_settings).
        stored_flags = site_config.load_stored(conn)
        active_check = dict(settings)
        for _ak in site_config.INTEGRATION_ACTIVE_KEYS.values():
            if _ak not in stored_flags:
                active_check.pop(_ak, None)

        p1_ip = settings.get('p1_ip', '').strip()
        if not p1_ip:
            err_msg = "Configuration error: P1 address is not set. Open Settings in the dashboard."
            log_event("ERROR", err_msg)
            store_fatal_error(err_msg)
            conn.close()
            print(err_msg)
            sys.exit(0)

        if not site_config.integration_active(active_check, 'p1'):
            err_msg = (
                "P1 is inactive (last Settings probe failed or was offline). "
                "Fix the P1 address on Settings and Save again."
            )
            log_event("ERROR", err_msg)
            store_fatal_error(err_msg)
            conn.close()
            print(err_msg)
            sys.exit(0)

        args = [a.lower() for a in sys.argv]
        is_forced = '-force' in args or '--force' in args

        now = datetime.now()
        timestamp = now.strftime('%Y-%m-%d %H:%M:%S')

        cur = conn.cursor()

        last_state_data = {}
        if not is_forced:
            cur.execute("SELECT updated_at, data_json FROM latest_state WHERE id = 1")
            last_row = cur.fetchone()
            if last_row:
                try:
                    last_dt = datetime.strptime(last_row[0], '%Y-%m-%d %H:%M:%S')
                    if (now - last_dt).total_seconds() < 45:
                        print("P1 meter live. (Already logged recently)")
                        conn.close()
                        sys.exit(0)
                    last_state_data = json.loads(last_row[1])
                except Exception:
                    pass

        # 3. Fetch P1 Meter
        try:
            p1_data = fetch_p1(p1_ip)
            if not isinstance(p1_data, dict) or 'active_power_w' not in p1_data:
                raise ValueError("Payload missing active_power_w")
        except (urllib.error.URLError, socket.timeout):
            err_msg = f"Connection error: Unable to reach P1 meter at {p1_ip}."
            log_event("ERROR", err_msg)
            store_fatal_error(err_msg)
            conn.close()
            print(err_msg)
            sys.exit(0)
        except Exception:
            err_msg = f"Payload error: P1 smart meter at {p1_ip} returned malformed data."
            log_event("ERROR", err_msg)
            store_fatal_error(err_msg)
            conn.close()
            print(err_msg)
            sys.exit(0)

        # 4. Check Solar Addons (SMA & WebBox) when active only (A15).
        alerts = []

        # SMA Inverter (optional). Empty address or inactive => skip poll.
        sma_ip = settings.get('sma_ip', '').strip()
        sma_data = None
        if sma_ip and site_config.integration_active(active_check, 'sma'):
            sma_user = settings.get('sma_user', '').strip() or 'usr'
            sma_pwd = settings.get('sma_password', '')
            sma_data, sma_alert = fetch_sma(sma_ip, sma_user, sma_pwd, last_state_data)
            if sma_alert:
                alerts.append(sma_alert)

        # Sunny WebBox (optional).
        wb_ip = settings.get('sunnywebbox_ip', '').strip()
        webbox_data = None
        if wb_ip and site_config.integration_active(active_check, 'sunnywebbox'):
            wb_pwd = settings.get('sunnywebbox_password', '')
            webbox_data, wb_alert = fetch_webbox(wb_ip, wb_pwd, last_state_data)
            if wb_alert:
                alerts.append(wb_alert)

        # 5. Aggregate Solar Generation
        total_solar_w = 0
        today_solar_kwh = 0.0
        total_solar_kwh = 0.0
        has_solar = False
        solar_l1_w = None
        solar_l2_w = None
        solar_l3_w = None

        if sma_data is not None:
            has_solar = True
            total_solar_w += sma_data.get('current_w', 0)
            solar_l1_w, solar_l2_w, solar_l3_w = solar_phases_if_complete(
                sma_data.get('phase_l1_w'),
                sma_data.get('phase_l2_w'),
                sma_data.get('phase_l3_w'),
            )
            if sma_data.get('today_kwh') is not None:
                today_solar_kwh += sma_data['today_kwh']
            if sma_data.get('total_kwh') is not None:
                total_solar_kwh += sma_data['total_kwh']

        if webbox_data is not None:
            has_solar = True
            total_solar_w += webbox_data.get('current_w', 0)
            # R6: SMA and WebBox are mutually exclusive; WebBox phases replace SMA.
            solar_l1_w, solar_l2_w, solar_l3_w = solar_phases_if_complete(
                webbox_data.get('phase_l1_w'),
                webbox_data.get('phase_l2_w'),
                webbox_data.get('phase_l3_w'),
            )
            if webbox_data.get('today_kwh') is not None:
                today_solar_kwh += webbox_data['today_kwh']
            if webbox_data.get('total_kwh') is not None:
                total_solar_kwh += webbox_data['total_kwh']

        # 6. Extract P1 Utility Meters (Nullable water handling)
        gas, water = None, None
        for ext in p1_data.get('external', []):
            if ext.get('type') == 'gas_meter':
                gas = float(ext['value'])
            elif ext.get('type') == 'water_meter':
                water = float(ext['value'])

        active_power = int(p1_data.get('active_power_w', 0))

        # B1 / B1c2: Marstek L6 W for house load and readings dual-write.
        # House = solar + grid - battery (charge +, discharge -).
        batt_power = batt_soc = batt_chg = batt_dis = None
        live_batt_w = None
        if site_config.integration_active(active_check, 'marstek'):
            ensure_warehouse_battery_schema(conn)
            # Prefer 1 s live JSON for calculated home; minute snap for readings row.
            live_row = conn.execute(
                "SELECT value FROM app_settings WHERE key = 'marstek_live_json' LIMIT 1"
            ).fetchone()
            if live_row and live_row[0]:
                try:
                    live_obj = json.loads(str(live_row[0]))
                    if isinstance(live_obj, dict) and live_obj.get('ac_power_w') is not None:
                        live_batt_w = int(live_obj['ac_power_w'])
                except (TypeError, ValueError, json.JSONDecodeError):
                    live_batt_w = None
            minute_ts = int(now.replace(second=0, microsecond=0).timestamp())
            snap = conn.execute(
                """
                SELECT battery_power_w, battery_soc_pct, battery_chg_kwh, battery_dis_kwh
                FROM marstek_minute_snap
                WHERE ts IN (?, ?)
                ORDER BY ts DESC
                LIMIT 1
                """,
                (minute_ts - 60, minute_ts),
            ).fetchone()
            if snap is not None:
                batt_power, batt_soc, batt_chg, batt_dis = snap
            if live_batt_w is None and batt_power is not None:
                live_batt_w = int(batt_power)

        if has_solar:
            if live_batt_w is not None:
                home_consumption_w = max(0, int(total_solar_w) + active_power - live_batt_w)
            else:
                home_consumption_w = max(0, int(total_solar_w) + active_power)
        else:
            if live_batt_w is not None:
                home_consumption_w = max(0, active_power - live_batt_w)
            else:
                home_consumption_w = max(0, active_power)

        # A16: per-phase W (3-phase plants only); scale so sum matches active_power.
        power_l1_w, power_l2_w, power_l3_w, phase_warn = compute_phase_powers(
            p1_data, active_power
        )
        if phase_warn:
            alerts.append(phase_warn)

        # 7. Construct Full JSON Snapshot
        full_state = {
            'fatal_error': None,
            'has_solar': has_solar,
            'has_sma': (sma_data is not None),
            'has_webbox': (webbox_data is not None),
            'has_water': (water is not None),
            'alerts': alerts,
            'p1_data': p1_data,
            'sma_data': sma_data,
            'webbox_data': webbox_data,
            'calculated': {
                'total_solar_w': total_solar_w,
                'today_solar_kwh': today_solar_kwh if has_solar else None,
                'total_solar_kwh': total_solar_kwh if has_solar else None,
                'home_consumption_w': home_consumption_w
            }
        }

        # Extract SensorBox metrics if available
        s_box = webbox_data.get('sensorbox') if webbox_data else None
        rad = s_box.get('radiation') if s_box else None
        t_mod = s_box.get('temp_module') if s_box else None
        w_spd = s_box.get('wind_speed') if s_box else None

        # Calculate total import / export and fetch capacity peak
        tot_import = float(p1_data.get('total_power_import_kwh') or 0.0)
        tot_export = float(p1_data.get('total_power_export_kwh') or 0.0)
        cap_peak = int(p1_data.get('montly_power_peak_w') or 0)

        # 8. Commit to Database
        try:
            with conn:
                conn.execute("""
                    INSERT OR IGNORE INTO readings
                    (timestamp, active_power, solar_power, import_t1, import_t2, export_t1, export_t2,
                     total_import, total_export, capacity_peak_w, solar_total_kwh,
                     solar_radiation, temp_module, wind_speed, gas, water,
                     power_l1_w, power_l2_w, power_l3_w,
                     solar_l1_w, solar_l2_w, solar_l3_w,
                     battery_power_w, battery_soc_pct, battery_chg_kwh, battery_dis_kwh)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                """, (
                    timestamp,
                    active_power,
                    total_solar_w,
                    float(p1_data.get('total_power_import_t1_kwh', 0.0)),
                    float(p1_data.get('total_power_import_t2_kwh', 0.0)),
                    float(p1_data.get('total_power_export_t1_kwh', 0.0)),
                    float(p1_data.get('total_power_export_t2_kwh', 0.0)),
                    tot_import,
                    tot_export,
                    cap_peak,
                    total_solar_kwh if has_solar else None,
                    rad,
                    t_mod,
                    w_spd,
                    gas,
                    water,
                    power_l1_w,
                    power_l2_w,
                    power_l3_w,
                    solar_l1_w,
                    solar_l2_w,
                    solar_l3_w,
                    batt_power,
                    batt_soc,
                    batt_chg,
                    batt_dis,
                ))
                # B1d: INSERT OR IGNORE leaves a prior row forever null if the snap
                # was late. Apply minute snaps onto readings in that local minute.
                if site_config.integration_active(active_check, 'marstek'):
                    for snap_ts in (minute_ts - 60, minute_ts):
                        snap_row = conn.execute(
                            """
                            SELECT battery_power_w, battery_soc_pct,
                                   battery_chg_kwh, battery_dis_kwh
                            FROM marstek_minute_snap WHERE ts = ? LIMIT 1
                            """,
                            (snap_ts,),
                        ).fetchone()
                        if snap_row is None:
                            continue
                        sp, ss, sc, sd = snap_row
                        if sp is None and ss is None and sc is None and sd is None:
                            continue
                        minute_start = datetime.fromtimestamp(snap_ts).strftime(
                            '%Y-%m-%d %H:%M:00'
                        )
                        minute_end = datetime.fromtimestamp(snap_ts).strftime(
                            '%Y-%m-%d %H:%M:59'
                        )
                        conn.execute(
                            """
                            UPDATE readings
                            SET battery_power_w = COALESCE(?, battery_power_w),
                                battery_soc_pct = COALESCE(?, battery_soc_pct),
                                battery_chg_kwh = COALESCE(?, battery_chg_kwh),
                                battery_dis_kwh = COALESCE(?, battery_dis_kwh)
                            WHERE timestamp >= ? AND timestamp <= ?
                              AND (
                                battery_power_w IS NULL
                                OR battery_soc_pct IS NULL
                                OR battery_chg_kwh IS NULL
                                OR battery_dis_kwh IS NULL
                              )
                            """,
                            (sp, ss, sc, sd, minute_start, minute_end),
                        )
                conn.execute("""
                    INSERT INTO latest_state (id, updated_at, data_json)
                    VALUES (1, ?, ?)
                    ON CONFLICT(id) DO UPDATE SET updated_at=excluded.updated_at, data_json=excluded.data_json
                """, (timestamp, json.dumps(full_state)))

                # no deletion!
                # conn.execute("DELETE FROM readings WHERE id NOT IN (SELECT id FROM readings ORDER BY id DESC LIMIT ?)", (MAX_ROWS,))

            conn.close()

            # Update event streak
            if alerts:
                log_event("WARN", "P1 read & DB saved. Alerts: " + "; ".join(alerts))
            else:
                devs = ["P1"]
                if sma_data:
                    devs.append(f"SMA({sma_data['status']})")
                if webbox_data:
                    devs.append(f"WebBox({webbox_data['status']})")
                log_event("SUCCESS", "Polled " + " & ".join(devs))

            print(f"Poll successful. P1: {p1_ip} | Solar: {total_solar_w}W")
            sys.exit(0)

        except Exception as e:
            msg = f"Database commit error: {e}"
            print(msg)
            log_event("ERROR", msg)
            conn.close()
            sys.exit(0)

    except Exception as unexpected:
        sys.stderr.write(f"Unexpected error: {unexpected}\n")
        sys.exit(0)


def show_log():
    if not os.path.exists(DB_FILE):
        print(f"Database file not found at: {DB_FILE}")
        sys.exit(0)
    try:
        conn = sqlite3.connect(DB_FILE)
        cur = conn.cursor()
        cur.execute("SELECT first_seen, last_seen, status, count, message FROM system_logs ORDER BY id DESC LIMIT 20")
        rows = cur.fetchall()
        conn.close()

        print(f"--- Last {len(rows)} event streaks ---")
        for r in reversed(rows):
            f_seen, l_seen, stat, count, msg = r
            t_span = f"[{f_seen}]" if f_seen == l_seen else f"[{f_seen} -> {l_seen}]"
            print(f"{t_span} [{stat.ljust(7)}] (x{str(count).ljust(4)}) {msg}")
    except Exception as e:
        print(f"Error reading DB: {e}")
    sys.exit(0)


if __name__ == "__main__":
    args = [a.lower() for a in sys.argv]
    if '-poll' in args or '--poll' in args:
        run_poll()
    elif '-log' in args or '--log' in args:
        show_log()
    else:
        print("P1 & Solar Data Logger (SQLite Edition)")
        print("Usage: python3 logger.py [-poll | -poll -force | -log]")