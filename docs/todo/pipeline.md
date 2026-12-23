# --- file: docs/todo/pipeline.md ---
# homepower_dashboard — Implementation pipeline

Ordered backlog + closed history. Specs / DoD / locks live in lettered phase files.

**Last updated:** 2026-12-23 (**B2j** triaged + kickoff started; **B2i** close held)

**Product reference:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · [`docs/roadmap.md`](../roadmap.md)

---

## How to use

| Band | Meaning |
|---|---|
| **Done** | Closed |
| **Sequence** | Ordered queue; numbers govern the next kickoff. Status: **open** \| **kickoff** \| **hold** |
| **Parallel** | May run concurrently with Sequence; does not change queue order. Note explicit dependencies or file conflicts. |
| **In progress** | Work already started. It may continue as a carry-over while the next queued item starts; any dependency on its completion must be stated. |
| **Future roadmap** | Unlettered parked ideas (no phase id until re-triaged) |
| **Ops** | Operator / site / non-lettered leftovers |

**Code gate:** No product code until Johan says `implement` after kickoff locks are in the phase file. Docs: `generate docs`. Close-out: `close phase`. See [`../cursor-authorize-commands.md`](../cursor-authorize-commands.md).

---

## Done

| Id | What |
|---|---|
| **M1** | Sanitize + migrate app from WLW `public/p1` — **2026-10-22** — [`_archive/phaseM-migration.md`](_archive/phaseM-migration.md) |
| **M2** | Stub WLW `public/p1` + docs pointer — **2026-10-22** — [`_archive/phaseM-migration.md`](_archive/phaseM-migration.md) |
| **Ops1** | Synology path + Task Scheduler jobs confirmed SoT after migrate — **2026-10-22** |
| **Ops2** | Runtime `.env` in encrypted storage; placed on host by hand (never via sync) — **2026-10-22** |
| **Ops3** | Local `helpers/p1-sync.config.json` filled with real sync targets — **2026-10-22** |
| **A0** | `sql_importer` staging gap-fill (not master) — **2026-10-22** — [`_archive/phaseA-aggregation.md`](_archive/phaseA-aggregation.md) |
| **Ops4** | Purge master + re-import `.sql` + consolidate/daily/buildall — **2026-10-22** |
| **A1** | Q4: `-purge_derived` keeps wiping `history_5min` (rebuildable) — leave as-is — **2026-10-22** |
| **A2** | Smoke analytics / Hall of Fame — **2026-10-22** |
| **A3 / Q3** | `analytics.php` + `summary.php` UI split; operator smoke Done — **2026-10-22** — [`_archive/phaseA-aggregation.md`](_archive/phaseA-aggregation.md) |
| **A4** | Top-N yield rankings (`topn.php` / `top_periods`) — **2026-10-25** — [`phaseA-analytics.md`](phaseA-analytics.md) |
| **A6** | Settings page (`settings.php`, `app_settings`) — **2026-10-26** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A10** | Warehouse rebuild: `-buildall` refills `history_5min` from `readings` and WebBox staging; `-aggregate5min` and `-today` removed — **2026-10-26** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **P3** | Fluvius manual CSV into `fluvius_interval`; electricity quarter backfill on `-buildall` / `-daily`. NAS CSV import smoked; `-buildall` not run — **2026-10-26** — [`phaseP-portals.md`](_archive/phaseP-portals.md) · [`architecture.md`](../architecture.md) |
| **A8** | Live chart clock window, presets through 7 days, drag zoom, gaps — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A9** | Settings encrypted database download and restore (`db_backup.py`); no synctool pull — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A13** | Grid import/export mode on summary and top-n. Analytics stays in A5 — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A5** | Balance chart (Balance/Classic, three painted bands, Fluvius W on analytics day) — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A7** | `top_records` on `topn.php`; `-daily` beat; `-buildalltoprecords` — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A5b** | Explorer + index 2h pulse; mixed 1/5-min V; Exchange default; CSV→Settings; drop telemetry — **2026-10-27** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **P2** | Closed as duplicate of **P1** (same ennexOS / `portal.sma.energy` login; no second Classic plant) — **2026-10-27** — [`phaseP-portals.md`](_archive/phaseP-portals.md) |
| **P1** | Sunny Portal / ennexOS PV: `sunnyportal_pull.py` → `sunnyportal_pv_5min`; rollup empty-fill; `.env` cleanup. Non-PV after `-probe` out until re-triaged — **2026-10-28** — [`phaseP-portals.md`](_archive/phaseP-portals.md) · [`architecture.md`](../architecture.md) |
| **A12** | Capacity peak on summary + top-n (Fluvius `piekvermogen` + live P1 open month) — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **Ops6** | Task Scheduler daily 00:05 `rollup.py -daily` — **2026-10-28** — [`roadmap.md`](../roadmap.md) · [`deploy.md`](../deploy.md) |
| **A16** | Per-phase W on `readings` + logger scale to `active_power` — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A17** | Per-phase W on `history_5min` via downsample — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A19** | Analytics explorer: calendar-day preset (default; chip later renamed **1 day**, id `today`, A33) — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A18** | UI: Phases view on index + analytics; CSV phase cols — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A20** | Settings locked-by-default; Unlock timed window; Save-if-dirty; CSV outside admin pane — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A15** | Settings save: probe + `*_active`; homepage errors; AJAX stay-unlocked on fail — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A14** | Virtual kWh meters: Settings CRUD + calc + debug page — **2026-10-29** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A21** | Raw Meter Registers: virtual meters + optional T1/T2/solar rows — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A11** | Historical gas, water, weather page (`weather.php`, summary/topn/index gas/water) — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A23** | Weather extremes on daily/monthly rollups; weather.php Week/Month/Year read those tables — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A22** | bugfix: analytics blank-chart harden; Virtual 'best-day' on Top-N; Summary PVGIS week/month — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A24** | bugfix: clear_sky envelopes rad>floor (WebBox kept) — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A25** | weather.php All years card from monthly_history extremes — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A26** | bugfix: purge WebBox +4h :00 staging clones; Virtual best-day yield + integer Y — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A27** | weather period avgs + Records (wind speed, module hi/lo, radiation max) — **2026-11-03** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **W2** | WanOS → Power display bridge (Settings link + mappings; Sensor readings / Utility / Raw; WebBox devices → Settings) — **2026-11-06** — [`phaseW-wanos.md`](phaseW-wanos.md) · [`architecture.md`](../architecture.md) · WanOS `docs/integration_power_bridge.md` |
| **Ops8** | bugfix: WanOS sensors vanished on DS723 — IPv6 auto-DNS overrode `1.1.1.1`; enable **First use IPv4 address to resolve domain names** — **2026-11-08** — [`deploy.md`](../deploy.md) · [`architecture.md`](../architecture.md) · [`phaseW-wanos.md`](phaseW-wanos.md) |
| **Ops5** | Scheduled plain `meter_history.db` zip → `/volume1/data/wlw_db_backup` (`power-db-D\|W\|M-…`; in-script prune; 04:00 DSM) — **Done 2026-11-12** (DS723 smoke + human size / zip % logs) — [`backup/power_db_backup.sh`](../../backup/power_db_backup.sh) · [`roadmap.md`](../roadmap.md) · [`deploy.md`](../deploy.md) |
| **A28** | Raw Meter Registers: header timestamp badge — **2026-11-19** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A29** | bugfix: analytics.php graph load (cheap range, defer compare, slim explorer, >24h 5-min) — **2026-11-24** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **B1** | Marstek observe: 1 s `marstek_raw.db` + poller/watchdog + `/marstek` + index battery graphs; no policy — **2026-12-01** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **B1b** | Remaining graphs: analytics Battery/SOC/Balance + summary/top-n Battery — **2026-12-01** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B1c** | `/marstek` rich live status + collapsed 1 s graph (Battery / P1 grid / SOC) — **2026-12-01** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B1c2** | Index hero equation + share bars + fixed chart palette — **2026-12-01** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **H1** | bugfix: Settings Save 60s probe timeout + PHP/JS error boundary (selective parallel probes, 8s/15s portal cap, 25s proc deadline, Throwable JSON, inactive unlock Save) — **2026-12-01** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) |
| **B1d** | bugfix: warehouse SOC/W into analytics + index pulse (`snap` upsert + paint) — **2026-12-03** — [`phaseB-battery.md`](phaseB-battery.md) §6e · [`architecture.md`](../architecture.md) |
| **H2** | Two DSM minute Tasks: logger `-poll` + `watchdog.sh ensure` (no boot poller; no process integrate; ensure exit 3 on recover; `-v` timings) — **2026-12-03** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **Ops9** | Same Ops5 DB zip backup on Synology **Sofie** (script, DSM 04:00, drop dir, offsite copy to S2) — **Done** (operator-confirmed 2026-12-08; completion date not recorded) — [`deploy.md`](../deploy.md) § Ops9 · [`roadmap.md`](../roadmap.md) § Ops9 |
| **H3** | bugfix: Marstek poller survive SQLite lock (soft-fail + `poller.heartbeat`) + Ops5 weekly `marstek_raw` — **2026-12-04** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **H4** | bugfix: throttle live_json 20s + Ops5 30min ceiling + begin/end/`-v` + `power_db_backup.log` — **2026-12-04** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **B2b** | Manual Force-Charge on `/marstek` (intent → poller @ 2000 W; confirm modal; goal 40–95%) — **2026-12-06** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B4** | Pack lifetime lost kWh + calculated RTE on `/marstek` Pack (`chg − dis − usable`) — **2026-12-06** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B2a** | Modbus force-charge probe CLI + dual capture; Q6.4 write map; Q1.3 kill-test (stays charging) — **2026-12-06** — [`phaseB-battery.md`](phaseB-battery.md) · [`marstek/probe_control.md`](../../marstek/probe_control.md) |
| **B5** | Force-charge W ±500 (500–2500) + Pack %/h + endurance @ 2500 W HH:MM on `/marstek` — **2026-12-06** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B6** | `/marstek` Live sliding now (1/2/5; Grid+Battery; Solar ~5 s; smooth scroll/curve; no SOC/phases) — **2026-12-06** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **B99** | Nav: Battery header link; Settings → dashboard status bar; Poll now → Settings behind unlock (inline AJAX; fatal-card poll button kept) — **2026-12-07** — [`phaseB-battery.md`](phaseB-battery.md) § 11 · [`architecture.md`](../architecture.md) |
| **A30** | Chart window pill + Y-axis snap and arrows (`chart_yaxis.js?v=a30l`; mode-switch freeze; preset pill; label grid) — **2026-12-07** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **B2c** | `/marstek` mode switch + status/pack/technical restructure; RTE cap + open-day Homepower; Work mode in Technical — **2026-12-07** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) |
| **A31** | Phases series checkboxes (Grid total/L1/L2/L3/Battery/SOC; Home/Solar/Surplus); keep drag-zoom; Reset view restores checkbox defaults — **2026-12-09** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A32** | Settings 1-min readings CSV: column 1 `Timestamp` `YYYY-MM-DD HH:MM:SS` local; Plant ID in filename; analytics chart day CSV + Weather/best-day CSV icons; gas/water card toolbar + own window; `DD/MM/YYYY HH:MM` labels; seconds dropped on server labels. Smoke BE90/Sofie OK; autumn DST test **waived** by operator 2026-12-09 (see [`architecture.md`](../architecture.md) risk note) — **2026-12-09** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **B2d** | Charge-cycle history on `/marstek` + Option D filters + ΔSOC&lt;1% discard + one-shot migrators — **2026-12-09** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **A33** | Phases viewframe energy lines + shared window snap (Today renamed to 1 day). Closed 2026-12-14; SOC math follow-up **A33b** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **A33b** | bugfix: Phases SOC energy line — same-sign run totals on chart polyline, no 1 pp floor — **2026-12-14** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **H5** | Settings LAN Find P1 / Marstek / WebBox (`find_lan_devices.py`); auto IP rewrite when unreachable; `p1_unique_id` on Find/pick — **2026-12-15** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) |
| **A34** | Standby consumption page (phase 1): `standby.php` + `standby_nightly`; 21-night baseline; no page-load ensure — **2026-12-17** — [`phaseA-analytics.md`](phaseA-analytics.md) · [`architecture.md`](../architecture.md) |
| **W4** | Standby phase 2: WanOS power-meter catalog + accounted circuits + unknown residual. Cross-repo WanOS **G28**. DS723 smoke 2026-12-18 (`-daily` pull ok; residual page) — **2026-12-18** — [`phaseW-wanos.md`](phaseW-wanos.md) · [`architecture.md`](../architecture.md) · WanOS `docs/integration_power_bridge.md` |
| **W4b** | bugfix: residual nights stay counted when a standby meter is thin; fold Nightly medians + Circuits; per-phase standby/residual; store 3-phase PV W. Live Standby 2026-12-20 — **2026-12-20** — [`phaseW-wanos.md`](phaseW-wanos.md) · [`architecture.md`](../architecture.md) |
| **W4c** | Standby 1-liners; incomplete explainers; `-daily` timestamp-range filters; readings probe indexes; Database backup file size; unknown-phase warning. DS723 `-daily` 8.6s. Smoke OK 2026-12-20 — **2026-12-20** — [`phaseW-wanos.md`](phaseW-wanos.md) · [`architecture.md`](../architecture.md) |
| **H8** | bugfix: poller heartbeat daemon thread; watchdog start-grace; leftover heartbeat cleared after kill; no second poller while a SIGKILL survivor lives. BE90 + Sofie smoke OK 2026-12-22 — **2026-12-22** — [`phaseH-hardening.md`](phaseH-hardening.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) |
| **B2f** | Discharge probe (`42010=2` / `42021`) + watchdog revert on poller death; forced-state persist; failsafe; SIGTERM; `pause`/`resume`. DS723 smokes PASS. **B2f.2** closed on operator statement that -2492 W discharge is already smoked — **2026-12-22** — [`phaseB-battery.md`](phaseB-battery.md) · [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) · [`marstek/probe_control.md`](../../marstek/probe_control.md) |

