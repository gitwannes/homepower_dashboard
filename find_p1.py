#!/usr/bin/env python3
# --- file: find_p1.py ---
"""Scan a local IPv4 subnet to locate HomeWizard P1 smart meter dongles.

Checks both /api (device identity) and /api/v1/data (live DSMR payload).
/api timeout alone is not fatal: /api/v1/data is still tried (logger/poller path).
A successful configured p1_ip check from meter_history.db counts as a hit so
scan-load misses do not report FAIL while the meter is ONLINE.
Zero pip dependencies; Python 3.9+ compatible; plain ASCII console output.

Synology usage:
    cd /volume1/web && /volume1/web/run_python.sh find_p1.py
    cd /volume1/web && /volume1/web/run_python.sh find_p1.py 192.168.1.0/24
"""
from __future__ import annotations

import argparse
import concurrent.futures
import ipaddress
import json
import os
import socket
import sqlite3
import sys
import urllib.error
import urllib.request
from typing import Any, Dict, List, Optional, Set, Tuple

import site_config


def _load_configured_p1_ip() -> Tuple[Optional[str], Optional[str]]:
    """Return (configured_p1_ip, db_path) without creating a new DB file."""
    db_path = site_config.resolve_db_path()
    if not os.path.isfile(db_path):
        return None, None
    try:
        uri = f"file:{db_path}?mode=ro"
        conn = sqlite3.connect(uri, uri=True, timeout=5.0)
        try:
            row = conn.execute(
                "SELECT value FROM app_settings WHERE key = 'p1_ip' LIMIT 1"
            ).fetchone()
        finally:
            conn.close()
        if row and row[0]:
            val = str(row[0]).strip()
            return (val or None), db_path
        return None, db_path
    except sqlite3.Error:
        return None, db_path


def _detect_local_ipv4() -> Optional[str]:
    """Best-effort outbound LAN IPv4 detection (sends no packets)."""
    for probe_target in ("192.168.0.1", "10.0.0.1", "1.1.1.1"):
        sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        try:
            sock.connect((probe_target, 80))
            local_ip = str(sock.getsockname()[0])
            if local_ip and not local_ip.startswith("127."):
                return local_ip
        except OSError:
            continue
        finally:
            sock.close()
    return None


def _parse_target_hosts(raw_targets: List[str], fallback_ips: List[str]) -> List[str]:
    """Expand CIDR blocks, 3-octet prefixes (e.g. 192.168.0), or single IPs."""
    specs: List[str] = list(raw_targets)
    if not specs:
        for ip_str in fallback_ips:
            try:
                addr = ipaddress.IPv4Address(ip_str)
                if not addr.is_loopback:
                    net = ipaddress.IPv4Network(f"{addr}/24", strict=False)
                    specs.append(str(net))
            except ipaddress.AddressValueError:
                continue

    seen: Set[str] = set()
    hosts: List[str] = []
    for spec in specs:
        token = spec.strip()
        if not token:
            continue
        # Support shorthand like "192.168.0" or "192.168.0."
        trimmed = token.rstrip(".")
        if trimmed.count(".") == 2 and "/" not in trimmed:
            token = f"{trimmed}.0/24"

        if "/" in token:
            net = ipaddress.IPv4Network(token, strict=False)
            if net.num_addresses > 4096:
                raise ValueError(
                    f"Network {net} is too large ({net.num_addresses} addresses); "
                    "specify a /20 or smaller subnet."
                )
            iterable = net.hosts() if net.prefixlen < 31 else net
            for host_ip in iterable:
                ip_text = str(host_ip)
                if ip_text not in seen:
                    seen.add(ip_text)
                    hosts.append(ip_text)
        else:
            # Single IPv4 address or hostname resolved to IPv4
            try:
                ip_text = str(ipaddress.IPv4Address(token))
            except ipaddress.AddressValueError:
                ip_text = socket.gethostbyname(token)
            if ip_text not in seen:
                seen.add(ip_text)
                hosts.append(ip_text)
    return hosts


