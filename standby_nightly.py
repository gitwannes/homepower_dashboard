#!/usr/bin/env python3
# --- file: standby_nightly.py ---
"""
A34: derived nightly house-standby medians (01:00-05:00 local).

Rebuildable from readings. Written by rollup.py -daily and by --ensure CLI.
"""
from __future__ import annotations

import argparse
import os
import sqlite3
import sys
import time
from datetime import date, datetime, timedelta
from statistics import median
from typing import Dict, List, Optional, Sequence, Tuple

import phase_power
import site_config

# Idle window: [01:00, 05:00) local -> 240 one-minute slots.
WINDOW_START_HOUR = 1
WINDOW_END_HOUR = 5
EXPECTED_SLOTS = (WINDOW_END_HOUR - WINDOW_START_HOUR) * 60
MIN_COVERAGE = 0.8
ROLLING_KEPT = 21
OUTLIER_MULT = 1.5
# How far back --ensure / -daily look when filling gaps.
ENSURE_DAYS_BACK = 60
# Qualified-night pool for outlier eval (must exceed ROLLING_KEPT).
OUTLIER_POOL = 40


def ensure_schema(conn: sqlite3.Connection) -> None:
    """Create standby_nightly if missing; add W4b phase / generation columns."""
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS standby_nightly (
            night_date TEXT PRIMARY KEY,
            median_w REAL NOT NULL,
            sample_count INTEGER NOT NULL,
            expected_count INTEGER NOT NULL,
            coverage_pct REAL NOT NULL,
            qualified INTEGER NOT NULL,
            h_min_w REAL,
            h_p25_w REAL,
            h_p75_w REAL,
            h_max_w REAL,
            outlier_dropped INTEGER NOT NULL DEFAULT 0,
            computed_at TEXT NOT NULL
        )
        """
    )
    have = {str(r[1]) for r in conn.execute("PRAGMA table_info(standby_nightly)")}
    extras = {
        "generation_skip": "INTEGER NOT NULL DEFAULT 0",
        "median_l1_w": "REAL",
        "median_l2_w": "REAL",
        "median_l3_w": "REAL",
        "sample_count_l1": "INTEGER",
        "sample_count_l2": "INTEGER",
        "sample_count_l3": "INTEGER",
        "coverage_pct_l1": "REAL",
        "coverage_pct_l2": "REAL",
        "coverage_pct_l3": "REAL",
        "qualified_l1": "INTEGER NOT NULL DEFAULT 0",
        "qualified_l2": "INTEGER NOT NULL DEFAULT 0",
        "qualified_l3": "INTEGER NOT NULL DEFAULT 0",
        "outlier_dropped_l1": "INTEGER NOT NULL DEFAULT 0",
        "outlier_dropped_l2": "INTEGER NOT NULL DEFAULT 0",
        "outlier_dropped_l3": "INTEGER NOT NULL DEFAULT 0",
    }
    for col, decl in extras.items():
        if col not in have:
            conn.execute(f"ALTER TABLE standby_nightly ADD COLUMN {col} {decl}")
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_standby_nightly_qualified "
        "ON standby_nightly(qualified, night_date)"
    )


def _house_w(
    active_power: Optional[float],
    solar_power: Optional[float],
    battery_power_w: Optional[float],
) -> Optional[float]:
    """H = max(0, solar + P1 - battery); None if grid sample missing."""
    if active_power is None:
        return None
    solar = float(solar_power) if solar_power is not None else 0.0
    batt = float(battery_power_w) if battery_power_w is not None else 0.0
    return max(0.0, solar + float(active_power) - batt)


def _percentile_sorted(sorted_vals: Sequence[float], p: float) -> float:
    """Linear percentile on a non-empty sorted list (p in 0..100)."""
    if not sorted_vals:
        raise ValueError("empty")
    if len(sorted_vals) == 1:
        return float(sorted_vals[0])
    rank = (p / 100.0) * (len(sorted_vals) - 1)
    lo = int(rank)
    hi = min(lo + 1, len(sorted_vals) - 1)
    frac = rank - lo
    return float(sorted_vals[lo]) * (1.0 - frac) + float(sorted_vals[hi]) * frac


def night_window_bounds(night: date) -> Tuple[str, str]:
    """Inclusive start / exclusive end timestamps for the idle window."""
    start = datetime(night.year, night.month, night.day, WINDOW_START_HOUR, 0, 0)
    end = datetime(night.year, night.month, night.day, WINDOW_END_HOUR, 0, 0)
    return start.strftime("%Y-%m-%d %H:%M:%S"), end.strftime("%Y-%m-%d %H:%M:%S")


def night_is_closed(night: date, now: Optional[datetime] = None) -> bool:
    """True when local now is at or after that calendar day's 05:00."""
    when = now or datetime.now()
    close_at = datetime(night.year, night.month, night.day, WINDOW_END_HOUR, 0, 0)
    return when >= close_at


