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

1. **Stop the poller first** — single Modbus owner only:
   ```bash
   /volume1/web/marstek/watchdog.sh stop
   ```
2. **Disable the Synology Task Scheduler job** that runs `watchdog.sh ensure` (normally every **1 minute** on the NAS).  
   If that Task stays enabled, `ensure` will see a missing/stale poller and **start it again** while you are probing — two Modbus clients, flaky reads/writes, and a fight over force-charge.  
   Re-enable the Task only after you have finished probing, run `revert` if needed, and started the poller cleanly.
3. Do **not** run this while B2b product force-charge is active on the live poller.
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
```

| Command | Behaviour |
|---|---|
| `status` | One sample snapshot into capture. **No** control writes. |
| `ladder` | Baseline → force-charge **500 W** → **2000 W** → full revert. |
| `failsafe-arm` | Charge at low W (default 500); on Ctrl+C **leaves forced** (no auto-revert). Watch the pack, then run `revert`. |
| `charge-soc --goal N` | Charge at 2000 W until SOC ≥ N (40–95), then revert. |
| `revert` | Stop force + clear setpoints + Self Consumption. |

Useful flags: `--interval 1.0`, `--hold-s 45`, `--low-w 500`, `--high-w 2000`, `--force` (override poller-alive refuse; unsafe).

## After probing

```bash
/volume1/web/marstek/watchdog.sh start
/volume1/web/marstek/watchdog.sh status
```

Re-enable the DSM **watchdog ensure** Task. Confirm health=ok and Marstek app / `/marstek` show Self Consumption (not stuck force-charge).

## Live lock (be90, 2026-12-06)

- Host/unit from Settings; proven unit **1** @ `10.32.251.43`.
- Ladder: ~497 W @ 500 cmd, ~1992 W @ 2000 cmd; revert OK.
- Kill test: pack **kept charging** after client exit until explicit `revert`.

Register constants: `marstek/registers.py` (control block comment).
