<!-- --- file: marstek/probe_control.md -->
# Marstek force-charge probe CLI (`probe_control.py`)

Operator tool (B2a). Kept for re-validation, register smoke, and fail-safe checks. **Not** the product control path (that is B2b: `/marstek` UI → `marstek_intent` → poller).

## What it does

- Opens **one** Modbus TCP session to the Venus (Settings `marstek_ip` / `marstek_unit_id`).
- Can **read** observe + control registers and **write** the proven force-charge path:
  - enable RS485 `42000 = 0x55AA`
  - charge setpoint `42020 = W` (0–2500)
  - force mode charge `42010 = 1`
  - revert: `42010 = 0`, setpoints `0`, `42000 = 0x55BB`, `43000 = 1` (Self Consumption)
- Every run dual-captures analysis data:
  - SQLite: `/volume1/web/marstek_probe.db` (beside `meter_history.db`)
  - Export folder: `marstek/probe_out/run-YYYYMMDD-HHMMSS-<id>/`
    - `run.json`, `events.csv`, `samples.csv`, `registers_long.csv`
- Console: ASCII PASS/FAIL + paths (not the SoT).

## Hard rules

1. **Pause the poller first** — single Modbus owner only. `pause` stops the poller and blocks the DSM `ensure` Task until expiry or `resume`. Do not disable the Task.
   ```bash
   /volume1/web/marstek/watchdog.sh pause 8
   ```
2. After the probe, `./watchdog.sh resume`. `ensure` restarts the poller within about one minute.
3. Do **not** run this while B2b product force-charge is active on the live poller.
3b. Venus accepts **one** Modbus TCP session. Do not start `status` / `hold` / `revert` while `failsafe-arm` (or another probe) is still connected. Ctrl+C the first process first. A refused connect prints `REFUSE: Modbus connect ...` and exits 2; no traceback.
4. Venus **keeps force-charging** if this process dies without `revert` (Q1.3). Always run `revert` (or confirm Self Consumption in the Marstek app) before restarting the poller after a failed/killed charge.
5. Prefer `/volume1/web/run_python.sh` on Synology (not bare `python3`).

## Commands

From `/volume1/web` or `/volume1/web/marstek`:

```bash
/volume1/web/run_python.sh marstek/probe_control.py status
/volume1/web/run_python.sh marstek/probe_control.py ladder
/volume1/web/run_python.sh marstek/probe_control.py failsafe-arm
/volume1/web/run_python.sh marstek/probe_control.py revert
/volume1/web/run_python.sh marstek/probe_control.py charge-soc --goal 50
/volume1/web/run_python.sh marstek/probe_control.py hold --risk charge
```

| Command | Behaviour |
|---|---|
| `status` | One sample snapshot into capture. **No** control writes. |
| `ladder` | Baseline → force-charge **500 W** → **2000 W** → full revert. |
| `failsafe-arm` | Charge at low W (default 500); on Ctrl+C **leaves forced** (no auto-revert). Watch the pack, then run `revert`. |
| `charge-soc --goal N` | Charge at 2000 W until SOC ≥ N (40–95), then revert. |
| `revert` | Stop force + clear setpoints + Self Consumption. |
| `discharge --export-guard-w N` | Stepped forced discharge 500 / 1000 / 2000 W, house-load capped, export guard N W. Needs a watchdog pause; see below. |
| `hold --risk charge\|discharge` | B2j candidate Hold write, then score `\|battery\|`. Needs a watchdog pause; see below. |

Useful flags: `--interval 1.0`, `--hold-s 45`, `--low-w 500`, `--high-w 2000`, `--force` (override poller-alive refuse; unsafe; not accepted by `discharge` or `hold`). Hold window: `--hold-probe-s 180`.

## Discharge probe (B2f.1)

Forced discharge with a house-load cap and an export guard. Acceptance export guard is **50 W** (operator decision 2026-12-09). Use the watchdog pause, not `stop`, so the DSM `ensure` task cannot restart the poller mid-run:

```bash
/volume1/web/marstek/watchdog.sh pause 8
/volume1/web/run_python.sh marstek/probe_control.py discharge --export-guard-w 50
/volume1/web/marstek/watchdog.sh resume
```

