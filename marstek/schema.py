# --- file: marstek/schema.py ---
"""B1 schema helpers for marstek_raw.db and meter_history.db battery columns."""
from __future__ import annotations

import os
import sqlite3
from typing import Set


def resolve_raw_db_path(meter_db_path: str) -> str:
    """Place marstek_raw.db beside meter_history.db."""
    return os.path.join(os.path.dirname(os.path.abspath(meter_db_path)), "marstek_raw.db")


def _cols(conn: sqlite3.Connection, table: str) -> Set[str]:
    return {str(row[1]) for row in conn.execute(f"PRAGMA table_info({table})")}


def ensure_raw_schema(conn: sqlite3.Connection) -> None:
    """Create rolling high-frequency tables in marstek_raw.db."""
    conn.execute("PRAGMA journal_mode=WAL")
    conn.execute("PRAGMA synchronous=NORMAL")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS marstek_samples_1s (
            ts          INTEGER PRIMARY KEY,
            ac_power_w  INTEGER,
            dc_power_w  INTEGER,
            soc_pct     REAL,
            batt_v      REAL,
            inv_state   INTEGER,
            work_mode   INTEGER,
            fault_code  INTEGER,
            p1_grid_w   INTEGER,
            solar_w     INTEGER
        )
        """
    )
    # B6: solar_w on existing raw DBs (latest readings.solar_power ~5 s).
    sample_cols = _cols(conn, "marstek_samples_1s")
    if "solar_w" not in sample_cols:
        conn.execute("ALTER TABLE marstek_samples_1s ADD COLUMN solar_w INTEGER")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS marstek_diag_60s (
            ts            INTEGER PRIMARY KEY,
            temp_c        REAL,
            total_chg_kwh REAL,
            total_dis_kwh REAL,
            cell_min_v    REAL,
            cell_max_v    REAL,
            cycles        INTEGER
        )
        """
    )
    conn.commit()


def ensure_warehouse_battery_schema(conn: sqlite3.Connection) -> None:
    """Nullable battery columns + snap + intent on meter_history.db."""
    conn.execute("PRAGMA busy_timeout = 10000")

    readings_cols = _cols(conn, "readings")
    for col, decl in (
        ("battery_power_w", "REAL"),
        ("battery_soc_pct", "REAL"),
        ("battery_chg_kwh", "REAL"),
        ("battery_dis_kwh", "REAL"),
    ):
        if col not in readings_cols:
            conn.execute(f"ALTER TABLE readings ADD COLUMN {col} {decl}")

    # history_5min may not exist yet on a fresh DB before rollup init.
    tables = {
        str(r[0])
        for r in conn.execute(
            "SELECT name FROM sqlite_master WHERE type='table'"
        )
    }
    if "history_5min" in tables:
        h_cols = _cols(conn, "history_5min")
        for col in ("battery_power_w", "battery_soc_pct"):
            if col not in h_cols:
                conn.execute(f"ALTER TABLE history_5min ADD COLUMN {col} REAL")

    if "daily_history" in tables:
        d_cols = _cols(conn, "daily_history")
        for col in ("battery_charge_kwh", "battery_discharge_kwh"):
            if col not in d_cols:
                conn.execute(f"ALTER TABLE daily_history ADD COLUMN {col} REAL")

    if "monthly_history" in tables:
        m_cols = _cols(conn, "monthly_history")
        for col in ("battery_charge_kwh", "battery_discharge_kwh"):
            if col not in m_cols:
                conn.execute(f"ALTER TABLE monthly_history ADD COLUMN {col} REAL")

    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS marstek_minute_snap (
            ts               INTEGER PRIMARY KEY,
            battery_power_w  REAL,
            battery_soc_pct  REAL,
            battery_chg_kwh  REAL,
            battery_dis_kwh  REAL
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS marstek_intent (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            intent_type     TEXT NOT NULL,
            target_start_ts INTEGER,
            target_soc_pct  REAL,
            duration_min    INTEGER,
            status          TEXT NOT NULL,
            created_at      INTEGER NOT NULL,
            applied_at      INTEGER,
            charge_w        INTEGER
        )
        """
    )
    # B5: charge_w on existing DBs created before the column existed.
    intent_cols = _cols(conn, "marstek_intent")
    if "charge_w" not in intent_cols:
        conn.execute("ALTER TABLE marstek_intent ADD COLUMN charge_w INTEGER")

    # B2d: durable charge-cycle history (poller + one-shot migrator).
    from marstek.charge_cycles import ensure_charge_cycles_schema

    ensure_charge_cycles_schema(conn)
    conn.commit()
