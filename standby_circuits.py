#!/usr/bin/env python3
# --- file: standby_circuits.py ---
"""
W4: WanOS circuit night medians + residual vs A34 house standby.

Pulls G28 hi-res samples for mapped meters. Persists derived per-meter nights
and residual rows. Does not clone the WanOS timeseries.
"""
from __future__ import annotations

import json
import os
import sqlite3
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import date, datetime, timedelta
from statistics import median
from typing import Dict, List, Optional, Sequence, Tuple

import site_config
import standby_nightly

HIRES_DAYS = 8
EXPECTED_SLOTS = standby_nightly.EXPECTED_SLOTS
MIN_COVERAGE = standby_nightly.MIN_COVERAGE
ROLLING_KEPT = standby_nightly.ROLLING_KEPT


def ensure_schema(conn: sqlite3.Connection) -> None:
    """Create W4 derived and mapping tables if missing."""
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS wanos_power_mappings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_id TEXT NOT NULL UNIQUE,
            display_name TEXT NOT NULL,
            show_dashboard INTEGER NOT NULL DEFAULT 0,
            use_standby INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS standby_circuit_nightly (
            night_date TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            median_w REAL,
            sample_count INTEGER NOT NULL,
            expected_count INTEGER NOT NULL,
            coverage_pct REAL NOT NULL,
            qualified INTEGER NOT NULL,
            computed_at TEXT NOT NULL,
            PRIMARY KEY (night_date, entity_id)
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS standby_residual_nightly (
            night_date TEXT PRIMARY KEY,
            house_median_w REAL,
            sum_c_w REAL,
            residual_w REAL,
            qualified INTEGER NOT NULL,
            over_accounted INTEGER NOT NULL DEFAULT 0,
            skip_reason TEXT,
            computed_at TEXT NOT NULL
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS standby_circuit_meta (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            last_pull_ok INTEGER NOT NULL DEFAULT 0,
            last_pull_at TEXT,
            last_error TEXT
        )
        """
    )
    conn.execute(
        "INSERT OR IGNORE INTO standby_circuit_meta (id, last_pull_ok) VALUES (1, 0)"
    )


def _now_s() -> str:
    return datetime.now().strftime("%Y-%m-%d %H:%M:%S")


def _wanos_base(settings: Dict[str, str]) -> str:
    raw = (settings.get("wanos_ip") or "").strip()
    if raw == "":
        return ""
    if raw.startswith("http://") or raw.startswith("https://"):
        return raw.rstrip("/")
    return "https://" + raw.rstrip("/")


def _wanos_get(settings: Dict[str, str], path: str, timeout: int = 12) -> Dict[str, object]:
    """GET JSON from WanOS bridge. TLS verify off matches other local HTTPS probes."""
    base = _wanos_base(settings)
    key = (settings.get("wanos_api_key") or "").strip()
    if base == "" or key == "":
        return {"ok": False, "error": "WanOS address or API key is empty."}
    url = base + path
    req = urllib.request.Request(
        url,
        headers={"Authorization": "Bearer " + key, "Accept": "application/json"},
    )
    ctx = ssl._create_unverified_context()
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=timeout) as resp:
            data = json.loads(resp.read().decode("utf-8"))
        if not isinstance(data, dict):
            return {"ok": False, "error": "WanOS returned invalid JSON."}
        return data
    except urllib.error.HTTPError as exc:
        return {"ok": False, "error": "WanOS HTTP %s" % exc.code}
    except urllib.error.URLError as exc:
        return {"ok": False, "error": "WanOS unreachable: %s" % exc.reason}
    except Exception as exc:
        return {"ok": False, "error": "WanOS request failed: %s" % exc}


def _set_meta(conn: sqlite3.Connection, ok: bool, error: Optional[str]) -> None:
    conn.execute(
        """
        UPDATE standby_circuit_meta
        SET last_pull_ok = ?, last_pull_at = ?, last_error = ?
        WHERE id = 1
        """,
        (1 if ok else 0, _now_s(), error),
    )


def mapped_meters(conn: sqlite3.Connection) -> List[Dict[str, object]]:
    ensure_schema(conn)
    rows = conn.execute(
        """
        SELECT entity_id, display_name, show_dashboard, use_standby
        FROM wanos_power_mappings
        ORDER BY id ASC
        """
    ).fetchall()
    out: List[Dict[str, object]] = []
    for r in rows:
        out.append(
            {
                "entity_id": str(r[0]),
                "display_name": str(r[1]),
                "show_dashboard": int(r[2]),
                "use_standby": int(r[3]),
            }
        )
    return out


def night_unix_bounds(night: date) -> Tuple[int, int]:
    start = datetime(night.year, night.month, night.day, 1, 0, 0)
    end = datetime(night.year, night.month, night.day, 5, 0, 0)
    return int(start.timestamp()), int(end.timestamp())


def stats_from_samples(values: Sequence[float]) -> Dict[str, object]:
    sample_count = len(values)
    coverage_pct = (100.0 * sample_count / float(EXPECTED_SLOTS)) if EXPECTED_SLOTS else 0.0
    qualified = 1 if sample_count >= int(MIN_COVERAGE * EXPECTED_SLOTS) else 0
    med: Optional[float] = float(median(values)) if values else None
    return {
        "median_w": med,
        "sample_count": sample_count,
        "expected_count": EXPECTED_SLOTS,
        "coverage_pct": round(coverage_pct, 2),
        "qualified": qualified,
    }


def upsert_circuit_night(
    conn: sqlite3.Connection,
    night: date,
    entity_id: str,
    stats: Dict[str, object],
) -> None:
    conn.execute(
        """
        INSERT INTO standby_circuit_nightly (
            night_date, entity_id, median_w, sample_count, expected_count,
            coverage_pct, qualified, computed_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(night_date, entity_id) DO UPDATE SET
            median_w = excluded.median_w,
            sample_count = excluded.sample_count,
            expected_count = excluded.expected_count,
            coverage_pct = excluded.coverage_pct,
            qualified = excluded.qualified,
            computed_at = excluded.computed_at
        """,
        (
            night.isoformat(),
            entity_id,
            stats["median_w"],
            stats["sample_count"],
            stats["expected_count"],
            stats["coverage_pct"],
            stats["qualified"],
            _now_s(),
        ),
    )


def pull_hires_nights(
    conn: sqlite3.Connection,
    settings: Dict[str, str],
    now: Optional[datetime] = None,
) -> Tuple[bool, str]:
    """Fetch G28 samples for mapped meters over the hi-res lookback."""
    ensure_schema(conn)
    meters = mapped_meters(conn)
    if not meters:
        _set_meta(conn, True, None)
        return True, "no power meters mapped"
    when = now or datetime.now()
    today = when.date()
    for meter in meters:
        eid = str(meter["entity_id"])
        for i in range(HIRES_DAYS + 1):
            night = today - timedelta(days=i)
            if not standby_nightly.night_is_closed(night, when):
                continue
            t0, t1 = night_unix_bounds(night)
            q = urllib.parse.urlencode(
                {"entity_id": eid, "from_unix": t0, "to_unix": t1}
            )
            payload = _wanos_get(settings, "/api/bridge/power-meters/samples?" + q)
            if not payload.get("ok"):
                err = str(payload.get("error") or "sample fetch failed")
                _set_meta(conn, False, err)
                return False, err
            samples = payload.get("samples") or []
            values: List[float] = []
            if isinstance(samples, list):
                for row in samples:
                    if not isinstance(row, dict):
                        continue
                    try:
                        values.append(float(row.get("w")))
                    except (TypeError, ValueError):
                        continue
            upsert_circuit_night(conn, night, eid, stats_from_samples(values))
    _set_meta(conn, True, None)
    return True, "pulled"


def recompute_residual(conn: sqlite3.Connection, days_back: int = 60) -> int:
    """Rebuild residual rows from house standby_nightly + current standby flags."""
    ensure_schema(conn)
    standby_nightly.ensure_schema(conn)
    meters = [m for m in mapped_meters(conn) if int(m["use_standby"]) == 1]
    today = datetime.now().date()
    written = 0
    for i in range(days_back + 1):
        night = today - timedelta(days=i)
        night_s = night.isoformat()
        house = conn.execute(
            """
            SELECT median_w, qualified, outlier_dropped
            FROM standby_nightly WHERE night_date = ?
            """,
            (night_s,),
        ).fetchone()
        skip: Optional[str] = None
        house_med: Optional[float] = None
        if house is None:
            skip = "no house night"
        else:
            house_med = float(house[0])
            if int(house[1]) != 1 or int(house[2]) == 1:
                skip = "house not kept"
        sum_c: Optional[float] = None
        residual: Optional[float] = None
        over = 0
        qualified = 0
        if skip is None:
            if not meters:
                skip = "no standby meters"
            else:
                total = 0.0
                missing = False
                for meter in meters:
                    row = conn.execute(
                        """
                        SELECT median_w, qualified FROM standby_circuit_nightly
                        WHERE night_date = ? AND entity_id = ?
                        """,
                        (night_s, str(meter["entity_id"])),
                    ).fetchone()
                    if row is None or int(row[1]) != 1 or row[0] is None:
                        missing = True
                        break
                    total += float(row[0])
                if missing:
                    skip = "circuit coverage"
                else:
                    sum_c = total
                    residual = float(house_med) - total
                    over = 1 if total > float(house_med) else 0
                    qualified = 1
        conn.execute(
            """
            INSERT INTO standby_residual_nightly (
                night_date, house_median_w, sum_c_w, residual_w,
                qualified, over_accounted, skip_reason, computed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(night_date) DO UPDATE SET
                house_median_w = excluded.house_median_w,
                sum_c_w = excluded.sum_c_w,
                residual_w = excluded.residual_w,
                qualified = excluded.qualified,
                over_accounted = excluded.over_accounted,
                skip_reason = excluded.skip_reason,
                computed_at = excluded.computed_at
            """,
            (
                night_s,
                house_med,
                sum_c,
                residual,
                qualified,
                over,
                skip,
                _now_s(),
            ),
        )
        written += 1
    return written


def run_daily_step(conn: sqlite3.Connection, step: Optional[int] = None) -> None:
    """After A34 house nights: pull G28 if WanOS active, then residual."""
    prefix = "[%s] " % step if step is not None else ""
    ensure_schema(conn)
    settings = site_config.load_settings(conn)
    filled = (settings.get("wanos_ip") or "").strip() != "" and (
        settings.get("wanos_api_key") or ""
    ).strip() != ""
    active_raw = (settings.get("wanos_active") or "").strip()
    active = filled and (active_raw in ("", "1") or "wanos_active" not in settings)
    if not filled:
        recompute_residual(conn)
        conn.commit()
        print("%sStandby circuits: WanOS not configured; residual recomputed." % prefix)
        return
    if not active:
        _set_meta(conn, False, "WanOS bridge inactive")
        recompute_residual(conn)
        conn.commit()
        print("%sStandby circuits: WanOS inactive; residual recomputed from store." % prefix)
        return
    ok, msg = pull_hires_nights(conn, settings)
    recompute_residual(conn)
    conn.commit()
    if ok:
        print("%sStandby circuits: %s; residual recomputed." % (prefix, msg))
    else:
        print("%sStandby circuits: pull failed (%s); residual from last store." % (prefix, msg))


def purge_derived(conn: sqlite3.Connection) -> None:
    """Wipe W4 derived nights. Mapping rows stay (config)."""
    ensure_schema(conn)
    conn.execute("DELETE FROM standby_circuit_nightly")
    conn.execute("DELETE FROM standby_residual_nightly")
    conn.execute(
        "UPDATE standby_circuit_meta SET last_pull_ok = 0, last_pull_at = NULL, last_error = NULL WHERE id = 1"
    )


def main(argv: Optional[List[str]] = None) -> int:
    db = site_config.resolve_db_path()
    if not os.path.isfile(db):
        sys.stderr.write("Database not found: %s\n" % db)
        return 1
    conn = sqlite3.connect(db)
    try:
        run_daily_step(conn)
        return 0
    finally:
        conn.close()


if __name__ == "__main__":
    sys.exit(main())