def _phase_coverage(samples: List[float]) -> Dict[str, object]:
    """Coverage / qualify / median for one phase sample list."""
    sample_count = len(samples)
    coverage_pct = (100.0 * sample_count / float(EXPECTED_SLOTS)) if EXPECTED_SLOTS else 0.0
    qualified = 1 if sample_count >= int(MIN_COVERAGE * EXPECTED_SLOTS) else 0
    med: Optional[float] = float(median(samples)) if samples else None
    return {
        "median_w": med,
        "sample_count": sample_count,
        "coverage_pct": round(coverage_pct, 2),
        "qualified": qualified,
    }


def _battery_phase_ready(settings: Dict[str, str]) -> Optional[str]:
    """Return L1/L2/L3 when phase math may run; None means skip per-phase."""
    marstek_on = site_config.integration_active(settings, "marstek")
    phase = (settings.get("battery_phase") or "").strip().upper()
    if marstek_on:
        if phase in ("L1", "L2", "L3"):
            return phase
        return None
    return ""


def compute_night_stats(
    conn: sqlite3.Connection, night: date
) -> Optional[Dict[str, object]]:
    """
    Build stats for one closed night from readings.
    Returns None when there are zero usable H samples.
    """
    phase_power.ensure_readings_phase_columns(conn)
    t0, t1 = night_window_bounds(night)
    rows = conn.execute(
        """
        SELECT active_power, solar_power, battery_power_w,
               power_l1_w, power_l2_w, power_l3_w
        FROM readings
        WHERE timestamp >= ? AND timestamp < ?
        ORDER BY timestamp ASC
        """,
        (t0, t1),
    ).fetchall()

    settings = site_config.load_settings(conn)
    batt_phase = _battery_phase_ready(settings)
    samples: List[float] = []
    phase_samples: List[List[float]] = [[], [], []]
    generation = False
    has_p1_phases = False
    for active, solar, batt, p1, p2, p3 in rows:
        if solar is not None and float(solar) > 0.0:
            generation = True
        h = _house_w(active, solar, batt)
        if h is not None:
            samples.append(h)
        if (
            batt_phase is not None
            and p1 is not None
            and p2 is not None
            and p3 is not None
        ):
            has_p1_phases = True
            batt_w = float(batt) if batt is not None else 0.0
            phases_w = [float(p1), float(p2), float(p3)]
            batt_on = [0.0, 0.0, 0.0]
            if batt_phase in ("L1", "L2", "L3"):
                batt_on[{"L1": 0, "L2": 1, "L3": 2}[batt_phase]] = batt_w
            # R4: kept nights have solar 0; compute H_Lx with solar_Lx = 0.
            for i in range(3):
                phase_samples[i].append(max(0.0, phases_w[i] - batt_on[i]))

    sample_count = len(samples)
    coverage_pct = (100.0 * sample_count / float(EXPECTED_SLOTS)) if EXPECTED_SLOTS else 0.0
    qualified = 1 if sample_count >= int(MIN_COVERAGE * EXPECTED_SLOTS) else 0
    # S6 / G1: any night generation drops the house night and residual.
    if generation:
        qualified = 0

    phase_stats = [_phase_coverage(phase_samples[i]) for i in range(3)]
    if generation or not has_p1_phases or batt_phase is None:
        for st in phase_stats:
            st["qualified"] = 0
            if not has_p1_phases or batt_phase is None:
                st["median_w"] = None
                st["sample_count"] = 0
                st["coverage_pct"] = 0.0

    empty_phases = {
        "median_l1_w": None,
        "median_l2_w": None,
        "median_l3_w": None,
        "sample_count_l1": 0,
        "sample_count_l2": 0,
        "sample_count_l3": 0,
        "coverage_pct_l1": 0.0,
        "coverage_pct_l2": 0.0,
        "coverage_pct_l3": 0.0,
        "qualified_l1": 0,
        "qualified_l2": 0,
        "qualified_l3": 0,
    }

    def _phase_fields() -> Dict[str, object]:
        out: Dict[str, object] = {}
        for i, key in enumerate(("l1", "l2", "l3")):
            out["median_%s_w" % key] = phase_stats[i]["median_w"]
            out["sample_count_%s" % key] = phase_stats[i]["sample_count"]
            out["coverage_pct_%s" % key] = phase_stats[i]["coverage_pct"]
            out["qualified_%s" % key] = phase_stats[i]["qualified"]
        return out

    if sample_count == 0:
        row = {
            "night_date": night.isoformat(),
            "median_w": 0.0,
            "sample_count": 0,
            "expected_count": EXPECTED_SLOTS,
            "coverage_pct": 0.0,
            "qualified": 0,
            "generation_skip": 1 if generation else 0,
            "h_min_w": None,
            "h_p25_w": None,
            "h_p75_w": None,
            "h_max_w": None,
        }
        row.update(empty_phases)
        return row

    ordered = sorted(samples)
    row = {
        "night_date": night.isoformat(),
        "median_w": float(median(ordered)),
        "sample_count": sample_count,
        "expected_count": EXPECTED_SLOTS,
        "coverage_pct": round(coverage_pct, 2),
        "qualified": qualified,
        "generation_skip": 1 if generation else 0,
        "h_min_w": float(ordered[0]),
        "h_p25_w": float(_percentile_sorted(ordered, 25.0)),
        "h_p75_w": float(_percentile_sorted(ordered, 75.0)),
        "h_max_w": float(ordered[-1]),
    }
    row.update(_phase_fields())
    return row