- The pause must have at least the planned run length + 120 s left (planned = 260 s at the default 60 s hold). Otherwise the probe refuses to start.
- Run with a steady house load on (e.g. a heater). Ironing or other large loads caused export swings of several kW during the 2026-12-09 runs.
- Steps: 500, 1000, 2000 W. Each setpoint is capped at the house load minus 100 W (floored to 50 W). House load is the smaller of the raw estimate and a 20 s rolling median (drops are followed at once, rises need the median to confirm). A step whose cap leaves no headroom is skipped. Ramp limit 500 W per 10 s in both directions. Hold per step: `--discharge-hold-s` (default 60); the hold timer runs while the setpoint is within 100 W of the cap.
- Start gate: SOC >= 25 %. Pre-flight: P1 must be readable within 5 s and not already beyond the guard. A `marstek_forced_state` record already present also refuses.
- Abort, revert immediately (no ramp-down): SOC <= 20 %; P1 unreadable on 3 consecutive polls; P1 export beyond the guard on any single sample; step over its time budget; pause expiry; stop signal.
- Normal end: ramp to 0 W, then revert.
- Revert verifies readback: `42010=0`, `42021=0`, `42000=0x55BB`, `43000=1`. The forced-state record is cleared only after that readback matches. If it does not, the record stays for the watchdog failsafe.
- Exit codes: 0 pass; 1 abort or revert not verified; 2 refused before any write.
- Liveness: the probe rewrites `marstek/probe_discharge.heartbeat` every tick and removes it after the revert. During a pause, the watchdog reverts forced discharge only when that file is missing or older than 30 s, so a live probe is never reverted underneath. If the probe dies (kill -9, dropped SSH), the watchdog reverts within about 90 s instead of at pause expiry. After a successful failsafe clear, `failsafe_revert.py` also removes a leftover heartbeat. Console lines from the probe and from `watchdog.sh` (`log`, `vlog`, and `status`) start with a `YYYY-MM-DD HH:MM:SS` timestamp.
- Guard trips on single samples (no debounce). Known limit: an export swing after arming trips the guard, it is not prevented.

## Hold probe (B2j)

Candidate AC-idle write: `42000=0x55AA`, setpoints `42020=0` / `42021=0`, `42010=0`. RS485 stays enabled. This is not `revert` (that disables RS485 and returns Self Consumption).

Pass bar for one run: after a **90 s** settle, every sample has `|battery L6| <= 50 W`. Default window `--hold-probe-s 180`. Full B2j.4 PASS needs **two** runs: `--risk charge` while sun would otherwise charge, and `--risk discharge` while house load would otherwise discharge.

Needs a watchdog pause that covers `--hold-probe-s` + 120 s. `--force` is refused.

```bash
/volume1/web/marstek/watchdog.sh pause 8
/volume1/web/run_python.sh marstek/probe_control.py hold --risk charge
/volume1/web/marstek/watchdog.sh resume
```

Repeat later with `--risk discharge` and a house load on. One pause can cover both runs if enough minutes remain.

- Writes `marstek_forced_state` kind `force_hold` before the first Hold write.
- Heartbeat: `marstek/probe_hold.heartbeat`. During a pause, watchdog failsafe reverts only when that file is missing or older than 30 s.
- Ctrl+C / SIGTERM / normal end: revert to Self Consumption and verify readback. A failed revert keeps the record.
- Exit codes: 0 this risk run passed; 1 fail / abort / revert not verified; 2 refused before any write (including Modbus connect refused while another session is open).
- Agent does not deploy or run this probe.

## After probing

```bash
/volume1/web/marstek/watchdog.sh resume
/volume1/web/marstek/watchdog.sh status
```

Leave the DSM **watchdog ensure** Task enabled. Confirm health=ok and Marstek app / `/marstek` show Self Consumption (not stuck force-charge).

## Live lock (be90, 2026-12-06)

- Host/unit from Settings; proven unit **1** @ `10.32.251.43`.
- Ladder: ~497 W @ 500 cmd, ~1992 W @ 2000 cmd; revert OK.
- Kill test: pack **kept charging** after client exit until explicit `revert`.

Register constants: `marstek/registers.py` (control block comment).
