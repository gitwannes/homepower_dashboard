# --- file: marstek/charge_cycles.py ---
"""B2d charge-cycle detection, warehouse rows, and raw backfill.

Cycle = power_state Charge entered from Hold/Discharge; ends on Hold/Discharge.
Segments shorter than MIN_DURATION_SEC are discarded. Peak 15-min = max mean
grid-import W over clock-aligned quarters overlapping the cycle.
B2d.17: closed cycles with soc_delta < MIN_SOC_DELTA_PCT are discarded
(same spirit as the duration gate; applied at close / backfill).
"""
from __future__ import annotations

import sqlite3
from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional, Sequence, Tuple

from marstek import registers

MIN_DURATION_SEC = 60
# B2d.17: keep only cycles with Delta SOC >= this (%). NULL delta is not discarded.
MIN_SOC_DELTA_PCT = 1.0
RETENTION_SEC = 365 * 24 * 3600
QUARTER_SEC = 900
# How often to persist running aggregates on an open row (poller).
OPEN_FLUSH_SEC = 5.0


def discard_for_soc_delta(soc_delta: Optional[float]) -> bool:
    """True when soc_delta is known and below the keep threshold."""
    if soc_delta is None:
        return False
    try:
        return float(soc_delta) < float(MIN_SOC_DELTA_PCT)
    except (TypeError, ValueError):
        return False


def grid_import_w(p1_grid_w: Optional[int]) -> Optional[int]:
    """Positive P1 watts = grid import; export/null ignored for max-net-draw."""
    if p1_grid_w is None:
        return None
    try:
        w = int(p1_grid_w)
    except (TypeError, ValueError):
        return None
    return w if w > 0 else 0


def quarter_start(ts: int) -> int:
    return int(ts) - (int(ts) % QUARTER_SEC)


def energy_from_soc(
    soc_pct: Optional[float], capacity_kwh: Optional[float]
) -> Tuple[Optional[float], Optional[float]]:
    """Return (remaining_kwh, usable_kwh) from SOC + pack capacity."""
    cap, _ = registers.normalize_capacity_kwh(capacity_kwh)
    energy = registers.pack_energy_from_soc(soc_pct, cap)
    rem = energy.get("remaining_kwh")
    use = energy.get("usable_kwh")
    return (
        None if rem is None else float(rem),
        None if use is None else float(use),
    )


def peak_15min_from_quarters(quarter_sums: Dict[int, List[float]]) -> Optional[float]:
    """Max mean grid-import W across quarter buckets that have samples."""
    best: Optional[float] = None
    for _q, vals in quarter_sums.items():
        if not vals:
            continue
        mean = sum(vals) / float(len(vals))
        if best is None or mean > best:
            best = mean
    if best is None:
        return None
    return round(best, 1)


