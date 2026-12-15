#!/usr/bin/env python3
# --- file: integration_probes.py ---
"""Structured live-integration probes for Settings Save (A15) and powertests.

Status values: ok | fail | offline | skipped
No pip dependencies. Console / JSON CLI for PHP.
"""
from __future__ import annotations

import concurrent.futures
import hashlib
import json
import os
import socket
import ssl
import sys
import urllib.error
import urllib.request
from typing import Any, Dict, List, Optional, Set

import site_config

ProbeResult = Dict[str, Any]


def _result(status: str, message: str, data: Optional[Any] = None) -> ProbeResult:
    out: ProbeResult = {"status": status, "message": message}
    if data is not None:
        out["data"] = data
    return out


def probe_p1(ip: str) -> ProbeResult:
    """HTTP GET /api/v1/data on the P1 meter."""
    host = (ip or "").strip()
    if not host:
        return _result("skipped", "P1 address is empty.")
    url = f"http://{host}/api/v1/data"
    try:
        req = urllib.request.Request(url)
        with urllib.request.urlopen(req, timeout=5) as resp:
            data = json.loads(resp.read().decode("utf-8"))
        if not isinstance(data, dict) or "active_power_w" not in data:
            return _result("fail", f"P1 at {host} returned an unexpected payload.")
        return _result("ok", f"P1 at {host} is online.", data)
    except urllib.error.URLError as exc:
        reason = getattr(exc, "reason", exc)
        return _result("fail", f"Unable to reach P1 at {host}: {reason}")
    except json.JSONDecodeError:
        return _result("fail", f"P1 at {host} returned invalid JSON.")
    except Exception as exc:
        return _result("fail", f"P1 probe error: {exc}")


def probe_sma(ip: str, user: str, password: str) -> ProbeResult:
    """SMA WebConnect login + a small values read."""
    host = (ip or "").strip()
    if not host:
        return _result("skipped", "SMA address is empty.")
    if not password:
        return _result("fail", "SMA password is missing.")

    ctx = ssl._create_unverified_context()
    # No free-text username on WebConnect. "sma_user" only picks right:
    # "istl"/"installer" -> installer; anything else (incl. empty) -> "usr".
    # Settings UI no longer edits this field; kept in app_settings for now.
    right = "istl" if (user or "").strip().lower() in ("istl", "installer") else "usr"
    sid = None
    try:
        req = urllib.request.Request(
            f"https://{host}/dyn/login.json",
            data=json.dumps({"right": right, "pass": password}).encode("utf-8"),
            headers={"Content-Type": "application/json"},
        )
        with urllib.request.urlopen(req, context=ctx, timeout=6) as resp:
            login_res = json.loads(resp.read().decode("utf-8"))
        sid = (login_res.get("result") or {}).get("sid")
        err_code = login_res.get("err")
        if not sid:
            if err_code == 401:
                return _result("fail", "SMA authentication failed (401).")
            if err_code == 503:
                return _result("fail", "SMA session limit reached (503). Try again later.")
            return _result("fail", f"SMA login rejected: {login_res}")

        keys = [
            "6100_40263F00",
            "6100_0046C200",
            "6400_00262200",
            "6400_00260100",
            "6800_085C5E00",
            "6800_00A21E00",
        ]
        val_req = urllib.request.Request(
            f"https://{host}/dyn/getValues.json?sid={sid}",
            data=json.dumps({"destDev": [], "keys": keys}).encode("utf-8"),
            headers={"Content-Type": "application/json"},
        )
        with urllib.request.urlopen(val_req, context=ctx, timeout=6) as resp:
            val_res = json.loads(resp.read().decode("utf-8"))
        return _result("ok", f"SMA at {host} is online.", val_res)
    except (urllib.error.URLError, socket.timeout):
        return _result(
            "offline",
            f"Unable to reach SMA at {host} (standby / night sleep or network).",
        )
    except Exception as exc:
        return _result("fail", f"SMA probe error: {exc}")
    finally:
        if sid:
            try:
                out_req = urllib.request.Request(
                    f"https://{host}/dyn/logout.json?sid={sid}",
                    data=b"{}",
                    headers={"Content-Type": "application/json"},
                )
                with urllib.request.urlopen(out_req, context=ctx, timeout=3):
                    pass
            except Exception:
                pass