def upsert_night(conn: sqlite3.Connection, stats: Dict[str, object]) -> None:
    """Insert or replace one nightly row (outlier flag refreshed later)."""
    now_s = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    conn.execute(
        """
        INSERT INTO standby_nightly (
            night_date, median_w, sample_count, expected_count, coverage_pct,
            qualified, h_min_w, h_p25_w, h_p75_w, h_max_w,
            outlier_dropped, computed_at, generation_skip,
            median_l1_w, median_l2_w, median_l3_w,
            sample_count_l1, sample_count_l2, sample_count_l3,
            coverage_pct_l1, coverage_pct_l2, coverage_pct_l3,
            qualified_l1, qualified_l2, qualified_l3
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(night_date) DO UPDATE SET
            median_w = excluded.median_w,
            sample_count = excluded.sample_count,
            expected_count = excluded.expected_count,
            coverage_pct = excluded.coverage_pct,
            qualified = excluded.qualified,
            h_min_w = excluded.h_min_w,
            h_p25_w = excluded.h_p25_w,
            h_p75_w = excluded.h_p75_w,
            h_max_w = excluded.h_max_w,
            computed_at = excluded.computed_at,
            generation_skip = excluded.generation_skip,
            median_l1_w = excluded.median_l1_w,
            median_l2_w = excluded.median_l2_w,
            median_l3_w = excluded.median_l3_w,
            sample_count_l1 = excluded.sample_count_l1,
            sample_count_l2 = excluded.sample_count_l2,
            sample_count_l3 = excluded.sample_count_l3,
            coverage_pct_l1 = excluded.coverage_pct_l1,
            coverage_pct_l2 = excluded.coverage_pct_l2,
            coverage_pct_l3 = excluded.coverage_pct_l3,
            qualified_l1 = excluded.qualified_l1,
            qualified_l2 = excluded.qualified_l2,
            qualified_l3 = excluded.qualified_l3
        """,
        (
            stats["night_date"],
            stats["median_w"],
            stats["sample_count"],
            stats["expected_count"],
            stats["coverage_pct"],
            stats["qualified"],
            stats["h_min_w"],
            stats["h_p25_w"],
            stats["h_p75_w"],
            stats["h_max_w"],
            now_s,
            stats.get("generation_skip", 0),
            stats.get("median_l1_w"),
            stats.get("median_l2_w"),
            stats.get("median_l3_w"),
            stats.get("sample_count_l1", 0),
            stats.get("sample_count_l2", 0),
            stats.get("sample_count_l3", 0),
            stats.get("coverage_pct_l1", 0.0),
            stats.get("coverage_pct_l2", 0.0),
            stats.get("coverage_pct_l3", 0.0),
            stats.get("qualified_l1", 0),
            stats.get("qualified_l2", 0),
            stats.get("qualified_l3", 0),
        ),
    )


def refresh_outlier_flags(conn: sqlite3.Connection) -> int:
    """
    Mark qualifying nights as outliers when median > 1.5x median of other
    qualifying nights in the recent pool (OUTLIER_POOL newest qualified).
    Returns number of nights flagged outlier.
    """
    rows = conn.execute(
        """
        SELECT night_date, median_w FROM standby_nightly
        WHERE qualified = 1
        ORDER BY night_date DESC
        LIMIT ?
        """,
        (OUTLIER_POOL,),
    ).fetchall()
    if not rows:
        conn.execute("UPDATE standby_nightly SET outlier_dropped = 0")
        return 0

    # Clear then set within the evaluated pool; older qualified stay 0.
    dates = [r[0] for r in rows]
    medians = {r[0]: float(r[1]) for r in rows}
    conn.execute("UPDATE standby_nightly SET outlier_dropped = 0")

    flagged = 0
    for d in dates:
        others = [medians[o] for o in dates if o != d]
        if not others:
            continue
        ref = float(median(others))
        if ref <= 0:
            continue
        if medians[d] > OUTLIER_MULT * ref:
            conn.execute(
                "UPDATE standby_nightly SET outlier_dropped = 1 WHERE night_date = ?",
                (d,),
            )
            flagged += 1
    # G3: independent 1.5x outlier on each phase median.
    for key in ("l1", "l2", "l3"):
        prow = conn.execute(
            f"""
            SELECT night_date, median_{key}_w FROM standby_nightly
            WHERE qualified_{key} = 1 AND median_{key}_w IS NOT NULL
            ORDER BY night_date DESC
            LIMIT ?
            """,
            (OUTLIER_POOL,),
        ).fetchall()
        conn.execute(f"UPDATE standby_nightly SET outlier_dropped_{key} = 0")
        if not prow:
            continue
        pdates = [r[0] for r in prow]
        pmed = {r[0]: float(r[1]) for r in prow}
        for d in pdates:
            others = [pmed[o] for o in pdates if o != d]
            if not others:
                continue
            ref = float(median(others))
            if ref <= 0:
                continue
            if pmed[d] > OUTLIER_MULT * ref:
                conn.execute(
                    f"UPDATE standby_nightly SET outlier_dropped_{key} = 1 WHERE night_date = ?",
                    (d,),
                )
    return flagged