---

## Sequence

| # | Status | Size | Id | What | Detail |
|---|---|---|---|---|---|
| 1 | kickoff | TBD | **B2j** | `/marstek` mode **Hold**: no charge or discharge until a chosen time, or indefinite until manual de-hold. Kickoff 2026-12-23. Locks not closed | [`phaseB-battery.md`](phaseB-battery.md) |
| 2 | open | TBD | **A36** | PV-per-phase graphs on the UI. Depends on **W4b** storing 3-phase PV W. Not kicked off | [`phaseA-analytics.md`](phaseA-analytics.md) |
| 3 | kickoff | L | **B2e** | Battery policy engine remainder (Peak Guard / Heavy-Load / BMS cal; prior **B2** body). Kickoff 2026-12-22 out of sequence (operator). Locks not yet closed | [`phaseB-battery.md`](phaseB-battery.md) |
| 4 | open | L | **B2g** | Budget + peak modes (Native / Peak shaving: Auto, Sauna prep, Force charge capped) | [`phaseB-battery.md`](phaseB-battery.md) |
| 5 | open | S | **B2h** | Edit / refine Charge cycles table filters (`/marstek`) | [`phaseB-battery.md`](phaseB-battery.md) |
| 6 | open | L | **W1** | Power → WanOS: `-daily` / raw opened / historical push + display Power readings in WanOS | [`phaseW-wanos.md`](phaseW-wanos.md) |
 
