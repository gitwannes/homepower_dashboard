#!/usr/bin/env python3
# --- file: helpers/sma_phase_probe.py ---
"""
Probe SMA WebConnect for total and per-phase AC power.

Reads SMA IP / user / password from meter_history.db app_settings.
Does not write the warehouse. Prints ASCII only. Does not print the password.

Sofie NAS (after the operator copies this file onto the host):
  /volume1/web/run_python.sh /volume1/web/helpers/sma_phase_probe.py
"""
from __future__ import annotations

import json
import os
import socket
import sqlite3
import ssl
import sys
import urllib.error
import urllib.request
from typing import Any, Dict, List, Optional, Tuple

# App root is the parent of helpers/ when the script lives in the clone or on the NAS.
_APP_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _APP_ROOT not in sys.path:
    sys.path.insert(0, _APP_ROOT)

import site_config  # noqa: E402

# Total Pac (logger today) plus two community key sets for GridMs.W.phsA/B/C.
PROBE_KEYS: List[Tuple[str, str]] = [
    ("total_w", "6100_40263F00"),
    ("l1_a", "6100_40463600"),
    ("l2_a", "6100_40463700"),
    ("l3_a", "6100_40463800"),
    ("l1_b", "6100_40464000"),
    ("l2_b", "6100_40464100"),
    ("l3_b", "6100_40464200"),
]


def _extract_sma_val(device_dict: Dict[str, Any], key: str) -> Optional[float]:
    """Same channel unwrap as logger.extract_sma_val."""
    reg = device_dict.get(key)
    if not reg or not isinstance(reg, dict):
        return None
    channel = next(iter(reg.values()), [])
    if channel and isinstance(channel, list) and len(channel) > 0:
        val = channel[0].get("val")
        if val is not None and isinstance(val, (int, float)):
            return float(val)
    return None


def _post_json(url: str, payload: Dict[str, Any], ctx: ssl.SSLContext, timeout: int) -> Dict[str, Any]:
    req = urllib.request.Request(
        url,
        data=json.dumps(payload).encode("utf-8"),
        headers={"Content-Type": "application/json"},
    )
    with urllib.request.urlopen(req, context=ctx, timeout=timeout) as resp:
        raw = resp.read().decode("utf-8")
    parsed = json.loads(raw)
    if not isinstance(parsed, dict):
        raise RuntimeError("SMA response is not a JSON object")
    return parsed


def main() -> int:
    db_path = site_config.resolve_db_path()
    if not os.path.isfile(db_path):
        sys.stderr.write("Database not found: %s\n" % db_path)
        return 1

    conn = sqlite3.connect(db_path)
    try:
        settings = site_config.load_settings(conn)
    finally:
        conn.close()

    ip = (settings.get("sma_ip") or "").strip()
    user = (settings.get("sma_user") or "").strip() or "usr"
    password = settings.get("sma_password") or ""
    if not ip or not password:
        sys.stderr.write("SMA IP or password missing in Settings.\n")
        return 1

    user_right = "istl" if user.lower() in ("istl", "installer") else "usr"
    ctx = ssl._create_unverified_context()
    sid: Optional[str] = None
    print("SMA phase probe")
    print("db: %s" % db_path)
    print("sma_ip: %s" % ip)
    print("login_right: %s" % user_right)

    try:
        login_res = _post_json(
            "https://%s/dyn/login.json" % ip,
            {"right": user_right, "pass": password},
            ctx,
            8,
        )
        sid_raw = (login_res.get("result") or {}).get("sid")
        sid = str(sid_raw) if sid_raw else None
        if not sid:
            sys.stderr.write("SMA login failed (err %s).\n" % login_res.get("err"))
            return 1

        keys = [key for _name, key in PROBE_KEYS]
        val_res = _post_json(
            "https://%s/dyn/getValues.json?sid=%s" % (ip, sid),
            {"destDev": [], "keys": keys},
            ctx,
            8,
        )
        result = val_res.get("result") or {}
        if not isinstance(result, dict) or not result:
            sys.stderr.write("SMA getValues returned no device result.\n")
            return 1

        dev_id = next(iter(result.keys()))
        dev_data = result.get(dev_id) or {}
        if not isinstance(dev_data, dict):
            sys.stderr.write("SMA device payload is not an object.\n")
            return 1

        print("device_id: %s" % dev_id)
        present = 0
        for name, key in PROBE_KEYS:
            val = _extract_sma_val(dev_data, key)
            if val is None:
                print("%s %s: missing" % (name, key))
            else:
                present += 1
                print("%s %s: %s" % (name, key, int(val) if val == int(val) else val))

        set_a = all(_extract_sma_val(dev_data, k) is not None for k in ("6100_40463600", "6100_40463700", "6100_40463800"))
        set_b = all(_extract_sma_val(dev_data, k) is not None for k in ("6100_40464000", "6100_40464100", "6100_40464200"))
        if set_a or set_b:
            print("phase_w: yes")
        else:
            print("phase_w: no")
        print("keys_with_value: %s / %s" % (present, len(PROBE_KEYS)))
        return 0
    except (urllib.error.URLError, socket.timeout) as exc:
        sys.stderr.write("SMA probe failed: %s\n" % exc)
        return 1
    finally:
        if sid:
            try:
                _post_json(
                    "https://%s/dyn/logout.json?sid=%s" % (ip, sid),
                    {},
                    ctx,
                    3,
                )
            except Exception:
                pass


if __name__ == "__main__":
    raise SystemExit(main())
