# --- file: docs/deploy.md ---
# Deploy notes

**Status:** as-is for Synology-first host.  
**Last updated:** 2026-12-23 (**B2j** Hold: restart poller after sync)

## Runtime `.env`

1. Keep the real `.env` in **encrypted storage**.
2. Place a copy next to the app on the host (same folder as `logger.py` / `index.php`).
3. **Never** commit `.env`. **Never** include `.env*` in robocopy MIR.

The file holds **`DB_BACKUP_ENCRYPTION_KEY` only**. Device addresses, device passwords, titles, plant limits, and Sunny Portal credentials are on the **Settings** page (`settings.php`) and stored in `meter_history.db`. Nothing else is read from `.env`.

The first browser open asks for an admin password (enter it twice) when none is stored. A new install with no imported P1 address then shows Settings and stays there until that page is saved. After admin exists, Settings config starts locked until **Unlock settings** (timed window; see [`architecture.md`](architecture.md)).

Use [`.env.example`](../.env.example) as the key list.

## Local sync (`helpers/`)

`helpers/` scripts may be committed. Site-specific `helpers/p1-sync.config.json` stays **gitignored** (LAN paths / IPs).

| File | Role | Git |
|---|---|---|
| `p1-sync.ps1` / `p1-sync.bat` | Robocopy `/E` PC → NAS (copy/update, **no purge** of dest-only files) | yes (when present) |
| `p1-sync.config.json` | Source path + named SMB targets (UNC / probe IP) | **no** |
| `README.md` | Local / operator notes | optional |

Per-target rules (local `p1-sync.config.json`):

| Target type | Behaviour |
|---|---|
| Synology | Sync **app** files (`/E`, no dest purge); typically **`helpers/` not copied** (`exclude_dirs`) — Ops5 script lives under tracked `backup/` so it reaches `/volume1/web/backup/` |
| OneDrive (optional) | Sync **`helpers/` only** (`source_subdir`) — backup of sync tool, not the app |

Shared excludes: `.env*`, `*.db*` (all SQLite + sidecars), import working dirs, `.gitignore`, `LICENSE`, `*.md`, `docs/`, `poller.log` / `poller.lock` / `poller.heartbeat`, `probe_discharge.heartbeat` / `probe_hold.heartbeat`.

Example config shape (placeholders only — put real values only in the local JSON):

```json
{
  "source": "C:\\path\\to\\homepower_dashboard",
  "targets": {
    "nas_a": {
      "path": "\\\\0.0.0.0\\web",
      "ip": "0.0.0.0",
      "exclude_dirs": [ "helpers" ]
    },
    "onedrive": {
      "path": "C:\\path\\to\\onedrive\\p1",
      "ip": "127.0.0.1",
      "source_subdir": "helpers"
    }
  }
}
```

## Synology

