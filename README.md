# --- file: README.md ---
# Home Power Dashboard

Standalone energy telemetry dashboard for:

- **P1** digital meter (HomeWizard Local API / DSMR-style JSON)
- **SMA** WebConnect inverter
- **Sunny WebBox** gateway (+ SensorBox when present)
- **Marstek Venus** (optional; Modbus observe + force-charge + Hold; **B2i** idle-with-import detect)

**Runtime host:** Synology DSM (Web Station + Python Task Scheduler). Two sites, each served from its NAS root: DS723 `10.32.251.246` (BE90) and Sofie `192.168.0.250` (Schilde).  
**License:** [MIT](LICENSE)

## Architecture

`logger.py` polls hardware and writes SQLite (`meter_history.db`).  
`marstek/poller.py` observes the Venus at 1 s and, in **B2i**, detects idle-with-import when the Marstek has lost its P1/CT session.  
`index.php` / `analytics.php` / `summary.php` / `standby.php` / `marstek/index.php` read that database. `settings.php` writes site configuration into it.

```
.env (backup key) + Settings page -> meter_history.db -> logger.py + marstek/poller.py -> index.php / marstek / analytics.php / summary.php / standby.php
```

See [`docs/architecture.md`](docs/architecture.md).

## Configuration

| File | Role | Git |
|---|---|---|
| `.env` | `DB_BACKUP_ENCRYPTION_KEY` only. Device and portal settings are on the Settings page. | **no** (encrypted storage → host by hand) |
| `.env.example` | Key names only | yes |
| `helpers/` | Local sync tool; `p1-sync.config.json` is site-local | scripts **yes**; `p1-sync.config.json` **no** |

Never put real LAN IPs or site nicknames in committed files.

## Main components

| File | Role |
|---|---|
| `logger.py` | 1-minute poll / hot DB writer |
| `marstek/poller.py` | 1 s Marstek observe; **B2i** idle-with-import detect (`marstek/p1_drop.py`) |
| `marstek/index.php` | `/marstek` status, force-charge, Hold, **B2i** banners |
| `index.php` | Live dashboard. 2-hour pulse; Exchange / Balance / Classic / Phases (A31 series checkboxes); unit-snap W/SOC Y-axis + arrows + keep drag-zoom (`chart_yaxis.js`); optional gas/water rate charts; **B2i** active banner |
| `settings.php` | Admin password; Unlock + countdown; selective parallel Save probes + `*_active` (AJAX; fail keeps unlock); Clear secrets; DB backup/restore; 1-min CSV (no password) |
| `analytics.php` | Explorer (`1 day` chip, preset id `today`, plus rolling presets, day pan, mixed 1/5-min ≤24h / 5-min only >24h, Exchange default), deferred two-day compare; unit-snap Y-axis + arrows, freeze on mode switch (A30); Phases checkboxes + keep-zoom + Reset view defaults (A31); power-chart window snap + Phases kWh lines (A33). Gas/water shares the `1 day` chip; its other windows stay end-at-now |
| `summary.php` | Week / month / year / All years (last). Solar / grid / Capacity peak / gas / water; solar week/month PVGIS daily-share line |
| `weather.php` | Weather explorer (chips `1 day` / `24 h` / `7 d`; id `today`; 24 h and 7 d end at now); Week / Month / Year / All years averages; Records (wind speed, module hi/lo, radiation) |
| `topn.php` | Best/worst solar, grid net, Capacity peak months, gas highest, water high/low; Virtual 'best-day' on solar; weather records on weather.php |
| `standby.php` | A34/W4/W4b/W4c Standby: house baseline \(S\), WanOS circuit residual \(S_R\), L1/L2/L3 when the plant has 3-phase P1, and 1-liners for what those numbers mean |
| `standby_nightly.py` | A34 derive/persist nightly standby rows (`rollup.py -daily` step 7) |
| `standby_circuits.py` | W4 G28 pull + per-meter night medians + residual (`-daily` step 8) |
| `importer.py` / `import_dashboard.php` | WebBox Mean XML and daily archives → staging tables |
| `fluvius_import.py` | Fluvius CSV in `import_queue/fluvius/` → `fluvius_interval` (Settings EANs only) |
| `sunnyportal_pull.py` | ennexOS PV → `sunnyportal_pv_5min` (`-pullall` / `-lastdays` / `-probe`) |
| `rollup.py` | Warehouse: `-consolidate`, nightly `-daily`, rare `-buildall` (Sunny Portal solar empty-fill + Fluvius electricity) |
| `backup/power_db_backup.sh` | Ops5: daily 04:00 plain zip → `/volume1/data/wlw_db_backup` (`power-db-D\|W\|M-…`; **D**/**M** warehouse; **W** + `marstek_raw`; begin/end/`-v`; 30 min `.backup` cap; `power_db_backup.log`) |
| `integration_probes.py` | Concurrent P1/SMA/WebBox/Portal/WanOS/Marstek probes (Settings Save + powertests) |
| `powertests.py` / `powertests.php` | Live hardware probes (ignores active flags) |
| `find_lan_devices.py` | CLI / Settings LAN Find: local `/24` scan for P1, Marstek, WebBox (H5; CLI needs `-p1`/`-marstek`/`-webbox`/`-all`) |

## Docs

| Doc | Purpose |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | Scope + config split |
| [`docs/power-notes.md`](docs/power-notes.md) | Operator warehouse cheat sheet (commands / tables) |
| [`docs/deploy.md`](docs/deploy.md) | Synology + local sync notes |
| [`docs/roadmap.md`](docs/roadmap.md) | Feature / archive roadmap |
| [`docs/todo/pipeline.md`](docs/todo/pipeline.md) | Delivery pipeline |
| [`docs/todo/_archive/phaseM-migration.md`](docs/todo/_archive/phaseM-migration.md) | Migrate DoD (Done) |
| [`docs/todo/_archive/phaseA-aggregation.md`](docs/todo/_archive/phaseA-aggregation.md) | Aggregation + A3 UI (Done — move offline when convenient) |
