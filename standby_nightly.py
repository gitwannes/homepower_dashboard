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
from datetime import date, datetime, timedelta
from statistics import median
from typing import Dict, List, Optional, Sequence, Tuple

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
    """Create standby_nightly if missing."""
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


def compute_night_stats(
    conn: sqlite3.Connection, night: date
) -> Optional[Dict[str, object]]:
    """
    Build stats for one closed night from readings.
    Returns None when there are zero usable H samples.
    """
    t0, t1 = night_window_bounds(night)
    rows = conn.execute(
        """
        SELECT active_power, solar_power, battery_power_w
        FROM readings
        WHERE timestamp >= ? AND timestamp < ?
        ORDER BY timestamp ASC
        """,
        (t0, t1),
    ).fetchall()

    samples: List[float] = []
    for active, solar, batt in rows:
        h = _house_w(active, solar, batt)
        if h is not None:
            samples.append(h)

    sample_count = len(samples)
    coverage_pct = (100.0 * sample_count / float(EXPECTED_SLOTS)) if EXPECTED_SLOTS else 0.0
    qualified = 1 if sample_count >= int(MIN_COVERAGE * EXPECTED_SLOTS) else 0

    if sample_count == 0:
        return {
            "night_date": night.isoformat(),
            "median_w": 0.0,
            "sample_count": 0,
            "expected_count": EXPECTED_SLOTS,
            "coverage_pct": 0.0,
            "qualified": 0,
            "h_min_w": None,
            "h_p25_w": None,
            "h_p75_w": None,
            "h_max_w": None,
        }

    ordered = sorted(samples)
    return {
        "night_date": night.isoformat(),
        "median_w": float(median(ordered)),
        "sample_count": sample_count,
        "expected_count": EXPECTED_SLOTS,
        "coverage_pct": round(coverage_pct, 2),
        "qualified": qualified,
        "h_min_w": float(ordered[0]),
        "h_p25_w": float(_percentile_sorted(ordered, 25.0)),
        "h_p75_w": float(_percentile_sorted(ordered, 75.0)),
        "h_max_w": float(ordered[-1]),
    }


def upsert_night(conn: sqlite3.Connection, stats: Dict[str, object]) -> None:
    """Insert or replace one nightly row (outlier flag refreshed later)."""
    now_s = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    conn.execute(
        """
        INSERT INTO standby_nightly (
            night_date, median_w, sample_count, expected_count, coverage_pct,
            qualified, h_min_w, h_p25_w, h_p75_w, h_max_w,
            outlier_dropped, computed_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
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
            computed_at = excluded.computed_at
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
    n = ensure_closed_nights(conn, days_back=ENSURE_DAYS_BACK)
    conn.commit()
    print(f"{prefix}Standby nightly: upserted/refreshed {n} closed night(s).")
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
