# --- file: marstek/probe_store.py ---
"""B2a dual-capture store: marstek_probe.db + per-run CSV/JSON export."""
from __future__ import annotations

import csv
import json
import os
import sqlite3
import time
from datetime import datetime
from typing import Any, Dict, List, Optional, Tuple


def resolve_probe_db_path(meter_db_path: str) -> str:
    """Place marstek_probe.db beside meter_history.db (app root)."""
    return os.path.join(os.path.dirname(os.path.abspath(meter_db_path)), "marstek_probe.db")


def resolve_probe_out_root(script_dir: str) -> str:
    """Per-run export folders under marstek/probe_out/."""
    return os.path.join(os.path.abspath(script_dir), "probe_out")


def ensure_probe_schema(conn: sqlite3.Connection) -> None:
    """Create probe analysis tables (no auto-prune)."""
    conn.execute("PRAGMA journal_mode=WAL")
    conn.execute("PRAGMA synchronous=NORMAL")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS probe_run (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            started_ts        INTEGER NOT NULL,
            ended_ts          INTEGER,
            host              TEXT NOT NULL,
            unit_id           INTEGER NOT NULL,
            cli_argv          TEXT NOT NULL,
            interval_s        REAL NOT NULL,
            overall_status    TEXT,
            kill_test_result  TEXT,
            notes             TEXT,
            export_dir        TEXT
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS probe_event (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id     INTEGER NOT NULL,
            ts         REAL NOT NULL,
            step       TEXT NOT NULL,
            kind       TEXT NOT NULL,
            detail     TEXT,
            addr       INTEGER,
            value      INTEGER,
            FOREIGN KEY (run_id) REFERENCES probe_run(id)
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS probe_sample (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id          INTEGER NOT NULL,
            ts_ms           INTEGER NOT NULL,
            step            TEXT NOT NULL,
            commanded_w     REAL,
            soc_pct         REAL,
            battery_w_l6    REAL,
            ac_raw_w        REAL,
            work_mode       INTEGER,
            rs485_control   INTEGER,
            force_mode      INTEGER,
            force_charge_w  INTEGER,
            force_discharge_w INTEGER,
            force_target_soc INTEGER,
            p1_grid_w       REAL,
            fault_code      INTEGER,
            regs_json       TEXT NOT NULL,
            FOREIGN KEY (run_id) REFERENCES probe_run(id)
        )
        """
    )
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_probe_sample_run_ts ON probe_sample(run_id, ts_ms)"
    )
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_probe_event_run_ts ON probe_event(run_id, ts)"
    )
    conn.commit()


_SAMPLE_CSV_FIELDS: List[str] = [
    "run_id",
    "ts_ms",
    "step",
    "commanded_w",
    "soc_pct",
    "battery_w_l6",
    "ac_raw_w",
    "work_mode",
    "rs485_control",
    "force_mode",
    "force_charge_w",
    "force_discharge_w",
    "force_target_soc",
    "p1_grid_w",
    "fault_code",
    "regs_json",
]

_EVENT_CSV_FIELDS: List[str] = [
    "run_id",
    "ts",
    "step",
    "kind",
    "detail",
    "addr",
    "value",
]

_REG_LONG_FIELDS: List[str] = ["run_id", "ts_ms", "addr", "raw"]


class ProbeCapture:
    """Dual-write one probe run to SQLite + export folder."""

    def __init__(self, meter_db_path: str, script_dir: str) -> None:
        self.db_path = resolve_probe_db_path(meter_db_path)
        self.out_root = resolve_probe_out_root(script_dir)
        self.run_id: Optional[int] = None
        self.export_dir: Optional[str] = None
        self._conn: Optional[sqlite3.Connection] = None
        self._sample_fh: Any = None
        self._sample_writer: Optional[csv.DictWriter] = None
        self._event_fh: Any = None
        self._event_writer: Optional[csv.DictWriter] = None
        self._reg_fh: Any = None
        self._reg_writer: Optional[csv.DictWriter] = None
        self._meta: Dict[str, Any] = {}

    def start_run(
        self,
        host: str,
        unit_id: int,
        cli_argv: List[str],
        interval_s: float,
        notes: str = "",
    ) -> Tuple[int, str]:
        """Create run row + export folder. Returns (run_id, export_dir)."""
        os.makedirs(self.out_root, exist_ok=True)
        stamp = datetime.now().strftime("%Y%m%d-%H%M%S")
        self._conn = sqlite3.connect(self.db_path, timeout=30)
        ensure_probe_schema(self._conn)
        started = int(time.time())
        cur = self._conn.execute(
            """
            INSERT INTO probe_run (
                started_ts, host, unit_id, cli_argv, interval_s, notes, overall_status
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
            """,
            (
                started,
                host,
                int(unit_id),
                json.dumps(list(cli_argv)),
                float(interval_s),
                notes or "",
                "running",
            ),
        )
        self._conn.commit()
        self.run_id = int(cur.lastrowid)
        folder = f"run-{stamp}-{self.run_id}"
        self.export_dir = os.path.join(self.out_root, folder)
        os.makedirs(self.export_dir, exist_ok=True)
        self._conn.execute(
            "UPDATE probe_run SET export_dir = ? WHERE id = ?",
            (self.export_dir, self.run_id),
        )
        self._conn.commit()

        self._meta = {
            "run_id": self.run_id,
            "started_ts": started,
            "host": host,
            "unit_id": unit_id,
            "cli_argv": list(cli_argv),
            "interval_s": interval_s,
            "notes": notes or "",
            "db_path": self.db_path,
            "export_dir": self.export_dir,
        }
        self._write_run_json()

        sample_path = os.path.join(self.export_dir, "samples.csv")
        event_path = os.path.join(self.export_dir, "events.csv")
        reg_path = os.path.join(self.export_dir, "registers_long.csv")
        self._sample_fh = open(sample_path, "w", newline="", encoding="utf-8")
        self._event_fh = open(event_path, "w", newline="", encoding="utf-8")
        self._reg_fh = open(reg_path, "w", newline="", encoding="utf-8")
        self._sample_writer = csv.DictWriter(self._sample_fh, fieldnames=_SAMPLE_CSV_FIELDS)
        self._event_writer = csv.DictWriter(self._event_fh, fieldnames=_EVENT_CSV_FIELDS)
        self._reg_writer = csv.DictWriter(self._reg_fh, fieldnames=_REG_LONG_FIELDS)
        self._sample_writer.writeheader()
        self._event_writer.writeheader()
        self._reg_writer.writeheader()
        return self.run_id, self.export_dir

    def add_event(
        self,
        step: str,
        kind: str,
        detail: str = "",
        addr: Optional[int] = None,
        value: Optional[int] = None,
    ) -> None:
        if self._conn is None or self.run_id is None or self._event_writer is None:
            raise RuntimeError("ProbeCapture not started.")
        ts = time.time()
        self._conn.execute(
            """
            INSERT INTO probe_event (run_id, ts, step, kind, detail, addr, value)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            """,
            (self.run_id, ts, step, kind, detail, addr, value),
        )
        self._conn.commit()
        self._event_writer.writerow(
            {
                "run_id": self.run_id,
                "ts": f"{ts:.3f}",
                "step": step,
                "kind": kind,
                "detail": detail,
                "addr": "" if addr is None else addr,
                "value": "" if value is None else value,
            }
        )
        self._event_fh.flush()

    def add_sample(
        self,
        step: str,
        commanded_w: Optional[float],
        decoded: Dict[str, Any],
        regs: Dict[int, int],
    ) -> None:
        if self._conn is None or self.run_id is None or self._sample_writer is None:
            raise RuntimeError("ProbeCapture not started.")
        if self._reg_writer is None:
            raise RuntimeError("ProbeCapture register writer missing.")
        ts_ms = int(time.time() * 1000)
        regs_json = json.dumps({str(k): int(v) for k, v in sorted(regs.items())}, separators=(",", ":"))
        row = {
            "run_id": self.run_id,
            "ts_ms": ts_ms,
            "step": step,
            "commanded_w": commanded_w,
            "soc_pct": decoded.get("soc_pct"),
            "battery_w_l6": decoded.get("battery_w_l6"),
            "ac_raw_w": decoded.get("ac_raw_w"),
            "work_mode": decoded.get("work_mode"),
            "rs485_control": decoded.get("rs485_control"),
            "force_mode": decoded.get("force_mode"),
            "force_charge_w": decoded.get("force_charge_w"),
            "force_discharge_w": decoded.get("force_discharge_w"),
            "force_target_soc": decoded.get("force_target_soc"),
            "p1_grid_w": decoded.get("p1_grid_w"),
            "fault_code": decoded.get("fault_code"),
            "regs_json": regs_json,
        }
        self._conn.execute(
            """
            INSERT INTO probe_sample (
                run_id, ts_ms, step, commanded_w, soc_pct, battery_w_l6, ac_raw_w,
                work_mode, rs485_control, force_mode, force_charge_w, force_discharge_w,
                force_target_soc, p1_grid_w, fault_code, regs_json
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            (
                row["run_id"],
                row["ts_ms"],
                row["step"],
                row["commanded_w"],
                row["soc_pct"],
                row["battery_w_l6"],
                row["ac_raw_w"],
                row["work_mode"],
                row["rs485_control"],
                row["force_mode"],
                row["force_charge_w"],
                row["force_discharge_w"],
                row["force_target_soc"],
                row["p1_grid_w"],
                row["fault_code"],
                row["regs_json"],
            ),
        )
        self._conn.commit()
        csv_row = {k: ("" if row[k] is None else row[k]) for k in _SAMPLE_CSV_FIELDS}
        self._sample_writer.writerow(csv_row)
        self._sample_fh.flush()
        for addr, raw in sorted(regs.items()):
            self._reg_writer.writerow(
                {"run_id": self.run_id, "ts_ms": ts_ms, "addr": addr, "raw": raw}
            )
        self._reg_fh.flush()

    def finish_run(
        self,
        overall_status: str,
        kill_test_result: str = "",
        notes_append: str = "",
    ) -> None:
        if self._conn is None or self.run_id is None:
            return
        ended = int(time.time())
        notes = str(self._meta.get("notes") or "")
        if notes_append:
            notes = (notes + " | " + notes_append).strip(" |")
        self._conn.execute(
            """
            UPDATE probe_run
            SET ended_ts = ?, overall_status = ?, kill_test_result = ?, notes = ?
            WHERE id = ?
            """,
            (ended, overall_status, kill_test_result or "", notes, self.run_id),
        )
        self._conn.commit()
        self._meta["ended_ts"] = ended
        self._meta["overall_status"] = overall_status
        self._meta["kill_test_result"] = kill_test_result or ""
        self._meta["notes"] = notes
        self._write_run_json()
        self.close()

    def close(self) -> None:
        for fh in (self._sample_fh, self._event_fh, self._reg_fh):
            if fh is not None:
                try:
                    fh.close()
                except OSError:
                    pass
        self._sample_fh = None
        self._event_fh = None
        self._reg_fh = None
        if self._conn is not None:
            try:
                self._conn.close()
            except sqlite3.Error:
                pass
            self._conn = None

    def _write_run_json(self) -> None:
        if not self.export_dir:
            return
        path = os.path.join(self.export_dir, "run.json")
        with open(path, "w", encoding="utf-8") as fh:
            json.dump(self._meta, fh, indent=2, sort_keys=True)
            fh.write("\n")