- **DNS / WanOS bridge (Ops8, 2026-11-08):** PHP resolves the WanOS Settings hostname on every index load (`wanos_bridge.php`, ~5s curl timeout). If DSM IPv6 **Auto** puts only the ISP IPv6 resolver in `/etc/resolv.conf`, names that Cloudflare answers (e.g. `app.wanos.be` → LAN IP) can fail while Windows still pings fine. Symptom: all mapped WanOS sensors missing, slow homepage, `index.php?action=wanos_live` → `Resolving timed out after 5000 milliseconds`, Settings chip still Active. Fix on DS723: **Control Panel → Network → General → Advanced Settings → First use IPv4 address to resolve domain names** (with manual IPv4 DNS `1.1.1.1`). Keep IPv6 on for traffic. Prefer hostname over raw IP for HTTPS (cert must match). Optional: static hosts entry `10.32.251.30 app.wanos.be`.
- Web Station: PHP with `curl`, `pdo_sqlite`, and `sqlite3`. `exec()` must be allowed. The dashboard poll button already uses it. The PHP `zip` extension is not used for the Settings backup.
- Settings backup and restore run `db_backup.py` via `hp_python_bin()` (same picker as the poll button, powertests, and import dashboard): Package Center 3.14 first, then versioned `/usr/local/bin/python3.14` .. `python3.9`, then bare `python3`. DS723 resolves to 3.14; Sofie to 3.9 when that binary exists. That script uses the Python standard library plus OpenSSL `libcrypto`, which DSM already has. No extra pip package. The key is read from `.env` inside Python. It is not a command argument.
- Download and restore call `set_time_limit(0)`. On Linux the wait for Python is outside PHP `max_execution_time`. The web server or PHP-FPM can still close the request. In Web Station, Core `default_socket_timeout` and `hard_timeout` are not that limit. `hard_timeout` is only the extra seconds after `max_execution_time`. The values that can still cut the request are Core `max_execution_time` (if `set_time_limit` is disabled), FPM `request_terminate_timeout`, and the web server read timeout.
- Task Scheduler (live ingest = **two** every-1-minute tasks only; **no** boot task for `marstek/poller.py` — **H2**): every 1 minute `logger.py -poll`; every 1 minute `marstek/watchdog.sh ensure` (cold-starts and keeps the observe daemon); daily at 00:05 `rollup.py -daily`; daily at **04:00** Ops5 DB zip (separate job — not folded into rollup); weekly Sunday `PRAGMA optimize`. Run Python jobs through `run_python.sh` (same candidate order as `hp_python_bin()`), so DS723 and Sofie share one task command without hardcoding 3.14 vs 3.9:
  - `/volume1/web/run_python.sh /volume1/web/logger.py -poll`
  - `/volume1/web/marstek/watchdog.sh ensure` (every **1 minute**; bare `watchdog.sh` prints help and exits; empty `marstek_ip` = no-op; if no healthy poller — missing lock, orphan `/proc` `poller.py` PIDs, or **`poller.heartbeat` age > 30 s** (**H3**) — sweeps and backgrounds one clean `marstek/poller.py`, then exits. **H8:** heartbeat is kept fresh by a poller daemon thread during warehouse waits; a lock-pid younger than 30 s is not killed for a stale/missing heartbeat; leftover heartbeat is cleared after a successful kill; a SIGKILL survivor blocks a second start). After reboot, first ensure tick starts the daemon (up to ~1 min). Operator CLI: `status` (`orphan_pids` / `all_pids` / `heartbeat_file`) / `start` / `stop` (kills lock + all `/proc` poller PIDs, clears lock + `poller.heartbeat`; use `sudo` if poller runs as `root`) / `restart` / `pause <min>` (1-120; stops the poller and blocks `ensure` / `start` until expiry or `resume`) / `resume`; `-v` / `--verbose` on any command for per-step ms timings (e.g. `watchdog.sh ensure -v`). If `marstek_forced_state` is set, `stop` / `start` / `pause` / `ensure` run `failsafe_revert.py` before a restart. During a pause, `ensure` does that revert only when the discharge-probe heartbeat is stale or missing. **`ensure` exit codes:** `0` healthy or empty-IP no-op; `3` recovered (started/restarted poller OK, including post-reboot cold start — use DSM “Send run details only when the script terminates abnormally” for mail); `1` hard failure; `2` bad args. Poller soft-fails SQLite locked/busy during Ops5 `.backup` (does not exit).
  - `/volume1/web/run_python.sh /volume1/web/rollup.py -daily` (includes **A34 / W4b** house nights and **W4 / W4b** G28 circuit / residual pull)
  - `/volume1/web/backup/power_db_backup.sh` (Ops5; optional `-v` step timings; needs `sqlite3` + `zip` on PATH; warehouse `.backup` max 30 min)
  After a **W4c** sync, the first `logger.py` poll, `rollup.py -daily`, or PHP page that ensures schema creates partial `readings` indexes. On a large warehouse that first create can take a while and can wait on the logger lock.
  After sync, `chmod +x /volume1/web/run_python.sh /volume1/web/backup/power_db_backup.sh /volume1/web/marstek/watchdog.sh`. Create the logger + Marstek **watchdog** minute tasks on **each** host (be90 and sofie) — same commands; site IP lives in that host’s Settings. Run both Tasks as the **same non-root user** that should own the poller (e.g. `wannes`); avoid `root` so CLI `stop`/`restart` without sudo stays possible. Remove any leftover **boot** `poller.py` Task if present. Bare `python3` on Sofie is often 3.8 and cannot import `zoneinfo`. `rollup.py -buildall` is a rare full rebuild, not a weekly job. `fluvius_import.py` is manual: drop CSVs in `import_queue/fluvius/` and run it when a file arrives. `sunnyportal_pull.py -pullall` / `-lastdays` is on-demand (Settings credentials → `sunnyportal_pv_5min`); nightly `-daily` empty-fills solar and stitches Fluvius quarters.
  Smoke keep-alive: with Marstek IP set, kill the poller PID → within ~1 minute watchdog brings it back; `/marstek` shows last restart reason. Smoke cold start: after reboot (or `watchdog.sh stop`), wait one ensure tick → poller running.
  **B2b/B5 Force-charge / B6 Live raw / B2d charge cycles / B2i detect / B2j Hold:** after syncing poller/control/`index.php`/`marstek/p1_drop.py`, always `watchdog.sh restart` so the running daemon loads `charge_w`, **1 s** flush / **1 s** P1, `marstek_samples_1s.solar_w`, the **B2d** cycle tracker, the **B2i** idle-with-import detector, and **B2j** Hold (file sync alone leaves the old process). Product path: `/marstek` Force-charge or Hold pane → `marstek_intent` → poller Modbus (keep the ensure Task **enabled**). Optional one-shot history backfill: `/volume1/web/run_python.sh helpers/migrate_b2d_charge_cycles.py` (add `--replace` only to wipe closed cycles and rebuild from raw). Purge ΔSOC &lt;1% cycles: `/volume1/web/run_python.sh helpers/migrate_b2d_purge_low_soc_delta_cycles.py` then `--apply` to delete. **B2a / B2f.1 / B2j** ops probe CLI (`ladder` / `discharge` / `hold`): use `watchdog.sh pause` so the ensure Task cannot restart the poller mid-run. Do not disable the DSM Task. See [`marstek/probe_control.md`](../marstek/probe_control.md).