def probe_webbox(ip: str, password: str) -> ProbeResult:
    """Sunny WebBox GetPlantOverview RPC."""
    host = (ip or "").strip()
    if not host:
        return _result("skipped", "Sunny WebBox address is empty.")
    if not password:
        return _result("fail", "Sunny WebBox password is missing.")

    md5_pass = hashlib.md5(password.encode("utf-8")).hexdigest()

    def rpc_call(proc: str, params: Optional[Any] = None) -> Dict[str, Any]:
        payload: Dict[str, Any] = {
            "version": "1.0",
            "proc": proc,
            "id": "1",
            "format": "JSON",
            "passwd": md5_pass,
        }
        if params is not None:
            payload["params"] = params
        post_data = ("RPC=" + json.dumps(payload)).encode("utf-8")
        req = urllib.request.Request(
            f"http://{host}/rpc",
            data=post_data,
            headers={
                "Content-Type": "application/x-www-form-urlencoded",
                "Accept": "application/json",
            },
        )
        with urllib.request.urlopen(req, timeout=5) as resp:
            return json.loads(resp.read().decode("utf-8"))

    try:
        plant = rpc_call("GetPlantOverview")
        if "error" in plant:
            err = plant.get("error") or {}
            msg = err.get("message") if isinstance(err, dict) else str(err)
            return _result("fail", f"WebBox authentication failed: {msg}")
        devices_res = rpc_call("GetDevices")
        return _result(
            "ok",
            f"Sunny WebBox at {host} is online.",
            {"plant": plant, "devices": devices_res},
        )
    except (urllib.error.URLError, socket.timeout):
        return _result(
            "offline",
            f"Unable to reach Sunny WebBox at {host} (power / network).",
        )
    except Exception as exc:
        return _result("fail", f"WebBox probe error: {exc}")


def probe_sunnyportal(
    user: str,
    password: str,
    plant_id: str,
    timezone_name: str = "",
) -> ProbeResult:
    """Login-only check against ennexOS (no channel discovery)."""
    u = (user or "").strip()
    p = (password or "").strip()
    plant = (plant_id or "").strip()
    if not u and not p and not plant:
        return _result("skipped", "Sunny Portal is empty.")
    if not u or not p or not plant:
        return _result(
            "fail",
            "Sunny Portal needs user, password, and plant id together.",
        )
    try:
        # Local import keeps powertests / Settings free of portal pull side effects.
        # H1: bound per-step (8s) and total login time (15s) so cloud stalls never
        # trip 60s HTTP gateway / PHP-FPM timeouts during Settings Save.
        import sunnyportal_pull

        sunnyportal_pull.login_and_token(
            plant,
            u,
            p,
            timeout=8.0,
            max_total_seconds=15.0,
        )
        zone = (timezone_name or "").strip() or "Europe/Paris"
        return _result(
            "ok",
            f"Sunny Portal login OK (plant {plant}, zone {zone}).",
        )
    except SystemExit as exc:
        return _result("fail", str(exc) or "Sunny Portal login failed.")
    except (urllib.error.URLError, socket.timeout) as exc:
        return _result("offline", f"Sunny Portal unreachable: {exc}")
    except Exception as exc:
        return _result("fail", f"Sunny Portal probe error: {exc}")


