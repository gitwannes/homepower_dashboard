#!/usr/bin/env python3
# --- file: find_lan_devices.py ---
"""Scan the local IPv4 /24 for P1, Marstek Venus, and Sunny WebBox (H5).

One concurrent subnet sweep, then classify open ports:
  - :80  HomeWizard P1 (/api + /api/v1/data) and Sunny WebBox RPC
  - :502 Marstek Modbus TCP (SOC holding register)

CLI (ASCII console; kind flag required):
  run_python.sh find_lan_devices.py -p1
  run_python.sh find_lan_devices.py -marstek
  run_python.sh find_lan_devices.py -webbox
  run_python.sh find_lan_devices.py -all
  run_python.sh find_lan_devices.py -p1 192.168.0.0/24

JSON stdin mode (Settings AJAX):
  {"action":"scan","kinds":["p1","marstek","webbox"],"settings":{...},
   "timeout":2.5,"workers":48,"port_timeout":0.35}
"""
from __future__ import annotations

import argparse
import concurrent.futures
import hashlib
import ipaddress
import json
import os
import socket
import sqlite3
import sys
import urllib.error
import urllib.request
from typing import Any, Dict, List, Optional, Sequence, Set, Tuple

import site_config

KIND_P1 = "p1"
KIND_MARSTEK = "marstek"
KIND_WEBBOX = "webbox"
ALL_KINDS = (KIND_P1, KIND_MARSTEK, KIND_WEBBOX)


def _load_settings_keys(keys: Sequence[str]) -> Tuple[Dict[str, str], Optional[str]]:
    """Read selected app_settings keys (read-only). Returns (map, db_path)."""
    db_path = site_config.resolve_db_path()
    out: Dict[str, str] = {k: "" for k in keys}
    if not os.path.isfile(db_path):
        return out, None
    try:
        uri = f"file:{db_path}?mode=ro"
        conn = sqlite3.connect(uri, uri=True, timeout=5.0)
        try:
            for key in keys:
                row = conn.execute(
                    "SELECT value FROM app_settings WHERE key = ? LIMIT 1",
                    (key,),
                ).fetchone()
                if row and row[0] is not None:
                    out[key] = str(row[0]).strip()
        finally:
            conn.close()
    except sqlite3.Error:
        pass
    return out, db_path


def detect_local_ipv4() -> Optional[str]:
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


def parse_target_hosts(raw_targets: List[str], fallback_ips: List[str]) -> List[str]:
    """Expand CIDR / 3-octet prefixes / single IPs. Empty specs use fallback /24s."""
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
            try:
                ip_text = str(ipaddress.IPv4Address(token))
            except ipaddress.AddressValueError:
                ip_text = socket.gethostbyname(token)
            if ip_text not in seen:
                seen.add(ip_text)
                hosts.append(ip_text)
    return hosts


def _tcp_open(ip: str, port: int, timeout: float) -> bool:
    """True when TCP connect to ip:port succeeds within timeout."""
    try:
        with socket.create_connection((ip, port), timeout=timeout):
            return True
    except OSError:
        return False