@dataclass
class CycleAccum:
    """In-memory aggregates for one open (or reconstructed) charge segment."""

    start_ts: int
    soc_start: Optional[float]
    remaining_start: Optional[float]
    usable_start: Optional[float]
    reason: str = "Native"
    intent_id: Optional[int] = None
    goal_soc_pct: Optional[float] = None
    setpoint_w: Optional[int] = None
    row_id: Optional[int] = None
    charge_sum: float = 0.0
    charge_n: int = 0
    max_charge_w: Optional[int] = None
    max_net_draw_w: Optional[int] = None
    quarter_imports: Dict[int, List[float]] = field(default_factory=dict)
    last_ts: int = 0
    last_soc: Optional[float] = None
    last_remaining: Optional[float] = None
    last_usable: Optional[float] = None
    last_flush_ts: float = 0.0

    def observe(
        self,
        ts: int,
        ac_power_w: Optional[int],
        p1_grid_w: Optional[int],
        soc_pct: Optional[float],
        remaining_kwh: Optional[float],
        usable_kwh: Optional[float],
    ) -> None:
        self.last_ts = int(ts)
        if soc_pct is not None:
            try:
                self.last_soc = float(soc_pct)
            except (TypeError, ValueError):
                pass
        if remaining_kwh is not None:
            self.last_remaining = float(remaining_kwh)
        if usable_kwh is not None:
            self.last_usable = float(usable_kwh)

        if ac_power_w is not None:
            try:
                aw = int(ac_power_w)
            except (TypeError, ValueError):
                aw = None
            if aw is not None:
                self.charge_sum += float(aw)
                self.charge_n += 1
                if self.max_charge_w is None or aw > self.max_charge_w:
                    self.max_charge_w = aw

        imp = grid_import_w(p1_grid_w)
        if imp is not None:
            if self.max_net_draw_w is None or imp > self.max_net_draw_w:
                self.max_net_draw_w = imp
            q = quarter_start(ts)
            self.quarter_imports.setdefault(q, []).append(float(imp))

    def duration_sec(self, end_ts: Optional[int] = None) -> int:
        end = int(end_ts if end_ts is not None else self.last_ts)
        return max(0, end - int(self.start_ts))

    def avg_charge_w(self) -> Optional[float]:
        if self.charge_n <= 0:
            return None
        return round(self.charge_sum / float(self.charge_n), 1)

    def peak_15min_w(self) -> Optional[float]:
        return peak_15min_from_quarters(self.quarter_imports)

    def close_fields(
        self, end_ts: int, end_cause: str
    ) -> Dict[str, Any]:
        soc_end = self.last_soc
        rem_end = self.last_remaining
        use_end = self.last_usable
        soc_delta = None
        if self.soc_start is not None and soc_end is not None:
            soc_delta = round(float(soc_end) - float(self.soc_start), 2)
        rem_delta = None
        if self.remaining_start is not None and rem_end is not None:
            rem_delta = round(float(rem_end) - float(self.remaining_start), 3)
        use_delta = None
        if self.usable_start is not None and use_end is not None:
            use_delta = round(float(use_end) - float(self.usable_start), 3)
        return {
            "end_ts": int(end_ts),
            "elapsed_sec": self.duration_sec(end_ts),
            "end_cause": end_cause,
            "soc_end": soc_end,
            "soc_delta": soc_delta,
            "remaining_kwh_end": rem_end,
            "remaining_kwh_delta": rem_delta,
            "usable_kwh_end": use_end,
            "usable_kwh_delta": use_delta,
            "max_net_draw_w": self.max_net_draw_w,
            "avg_charge_w": self.avg_charge_w(),
            "max_charge_w": self.max_charge_w,
            "peak_15min_w": self.peak_15min_w(),
            "reason": self.reason,
            "intent_id": self.intent_id,
            "goal_soc_pct": self.goal_soc_pct,
            "setpoint_w": self.setpoint_w,
        }