def probe_marstek(ip: str, unit_id: str = "1") -> ProbeResult:
    """Modbus TCP probe for Marstek Venus (B1).

    When the poller heartbeat is fresh, request a probe through the poller
    (sole Modbus owner). Otherwise open a direct short-lived Modbus session.
    """
    host = (ip or "").strip()
    if not host:
        return _result("skipped", "Marstek address is empty.")
    try:
        unit = int(float((unit_id or "1").strip() or "1"))
    except ValueError:
        return _result("fail", "Marstek unit ID must be an integer (default 1).")

    db_path = site_config.resolve_db_path()
    conn = __import__("sqlite3").connect(db_path, timeout=10)
    try:
        site_config.ensure_schema(conn)
        stored = site_config.load_stored(conn)
    finally:
        conn.close()

    # H3: health SoT is marstek/poller.heartbeat (file); fall back to legacy app_settings.
    import time as _time_mod

    hb = 0
    hb_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "marstek", "poller.heartbeat")
    try:
        with open(hb_path, "r", encoding="ascii", errors="replace") as fh:
            hb_raw_file = (fh.read() or "").strip()
        if hb_raw_file:
            hb = int(float(hb_raw_file))
    except (OSError, ValueError):
        hb = 0
    if hb <= 0:
        hb_raw = (stored.get("marstek_poller_heartbeat_ts") or "").strip()
        try:
            hb = int(float(hb_raw)) if hb_raw else 0
        except ValueError:
            hb = 0
    poller_alive = hb > 0 and (int(_time_mod.time()) - hb) <= 15

    if poller_alive:
        import time as _time

        req_ts = int(_time.time())
        conn = __import__("sqlite3").connect(db_path, timeout=10)
        try:
            with conn:
                conn.execute(
                    "INSERT INTO app_settings (key, value) VALUES (?, ?) "
                    "ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                    ("marstek_probe_request_ts", str(req_ts)),
                )
        finally:
            conn.close()
        deadline = _time.time() + 8.0
        while _time.time() < deadline:
            _time.sleep(0.4)
            conn = __import__("sqlite3").connect(db_path, timeout=10)
            try:
                site_config.ensure_schema(conn)
                stored = site_config.load_stored(conn)
            finally:
                conn.close()
            done_raw = (stored.get("marstek_probe_done_ts") or "").strip()
            try:
                done = int(float(done_raw)) if done_raw else 0
            except ValueError:
                done = 0
            if done >= req_ts:
                raw = (stored.get("marstek_probe_result_json") or "").strip()
                try:
                    payload = json.loads(raw) if raw else {}
                except json.JSONDecodeError:
                    payload = {}
                status = str(payload.get("status") or "fail")
                message = str(payload.get("message") or "Marstek probe returned no message.")
                return _result(status, message)
        return _result("fail", "Marstek poller did not answer the probe in time.")

    # Direct probe when poller is not running.
    try:
        from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError
        from marstek import registers as marstek_registers
    except Exception as exc:
        return _result("fail", f"Marstek probe modules missing: {exc}")
    try:
        with ModbusTcpClient(host, unit_id=unit, timeout_s=3.0) as client:
            regs = client.read_holding_registers(marstek_registers.REG_SOC_PCT, 1)
            soc = marstek_registers.decode_u16(regs[0]) * marstek_registers.SCALE_SOC
        return _result(
            "ok",
            f"Marstek at {host} unit {unit} is online (SOC {soc}%).",
            {"soc": soc, "unit_id": unit},
        )
    except ModbusTcpError as exc:
        return _result("fail", f"Marstek Modbus error at {host}: {exc}")
    except (OSError, socket.timeout) as exc:
        return _result("offline", f"Unable to reach Marstek at {host}: {exc}")
    except Exception as exc:
        return _result("fail", f"Marstek probe error: {exc}")


def probe_wanos(ip: str, api_key: str) -> ProbeResult:
    """GET /api/bridge/probe with Bearer machine API key (W2)."""
    host = (ip or "").strip()
    key = (api_key or "").strip()
    if not host and not key:
        return _result("skipped", "WanOS address and API key are empty.")
    if not host or not key:
        return _result("fail", "WanOS address and API key are both required.")
    if host.startswith("http://") or host.startswith("https://"):
        base = host.rstrip("/")
    else:
        # WanOS nginx 301 HTTP -> HTTPS; default https so Bearer survives.
        base = "https://" + host.rstrip("/")
    url = base + "/api/bridge/probe"
    try:
        req = urllib.request.Request(
            url,
            headers={
                "Authorization": "Bearer " + key,
                "Accept": "application/json",
            },
        )
        with urllib.request.urlopen(req, timeout=5) as resp:
            data = json.loads(resp.read().decode("utf-8"))
        if not isinstance(data, dict) or not data.get("ok"):
            return _result("fail", f"WanOS at {host} returned an unexpected probe payload.")
        return _result("ok", f"WanOS bridge at {host} is online.")
    except urllib.error.HTTPError as exc:
        if exc.code in (401, 403):
            return _result("fail", f"WanOS bridge auth failed ({exc.code}). Check the API key.")
        return _result("fail", f"WanOS bridge HTTP {exc.code}.")
    except urllib.error.URLError as exc:
        reason = getattr(exc, "reason", exc)
        return _result("offline", f"Unable to reach WanOS at {host}: {reason}")
    except json.JSONDecodeError:
        return _result("fail", f"WanOS at {host} returned invalid JSON.")
    except Exception as exc:
        return _result("fail", f"WanOS probe error: {exc}")