def _http_get(url: str, timeout: float) -> Tuple[int, str]:
    """GET url; return (status, body). status 0 = connect/timeout failure."""
    req = urllib.request.Request(url, headers={"Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            status = int(getattr(resp, "status", 200))
            raw = resp.read(16384).decode("utf-8", errors="replace")
            return status, raw
    except urllib.error.HTTPError as exc:
        try:
            raw = exc.read(4096).decode("utf-8", errors="replace")
        except Exception:
            raw = ""
        return int(exc.code), raw
    except Exception:
        return 0, ""


def _parse_json_dict(text: str) -> Optional[Dict[str, Any]]:
    stripped = text.strip()
    if not stripped.startswith("{"):
        return None
    try:
        parsed = json.loads(stripped)
        return parsed if isinstance(parsed, dict) else None
    except json.JSONDecodeError:
        return None


def probe_p1_host(ip: str, timeout: float) -> Optional[Dict[str, Any]]:
    """Classify a host as HomeWizard P1 only (not sockets / kWh meters).

    Rule: if /api returns product_type, it must be HWE-P1. If /api is missing
    under scan load, require DSMR markers (unique_id + smr_version or meter_model).
    """
    api_status, api_body = _http_get(f"http://{ip}/api", timeout)
    api_json = _parse_json_dict(api_body) if api_body else None
    is_hw_info = bool(
        api_json and ("product_type" in api_json or "api_version" in api_json)
    )
    data_status = 0
    data_json: Optional[Dict[str, Any]] = None
    should_fetch = is_hw_info or api_status in (0, 200, 403, 404)
    if should_fetch:
        data_status, data_body = _http_get(f"http://{ip}/api/v1/data", timeout)
        data_json = _parse_json_dict(data_body) if data_body else None
    if api_status == 0 and data_status == 0:
        return None

    product_type = str((api_json or {}).get("product_type") or "").strip()
    product_upper = product_type.upper()
    # Explicit reject: Energy Socket, kWh meter, plugs, etc.
    if product_upper and product_upper != "HWE-P1":
        return None

    data = data_json or {}
    unique_id = str(data.get("unique_id") or "").strip()
    has_dsmr = bool(
        unique_id
        and (
            data.get("smr_version") is not None
            or str(data.get("meter_model") or "").strip() != ""
        )
    )
    is_hwe_p1 = product_upper == "HWE-P1"
    if not (is_hwe_p1 or has_dsmr):
        return None

    info = api_json or {}
    ready = bool(
        data
        and (
            "active_power_w" in data
            or data.get("smr_version") is not None
            or "total_power_import_kwh" in data
        )
    )
    return {
        "ip": ip,
        "unique_id": unique_id,
        "product_type": product_type or "HWE-P1",
        "product_name": str(info.get("product_name") or "HomeWizard P1 Meter"),
        "meter_model": str(data.get("meter_model") or ""),
        "active_power_w": data.get("active_power_w"),
        "firmware_version": str(info.get("firmware_version") or ""),
        "serial": str(info.get("serial") or ""),
        "ready": ready and (is_hwe_p1 or has_dsmr),
    }


def _probe_marstek_direct(
    ip: str, unit_id: int, timeout: float
) -> Optional[Dict[str, Any]]:
    """Direct Modbus SOC read (fails when the poller already holds :502)."""
    try:
        from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError
        from marstek import registers as marstek_registers
    except Exception:
        return None
    try:
        with ModbusTcpClient(ip, unit_id=unit_id, timeout_s=timeout) as client:
            regs = client.read_holding_registers(marstek_registers.REG_SOC_PCT, 1)
            soc = marstek_registers.decode_u16(regs[0]) * marstek_registers.SCALE_SOC
        if soc < 0.0 or soc > 100.5:
            return None
        return {
            "ip": ip,
            "unit_id": unit_id,
            "soc": round(float(soc), 1),
            "via": "direct",
        }
    except (ModbusTcpError, OSError, socket.timeout, ValueError):
        return None
    except Exception:
        return None


def _probe_marstek_via_poller(ip: str, unit_id: int) -> Optional[Dict[str, Any]]:
    """Ask the running poller (sole Modbus owner) or fall through to its direct path."""
    try:
        from integration_probes import probe_marstek
    except Exception:
        return None
    try:
        result = probe_marstek(ip, str(unit_id))
    except Exception:
        return None
    if not isinstance(result, dict) or str(result.get("status") or "") != "ok":
        return None
    soc: Optional[float] = None
    data = result.get("data")
    if isinstance(data, dict) and data.get("soc") is not None:
        try:
            soc = round(float(data["soc"]), 1)
        except (TypeError, ValueError):
            soc = None
    if soc is None:
        # Message form: "... (SOC 45.2%)."
        msg = str(result.get("message") or "")
        marker = "SOC "
        idx = msg.find(marker)
        if idx >= 0:
            tail = msg[idx + len(marker) :].split("%", 1)[0].strip()
            try:
                soc = round(float(tail), 1)
            except ValueError:
                soc = None
    return {
        "ip": ip,
        "unit_id": unit_id,
        "soc": soc if soc is not None else 0.0,
        "via": "poller",
    }


def probe_marstek_host(
    ip: str,
    unit_id: int,
    timeout: float,
    *,
    allow_poller: bool = False,
) -> Optional[Dict[str, Any]]:
    """Venus-like Modbus hit. Poller fallback only for the configured Settings IP.

    Venus accepts one Modbus TCP client; the observe poller holds it, so a raw
    LAN sweep often sees :502 open but SOC reads fail. For that host, reuse
    integration_probes.probe_marstek (poller request or direct when idle).
    """
    hit = _probe_marstek_direct(ip, unit_id, timeout)
    if hit is not None:
        return hit
    if allow_poller:
        return _probe_marstek_via_poller(ip, unit_id)
    return None


def probe_webbox_host(ip: str, password: str, timeout: float) -> Optional[Dict[str, Any]]:
    """Sunny WebBox GetPlantOverview with stored password (auth = identity)."""
    host = (ip or "").strip()
    pw = (password or "").strip()
    if not host or not pw:
        return None
    md5_pass = hashlib.md5(pw.encode("utf-8")).hexdigest()
    payload = {
        "version": "1.0",
        "proc": "GetPlantOverview",
        "id": "1",
        "format": "JSON",
        "passwd": md5_pass,
    }
    post_data = ("RPC=" + json.dumps(payload)).encode("utf-8")
    req = urllib.request.Request(
        f"http://{host}/rpc",
        data=post_data,
        headers={
            "Content-Type": "application/x-www-form-urlencoded",
            "Accept": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            body = json.loads(resp.read().decode("utf-8"))
        if not isinstance(body, dict) or "error" in body:
            return None
        result = body.get("result") if isinstance(body.get("result"), dict) else {}
        overview = result.get("overview") if isinstance(result.get("overview"), dict) else {}
        name = str(overview.get("name") or overview.get("plant") or "")
        return {"ip": host, "plant_name": name, "ok": True}
    except Exception:
        return None


def p1_reachable(ip: str, timeout: float = 3.0) -> bool:
    hit = probe_p1_host(ip, timeout)
    return bool(hit and hit.get("ready"))


def marstek_reachable(
    ip: str, unit_id: int, timeout: float = 3.0, *, allow_poller: bool = True
) -> bool:
    """Reachability for a known Marstek IP (poller fallback on by default)."""
    return probe_marstek_host(ip, unit_id, timeout, allow_poller=allow_poller) is not None


def webbox_reachable(ip: str, password: str, timeout: float = 5.0) -> bool:
    return probe_webbox_host(ip, password, timeout) is not None


def _normalize_kinds(raw: Sequence[str]) -> List[str]:
    kinds: List[str] = []
    for item in raw:
        for part in str(item).replace(" ", "").split(","):
            token = part.strip().lower()
            if token in ("all", "*"):
                return list(ALL_KINDS)
            if token in ALL_KINDS and token not in kinds:
                kinds.append(token)
    return kinds or list(ALL_KINDS)


def scan_lan(
    kinds: Sequence[str],
    settings: Dict[str, str],
    targets: Optional[List[str]] = None,
    timeout: float = 2.5,
    workers: int = 48,
    port_timeout: float = 0.35,
) -> Dict[str, Any]:
    """Sweep local /24 (or explicit targets) once; return classified hits."""
    want = _normalize_kinds(kinds)
    local_ip = detect_local_ipv4()
    configured_ips: List[str] = []
    for key in ("p1_ip", "marstek_ip", "sunnywebbox_ip"):
        val = (settings.get(key) or "").strip()
        if val:
            configured_ips.append(val)
    fallback = list(configured_ips)
    if local_ip:
        fallback.append(local_ip)

    try:
        hosts = parse_target_hosts(list(targets or []), fallback)
    except (ValueError, OSError) as exc:
        return {"ok": False, "error": f"Invalid scan target: {exc}", "hits": {}}

    if not hosts:
        return {
            "ok": False,
            "error": "Could not determine a local /24 subnet. Pass one explicitly.",
            "hits": {},
            "local_ip": local_ip,
        }

    need_80 = KIND_P1 in want or KIND_WEBBOX in want
    need_502 = KIND_MARSTEK in want
    unit_id = 1
    try:
        unit_id = int(float((settings.get("marstek_unit_id") or "1").strip() or "1"))
    except ValueError:
        unit_id = 1
    configured_marstek = (settings.get("marstek_ip") or "").strip()
    webbox_password = (settings.get("sunnywebbox_password") or "").strip()
    skip_webbox = KIND_WEBBOX in want and not webbox_password

    open_80: Set[str] = set()
    open_502: Set[str] = set()
    worker_count = max(1, min(int(workers), len(hosts)))

    def _port_pass(ip: str) -> Tuple[str, bool, bool]:
        h80 = _tcp_open(ip, 80, port_timeout) if need_80 else False
        h502 = _tcp_open(ip, 502, port_timeout) if need_502 else False
        return ip, h80, h502

    with concurrent.futures.ThreadPoolExecutor(max_workers=worker_count) as pool:
        for ip, h80, h502 in pool.map(_port_pass, hosts):
            if h80:
                open_80.add(ip)
            if h502:
                open_502.add(ip)

    # Always include configured IPs in the classify pass (port filter can miss
    # briefly busy devices under scan load).
    for ip in configured_ips:
        if need_80:
            open_80.add(ip)
        if need_502:
            open_502.add(ip)

    def _classify(ip: str) -> Dict[str, Optional[Dict[str, Any]]]:
        """Return at most one hit per kind for this host (thread-safe via return)."""
        out: Dict[str, Optional[Dict[str, Any]]] = {
            KIND_P1: None,
            KIND_MARSTEK: None,
            KIND_WEBBOX: None,
        }
        p1_ready = False
        if KIND_P1 in want and ip in open_80:
            hit = probe_p1_host(ip, timeout)
            if hit and hit.get("ready"):
                out[KIND_P1] = hit
                p1_ready = True
        # Same host is never both P1 and WebBox; skip RPC when P1 already matched.
        if KIND_WEBBOX in want and not skip_webbox and ip in open_80 and not p1_ready:
            hit_wb = probe_webbox_host(ip, webbox_password, timeout)
            if hit_wb:
                out[KIND_WEBBOX] = hit_wb
        if KIND_MARSTEK in want and ip in open_502:
            # Poller fallback only for the Settings marstek_ip (sole Modbus owner).
            hit_m = probe_marstek_host(
                ip,
                unit_id,
                timeout,
                allow_poller=(bool(configured_marstek) and ip == configured_marstek),
            )
            if hit_m:
                out[KIND_MARSTEK] = hit_m
        return out

    classify_hosts = sorted(open_80 | open_502, key=lambda x: ipaddress.IPv4Address(x))
    class_workers = max(1, min(worker_count, max(1, len(classify_hosts))))
    p1_hits: List[Dict[str, Any]] = []
    marstek_hits: List[Dict[str, Any]] = []
    webbox_hits: List[Dict[str, Any]] = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=class_workers) as pool:
        for row in pool.map(_classify, classify_hosts):
            if row.get(KIND_P1):
                p1_hits.append(row[KIND_P1])  # type: ignore[arg-type]
            if row.get(KIND_MARSTEK):
                marstek_hits.append(row[KIND_MARSTEK])  # type: ignore[arg-type]
            if row.get(KIND_WEBBOX):
                webbox_hits.append(row[KIND_WEBBOX])  # type: ignore[arg-type]

    # Configured Marstek: dedicated retry with poller path (scan-load / sole-client).
    if KIND_MARSTEK in want and configured_marstek:
        already_m = any(str(r.get("ip")) == configured_marstek for r in marstek_hits)
        if not already_m:
            dedicated = probe_marstek_host(
                configured_marstek,
                unit_id,
                max(timeout, 3.0),
                allow_poller=True,
            )
            if dedicated is not None:
                marstek_hits.append(dedicated)

    def _sort_hits(rows: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
        return sorted(rows, key=lambda r: ipaddress.IPv4Address(str(r["ip"])))

    hits: Dict[str, Any] = {}
    if KIND_P1 in want:
        hits[KIND_P1] = _sort_hits(p1_hits)
    if KIND_MARSTEK in want:
        hits[KIND_MARSTEK] = _sort_hits(marstek_hits)
    if KIND_WEBBOX in want:
        hits[KIND_WEBBOX] = [] if skip_webbox else _sort_hits(webbox_hits)

    return {
        "ok": True,
        "error": "",
        "local_ip": local_ip,
        "hosts_scanned": len(hosts),
        "open_80": len(open_80),
        "open_502": len(open_502),
        "webbox_skipped_no_password": skip_webbox,
        "hits": hits,
        "settings_snapshot": {
            "p1_ip": (settings.get("p1_ip") or "").strip(),
            "p1_unique_id": (settings.get("p1_unique_id") or "").strip(),
            "marstek_ip": (settings.get("marstek_ip") or "").strip(),
            "marstek_unit_id": str(unit_id),
            "sunnywebbox_ip": (settings.get("sunnywebbox_ip") or "").strip(),
        },
    }


def resolve_auto_actions(scan: Dict[str, Any], settings: Dict[str, str]) -> Dict[str, Any]:
    """Decide per-kind auto rewrite from a scan + reachability of configured IPs."""
    checks: Dict[str, Any] = {}
    hits = scan.get("hits") if isinstance(scan.get("hits"), dict) else {}

    # --- P1 ---
    p1_ip = (settings.get("p1_ip") or "").strip()
    p1_uid = (settings.get("p1_unique_id") or "").strip()
    if not p1_ip:
        checks[KIND_P1] = {
            "configured_ip": "",
            "reachable": False,
            "action": "skipped",
            "message": "P1 address is empty.",
        }
    else:
        reachable = p1_reachable(p1_ip, timeout=3.0)
        if reachable:
            checks[KIND_P1] = {
                "configured_ip": p1_ip,
                "reachable": True,
                "action": "none",
                "message": "Configured P1 is reachable.",
            }
        else:
            p1_list = list(hits.get(KIND_P1) or [])
            match: Optional[Dict[str, Any]] = None
            if p1_uid:
                for row in p1_list:
                    if str(row.get("unique_id") or "") == p1_uid:
                        match = row
                        break
                if match is None:
                    checks[KIND_P1] = {
                        "configured_ip": p1_ip,
                        "reachable": False,
                        "action": "not_found",
                        "message": "P1 unreachable; no meter with the stored unique_id on the LAN.",
                        "hits": p1_list,
                    }
                elif str(match.get("ip")) == p1_ip:
                    checks[KIND_P1] = {
                        "configured_ip": p1_ip,
                        "reachable": False,
                        "action": "none",
                        "message": "Stored unique_id still at configured IP but probe failed transiently.",
                    }
                else:
                    checks[KIND_P1] = {
                        "configured_ip": p1_ip,
                        "reachable": False,
                        "action": "rewrite",
                        "new_ip": str(match["ip"]),
                        "unique_id": p1_uid,
                        "message": f"P1 moved to {match['ip']} (same unique_id).",
                        "hit": match,
                    }
            else:
                # Q13: no stored ID + 2+ hits -> need_pick; 1 hit -> still need_pick
                # for first stamp (operator must Find/pick to store ID). Auto must
                # not invent an ID. With 0 hits: not_found.
                if len(p1_list) == 0:
                    checks[KIND_P1] = {
                        "configured_ip": p1_ip,
                        "reachable": False,
                        "action": "not_found",
                        "message": "P1 unreachable; no P1 meters found on the LAN.",
                        "hits": [],
                    }
                else:
                    checks[KIND_P1] = {
                        "configured_ip": p1_ip,
                        "reachable": False,
                        "action": "need_pick",
                        "message": (
                            "P1 unreachable and no stored meter ID. "
                            "Unlock and Find to pick the correct meter."
                        ),
                        "hits": p1_list,
                    }

    # --- Marstek (Q16: exactly one Venus-like hit) ---
    m_ip = (settings.get("marstek_ip") or "").strip()
    try:
        unit_id = int(float((settings.get("marstek_unit_id") or "1").strip() or "1"))
    except ValueError:
        unit_id = 1
    if not m_ip:
        checks[KIND_MARSTEK] = {
            "configured_ip": "",
            "reachable": False,
            "action": "skipped",
            "message": "Marstek address is empty.",
        }
    else:
        reachable_m = marstek_reachable(m_ip, unit_id, timeout=3.0)
        if reachable_m:
            checks[KIND_MARSTEK] = {
                "configured_ip": m_ip,
                "reachable": True,
                "action": "none",
                "message": "Configured Marstek is reachable.",
            }
        else:
            m_list = list(hits.get(KIND_MARSTEK) or [])
            if len(m_list) == 1:
                new_ip = str(m_list[0]["ip"])
                if new_ip == m_ip:
                    checks[KIND_MARSTEK] = {
                        "configured_ip": m_ip,
                        "reachable": False,
                        "action": "none",
                        "message": "Single Marstek still at configured IP but probe failed transiently.",
                    }
                else:
                    checks[KIND_MARSTEK] = {
                        "configured_ip": m_ip,
                        "reachable": False,
                        "action": "rewrite",
                        "new_ip": new_ip,
                        "message": f"Marstek moved to {new_ip} (single Venus-like hit).",
                        "hit": m_list[0],
                    }
            elif len(m_list) == 0:
                checks[KIND_MARSTEK] = {
                    "configured_ip": m_ip,
                    "reachable": False,
                    "action": "not_found",
                    "message": "Marstek unreachable; no Venus-like Modbus host on the LAN.",
                    "hits": [],
                }
            else:
                checks[KIND_MARSTEK] = {
                    "configured_ip": m_ip,
                    "reachable": False,
                    "action": "ambiguous",
                    "message": "Marstek unreachable; multiple Modbus candidates - use Find.",
                    "hits": m_list,
                }

    # --- WebBox ---
    wb_ip = (settings.get("sunnywebbox_ip") or "").strip()
    wb_pw = (settings.get("sunnywebbox_password") or "").strip()
    if not wb_ip:
        checks[KIND_WEBBOX] = {
            "configured_ip": "",
            "reachable": False,
            "action": "skipped",
            "message": "WebBox address is empty.",
        }
    elif not wb_pw:
        checks[KIND_WEBBOX] = {
            "configured_ip": wb_ip,
            "reachable": False,
            "action": "skipped",
            "message": "WebBox password missing; Find skipped.",
        }
    else:
        reachable_w = webbox_reachable(wb_ip, wb_pw, timeout=5.0)
        if reachable_w:
            checks[KIND_WEBBOX] = {
                "configured_ip": wb_ip,
                "reachable": True,
                "action": "none",
                "message": "Configured WebBox is reachable.",
            }
        else:
            w_list = list(hits.get(KIND_WEBBOX) or [])
            if len(w_list) == 1:
                new_ip = str(w_list[0]["ip"])
                if new_ip == wb_ip:
                    checks[KIND_WEBBOX] = {
                        "configured_ip": wb_ip,
                        "reachable": False,
                        "action": "none",
                        "message": "Single WebBox still at configured IP but probe failed transiently.",
                    }
                else:
                    checks[KIND_WEBBOX] = {
                        "configured_ip": wb_ip,
                        "reachable": False,
                        "action": "rewrite",
                        "new_ip": new_ip,
                        "message": f"WebBox moved to {new_ip} (password authenticated).",
                        "hit": w_list[0],
                    }
            elif len(w_list) == 0:
                checks[KIND_WEBBOX] = {
                    "configured_ip": wb_ip,
                    "reachable": False,
                    "action": "not_found",
                    "message": "WebBox unreachable; no authenticated WebBox on the LAN.",
                    "hits": [],
                }
            else:
                checks[KIND_WEBBOX] = {
                    "configured_ip": wb_ip,
                    "reachable": False,
                    "action": "ambiguous",
                    "message": "WebBox unreachable; multiple candidates - use Find.",
                    "hits": w_list,
                }

    return {"ok": True, "checks": checks}


def _print_cli_report(scan: Dict[str, Any]) -> int:
    """Human ASCII report; exit 0 when at least one requested kind has a hit."""
    print("=" * 65)
    print(" LAN device discovery (P1 / Marstek / WebBox)")
    print("=" * 65)
    snap = scan.get("settings_snapshot") or {}
    print(f"Host LAN IPv4       : {scan.get('local_ip') or '(unknown)'}")
    print(f"Hosts scanned       : {scan.get('hosts_scanned', 0)}")
    print(f"Open :80 / :502     : {scan.get('open_80', 0)} / {scan.get('open_502', 0)}")
    print(f"Configured p1_ip    : {snap.get('p1_ip') or '(not set)'}")
    print(f"Configured p1 ID    : {snap.get('p1_unique_id') or '(not set)'}")
    print(f"Configured marstek  : {snap.get('marstek_ip') or '(not set)'}")
    print(f"Configured webbox   : {snap.get('sunnywebbox_ip') or '(not set)'}")
    if scan.get("webbox_skipped_no_password"):
        print("WebBox Find         : skipped (no password in Settings)")
    if not scan.get("ok"):
        print(f"\n[ERROR] {scan.get('error')}")
        print("=" * 65)
        return 2

    hits = scan.get("hits") or {}
    exit_code = 1
    configured_p1 = str(snap.get("p1_ip") or "")

    p1_rows = list(hits.get(KIND_P1) or [])
    if KIND_P1 in hits:
        print("-" * 65)
        if not p1_rows:
            print("[FAIL] No HomeWizard P1 meter responded.")
        else:
            exit_code = 0
            for idx, hit in enumerate(p1_rows, 1):
                ip = str(hit["ip"])
                note = ""
                if configured_p1:
                    note = (
                        " [matches Settings p1_ip]"
                        if ip == configured_p1
                        else f" [NEW IP - Settings still has {configured_p1}]"
                    )
                print(
                    f"[ OK ] #{idx} Found {hit.get('product_name')} "
                    f"({hit.get('product_type')}) at {ip}{note}"
                )
                print(f"       * Endpoint      : http://{ip}/api/v1/data")
                print(
                    f"       * Dongle S/N    : {hit.get('serial') or 'unknown'} "
                    f"(FW {hit.get('firmware_version') or 'unknown'})"
                )
                print(
                    f"       * Smart Meter   : {hit.get('meter_model') or 'Unknown'} "
                    f"| ID {hit.get('unique_id') or 'Unknown'}"
                )
                print(f"       * Active Power  : {hit.get('active_power_w', '?')} W")

    m_rows = list(hits.get(KIND_MARSTEK) or [])
    if KIND_MARSTEK in hits:
        print("-" * 65)
        if not m_rows:
            print("[FAIL] No Marstek Venus-like Modbus host on :502.")
        else:
            exit_code = 0
            for idx, hit in enumerate(m_rows, 1):
                via = str(hit.get("via") or "direct")
                print(
                    f"[ OK ] #{idx} Marstek candidate at {hit['ip']} "
                    f"(unit {hit.get('unit_id')}, SOC {hit.get('soc')}%, via {via})"
                )
            if not m_rows and int(scan.get("open_502") or 0) > 0:
                print(
                    "[NOTE] Port 502 was open on some hosts but SOC read failed. "
                    "If the poller holds Modbus, configured marstek_ip is retried via the poller."
                )

    w_rows = list(hits.get(KIND_WEBBOX) or [])
    if KIND_WEBBOX in hits and not scan.get("webbox_skipped_no_password"):
        print("-" * 65)
        if not w_rows:
            print("[FAIL] No Sunny WebBox answered with the Settings password.")
        else:
            exit_code = 0
            for idx, hit in enumerate(w_rows, 1):
                plant = hit.get("plant_name") or "(unnamed plant)"
                print(f"[ OK ] #{idx} Sunny WebBox at {hit['ip']} ({plant})")

    print("=" * 65)
    return exit_code


def _run_json_stdin() -> int:
    """Settings AJAX entry: read JSON request on stdin, write JSON on stdout."""
    try:
        raw = sys.stdin.read()
        req = json.loads(raw) if raw.strip() else {}
    except json.JSONDecodeError as exc:
        print(json.dumps({"ok": False, "error": f"Invalid JSON: {exc}"}))
        return 2
    if not isinstance(req, dict):
        print(json.dumps({"ok": False, "error": "Request must be a JSON object."}))
        return 2

    action = str(req.get("action") or "scan").strip().lower()
    kinds = req.get("kinds") or ["all"]
    if isinstance(kinds, str):
        kinds = [kinds]
    settings_in = req.get("settings") if isinstance(req.get("settings"), dict) else {}
    # Merge DB settings under caller overrides (password may only live in DB).
    db_keys = [
        "p1_ip",
        "p1_unique_id",
        "marstek_ip",
        "marstek_unit_id",
        "sunnywebbox_ip",
        "sunnywebbox_password",
    ]
    db_settings, _db_path = _load_settings_keys(db_keys)
    settings = dict(db_settings)
    for key, val in settings_in.items():
        if val is None:
            continue
        settings[str(key)] = str(val)

    timeout = float(req.get("timeout") or 2.5)
    workers = int(req.get("workers") or 48)
    port_timeout = float(req.get("port_timeout") or 0.35)
    targets = req.get("targets") if isinstance(req.get("targets"), list) else []

    want = _normalize_kinds([str(k) for k in kinds])
    # Auto: only scan kinds that look configured and may need rewrite.
    if action == "auto":
        want_auto: List[str] = []
        if (settings.get("p1_ip") or "").strip():
            want_auto.append(KIND_P1)
        if (settings.get("marstek_ip") or "").strip():
            want_auto.append(KIND_MARSTEK)
        if (settings.get("sunnywebbox_ip") or "").strip() and (
            settings.get("sunnywebbox_password") or ""
        ).strip():
            want_auto.append(KIND_WEBBOX)
        # Cheap reachability first; skip full scan when everything answers.
        need_scan: List[str] = []
        for kind in want_auto:
            if kind == KIND_P1 and not p1_reachable(
                (settings.get("p1_ip") or "").strip(), timeout=3.0
            ):
                need_scan.append(kind)
            elif kind == KIND_MARSTEK:
                try:
                    uid = int(
                        float((settings.get("marstek_unit_id") or "1").strip() or "1")
                    )
                except ValueError:
                    uid = 1
                if not marstek_reachable(
                    (settings.get("marstek_ip") or "").strip(), uid, timeout=3.0
                ):
                    need_scan.append(kind)
            elif kind == KIND_WEBBOX and not webbox_reachable(
                (settings.get("sunnywebbox_ip") or "").strip(),
                (settings.get("sunnywebbox_password") or "").strip(),
                timeout=5.0,
            ):
                need_scan.append(kind)
        if not need_scan:
            print(
                json.dumps(
                    {
                        "ok": True,
                        "scan_skipped": True,
                        "checks": {
                            k: {
                                "action": "none",
                                "reachable": True,
                                "message": "Configured device is reachable.",
                            }
                            for k in want_auto
                        },
                    }
                )
            )
            return 0
        want = need_scan

    scan = scan_lan(
        want,
        settings,
        targets=[str(t) for t in targets],
        timeout=timeout,
        workers=workers,
        port_timeout=port_timeout,
    )
    if action == "auto":
        resolved = resolve_auto_actions(scan, settings)
        out = {
            "ok": bool(scan.get("ok")) and bool(resolved.get("ok")),
            "error": scan.get("error") or "",
            "scan": scan,
            "checks": resolved.get("checks") or {},
        }
        print(json.dumps(out))
        return 0 if out["ok"] else 1

    print(json.dumps(scan))
    return 0 if scan.get("ok") else 1


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser(
        description=(
            "Scan local IPv4 /24 for HomeWizard P1, Marstek Venus (:502), "
            "and Sunny WebBox (RPC + Settings password)."
        )
    )
    parser.add_argument(
        "targets",
        nargs="*",
        help="Optional CIDR / 3-octet prefix / IP. Default: local LAN /24.",
    )
    parser.add_argument(
        "-p1",
        action="store_true",
        help="Scan for HomeWizard P1 only.",
    )
    parser.add_argument(
        "-marstek",
        action="store_true",
        help="Scan for Marstek Venus (Modbus :502) only.",
    )
    parser.add_argument(
        "-webbox",
        action="store_true",
        help="Scan for Sunny WebBox only (needs Settings password).",
    )
    parser.add_argument(
        "-all",
        action="store_true",
        help="Scan for P1 + Marstek + WebBox.",
    )
    parser.add_argument(
        "--kind",
        default="",
        help="Optional comma list: p1,marstek,webbox,all (same as -p1/-marstek/-webbox/-all).",
    )
    parser.add_argument(
        "--timeout",
        type=float,
        default=2.5,
        help="Per-request classify timeout in seconds (default: 2.5).",
    )
    parser.add_argument(
        "--workers",
        type=int,
        default=48,
        help="Concurrent scanner threads (default: 48).",
    )
    parser.add_argument(
        "--port-timeout",
        type=float,
        default=0.35,
        help="TCP port probe timeout in seconds (default: 0.35).",
    )
    parser.add_argument(
        "--json",
        action="store_true",
        help="Emit machine JSON on stdout (also used with stdin action payload).",
    )
    parser.add_argument(
        "--stdin",
        action="store_true",
        help="Read JSON request from stdin (Settings AJAX).",
    )
    args = parser.parse_args(argv)

    if args.stdin or (args.json and not sys.stdin.isatty() and not args.targets):
        # PHP always uses --stdin; also accept piped JSON with --json.
        if args.stdin or not sys.stdin.isatty():
            return _run_json_stdin()

    kind_tokens: List[str] = []
    if args.all:
        kind_tokens.append("all")
    if args.p1:
        kind_tokens.append("p1")
    if args.marstek:
        kind_tokens.append("marstek")
    if args.webbox:
        kind_tokens.append("webbox")
    if args.kind:
        kind_tokens.append(str(args.kind))
    if not kind_tokens:
        print(
            "Usage: find_lan_devices.py -p1 | -marstek | -webbox | -all "
            "[CIDR_OR_IP]\n"
        )
        parser.print_help()
        return 2

    db_keys = [
        "p1_ip",
        "p1_unique_id",
        "marstek_ip",
        "marstek_unit_id",
        "sunnywebbox_ip",
        "sunnywebbox_password",
    ]
    settings, _db_path = _load_settings_keys(db_keys)
    scan = scan_lan(
        kind_tokens,
        settings,
        targets=list(args.targets),
        timeout=args.timeout,
        workers=args.workers,
        port_timeout=args.port_timeout,
    )
    if args.json:
        print(json.dumps(scan))
        return 0 if scan.get("ok") else 1
    return _print_cli_report(scan)


if __name__ == "__main__":
    sys.exit(main())