**Next kickoff:** **B2j** (#1) kickoff started 2026-12-23. **B2i** is In progress (close held). **B2e** kickoff remains open (locks not closed). **A36** is Sequence #2 and is not kicked off.
**Note:** Done **B2a**–**B2d** and **B2f**. Unfinished letter B: **B2i**, **B2j**, **B2h**, **B2e**, **B2g**. Historical: operator "B3"/"B4" (2026-12-09) → **B2f**/**B2g**; **B4** Done as pack RTE.
**Related:** Done **W4** ↔ WanOS **G28**. Done **W4b**. Done **W4c**. **B2g** soak / **A34** share standby statistic shape — definition SoT **A34** (21-night mean). **W3** Parallel may overlap bridge files with **W4**/**G28**; sauna/cap stays **W3**. **B2g** Sauna prep still needs **W3** cap write when that submode ships.

---

## In progress

| Status | Size | Id | What | Detail |
|---|---|---|---|---|
| coding | TBD | **B2i** | bugfix: Marstek lost HomeWizard P1 / CT detect. Code in clone. Close held: BE90/Sofie deploy + smoke unconfirmed | [`phaseB-battery.md`](phaseB-battery.md) |

---

## Parallel

| Status | Size | Id | What | Detail |
|---|---|---|---|---|
| open | TBD | **H6** | Logging approach for future features (triage; size TBD at kickoff) | [`phaseH-hardening.md`](phaseH-hardening.md) |
| open | TBD | **H7** | bugfix: index hero formula consistency (Solar + Grid - Battery = Home; no silent clamp to 0 W on negative residual; home-feed share bar summing to 138%) | [`phaseH-hardening.md`](phaseH-hardening.md) |
| open | L | **W3** | Bridge extension (sauna state / Real W / 11001 Wh / element sum) + W-budget cap write + WanOS entry | [`phaseW-wanos.md`](phaseW-wanos.md) |
| open | M | **A35** | Notifications: `notifier.py` (MWh milestones, inverter fault, monthly vs PVGIS; DSM / SMTP) — roadmap Phase 3. **Not** Ops; **not** WanOS Ops7 | [`phaseA-analytics.md`](phaseA-analytics.md) · [`roadmap.md`](../roadmap.md) |

---

## Future roadmap

Unlettered (no phase id). Not in Sequence / Parallel. Battery items: [`phaseB-battery.md`](phaseB-battery.md) § Future roadmap. Fluvius `-daily` load speed lives in this table only.

| Item | What |
|---|---|
| Euro & ROI reporting | Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek` |
| Dry-run / shadow simulator | Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before live writes |
| Pack lifetime RTE note | Period/warehouse loss accounting stays out unless re-triaged; pack lifetime lost/RTE on `/marstek` already shipped as **B4** (Done) |
| Fluvius `-daily` load speed | Only if later required. Sofie leftover `-daily` ~52s is Fluvius **2b**/**3a** (~23s + ~25s). DS723 Fluvius is ~3s+3s with more `15min` rows. `load_electricity()` has no date bound and runs twice. Hold 2026-12-20: Sofie is another Synology host; BE90 is faster. Not **W4c**. |

**Verbatim (2026-12-20, Fluvius `-daily` load speed):**

> fluvius speed: fold into current phase: kickoff

> lets hold these - sofie is another synology host, be90 is faster - so lets not do this now - triagte as other phase and make note that that only needs to be done if required - close B4c then

Operator confirmed placement: Future roadmap, unlettered, only if required. Close target: **W4c**.

---

## Ops

| Status | Id | What | Detail |
|---|---|---|---|
| leftover | **R7** | WebBox 3-phase channel probe on the host that has WebBox filled, before trusting WebBox PV phase store. Does not reopen **W4b**. Sofie SMA keys already verified. | [`phaseW-wanos.md`](phaseW-wanos.md) |

Done Ops stay in **Done** only.  
**Do not** reuse id **Ops7** in this repo — that id means **WanOS/WLW fresh main Pi** in sibling pipelines; Homepower notifications are **A35**.

---

## Detail files

| Letter | Affinity | File |
|---|---|---|
| **M** | Migration + public-repo hygiene + local sync | [`_archive/phaseM-migration.md`](_archive/phaseM-migration.md) (**archived**) |
| **A** | Aggregation warehouse + analytics UI | [`_archive/phaseA-aggregation.md`](_archive/phaseA-aggregation.md) (A0–A3 Done) · [`phaseA-analytics.md`](phaseA-analytics.md) (A4–**A34** Done; **A35** Parallel open; **A36** Sequence #2) |
| **B** | Marstek battery: B1–B1d / **B2a**–**B2d** / **B2f** / **B4**–**B6** / **B99** Done; **B2i** coding (close held); **B2j** kickoff; **B2h**, **B2e**, **B2g** open; Future roadmap unlettered | [`phaseB-battery.md`](phaseB-battery.md) |
| **P** | Cloud / utility portal ingest (P1–P3 Done; detail archived) | [`phaseP-portals.md`](_archive/phaseP-portals.md) |
| **W** | WanOS bridge (**W2** / **W4** / **W4b** / **W4c** Done; **W1** Sequence #6; **W3** Parallel) | [`phaseW-wanos.md`](phaseW-wanos.md) |
| **H** | Operational & Settings hardening (**H1**–**H5** / **H8** Done; **H6** / **H7** Parallel) | [`phaseH-hardening.md`](phaseH-hardening.md) |