def ensure_charge_cycles_schema(conn: sqlite3.Connection) -> None:
    """Create marstek_charge_cycles on meter_history.db."""
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS marstek_charge_cycles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            start_ts INTEGER NOT NULL,
            end_ts INTEGER,
            elapsed_sec INTEGER,
            reason TEXT,
            end_cause TEXT,
            soc_start REAL,
            soc_end REAL,
            soc_delta REAL,
            remaining_kwh_start REAL,
            remaining_kwh_end REAL,
            remaining_kwh_delta REAL,
            usable_kwh_start REAL,
            usable_kwh_end REAL,
            usable_kwh_delta REAL,
            max_net_draw_w INTEGER,
            avg_charge_w REAL,
            max_charge_w INTEGER,
            peak_15min_w REAL,
            goal_soc_pct REAL,
            setpoint_w INTEGER,
            intent_id INTEGER,
            status TEXT NOT NULL
        )
        """
    )
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_msk_cycles_start "
        "ON marstek_charge_cycles(start_ts DESC)"
    )
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_msk_cycles_status "
        "ON marstek_charge_cycles(status, end_ts)"
    )


def prune_old_cycles(conn: sqlite3.Connection, now_ts: Optional[int] = None) -> int:
    """Delete closed cycles older than 1 year. Returns rows deleted."""
    import time as _time

    now = int(now_ts if now_ts is not None else _time.time())
    cutoff = now - RETENTION_SEC
    cur = conn.execute(
        """
        DELETE FROM marstek_charge_cycles
        WHERE status = 'closed'
          AND end_ts IS NOT NULL
          AND end_ts < ?
        """,
        (cutoff,),
    )
    return int(cur.rowcount or 0)


def fetch_open_cycle(conn: sqlite3.Connection) -> Optional[Dict[str, Any]]:
    row = conn.execute(
        """
        SELECT id, start_ts, reason, intent_id, goal_soc_pct, setpoint_w,
               soc_start, remaining_kwh_start, usable_kwh_start,
               max_net_draw_w, avg_charge_w, max_charge_w, peak_15min_w,
               soc_end, remaining_kwh_end, usable_kwh_end
        FROM marstek_charge_cycles
        WHERE status = 'open'
        ORDER BY id DESC
        LIMIT 1
        """
    ).fetchone()
    if row is None:
        return None
    keys = (
        "id",
        "start_ts",
        "reason",
        "intent_id",
        "goal_soc_pct",
        "setpoint_w",
        "soc_start",
        "remaining_kwh_start",
        "usable_kwh_start",
        "max_net_draw_w",
        "avg_charge_w",
        "max_charge_w",
        "peak_15min_w",
        "soc_end",
        "remaining_kwh_end",
        "usable_kwh_end",
    )
    return dict(zip(keys, row))


def insert_open_cycle(conn: sqlite3.Connection, acc: CycleAccum) -> int:
    cur = conn.execute(
        """
        INSERT INTO marstek_charge_cycles (
            start_ts, end_ts, elapsed_sec, reason, end_cause,
            soc_start, soc_end, soc_delta,
            remaining_kwh_start, remaining_kwh_end, remaining_kwh_delta,
            usable_kwh_start, usable_kwh_end, usable_kwh_delta,
            max_net_draw_w, avg_charge_w, max_charge_w, peak_15min_w,
            goal_soc_pct, setpoint_w, intent_id, status
        ) VALUES (
            ?, NULL, NULL, ?, NULL,
            ?, NULL, NULL,
            ?, NULL, NULL,
            ?, NULL, NULL,
            ?, ?, ?, ?,
            ?, ?, ?, 'open'
        )
        """,
        (
            int(acc.start_ts),
            acc.reason,
            acc.soc_start,
            acc.remaining_start,
            acc.usable_start,
            acc.max_net_draw_w,
            acc.avg_charge_w(),
            acc.max_charge_w,
            acc.peak_15min_w(),
            acc.goal_soc_pct,
            acc.setpoint_w,
            acc.intent_id,
        ),
    )
    return int(cur.lastrowid)


def update_open_cycle(conn: sqlite3.Connection, acc: CycleAccum) -> None:
    if acc.row_id is None:
        return
    conn.execute(
        """
        UPDATE marstek_charge_cycles SET
            reason = ?,
            intent_id = ?,
            goal_soc_pct = ?,
            setpoint_w = ?,
            elapsed_sec = ?,
            soc_end = ?,
            remaining_kwh_end = ?,
            usable_kwh_end = ?,
            max_net_draw_w = ?,
            avg_charge_w = ?,
            max_charge_w = ?,
            peak_15min_w = ?
        WHERE id = ? AND status = 'open'
        """,
        (
            acc.reason,
            acc.intent_id,
            acc.goal_soc_pct,
            acc.setpoint_w,
            acc.duration_sec(),
            acc.last_soc,
            acc.last_remaining,
            acc.last_usable,
            acc.max_net_draw_w,
            acc.avg_charge_w(),
            acc.max_charge_w,
            acc.peak_15min_w(),
            int(acc.row_id),
        ),
    )


def finalize_cycle(
    conn: sqlite3.Connection, acc: CycleAccum, end_ts: int, end_cause: str
) -> None:
    """Close and keep, or delete if under duration / Delta-SOC gates."""
    if acc.row_id is None:
        return
    elapsed = acc.duration_sec(end_ts)
    if elapsed < MIN_DURATION_SEC:
        conn.execute(
            "DELETE FROM marstek_charge_cycles WHERE id = ?", (int(acc.row_id),)
        )
        return
    fields = acc.close_fields(end_ts, end_cause)
    if discard_for_soc_delta(fields.get("soc_delta")):
        conn.execute(
            "DELETE FROM marstek_charge_cycles WHERE id = ?", (int(acc.row_id),)
        )
        return
    conn.execute(
        """
        UPDATE marstek_charge_cycles SET
            end_ts = ?,
            elapsed_sec = ?,
            reason = ?,
            end_cause = ?,
            soc_end = ?,
            soc_delta = ?,
            remaining_kwh_end = ?,
            remaining_kwh_delta = ?,
            usable_kwh_end = ?,
            usable_kwh_delta = ?,
            max_net_draw_w = ?,
            avg_charge_w = ?,
            max_charge_w = ?,
            peak_15min_w = ?,
            goal_soc_pct = ?,
            setpoint_w = ?,
            intent_id = ?,
            status = 'closed'
        WHERE id = ?
        """,
        (
            fields["end_ts"],
            fields["elapsed_sec"],
            fields["reason"],
            fields["end_cause"],
            fields["soc_end"],
            fields["soc_delta"],
            fields["remaining_kwh_end"],
            fields["remaining_kwh_delta"],
            fields["usable_kwh_end"],
            fields["usable_kwh_delta"],
            fields["max_net_draw_w"],
            fields["avg_charge_w"],
            fields["max_charge_w"],
            fields["peak_15min_w"],
            fields["goal_soc_pct"],
            fields["setpoint_w"],
            fields["intent_id"],
            int(acc.row_id),
        ),
    )


def abandon_open_cycles(
    conn: sqlite3.Connection, end_ts: int, end_cause: str = "poller_restart"
) -> None:
    """Close or delete any leftover open rows (poller start)."""
    rows = conn.execute(
        "SELECT id, start_ts FROM marstek_charge_cycles WHERE status = 'open'"
    ).fetchall()
    for row_id, start_ts in rows:
        elapsed = max(0, int(end_ts) - int(start_ts))
        if elapsed < MIN_DURATION_SEC:
            conn.execute(
                "DELETE FROM marstek_charge_cycles WHERE id = ?", (int(row_id),)
            )
        else:
            conn.execute(
                """
                UPDATE marstek_charge_cycles
                SET end_ts = ?, elapsed_sec = ?, end_cause = ?, status = 'closed'
                WHERE id = ?
                """,
                (int(end_ts), elapsed, end_cause, int(row_id)),
            )


def force_context_for_window(
    conn: sqlite3.Connection, start_ts: int, end_ts: int
) -> Tuple[str, Optional[int], Optional[float], Optional[int]]:
    """Backfill: Force if any force_charge intent applied inside the window."""
    row = conn.execute(
        """
        SELECT id, target_soc_pct, charge_w
        FROM marstek_intent
        WHERE intent_type = 'force_charge'
          AND applied_at IS NOT NULL
          AND applied_at >= ?
          AND applied_at <= ?
        ORDER BY id DESC
        LIMIT 1
        """,
        (int(start_ts), int(end_ts)),
    ).fetchone()
    if row is None:
        # Intent still open overlapping start.
        row2 = conn.execute(
            """
            SELECT id, target_soc_pct, charge_w
            FROM marstek_intent
            WHERE intent_type = 'force_charge'
              AND status IN ('pending', 'active', 'cancel_requested')
              AND created_at <= ?
            ORDER BY id DESC
            LIMIT 1
            """,
            (int(end_ts),),
        ).fetchone()
        if row2 is None:
            return ("Native", None, None, None)
        return (
            "Force",
            int(row2[0]),
            None if row2[1] is None else float(row2[1]),
            None if row2[2] is None else int(row2[2]),
        )
    return (
        "Force",
        int(row[0]),
        None if row[1] is None else float(row[1]),
        None if row[2] is None else int(row[2]),
    )


def _force_fields(
    force_intent: Optional[Dict[str, Any]],
) -> Tuple[str, Optional[int], Optional[float], Optional[int]]:
    if force_intent is not None and str(force_intent.get("status") or "") in (
        "pending",
        "active",
        "cancel_requested",
    ):
        goal = force_intent.get("target_soc_pct")
        setpoint = force_intent.get("charge_w")
        return (
            "Force",
            int(force_intent["id"]),
            None if goal is None else float(goal),
            None if setpoint is None else int(setpoint),
        )
    return ("Native", None, None, None)


def _pack_energy(
    soc_pct: Optional[float],
    remaining_kwh: Optional[float],
    usable_kwh: Optional[float],
) -> Tuple[Optional[float], Optional[float]]:
    rem, use = remaining_kwh, usable_kwh
    if rem is None or use is None:
        rem2, use2 = energy_from_soc(soc_pct, None)
        if rem is None:
            rem = rem2
        if use is None:
            use = use2
    return rem, use


class CycleTracker:
    """Poller-facing state machine for open/close charge cycles."""

    def __init__(self) -> None:
        self.open: Optional[CycleAccum] = None
        self.prev_state: Optional[str] = None

    def _start_open(
        self,
        meter_conn: sqlite3.Connection,
        ts: int,
        ac_power_w: Optional[int],
        p1_grid_w: Optional[int],
        soc_pct: Optional[float],
        remaining_kwh: Optional[float],
        usable_kwh: Optional[float],
        force_intent: Optional[Dict[str, Any]],
        mono: float,
    ) -> None:
        reason, intent_id, goal, setpoint = _force_fields(force_intent)
        rem, use = _pack_energy(soc_pct, remaining_kwh, usable_kwh)
        acc = CycleAccum(
            start_ts=int(ts),
            soc_start=None if soc_pct is None else float(soc_pct),
            remaining_start=rem,
            usable_start=use,
            reason=reason,
            intent_id=intent_id,
            goal_soc_pct=goal,
            setpoint_w=setpoint,
            last_ts=int(ts),
            last_soc=None if soc_pct is None else float(soc_pct),
            last_remaining=rem,
            last_usable=use,
            last_flush_ts=mono,
        )
        acc.observe(ts, ac_power_w, p1_grid_w, soc_pct, rem, use)
        acc.row_id = insert_open_cycle(meter_conn, acc)
        self.open = acc

    def on_sample(
        self,
        meter_conn: sqlite3.Connection,
        ts: int,
        power_state: str,
        ac_power_w: Optional[int],
        p1_grid_w: Optional[int],
        soc_pct: Optional[float],
        remaining_kwh: Optional[float],
        usable_kwh: Optional[float],
        force_intent: Optional[Dict[str, Any]] = None,
        now_monotonic: Optional[float] = None,
    ) -> None:
        import time as _time

        state = (
            power_state
            if power_state in ("Charge", "Discharge", "Hold")
            else "Unknown"
        )
        prev = self.prev_state
        mono = float(now_monotonic if now_monotonic is not None else _time.time())

        if state == "Charge":
            if self.open is None and prev in ("Hold", "Discharge", None):
                # Hold/Discharge -> Charge, or first sample already Charging after restart.
                self._start_open(
                    meter_conn,
                    ts,
                    ac_power_w,
                    p1_grid_w,
                    soc_pct,
                    remaining_kwh,
                    usable_kwh,
                    force_intent,
                    mono,
                )
            elif self.open is not None:
                self._tick_open(
                    meter_conn,
                    ts,
                    ac_power_w,
                    p1_grid_w,
                    soc_pct,
                    remaining_kwh,
                    usable_kwh,
                    force_intent,
                    mono,
                )
        elif state in ("Hold", "Discharge") and self.open is not None:
            end_cause = state
            hint = None
            if force_intent is not None:
                hint = force_intent.get("cycle_end_hint")
            if hint in ("goal", "cancel", "fault", "mode_change"):
                end_cause = str(hint)
            finalize_cycle(meter_conn, self.open, int(ts), end_cause)
            self.open = None

        if state in ("Charge", "Discharge", "Hold"):
            self.prev_state = state

    def _tick_open(
        self,
        meter_conn: sqlite3.Connection,
        ts: int,
        ac_power_w: Optional[int],
        p1_grid_w: Optional[int],
        soc_pct: Optional[float],
        remaining_kwh: Optional[float],
        usable_kwh: Optional[float],
        force_intent: Optional[Dict[str, Any]],
        mono: float,
    ) -> None:
        acc = self.open
        if acc is None:
            return
        rem, use = _pack_energy(soc_pct, remaining_kwh, usable_kwh)
        reason, intent_id, goal, setpoint = _force_fields(force_intent)
        if reason == "Force":
            acc.reason = reason
            acc.intent_id = intent_id
            if goal is not None:
                acc.goal_soc_pct = goal
            if setpoint is not None:
                acc.setpoint_w = setpoint
        acc.observe(ts, ac_power_w, p1_grid_w, soc_pct, rem, use)
        if (mono - acc.last_flush_ts) >= OPEN_FLUSH_SEC:
            update_open_cycle(meter_conn, acc)
            acc.last_flush_ts = mono


def reconstruct_cycles_from_samples(
    samples: Sequence[Tuple[Any, ...]],
    capacity_kwh: Optional[float] = None,
) -> List[CycleAccum]:
    """
    Build closed CycleAccum list from raw rows:
    (ts, ac_power_w, soc_pct, p1_grid_w).
    """
    closed: List[CycleAccum] = []
    open_acc: Optional[CycleAccum] = None
    prev: Optional[str] = None
    cap, _ = registers.normalize_capacity_kwh(capacity_kwh)

    for row in samples:
        ts = int(row[0])
        ac = row[1]
        soc = row[2]
        p1 = row[3]
        ac_i: Optional[int]
        try:
            ac_i = None if ac is None else int(ac)
        except (TypeError, ValueError):
            ac_i = None
        soc_f: Optional[float]
        try:
            soc_f = None if soc is None else float(soc)
        except (TypeError, ValueError):
            soc_f = None
        p1_i: Optional[int]
        try:
            p1_i = None if p1 is None else int(p1)
        except (TypeError, ValueError):
            p1_i = None

        state = registers.power_state_l6(
            None if ac_i is None else float(ac_i), registers.HOLD_DEADBAND_W
        )
        rem, use = energy_from_soc(soc_f, cap)

        # Hold/Discharge -> Charge, or first sample already Charging (raw window edge).
        if (
            state == "Charge"
            and open_acc is None
            and prev in ("Hold", "Discharge", None)
        ):
            open_acc = CycleAccum(
                start_ts=ts,
                soc_start=soc_f,
                remaining_start=rem,
                usable_start=use,
                last_ts=ts,
                last_soc=soc_f,
                last_remaining=rem,
                last_usable=use,
            )
            open_acc.observe(ts, ac_i, p1_i, soc_f, rem, use)
        elif state == "Charge" and open_acc is not None:
            open_acc.observe(ts, ac_i, p1_i, soc_f, rem, use)
        elif state in ("Hold", "Discharge") and open_acc is not None:
            open_acc.observe(ts, ac_i, p1_i, soc_f, rem, use)
            if open_acc.duration_sec(ts) >= MIN_DURATION_SEC:
                preview = open_acc.close_fields(ts, state)
                if not discard_for_soc_delta(preview.get("soc_delta")):
                    open_acc._end_cause = state  # type: ignore[attr-defined]
                    open_acc._end_ts = ts  # type: ignore[attr-defined]
                    closed.append(open_acc)
            open_acc = None

        if state in ("Charge", "Discharge", "Hold"):
            prev = state

    return closed


def insert_closed_cycle(
    conn: sqlite3.Connection, acc: CycleAccum, end_ts: int, end_cause: str
) -> str:
    """
    Insert a finished cycle (migrator).
    Returns: 'ok' | 'short' | 'low_delta' (skipped under duration / Delta-SOC gates).
    """
    if acc.duration_sec(end_ts) < MIN_DURATION_SEC:
        return "short"
    fields = acc.close_fields(end_ts, end_cause)
    if discard_for_soc_delta(fields.get("soc_delta")):
        return "low_delta"
    conn.execute(
        """
        INSERT INTO marstek_charge_cycles (
            start_ts, end_ts, elapsed_sec, reason, end_cause,
            soc_start, soc_end, soc_delta,
            remaining_kwh_start, remaining_kwh_end, remaining_kwh_delta,
            usable_kwh_start, usable_kwh_end, usable_kwh_delta,
            max_net_draw_w, avg_charge_w, max_charge_w, peak_15min_w,
            goal_soc_pct, setpoint_w, intent_id, status
        ) VALUES (
            ?, ?, ?, ?, ?,
            ?, ?, ?,
            ?, ?, ?,
            ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, 'closed'
        )
        """,
        (
            int(acc.start_ts),
            fields["end_ts"],
            fields["elapsed_sec"],
            fields["reason"],
            fields["end_cause"],
            acc.soc_start,
            fields["soc_end"],
            fields["soc_delta"],
            acc.remaining_start,
            fields["remaining_kwh_end"],
            fields["remaining_kwh_delta"],
            acc.usable_start,
            fields["usable_kwh_end"],
            fields["usable_kwh_delta"],
            fields["max_net_draw_w"],
            fields["avg_charge_w"],
            fields["max_charge_w"],
            fields["peak_15min_w"],
            fields["goal_soc_pct"],
            fields["setpoint_w"],
            fields["intent_id"],
        ),
    )
    return "ok"


def purge_low_soc_delta_cycles(
    conn: sqlite3.Connection, *, dry_run: bool = True
) -> int:
    """
    B2d.16: delete rows with known soc_delta < MIN_SOC_DELTA_PCT.
    Returns matching row count (deleted, or would-delete when dry_run).
    """
    ensure_charge_cycles_schema(conn)
    cur = conn.execute(
        """
        SELECT COUNT(*) FROM marstek_charge_cycles
        WHERE soc_delta IS NOT NULL AND soc_delta < ?
        """,
        (float(MIN_SOC_DELTA_PCT),),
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
        (float(MIN_SOC_DELTA_PCT),),
    )
    return n


def backfill_from_raw(
    meter_conn: sqlite3.Connection,
    raw_conn: sqlite3.Connection,
    *,
    replace_existing: bool = False,
) -> Dict[str, int]:
    """
    One-shot: scan marstek_samples_1s and insert closed cycles.
    Skips duration < MIN_DURATION_SEC and soc_delta < MIN_SOC_DELTA_PCT.
    Returns counts: candidates, inserted, skipped_short, skipped_low_delta.
    """
    ensure_charge_cycles_schema(meter_conn)
    if replace_existing:
        meter_conn.execute(
            "DELETE FROM marstek_charge_cycles WHERE status = 'closed'"
        )
    else:
        existing = meter_conn.execute(
            "SELECT COUNT(*) FROM marstek_charge_cycles WHERE status = 'closed'"
        ).fetchone()
        if existing and int(existing[0]) > 0:
            raise RuntimeError(
                "closed charge cycles already exist; pass --replace to wipe closed rows"
            )

    samples = raw_conn.execute(
        """
        SELECT ts, ac_power_w, soc_pct, p1_grid_w
        FROM marstek_samples_1s
        ORDER BY ts ASC
        """
    ).fetchall()
    cycles = reconstruct_cycles_from_samples(samples)
    inserted = 0
    skipped_short = 0
    skipped_low_delta = 0
    for acc in cycles:
        end_ts = int(getattr(acc, "_end_ts", acc.last_ts))
        end_cause = str(getattr(acc, "_end_cause", "Hold"))
        reason, intent_id, goal, setpoint = force_context_for_window(
            meter_conn, acc.start_ts, end_ts
        )
        acc.reason = reason
        acc.intent_id = intent_id
        acc.goal_soc_pct = goal
        acc.setpoint_w = setpoint
        result = insert_closed_cycle(meter_conn, acc, end_ts, end_cause)
        if result == "ok":
            inserted += 1
        elif result == "short":
            skipped_short += 1
        elif result == "low_delta":
            skipped_low_delta += 1
    return {
        "candidates": len(cycles),
        "inserted": inserted,
        "skipped_short": skipped_short,
        "skipped_low_delta": skipped_low_delta,
    }