def ensure_closed_nights(
    conn: sqlite3.Connection,
    days_back: int = ENSURE_DAYS_BACK,
    now: Optional[datetime] = None,
) -> int:
    """
    Upsert every closed night in the lookback that has readings coverage path.
    Returns number of nights upserted.
    """
    ensure_schema(conn)
    when = now or datetime.now()
    today = when.date()
    upserted = 0
    for i in range(days_back + 1):
        night = today - timedelta(days=i)
        if not night_is_closed(night, when):
            continue
        stats = compute_night_stats(conn, night)
        if stats is None:
            continue
        # Always upsert (including zero-sample unqualified) so the table shows gaps.
        upsert_night(conn, stats)
        upserted += 1
    refresh_outlier_flags(conn)
    return upserted


def baseline_summary(conn: sqlite3.Connection) -> Dict[str, object]:
    """
    Compute provisional/trusted S from kept nights (qualified, not outlier).
    """
    ensure_schema(conn)
    rows = conn.execute(
        """
        SELECT night_date, median_w, sample_count, coverage_pct,
               qualified, outlier_dropped, h_min_w, h_p25_w, h_p75_w, h_max_w,
               computed_at, expected_count
        FROM standby_nightly
        ORDER BY night_date DESC
        """
    ).fetchall()

    kept: List[Tuple[str, float]] = []
    for r in rows:
        if int(r[4]) == 1 and int(r[5]) == 0:
            kept.append((str(r[0]), float(r[1])))

    n = len(kept)
    used = kept[:ROLLING_KEPT]
    if used:
        s_w = sum(m for _, m in used) / float(len(used))
    else:
        s_w = None

    trusted = n >= ROLLING_KEPT
    return {
        "kept_n": n,
        "rolling_n": ROLLING_KEPT,
        "need_k": max(0, ROLLING_KEPT - n),
        "trusted": trusted,
        "s_w": s_w,
        "used_nights": used,
    }


def run_daily_step(conn: sqlite3.Connection, step: Optional[int] = None) -> int:
    """rollup.py -daily hook: ensure recent closed nights. Returns upsert count."""
    prefix = f"[{step}] " if step is not None else ""
    t0 = time.time()
    n = ensure_closed_nights(conn, days_back=ENSURE_DAYS_BACK)
    conn.commit()
    elapsed = time.time() - t0
    print(
        f"{prefix}Standby nightly: upserted/refreshed {n} closed night(s). "
        f"({elapsed:.1f}s)"
    )
    # W4: circuit medians + residual after house nights exist.
    import standby_circuits

    next_step = (int(step) + 1) if step is not None else None
    standby_circuits.run_daily_step(conn, step=next_step)
    return n


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser(description="A34 standby_nightly ensure/rebuild")
    parser.add_argument(
        "--ensure",
        action="store_true",
        help="Upsert closed nights in the lookback and refresh outlier flags",
    )
    parser.add_argument(
        "--days-back",
        type=int,
        default=ENSURE_DAYS_BACK,
        help="Calendar days to scan (default %d)" % ENSURE_DAYS_BACK,
    )
    args = parser.parse_args(argv)
    if not args.ensure:
        parser.print_help()
        return 2

    db = site_config.resolve_db_path()
    if not os.path.isfile(db):
        sys.stderr.write("Database not found: %s\n" % db)
        return 1
    conn = sqlite3.connect(db)
    try:
        n = ensure_closed_nights(conn, days_back=max(1, int(args.days_back)))
        conn.commit()
        print("standby_nightly ensure: %d night(s)." % n)
        import standby_circuits

        standby_circuits.run_daily_step(conn)
        return 0
    finally:
        conn.close()


if __name__ == "__main__":
    sys.exit(main())
