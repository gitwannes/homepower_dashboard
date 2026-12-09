#!/usr/bin/env python3
# --- file: helpers/migrate_b2d_charge_cycles.py ---
"""B2d one-shot: backfill marstek_charge_cycles from marstek_raw samples.

Gates (same as live poller):
  - duration < 60 s -> skip
  - soc_delta < 1% (when known) -> skip  (B2d.17)

Usage (Synology, from /volume1/web):
  /volume1/web/run_python.sh helpers/migrate_b2d_charge_cycles.py
  /volume1/web/run_python.sh helpers/migrate_b2d_charge_cycles.py --replace

--replace deletes existing closed rows before insert. Open rows are left alone.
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
from marstek import charge_cycles as msk_cycles  # noqa: E402
from marstek.schema import (  # noqa: E402
    ensure_raw_schema,
    ensure_warehouse_battery_schema,
    resolve_raw_db_path,
)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="B2d backfill charge cycles from marstek_raw.db"
    )
    parser.add_argument(
        "--replace",
        action="store_true",
        help="Delete existing closed cycles before insert",
    )
    parser.add_argument(
        "--db",
        default="",
        help="Path to meter_history.db (default: site_config.resolve_db_path)",
    )
    args = parser.parse_args(argv)

    meter_db = (args.db or "").strip() or site_config.resolve_db_path()
    raw_path = resolve_raw_db_path(meter_db)
    if not os.path.isfile(meter_db):
        print(f"meter DB not found: {meter_db}", flush=True)
        return 1
    if not os.path.isfile(raw_path):
        print(f"raw DB not found: {raw_path}", flush=True)
        return 1

    if not hasattr(msk_cycles, "MIN_SOC_DELTA_PCT"):
        print(
            "abort: marstek/charge_cycles.py is outdated "
            "(missing MIN_SOC_DELTA_PCT). Sync charge_cycles.py first.",
            flush=True,
        )
        return 3

    print(f"meter_db={meter_db}", flush=True)
    print(f"raw_db={raw_path}", flush=True)
    print(
        f"gates: duration>={msk_cycles.MIN_DURATION_SEC}s, "
        f"soc_delta>={msk_cycles.MIN_SOC_DELTA_PCT}%",
        flush=True,
    )

    meter_conn = sqlite3.connect(meter_db, timeout=60)
    raw_conn = sqlite3.connect(raw_path, timeout=60)
    try:
        ensure_warehouse_battery_schema(meter_conn)
        ensure_raw_schema(raw_conn)
        try:
            stats = msk_cycles.backfill_from_raw(
                meter_conn,
                raw_conn,
                replace_existing=bool(args.replace),
            )
            meter_conn.commit()
        except RuntimeError as exc:
            print(f"abort: {exc}", flush=True)
            return 2

        if isinstance(stats, dict):
            print(
                "candidates={candidates} inserted={inserted} "
                "skipped_short={skipped_short} skipped_low_delta={skipped_low_delta}".format(
                    **stats
                ),
                flush=True,
            )
        else:
            print(f"inserted {int(stats)} closed charge cycle(s)", flush=True)
    finally:
        raw_conn.close()
        meter_conn.close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