def _http_get(url: str, timeout: float) -> Tuple[int, Dict[str, str], str]:
    """Perform HTTP GET and return (status_code, lower_headers, body_text).

    Returns status_code == 0 when connection/timeout fails before HTTP headers.
    """
    req = urllib.request.Request(url, headers={"Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            status = int(getattr(resp, "status", 200))
            headers = {k.lower(): v for k, v in resp.headers.items()}
            raw = resp.read(16384).decode("utf-8", errors="replace")
            return status, headers, raw
    except urllib.error.HTTPError as exc:
        headers = {k.lower(): v for k, v in exc.headers.items()} if exc.headers else {}
        try:
            raw = exc.read(4096).decode("utf-8", errors="replace")
        except Exception:
            raw = ""
        return int(exc.code), headers, raw
    except Exception:
        return 0, {}, ""


def _parse_json_dict(text: str) -> Optional[Dict[str, Any]]:
    """Return parsed JSON object if text is a JSON dict, else None."""
    stripped = text.strip()
    if not stripped.startswith("{"):
        return None
    try:
        parsed = json.loads(stripped)
        return parsed if isinstance(parsed, dict) else None
    except json.JSONDecodeError:
        return None


def _inspect_configured_host(
    host: str, timeout: float
) -> Tuple[str, Optional[Dict[str, Any]]]:
    """Explain what currently answers at the configured p1_ip.

    Returns (status_line, data_payload). data_payload is set when /api/v1/data
    returned a live HomeWizard P1 JSON body (same path as logger/poller).
    """
    url = f"http://{host}/api/v1/data"
    req = urllib.request.Request(url, headers={"Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            body = resp.read(16384).decode("utf-8", errors="replace")
            payload = _parse_json_dict(body)
            if payload and "active_power_w" in payload:
                line = f"ONLINE HomeWizard P1 ({payload.get('active_power_w')} W)"
                return line, payload
            return (
                f"HTTP {resp.status}, but response is not a HomeWizard P1 JSON payload",
                None,
            )
    except urllib.error.HTTPError as exc:
        server = exc.headers.get("Server", "") if exc.headers else ""
        auth = exc.headers.get("WWW-Authenticate", "") if exc.headers else ""
        extra_parts: List[str] = []
        if server:
            extra_parts.append(f"Server={server}")
        if auth:
            extra_parts.append(f"WWW-Authenticate={auth}")
        extra = f" ({', '.join(extra_parts)})" if extra_parts else ""
        return f"HTTP {exc.code} {exc.reason}{extra} - NOT a ready P1 endpoint", None
    except socket.timeout:
        return f"Timed out after {timeout:.1f}s (no HTTP response on port 80)", None
    except urllib.error.URLError as exc:
        reason = getattr(exc, "reason", exc)
        return f"Unreachable on HTTP port 80 ({reason})", None
    except Exception as exc:
        return f"Probe error ({exc})", None


def _hit_from_p1_data(ip: str, data: Dict[str, Any]) -> Dict[str, Any]:
    """Build a scan-style hit from a known-good /api/v1/data payload."""
    return {
        "kind": "p1_ready",
        "ip": ip,
        "info": {},
        "data": data,
        "data_status": 200,
        "error": None,
    }


def _probe_candidate(ip: str, timeout: float) -> Optional[Dict[str, Any]]:
    """Probe a single IPv4 host for HomeWizard Energy API endpoints.

    /api is preferred for identity, but a concurrent /24 scan often times it out
    while /api/v1/data (logger/poller path) still answers. Do not hard-bail on
    /api failure alone.
    """
    api_status, _api_headers, api_body = _http_get(f"http://{ip}/api", timeout)
    api_json = _parse_json_dict(api_body) if api_body else None

    is_hw_info = bool(
        api_json and ("product_type" in api_json or "api_version" in api_json)
    )
    hw_error_obj = api_json.get("error") if isinstance(api_json, dict) else None
    is_hw_disabled = isinstance(hw_error_obj, dict) and "id" in hw_error_obj

    data_status = 0
    data_json: Optional[Dict[str, Any]] = None
    # Query live data when /api looks like HomeWizard, returned a normal HTTP
    # status, or timed out / failed entirely (status 0) - P1 may still answer
    # on /api/v1/data under scan load.
    should_fetch_data = is_hw_info or api_status in (0, 200, 403, 404)
    if should_fetch_data:
        data_status, _data_headers, data_body = _http_get(
            f"http://{ip}/api/v1/data", timeout
        )
        data_json = _parse_json_dict(data_body) if data_body else None
        if not is_hw_disabled and isinstance(data_json, dict):
            err_candidate = data_json.get("error")
            if isinstance(err_candidate, dict) and "id" in err_candidate:
                hw_error_obj = err_candidate
                is_hw_disabled = True

    # Both /api and /api/v1/data unreachable - not a candidate.
    if api_status == 0 and data_status == 0:
        return None

    is_p1_data = bool(
        data_json
        and (
            "active_power_w" in data_json
            or "smr_version" in data_json
            or "total_power_import_kwh" in data_json
        )
    )
    product_type = str((api_json or {}).get("product_type") or "")

    if is_p1_data or product_type.upper() == "HWE-P1":
        return {
            "kind": "p1_ready" if is_p1_data else "p1_api_blocked",
            "ip": ip,
            "info": api_json or {},
            "data": data_json or {},
            "data_status": data_status,
            "error": hw_error_obj,
        }

    if is_hw_disabled:
        return {
            "kind": "hw_local_api_disabled",
            "ip": ip,
            "info": api_json or {},
            "data": {},
            "data_status": data_status or api_status,
            "error": hw_error_obj,
        }

    if is_hw_info:
        return {
            "kind": "hw_other",
            "ip": ip,
            "info": api_json or {},
            "data": data_json or {},
            "data_status": data_status,
            "error": None,
        }

    return None


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser(
        description="Scan local IPv4 subnet(s) for HomeWizard P1 smart meter dongles."
    )
    parser.add_argument(
        "targets",
        nargs="*",
        help=(
            "Optional CIDR (192.168.0.0/24), 3-octet prefix (192.168.0), or IP. "
            "Defaults to local LAN /24 plus configured p1_ip /24."
        ),
    )
    parser.add_argument(
        "--timeout",
        type=float,
        default=2.5,
        help="Per-request HTTP timeout in seconds (default: 2.5).",
    )
    parser.add_argument(
        "--workers",
        type=int,
        default=48,
        help="Concurrent scanner threads (default: 48).",
    )
    args = parser.parse_args(argv)

    print("=" * 65)
    print(" HomeWizard P1 LAN Discovery Tool")
    print("=" * 65)

    configured_ip, db_path = _load_configured_p1_ip()
    local_ip = _detect_local_ipv4()
    # Dedicated configured-IP check gets a bit more headroom than the /24 sweep.
    configured_timeout = max(args.timeout, 3.0)
    configured_data: Optional[Dict[str, Any]] = None

    if db_path:
        print(f"Settings DB         : {db_path}")
        print(f"Configured p1_ip    : {configured_ip or '(not set)'}")
    else:
        print("Settings DB         : (not found in current environment)")
    print(f"Host LAN IPv4       : {local_ip or '(unknown)'}")

    if configured_ip:
        status_line, configured_data = _inspect_configured_host(
            configured_ip, configured_timeout
        )
        print(f"Check {configured_ip.ljust(14)}: {status_line}")

    fallback_ips: List[str] = []
    if configured_ip:
        fallback_ips.append(configured_ip)
    if local_ip:
        fallback_ips.append(local_ip)

    try:
        hosts = _parse_target_hosts(args.targets, fallback_ips)
    except (ValueError, OSError) as exc:
        print(f"\n[ERROR] Invalid scan target: {exc}")
        return 2

    if not hosts:
        print(
            "\n[ERROR] Could not determine a local /24 subnet automatically. "
            "Pass one explicitly, e.g.: find_p1.py 192.168.0.0/24"
        )
        return 2

    print(
        f"\nScanning {len(hosts)} host(s) ({hosts[0]} .. {hosts[-1]}) "
        f"[timeout={args.timeout:.1f}s, workers={args.workers}] ..."
    )

    found: List[Dict[str, Any]] = []
    worker_count = max(1, min(args.workers, len(hosts)))
    with concurrent.futures.ThreadPoolExecutor(max_workers=worker_count) as pool:
        future_map = {
            pool.submit(_probe_candidate, ip, args.timeout): ip for ip in hosts
        }
        for fut in concurrent.futures.as_completed(future_map):
            res = fut.result()
            if res is not None:
                found.append(res)

    # Scan-load false negatives: retry the configured host alone, then fall back
    # to the successful /api/v1/data inspect payload so ONLINE never becomes FAIL.
    if configured_ip:
        already = any(str(r.get("ip")) == configured_ip for r in found)
        if not already:
            dedicated = _probe_candidate(configured_ip, configured_timeout)
            if dedicated is not None:
                found.append(dedicated)
            elif configured_data is not None:
                found.append(_hit_from_p1_data(configured_ip, configured_data))

    found.sort(key=lambda item: ipaddress.IPv4Address(str(item["ip"])))

    p1_hits = [
        r for r in found if r["kind"] in ("p1_ready", "p1_api_blocked", "hw_local_api_disabled")
    ]
    other_hw = [r for r in found if r["kind"] == "hw_other"]

    print("-" * 65)
    exit_code = 1

    if not p1_hits:
        print("[FAIL] No HomeWizard P1 meter responded on the scanned range.")
        print("       Next checks:")
        print("         1. Check the LED ring on the P1 meter (flashing/red = Wi-Fi issue).")
        print("         2. Open HomeWizard Energy app -> Settings -> Meters -> P1 Meter:")
        print("            confirm Wi-Fi connection, IP/subnet, and 'Local API' = ON.")
        print("         3. If the meter is on another VLAN/subnet, pass that CIDR explicitly.")
    else:
        for idx, hit in enumerate(p1_hits, 1):
            ip = str(hit["ip"])
            info = hit["info"]
            data = hit["data"]
            kind = str(hit["kind"])

            match_note = ""
            if configured_ip:
                if ip == configured_ip:
                    match_note = " [matches Settings p1_ip]"
                else:
                    match_note = f" [NEW IP - Settings still has {configured_ip}]"

            if kind == "p1_ready":
                exit_code = 0
                prod_name = info.get("product_name") or "HomeWizard P1 Meter"
                prod_type = info.get("product_type") or "HWE-P1"
                fw = info.get("firmware_version") or "unknown"
                hw_serial = info.get("serial") or "unknown"
                meter_model = data.get("meter_model") or "Unknown"
                unique_id = data.get("unique_id") or "Unknown"
                smr = data.get("smr_version") or "?"
                ssid = data.get("wifi_ssid") or "Unknown"
                rssi = data.get("wifi_strength")
                pwr = data.get("active_power_w")

                print(f"[ OK ] #{idx} Found {prod_name} ({prod_type}) at {ip}{match_note}")
                print(f"       * Endpoint      : http://{ip}/api/v1/data")
                print(f"       * Dongle S/N    : {hw_serial} (FW {fw})")
                print(f"       * Smart Meter   : {meter_model} | DSMR v{smr} | ID {unique_id}")
                print(f"       * Wi-Fi         : {ssid} ({rssi if rssi is not None else '?'}%)")
                print(f"       * Active Power  : {pwr if pwr is not None else '?'} W")
            else:
                err_desc = ""
                if isinstance(hit.get("error"), dict):
                    err_desc = str(hit["error"].get("description") or hit["error"])
                print(
                    f"[WARN] #{idx} HomeWizard device at {ip}{match_note} "
                    f"(HTTP {hit['data_status']})"
                )
                print(
                    "       * Local API appears disabled or blocked. Enable in HomeWizard app:"
                )
                print("         Settings -> Meters -> P1 Meter -> Local API = ON")
                if err_desc:
                    print(f"       * Device reply  : {err_desc}")

    if other_hw:
        print("\nOther HomeWizard Energy devices found:")
        for dev in other_hw:
            info = dev["info"]
            print(
                f"  - {dev['ip']}: {info.get('product_name', 'Unknown')} "
                f"({info.get('product_type', '?')}, S/N {info.get('serial', '?')})"
            )

    print("=" * 65)
    return exit_code


if __name__ == "__main__":
    sys.exit(main())
