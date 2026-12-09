#!/usr/bin/env python3
# --- file: helpers/migrate_b2d_purge_low_soc_delta_cycles.py ---
"""B2d.16 one-shot: delete marstek_charge_cycles with soc_delta < 1%.

Usage (Synology, from /volume1/web):
  /volume1/web/run_python.sh helpers/migrate_b2d_purge_low_soc_delta_cycles.py
  /volume1/web/run_python.sh helpers/migrate_b2d_purge_low_soc_delta_cycles.py --apply

Default is dry-run (count only). Pass --apply to DELETE.
Delete after soak (operator confirm) - one-shot only.
"""
from __future__ import annotations

import argparse
import os
import sqlite3
import sys

_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if _ROOT not in sys.path:
    sys.path.insert(0, _ROOT)

import site_config  # noqa: E402

THRESHOLD_SOC_DELTA = 1.0


def _purge(conn: sqlite3.Connection, threshold: float, dry_run: bool) -> int:
    cur = conn.execute(
        """
        SELECT COUNT(*) FROM marstek_charge_cycles
        WHERE soc_delta IS NOT NULL AND soc_delta < ?
        """,
        (float(threshold),),
    )
    row = cur.fetchone()
    n = int(row[0]) if row else 0
    if dry_run or n <= 0:
        return n
    conn.execute(
        """
        DELETE FROM marstek_charge_cycles
        WHERE soc_delta IS NOT NULL AND soc_delta < ?
        """,
        (float(threshold),),
    )
    return n


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="B2d purge charge cycles with Delta SOC < 1%"
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Actually DELETE matching rows (default: dry-run count only)",
    )
    parser.add_argument(
        "--db",
        default="",
        help="Path to meter_history.db (default: site_config.resolve_db_path)",
    )
    args = parser.parse_args(argv)

    meter_db = (args.db or "").strip() or site_config.resolve_db_path()
    if not os.path.isfile(meter_db):
        print(f"meter DB not found: {meter_db}", flush=True)
        return 1

    threshold = float(THRESHOLD_SOC_DELTA)
    try:
        from marstek import charge_cycles as msk_cycles  # noqa: WPS433

        if hasattr(msk_cycles, "MIN_SOC_DELTA_PCT"):
            threshold = float(msk_cycles.MIN_SOC_DELTA_PCT)
    except Exception as exc:
        print(f"note: could not import marstek.charge_cycles ({exc}); using 1.0", flush=True)

    print(f"meter_db={meter_db}", flush=True)
    print(f"threshold soc_delta < {threshold}", flush=True)

    conn = sqlite3.connect(meter_db, timeout=60)
    try:
        conn.execute("PRAGMA busy_timeout = 10000")
        tables = {
            str(r[0])
            for r in conn.execute(
                "SELECT name FROM sqlite_master WHERE type='table'"
            )
        }
        if "marstek_charge_cycles" not in tables:
            print("abort: marstek_charge_cycles table missing", flush=True)
            return 2
        dry = not bool(args.apply)
        n = _purge(conn, threshold, dry)
        if dry:
            print(f"dry-run: would delete {n} row(s)", flush=True)
        else:
            conn.commit()
            print(f"deleted {n} row(s)", flush=True)
    finally:
        conn.close()
    return 0


if __name__ == "__main__":
    sys.exit(main())