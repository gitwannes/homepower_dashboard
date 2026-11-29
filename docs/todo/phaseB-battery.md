# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1** kickoff locked (ready for `implement` / `patch`). **B2+** in **Plan Mode** — Groups 1–3 (`Q1.x`–`Q3.x`) **locked**; Groups 4–5 (`Q4.x`–`Q5.x`) open below.  
**Last updated:** 2026-11-29  
**Pointers:** Site install context: `C:\data\OneDrive\_immo\Borsbeekhuis\04-werken\thuisbatterij\thuisbatterij.md`

---

## Index

- [0. Architectural Context & Active Locks](#0-architectural-context--active-locks)
- [1. General — Data, Storage, Infrastructure & Software Architecture (Q1.x — Locked)](#1-general--data-storage-infrastructure--software-architecture-q1x--locked)
- [2. General — Electrical & Multi-Tenant Defaults (Q2.x — Locked)](#2-general--electrical--multi-tenant-defaults-q2x--locked)
- [3. Scenario 1 — Solar Self-Consumption & Standby (Q3.x — Locked)](#3-scenario-1--solar-self-consumption--standby-q3x--locked)
- [4. Scenario 2 — Peak Shaving & Heavy Load / Sauna (Q4.x)](#4-scenario-2--peak-shaving--heavy-load--sauna-q4x)
- [5. Scenario 3 — Tariffs & Grid-Charging (Q5.x)](#5-scenario-3--tariffs--grid-charging-q5x)
- [6. B1 — S6 Observe (Telemetry, Graphs, Operator Checklist & DoD)](#6-b1--s6-observe-telemetry-graphs-operator-checklist--dod)
- [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1` (Observe) → `W1` (Power → WanOS bridge) → `B2` (Policy Engine) → `B3+` (Euro/ROI) → `Ops9` → `Ops7`.  
*(Note: B2 depends on the B1 2-week soak, not on W1.)*

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | Kickoff locked | S6 observe: 2-week soak reading Marstek Modbus telemetry (1 s) → G1–G9 graphs + `/marstek` status page. No policy writes. |
| **B2** | Plan mode (queued) | Own policy engine UI at `/marstek` (integrated PHP frontend + Python Modbus daemon) + contract with homepower. Starts after B1 soak. |
| **B3+** | Queued | Euro / ROI scoring, dry-run backtesting, dynamic 15-min tariff arbitrage (if ever needed), multi-battery orchestration. |

### Active Cross-Cutting Locks (Apply to B1 & B2+)

| ID | Status | Lock |
| :--- | :--- | :--- |
| **L3** | Active | **Same git repo** (`homepower_dashboard`). Engine code lives in a separate folder and is served at URL path **`/marstek`** (integrated into the existing PHP app). |
| **L4** | Active | After S6, policy owner = **own local Synology engine** via Modbus TCP (not Marstek cloud AI as source of truth). |
| **L5** | Active | Engine UI at **`/marstek`** reads device config from **homepower Settings** (`app_settings` / `settings.php`). History/charts remain in homepower. |
| **L6** | Active | Graph sign convention everywhere: **battery charge = positive (+)**, **discharge = negative (−)**. |
| **L8** | Active | **Multi-tenant product goal:** user-configurable and deployable to any site with HomeWizard P1 + Marstek (currently **`be90`** / DS723 and **`sofie`**, 1 Marstek each; no hardcoded site values). |
| **L10** | **Revised (`Q1.1`)** | High-speed 1 s Marstek telemetry lives in a **separate SQLite file (`marstek_raw.db`)** on a 30-day rolling window (15–30 s RAM-batched commits), **included in daily backups**. Permanent **1-min / 5-min** rollups live in `meter_history.db`. |
| **L17** | Active | Marstek IP, unit ID, active/probe flags, site Location (`lat`/`lon`), and B2 policy feature flags (`Q2.3`, `Q3.1`) are configured in **homepower Settings** (same pattern as P1 / SMA). |
| **L18** | Active | `/marstek` uses the same **power admin unlock** as homepower Settings (no separate password). |
| **L21** | Active | When Marstek is **not configured / inactive**, homepower UI remains identical to today (no battery series, SOC tile, or error banner). |
| **L22** | Active | **Settings Save** probes Modbus (A15 pattern): atomic validation, sets `marstek_active=1` on success, `0` + dismissible modal on fail. |

---

## 1. General — Data, Storage, Infrastructure & Software Architecture (`Q1.x` — Locked)

### Q1.1 — High-speed 1 s DB separation & backup *(Revises `L10`)*
* **Status:** `Decided`
* **Question / Context:** During the 2-week B1 soak (and beyond), we gather 1-second Marstek telemetry. Should this high-frequency data be isolated in a dedicated SQLite DB file so `meter_history.db` is not compromised?
* **Decision:**
  * Store 1 s raw Marstek telemetry in a **separate SQLite file (`marstek_raw.db`)** with a **rolling 30-day retention window** (min 2 weeks, max 1 month) using **15–30 s RAM-batched commits** to minimize NAS IOPS.
  * **Daily backup lock:** `backup/power_db_backup.sh` / `db_backup.py` must back up `marstek_raw.db` daily alongside `meter_history.db`.
  * Permanent post-B2 storage matches the existing warehouse spine in `meter_history.db` (already in SQLite WAL mode): **1-minute** rows (for `index.php` pulse & `Balance`) and **5-minute** rollups in `history_5min` (+ `daily_history` / `monthly_history`).

### Q1.2 — SD card wear vs. USB stick for DB and logs
* **Status:** `Closed (N/A)`
* **Question / Context:** Is a USB stick useful to reduce SD card degradation?
* **Decision:** Not applicable — both hosts (`be90` and `sofie`) run on **Synology NAS**, not Raspberry Pi SD cards. Write optimization is handled by the 15–30 s batched commits in `Q1.1`.

### Q1.3 — B2 control loop architecture & fail-safe fallback
* **Status:** `Decided`
* **Question / Context:** How should the `/marstek` policy engine own Modbus control after B1, and how should it fail safely if the Synology NAS reboots?
* **Decision:** **Option A — Hybrid Override.** Keep the Marstek in native **Auto (P1 zero-sum)** as its safe default baseline, and push Modbus overrides only during active policy windows (heavy-load prep, peak guard, LFP calibration). Both sites (`be90`, `sofie`) run 1 Marstek unit, and reverting to native zero-summing on host crash is the desired fail-safe.
  * *Hardware Gate:* Verify clean Auto↔Modbus handoff and check for an internal Modbus watchdog timeout during the B1 hardware probe (folded into Section 6 Operator Checklist).

### Q1.4 — Homepower ↔ `/marstek` boundary contract *(formerly `Q7`)*
* **Status:** `Decided`
* **Question / Context:** How do the integrated `/marstek` PHP pages communicate user commands (*"Sauna in 2 h"*, *"Cancel override"*) to the Python Modbus daemon?
* **Decision:** **Option 1 — SQLite intent table (`marstek_intent` in `meter_history.db`).**
  * The Python daemon is the **sole Modbus TCP owner** (PHP never opens Modbus sockets directly, except via the existing `integration_probes.py` Save-probe pattern).
  * PHP reads live battery state from SQLite and writes stateful intents to `marstek_intent`; the Python daemon picks them up on its next 1–2 s tick and writes back `status` / `applied_at`. Survives reboots cleanly with zero extra HTTP ports on Synology.

### Q1.5 — Solar forecast & dynamic tariffs
* **Status:** `Decided`
* **Question / Context:** Do we need dynamic 15-min tariffs and a next-day solar forecast in B2, and is monthly `Expected generation (kWh)` sufficient?
* **Decision:**
  * **Dynamic 15-min tariffs:** Dropped from B2 (neither `be90` nor `sofie` has a 15-min dynamic contract; defer to B3+ if ever needed).
  * **Solar forecast:** Kept in B2 (e.g., to decide whether to wait for afternoon sun before a sauna). Add **Location (`lat`/`lon`)** to homepower Settings and fetch next-day hourly solar radiation from **Open-Meteo** (free, no API key), scaled by each site's existing monthly `Expected generation (kWh)` baseline — no panel count, tilt, or azimuth needed.

---

## 2. General — Electrical & Multi-Tenant Defaults (`Q2.x` — Locked)

### Q2.1 — Phase selection for Marstek connection
* **Status:** `Decided`
* **Question / Context:** Does it matter which phase (L1/L2/L3) the single-phase Marstek is connected to? Should it match a 1-phase solar inverter's phase, and if a user has a 3-phase inverter, should it be placed on the phase with the highest load?
* **Decision:** Document as the multi-tenant installation guideline:
  * **1-phase PV inverter:** Connect the Marstek to the **same phase** as the PV inverter (reduces local 253 V voltage rise on sunny afternoons).
  * **3-phase PV inverter:** Connect to the **highest-load phase** (reduces peak current through the main breaker).
  * Explicitly note that **any existing dedicated 16 A / 20 A circuit works identically for Fluvius billing and ROI** (3-phase algebraic summing); users do not need to rewire solely to switch phases.

### Q2.2 — Universal default policy for multi-tenant sites
* **Status:** `Decided`
* **Question / Context:** Is there a sensible "fits-all" default policy for all users—for example, targeting a maximum net load of `150 W` (summarized across all 3 phases) rather than strict `0 W` zero-summing?
* **Decision:** Keep native **Auto (0 W zero-sum)** as the universal default for all sites. Do **not** use a `150 W` net grid offset — it would break `Q1.3` Option A (Hybrid Override) and sacrifice ~€175–€200/year in solar self-consumption.

### Q2.3 — Multi-tenant tariff & feature flags
* **Status:** `Decided`
* **Question / Context:** How should Settings cleanly separate sites with different profiles (e.g., single-tariff + 9 kW sauna vs. no sauna) so the same codebase deploys cleanly to `be90`, `sofie`, and future users?
* **Decision:** Use capability-based feature flags in `app_settings` (all active policies default to `0` / off on a fresh install; zero site-specific hardcoding):
  * `marstek_policy_mode`: `observe` (B1) | `auto_hybrid` (B2)
  * `marstek_peak_guard_enabled` (`0`/`1`) + `marstek_peak_target_w` + `marstek_peak_reserve_soc_pct` (`Q3.1`)
  * `marstek_heavy_load_enabled` (`0`/`1`) + `marstek_heavy_load_name` (user-configurable label, e.g., `"Sauna"`) + `marstek_heavy_load_w` (configurable power in W, e.g., `9000`)
  * `marstek_solar_forecast_enabled` (`0`/`1`) (uses `site_lat` / `site_lon`)

---

## 3. Scenario 1 — Solar Self-Consumption & Standby (`Q3.x` — Locked)

### Q3.1 — 5 kWh capacity priority: Peak shaving vs. immediate zero-sum
* **Status:** `Decided`
* **Question / Context:** With "only" ~4.5–5 kWh of usable capacity, is it better to reserve stored power for peak shaving rather than immediately zero-summing as soon as the battery has charge?
* **Decision:** **Immediate zero-sum by default**, with a user-configurable **`marstek_peak_reserve_soc_pct`** option in homepower Settings (default `0%` on heavy-load sites like `be90`, optional `15–20%` on sites like `sofie` to hold ~0.8–1.0 kWh for unexpected 15-minute peaks).

### Q3.2 — Solar forecast scaling & confidence
* **Status:** `Decided`
* **Question / Context:** Building on `Q1.5` (Open-Meteo radiation + existing monthly expected kWh), how should B2 translate tomorrow's forecast into actionable tiers for standby vs. heavy-load prep decisions?
* **Decision:** Fetch hourly `shortwave_radiation` (W/m²) from Open-Meteo once nightly (with optional 10:00 refresh) and scale using each site's existing monthly `Expected generation (kWh)` / irradiance baseline. Compare estimated remaining solar (`est_remaining_kwh`) against needed battery charge (`needed_kwh`) using 3 tiers:
  * **High (`est ≥ 1.3 × needed`):** Wait for solar; do not grid-charge.
  * **Medium (`0.6 × needed ≤ est < 1.3 × needed`):** Delay grid-charge until the final lead window, then top up only the actual shortfall.
  * **Low (`est < 0.6 × needed`):** Dark day; allow early throttled pre-charge without waiting for sun.

### Q3.3 — Low-load deadband & LFP BMS calibration
* **Status:** `Decided`
* **Question / Context:** Should B2 enforce a low-wattage deadband to avoid inefficient inverter toggling at tiny loads, and how should it handle periodic 100% SOC calibration during dark winter weeks?
* **Decision:**
  * **Low-load deadband:** Skipped — rely on Marstek's native `Auto` firmware (both `be90` and `sofie` draw 220–333 W overnight, well above the inefficient zone).
  * **LFP BMS calibration (Option A — Automatic):** Track `last_100pct_soc_ts` in SQLite. If `> 30 days` (configurable) pass without hitting 100% SOC, B2 automatically triggers a single throttled grid-charge (e.g., `1,000 W` so it never creates a *kwartierpiek*) to 100% + 1–2 h cell-balancing hold, then returns to `Auto`.

---

## 4. Scenario 2 — Peak Shaving & Heavy Load / Sauna (`Q4.x`)

### Q4.1 — Shaving 3 kW peaks when a heavy load (e.g., 9 kW sauna) sets the monthly floor
* **Status:** `Open`
* **Question / Context:** Is there any value in shaving a 3 kW household peak when a weekly 9 kW heavy load (`marstek_heavy_load_w`) will always result in at least a `6.5 kW` (+ standby) monthly *kwartierpiek* (`9 kW − 2.5 kW`) anyway?
* **Decision:** `TBD`

### Q4.2 — Heavy-load prep ("Sauna Mode") button behavior
* **Status:** `Open`
* **Question / Context:** In the `/marstek` UI, there will be a configurable heavy-load prep button (labeled via `marstek_heavy_load_name`, e.g., *"I want to take a Sauna in 1 hr / 2 hrs / this evening / tomorrow"*). What exact charge, hold, and discharge state machine should run for each lead time (factoring in Open-Meteo afternoon solar)?
* **Decision:** `TBD`

### Q4.3 — Dynamic monthly peak ceiling & pre-charge throttling
* **Status:** `Open`
* **Question / Context:** Should the peak-shaving target automatically track the highest 15-minute peak *already recorded in the current calendar month* (or `marstek_heavy_load_w − 2,500 W + standby`), and how should pre-charging throttle itself so grid-charging never creates a new monthly peak?
* **Decision:** `TBD`

---

## 5. Scenario 3 — Tariffs & Grid-Charging (`Q5.x`)

### Q5.1 — Single-tariff reality (Bolt Plenty Variabel Online)
* **Status:** `Open`
* **Question / Context:** With a single flat tariff (no day/night split, per the Bolt Plenty Variabel Online tariff card), is charging the battery from the grid at night to release during the day useless—or net money-losing due to round-trip conversion losses?
* **Decision:** `TBD`

### Q5.2 — Low-power grid trickle-charging (e.g., 500 W) when idle
* **Status:** `Open`
* **Question / Context:** When there is no significant household load and no solar production, is it a good idea to charge the battery from the grid at ~500 W so power is available for peak shaving or night zero-summing?
* **Decision:** `TBD`

### Q5.3 — Future-proofing for dynamic quarter-hourly contracts
* **Status:** `Open`
* **Question / Context:** Since 15-min tariffs are deferred out of B2 (`Q1.5`), should B2 still keep its policy state machine modular enough to plug in a dynamic tariff module in B3+ without refactoring?
* **Decision:** `TBD`

---

## 6. B1 — S6 Observe (Telemetry, Graphs, Operator Checklist & DoD)

**Status:** Kickoff **locked** (awaiting `implement` / `patch` + hardware Modbus probe).  
**Size:** L · **Depends on:** Venus on LAN + Ethernet Modbus; HomeWizard Local API for Marstek zero-sum. Not blocked by W1.

### Summary & Locked Scope
* **Observe Only (`L9`, `L16`):** Read Marstek over Modbus TCP, store telemetry, and render graphs. Zero charge/discharge setpoints written by our code in B1. Marstek runs in native **Auto (P1 zero-sum)** mode—not Marstek AI—for the ~2-week soak.
* **Granularity & Storage (`L10`, `L15`, `Q1.1`):** Store **1-second** samples (`power_w`, `soc_pct`, mode/status, timestamp) in `marstek_raw.db` (30-day rolling, 15–30 s batched commits, daily backup included); fall back to **5 s** only if probe proves 1 s unsustainable. Homepower charts derive 1-min pulse / 5-min history in `meter_history.db`.
* **Firmware & Probe (`L13`, `Q1.3`):** Upgrade Venus to latest firmware on arrival, probe Modbus registers, and verify Auto↔Modbus handoff + watchdog timeout behavior before locking B2 control assumptions.
* **`/marstek` in B1 (`L20`):** Light status page only (live SOC, live W with L6 sign, link OK/fail, link to Settings). No history charts; no policy controls.

### Graph Inventory (`L19` — Homepower Pages Only, When Configured & Active)

| ID | What | Where | Notes |
| :--- | :--- | :--- | :--- |
| **G1** | **Battery power** (bipolar W) | `index.php` 2 h pulse | Beside Exchange / extra series; same refresh as P1 |
| **G2** | **Battery power** (bipolar W) | `analytics.php` explorer | All presets + **Today** day pan; mixed 1-min/5-min rule V |
| **G3** | **SOC %** | `index.php` tile / pulse | When Marstek active |
| **G4** | **SOC %** | `analytics.php` | Secondary axis or companion series |
| **G5** | **Balance** bands with battery | `index.php` + `analytics.php` `view=balance` | House load = `solar + grid_net − battery_w` (`L6`) |
| **G6** | Exchange / Classic / Phases | Existing views | Unchanged when no battery; battery is **extra**, not a fake phase |
| **G7** | **Charge / discharge kWh** | `summary.php` | Period bars (week/month/year/all-years) |
| **G8** | **Charge / discharge rankings** | `topn.php` | Highest charge/discharge days (and months if data allows) |
| **G9** | Live SOC / W / link status | Settings probe (`L22`) + homepage error banner | Banner only when configured-but-inactive (`L21`) |

### Operator Checklist — Hardware, Network & Soak *(Merged from `operator-b1-marstek.md`)*

**1. Electrical & Placement**
- [ ] Dedicated circuit / breaker **16 A** (or 20 A) — unlocks **2,500 W** (no shared socket / 800 W limit). Recommended phase (`Q2.1`): same phase as 1-phase PV inverter (e.g., L1 on `be90`), or highest-load phase if 3-phase PV (any existing dedicated circuit works identically for Fluvius billing)
- [ ] Installed **indoors**, ideally **> 15 °C** (LFP charging throttles in cold)
- [ ] Two people for physical placement (~63–65 kg, no wheels)

**2. Network (Required for B1)**
- [ ] **Wired Ethernet (RJ45)** from Marstek to local LAN switch/router
- [ ] Assign a **static IP** (DHCP reservation on router or static IP on device)
- [ ] Verify **Synology** reaches `Marstek-IP:502` (Modbus TCP); no port-forwarding to the internet

**3. Marstek App — Initial Setup & Firmware Gate**
- [ ] Commission device per Marstek manual and **update firmware to latest version** (before locking Modbus register map)
- [ ] Meter / CT: select **P1 Meter**, enter **HomeWizard P1 IP**, save (ensure P1 Local API is enabled)
- [ ] Phase mode: **Three-phase / Total Sum** · Max power: **2,500 W**
- [ ] Operating mode: **Auto** (self-consumption / P1 zero-sum) — **not** Marstek AI tariff mode
- [ ] Keep Open API / UDP (port 30000) **disabled** to avoid P1/Modbus conflicts
- [ ] **B2 Hardware Gate (`Q1.3`):** During initial Modbus probe, verify that releasing a Modbus override cleanly reverts the battery to native **Auto (P1 zero-sum)** and document whether the firmware has an internal Modbus watchdog timeout if Synology disconnects mid-override

**4. Administration (Belgium / Flanders)**
- [ ] Register within **30 days** on **Mijn Fluvius** (decentralized storage **2.5 kW**, Synergrid C10/26)
- [ ] Notify **fire insurer** (*brandverzekeraar*) by email

**5. B1 Software Go-Live & 2-Week Soak**
- [ ] Enter Marstek IP in **homepower Settings** (Save probe green) and verify `/marstek` status page
- [ ] Leave Marstek in **Auto** during the ~2-week soak (no AI, no manual force-charge unless needed)
- [ ] Verify 1 s logging, graphs (`G1–G9`), and note anomalies (empty evening battery, peaks, link drops)

### Open B1 Implementation Questions (`Q6.x`)

* **Q6.1 — Marstek table names/schema** *(defer to implement):* Exact table names/columns in `marstek_raw.db` (1 s) and `meter_history.db` (1-min/5-min rollups + `marstek_intent`).
* **Q6.2 — Repo folder name for `/marstek`** *(defer to implement):* Directory name inside `homepower_dashboard`.
* **Q6.3 — Modbus Unit ID** *(defer to probe):* Default `1`; verify on hardware.
* **Q6.4 — Modbus register map** *(defer to probe):* Lock exact registers after firmware upgrade + live probe.

### B1 Soak Baselines to Extract (Input for B2)
1. **Empirical Round-Trip Efficiency (`RTE %`):** Low-load standby (200–350 W) vs. high-load bursts (2,000–2,500 W).
2. **Native Zero-Sum Reaction Lag:** Latency (seconds) between P1 `grid_net` changes and Marstek `power_w` response, plus HomeWizard P1 double-polling stability (keep Synology P1 poll ≥ 2 s).
3. **Nightly Standby Consumption (`22:00–07:00`):** kWh distribution per site (`be90` vs. `sofie`).
4. **Monthly *Kwartierpiek* Baseline:** Running 15-minute averages and heavy-appliance/sauna signatures.

### B1 Definition of Done (DoD)
- [ ] **1 s** Marstek samples stored in `marstek_raw.db` (30-day rolling, 15–30 s batched commits, included in daily backup); survive reboot; configurable Marstek IP/unit in Settings
- [ ] Settings Save probes Marstek (`L22` / A15); `marstek_active` chip + modal + homepage banner behaviour match P1/WebBox
- [ ] Probe path + firmware note + Auto↔Modbus handoff/watchdog check documented after first hardware smoke
- [ ] Index + analytics Battery series (charge positive); SOC visible; Balance + summary/topn per `L19`
- [ ] `/marstek` status page (`L20`): live SOC, live W, link OK/fail, Settings link; same admin unlock (`L18`); no history charts; no control
- [ ] Not configured → power UI identical to today (`L21`)
- [ ] Works with config on `be90` (DS723) and `sofie` (no hard-coded plant IPs in code)
- [ ] No policy/control writes in B1; operator leaves Marstek in **Auto** (not AI) for soak
- [ ] Product docs (`architecture.md` / deploy) updated on ship; Last DoD audit

### Out of Scope (B1)
* Modbus force-charge / force-discharge / schedule UI (→ **B2**)
* Euro / ROI scoring as a product feature (→ **B3+**)
* Replacing Marstek↔P1 zero-sum link (Marstek keeps talking to HomeWizard Local API)

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.
* **Dynamic 15-Min Tariff Arbitrage:** Optional module if a site switches to a quarter-hourly dynamic contract.
* **Multi-Battery Orchestration:** Coordinated Modbus dispatch across 2+ Venus units per site.