def _probe_one(settings: Dict[str, str], name: str) -> ProbeResult:
    """Execute one named integration probe against resolved settings."""
    if name == "p1":
        return probe_p1(settings.get("p1_ip", ""))
    if name == "sma":
        return probe_sma(
            settings.get("sma_ip", ""),
            settings.get("sma_user", "") or "usr",
            settings.get("sma_password", ""),
        )
    if name == "sunnywebbox":
        return probe_webbox(
            settings.get("sunnywebbox_ip", ""),
            settings.get("sunnywebbox_password", ""),
        )
    if name == "sunnyportal":
        return probe_sunnyportal(
            settings.get("sunnyportal_user", ""),
            settings.get("sunnyportal_password", ""),
            settings.get("sunnyportal_plant_id", ""),
            settings.get("sunnyportal_timezone", ""),
        )
    if name == "wanos":
        return probe_wanos(
            settings.get("wanos_ip", ""),
            settings.get("wanos_api_key", ""),
        )
    if name == "marstek":
        return probe_marstek(
            settings.get("marstek_ip", ""),
            settings.get("marstek_unit_id", "1"),
        )
    return _result("fail", f"Unknown integration: {name}")


def probe_selected(settings: Dict[str, str], names: List[str]) -> Dict[str, ProbeResult]:
    """Run named probes concurrently against a settings dict (resolved passwords)."""
    unique_names: List[str] = []
    seen: Set[str] = set()
    for raw_name in names:
        if raw_name not in seen:
            seen.add(raw_name)
            unique_names.append(raw_name)
    if not unique_names:
        return {}
    if len(unique_names) == 1:
        only = unique_names[0]
        return {only: _probe_one(settings, only)}

    results_by_name: Dict[str, ProbeResult] = {}
    workers = max(1, min(6, len(unique_names)))
    with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
        future_map = {
            pool.submit(_probe_one, settings, name): name for name in unique_names
        }
        for fut in concurrent.futures.as_completed(future_map):
            name = future_map[fut]
            try:
                results_by_name[name] = fut.result()
            except Exception as exc:
                results_by_name[name] = _result("fail", f"{name} probe error: {exc}")

    return {name: results_by_name[name] for name in unique_names}


def main() -> None:
    """CLI: JSON object on stdin -> JSON probe results on stdout.

    Input: {"probe": ["p1","sma",...], "settings": { ... }}
    """
    raw = sys.stdin.read()
    try:
        payload = json.loads(raw) if raw.strip() else {}
    except json.JSONDecodeError:
        print(json.dumps({"error": "Invalid JSON on stdin."}))
        raise SystemExit(2)
    names = payload.get("probe") or []
    settings = payload.get("settings") or {}
    if not isinstance(names, list) or not isinstance(settings, dict):
        print(json.dumps({"error": "Expected probe list and settings object."}))
        raise SystemExit(2)
    # Strip nested data from responses for a smaller PHP payload.
    results = probe_selected(
        {str(k): "" if v is None else str(v) for k, v in settings.items()},
        [str(n) for n in names],
    )
    slim = {
        key: {"status": val.get("status"), "message": val.get("message")}
        for key, val in results.items()
    }
    print(json.dumps(slim))


if __name__ == "__main__":
    main()