- DB file lives beside the app on Synology (`meter_history.db`).

### Ops5 — scheduled DB zip (plain; C2 via existing Hyper Backup)

**Script (in git / MIR to NAS):** [`backup/power_db_backup.sh`](../backup/power_db_backup.sh). Staging runs under the drop dir on `/volume1` (never `/tmp` — Synology tmpfs is too small for a full DB snapshot).

| | |
|---|---|
| Drop dir | `/volume1/data/wlw_db_backup` (same folder Hyper Backup already mirrors to C2; shared with WLW `wlw-db-*`) |
| Names | `power-db-D-YYYYMMDD-HHMMSS.zip` · `power-db-W-…` · `power-db-M-…` (Europe/Brussels) |
| Contents | SQLite online `.backup`: **D**/**M** = `meter_history.db` only; **W** (Sunday) also `marstek_raw.db` when present (**H3**; `HP_BACKUP_MARSTEK_RAW=0` excludes raw). Plain zip; no encrypt; no `.env` |
| Timing / limits (**H4**) | Always logs **begin / end / elapsed**. Warehouse `.backup` max **30 min** (`HP_BACKUP_WAREHOUSE_MAX_SEC`, default 1800) then fail. Optional `-v` / `--verbose`: step timings (warehouse/raw snap, zip lanes, prune) |
| Log file (**H4**) | Append tee to `/volume1/web/backup/power_db_backup.log` (`HP_BACKUP_LOG` override); soft-rotate to `.old` above ~2 MiB |
| Cadence | Always **D**; also **W** on Sunday; also **M** on day 1 — one 04:00 fire |
| Prune | In-script after write: `power-db-D-*` >14d / `W` >90d / `M` >365d; never deletes `wlw-db-*` |
| Schedule | **Separate** DSM task daily **04:00** (leave `-daily` at 00:05) |
| Logs | Human-readable sizes (KiB/MiB/GiB) + zip size with **% reduction vs snapshot** |
| Restore | **Manual** only — unzip, stop writers if needed, replace `meter_history.db` (A9 Settings restore stays for encrypted on-demand files) |
| Overrides | `HP_DB_FILE`, `HP_DB_BACKUP_DIR` (optional test) |
| Hosts | **DS723** Done (Ops5). **Sofie** Done (Ops9, same job, offsite copy to S2) |

**Setup steps (used on DS723 for Ops5 and on Sofie for Ops9):**

1. `chmod +x /volume1/web/backup/power_db_backup.sh`
2. DSM Task Scheduler → new user-defined script, daily 04:00, command above; run as a user that can read the DB and write the drop dir
3. Smoke: run the task once → `ls /volume1/data/wlw_db_backup/power-db-D-*.zip`
4. Confirm the offsite copy still includes that folder. DS723: Hyper Backup → C2. Sofie: copy to S2 (operator-confirmed; the transfer method is not recorded in this repo).

### Ops9 — Sofie backup (Done)

Sofie is a full second homepower site with its own PV panels and its own Marstek battery. It is not a backup-only host. Its Synology is the Schilde NAS (LAN `192.168.0.250`; VPN endpoint `mapa-sofie.synology.me`). The backup job is the same as on DS723: same script, same schedule, same drop folder path.

| | |
|---|---|
| Host | Synology **Sofie** (Schilde NAS) |
| Script | `/volume1/web/backup/power_db_backup.sh` (deployed from git, same as DS723) |
| Web root / DB | `/volume1/web/` with `meter_history.db` beside the app |
| Drop dir | `/volume1/data/wlw_db_backup` on Sofie (local to that NAS) |
| Schedule | DSM Task Scheduler, daily 04:00 Europe/Brussels, separate from `rollup.py -daily` |
| Output and prune | As Ops5: `power-db-D|W|M-*.zip`; prune touches `power-db-*` only |
| Offsite | Copy of that folder to **S2** (operator-confirmed; transfer method not recorded here) |
| Status | **Done**, operator-confirmed 2026-12-08. Completion date not recorded |

Verify on Sofie: `ls /volume1/data/wlw_db_backup/power-db-D-*.zip` after the first 04:00 run or a manual run.

Note: in this repo "Ops9" means only this Sofie backup. The be90 `webserver` repo uses the same id for the Schilde VPN.

## Pi / log2ram (optional)

If not on Synology, `logger.py` / `index.php` may use `/var/log/p1/` or `/dev/shm/` for the hot DB when those paths are writable. Prefer Synology for this product.
