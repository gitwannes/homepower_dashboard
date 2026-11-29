# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1** kickoff locked (ready for `implement` / `patch`). **B2+** in **Plan Mode** (architecture & policy questions open below; queued after W1).  
**Last updated:** 2026-11-29  
**Pointers:** Operator checklist (NL): [`docs/operator-b1-marstek.md`](../operator-b1-marstek.md) · Site install context: `C:\data\OneDrive\_immo\Borsbeekhuis\04-werken\thuisbatterij\thuisbatterij.md`

---

## Index

- [0. Architectural Context & Active Locks](#0-architectural-context--active-locks)
- [1. General — Data, Storage, Infrastructure & Software Architecture (Q1.x)](#1-general--data-storage-infrastructure--software-architecture-q1x)
- [2. General — Electrical & Multi-Tenant Defaults (Q2.x)](#2-general--electrical--multi-tenant-defaults-q2x)
- [3. Scenario 1 — Solar Self-Consumption & Standby (Q3.x)](#3-scenario-1--solar-self-consumption--standby-q3x)
- [4. Scenario 2 — Peak Shaving & 9 kW Sauna (Q4.x)](#4-scenario-2--peak-shaving--9-kw-sauna-q4x)
- [5. Scenario 3 — Tariffs & Grid-Charging (Q5.x)](#5-scenario-3--tariffs--grid-charging-q5x)
- [6. B1 — S6 Observe (Telemetry, Graphs & Checklist)](#6-b1--s6-observe-telemetry-graphs--checklist)
- [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1` (Observe) → `W1` (Weather/Tariffs) → `B2` (Policy Engine) → `B3+` (Euro/ROI) → `Ops9` → `Ops7`.

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | Kickoff locked | S6 observe: 2-week soak reading Marstek Modbus telemetry (1 s) → G1–G9 graphs + `/marstek` status page. No policy writes. |
| **B2** | Plan mode (queued) | Own policy engine UI at `/marstek` + Modbus control + contract with homepower. Starts after B1 soak + **W1**. |
| **B3+** | Queued | Euro / ROI scoring, dry-run backtesting, multi-battery orchestration. |

### Active Cross-Cutting Locks (Apply to B1 & B2+)

| ID | Status | Lock |
| :--- | :--- | :--- |
| **L3** | Active | **Same git repo** (`homepower_dashboard`). Engine code lives in a separate folder and is served at URL path **`/marstek`**. |
| **L4** | Active | After S6, policy owner = **own local engine** via Modbus TCP (not Marstek cloud AI as source of truth). |
| **L5** | Active | Engine has its own UI at **`/marstek`**, reads device config from **homepower Settings** (`app_settings` / `settings.php`). History/charts remain in homepower. |
| **L6** | Active | Graph sign convention everywhere: **battery charge = positive (+)**, **discharge = negative (−)**. |
| **L8** | Active | **Multi-tenant product goal:** user-configurable and deployable to any site with HomeWizard P1 + Marstek (e.g., **DS723** and **Sofie**; no hardcoded site values). |
| **L10** | **Reopened** | Same SQLite file (`meter_history.db`) for 1 s Marstek telemetry — **reopened for review in `Q1.1`**. |
| **L17** | Active | Marstek IP, unit ID, and active/probe flags are configured in **homepower Settings** (same pattern as P1 / SMA). |
| **L18** | Active | `/marstek` uses the same **power admin unlock** as homepower Settings (no separate password). |
| **L21** | Active | When Marstek is **not configured / inactive**, homepower UI remains identical to today (no battery series, SOC tile, or error banner). |
| **L22** | Active | **Settings Save** probes Modbus (A15 pattern): atomic validation, sets `marstek_active=1` on success, `0` + dismissible modal on fail. |

---

## 1. General — Data, Storage, Infrastructure & Software Architecture (`Q1.x`)

### Q1.1 — High-speed 1 s DB separation *(Reopens `L10`)*
* **Status:** `Reopened`
* **Question / Context:** During the 2-week B1 soak (and beyond), we gather 1-second Marstek telemetry. Should this high-frequency data be isolated in a dedicated SQLite DB file so the main `meter_history.db` is not compromised by write contention, bloat, or corruption risk?
* **Decision:** `TBD`

### Q1.2 — SD card wear vs. USB stick for DB and logs
* **Status:** `Open`
* **Question / Context:** Currently the host runs on an SD card with `log2ram`. With 1 s battery telemetry added, is it useful to plug in a USB stick (or external SSD) for the database and logs to further reduce SD card degradation?
* **Decision:** `TBD`

### Q1.3 — B2 control loop architecture & fail-safe fallback
* **Status:** `Open`
* **Question / Context:** How should the `/marstek` policy engine own Modbus control after B1?
  * *Option A (Hybrid Override):* Keep Marstek in native Auto (P1 zero-sum) as safe baseline; push Modbus overrides only during active policy windows (sauna, peak guard, tariff charge/hold).
  * *Option B (Full Local Control Loop):* Engine reads P1 from DB and writes target W every 2–5 s over Modbus TCP (requires hardware watchdog fallback if host reboots).
  * *Option C (Schedule-Slot Writer):* Write hourly time-of-use registers to the battery.
* **Decision:** `TBD`

### Q1.4 — Homepower ↔ `/marstek` boundary contract *(formerly `Q7`)*
* **Status:** `Open`
* **Question / Context:** What is the exact data/API contract between the homepower dashboard and the `/marstek` engine (shared SQLite read/write boundaries, live status polling, and Settings reload triggers)?
* **Decision:** `TBD`

### Q1.5 — W1 dynamic price feed & solar forecast ingestion
* **Status:** `Open`
* **Question / Context:** Should day-ahead EPEX Belgium prices and solar forecasts be ingested and cached by **W1** into the shared DB so B2 can immediately use them (and run dry-run simulations against B1 traces)?
* **Decision:** `TBD`

---

## 2. General — Electrical & Multi-Tenant Defaults (`Q2.x`)

### Q2.1 — Phase selection for Marstek connection
* **Status:** `Open`
* **Question / Context:** Does it matter which phase (L1/L2/L3) the single-phase Marstek is connected to? Should it match a 1-phase solar inverter's phase, and if a user has a 3-phase inverter, should it be placed on the phase with the highest load?
* **Decision:** `TBD`

### Q2.2 — Universal default policy for multi-tenant sites
* **Status:** `Open`
* **Question / Context:** Is there a sensible "fits-all" default policy for all users—for example, targeting a maximum net load of `150 W` (summarized across all 3 phases) rather than strict `0 W` zero-summing?
* **Decision:** `TBD`

### Q2.3 — Multi-tenant tariff & feature flags
* **Status:** `Open`
* **Question / Context:** How should Settings cleanly separate sites with different profiles (e.g., single-tariff + 9 kW sauna vs. dynamic-tariff + no sauna) so the same codebase deploys cleanly to DS723, Sofie, and future users?
* **Decision:** `TBD`

---

## 3. Scenario 1 — Solar Self-Consumption & Standby (`Q3.x`)

### Q3.1 — 5 kWh capacity priority: Peak shaving vs. immediate zero-sum
* **Status:** `Open`
* **Question / Context:** With "only" ~4.5–5 kWh of usable capacity, is it better to reserve stored power for peak shaving rather than immediately zero-summing as soon as the battery has charge?
* **Decision:** `TBD`

### Q3.2 — Solar forecast & plant profile
* **Status:** `Open`
* **Question / Context:** When checking expected next-day solar production at night as input for battery policies, do we need a detailed panel profile (panel count, yield, orientation, slope — already present on the Settings page), or is a simpler forecast model sufficient?
* **Decision:** `TBD`

### Q3.3 — Low-load deadband & LFP BMS calibration
* **Status:** `Open`
* **Question / Context:** Should B2 enforce a low-wattage deadband to avoid inefficient inverter toggling at tiny loads, and how should it handle periodic 100% SOC calibration during dark winter weeks?
* **Decision:** `TBD`

---

## 4. Scenario 2 — Peak Shaving & 9 kW Sauna (`Q4.x`)

### Q4.1 — Shaving 3 kW peaks when a 9 kW sauna sets the monthly floor
* **Status:** `Open`
* **Question / Context:** Is there any value in shaving a 3 kW household peak when a weekly 9 kW sauna will always result in at least a `6.5 kW` (+ standby) monthly *kwartierpiek* (`9 kW − 2.5 kW`) anyway?
* **Decision:** `TBD`

### Q4.2 — "Sauna Mode" button behavior
* **Status:** `Open`
* **Question / Context:** In the `/marstek` UI, there will be a button: *"I want to take a sauna in 1 hr / 2 hrs / this evening / tomorrow"*. What exact charge, hold, and discharge state machine should run for each lead time?
* **Decision:** `TBD`

### Q4.3 — Dynamic monthly peak ceiling & pre-charge throttling
* **Status:** `Open`
* **Question / Context:** Should the peak-shaving target automatically track the highest 15-minute peak *already recorded in the current calendar month*, and how should pre-charging throttle itself so grid-charging never creates a new monthly peak?
* **Decision:** `TBD`

---

## 5. Scenario 3 — Tariffs & Grid-Charging (`Q5.x`)

### Q5.1 — Single-tariff reality (Bolt Plenty Variabel Online)
* **Status:** `Open`
* **Question / Context:** With a single flat tariff (no day/night split, per the attached Bolt Plenty Variabel Online tariff card), is charging the battery from the grid at night to release during the day useless—or net money-losing due to round-trip conversion losses?
* **Decision:** `TBD`

### Q5.2 — Low-power grid trickle-charging (e.g., 500 W) when idle
* **Status:** `Open`
* **Question / Context:** When there is no significant household load and no solar production, is it a good idea to charge the battery from the grid at ~500 W so power is available for peak shaving or night zero-summing?
* **Decision:** `TBD`

### Q5.3 — Future-proofing for dynamic quarter-hourly contracts
* **Status:** `Open`
* **Question / Context:** Should B2 still include a dormant "Dynamic Tariff Arbitrage" module (disabled by default on single-tariff sites) so any tenant can enable it immediately if they switch to a quarter-hourly dynamic contract?
* **Decision:** `TBD`

---

## 6. B1 — S6 Observe (Telemetry, Graphs & Checklist)

**Status:** Kickoff **locked** (awaiting `implement` / `patch` + hardware Modbus probe).  
**Size:** L · **Depends on:** Venus on LAN + Ethernet Modbus; HomeWizard Local API for Marstek zero-sum. Not blocked by W1.

### Summary & Locked Scope
* **Observe Only (`L9`, `L16`):** Read Marstek over Modbus TCP, store telemetry, and render graphs. Zero charge/discharge setpoints written by our code in B1. Marstek runs in native **Auto (P1 zero-sum)** mode—not Marstek AI—for the ~2-week soak.
* **Granularity (`L15`):** Store **1-second** samples (`power_w`, `soc_pct`, mode/status, timestamp); fall back to **5 s** only if probe proves 1 s unsustainable (never 1 min as raw SoT). Homepower charts derive 1-min pulse / 5-min history.
* **Firmware & Probe (`L13`):** Upgrade Venus to latest firmware on arrival and probe Modbus registers before locking the register map.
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

### Open B1 Implementation Questions (`Q6.x`)

* **Q6.1 — Marstek table names/schema** *(formerly `Q9`, defer to implement):* Exact table names and column schema (pending `Q1.1` DB decision).
* **Q6.2 — Repo folder name for `/marstek`** *(formerly `Q10`, defer to implement):* Directory name inside `homepower_dashboard`.
* **Q6.3 — Modbus Unit ID** *(formerly `Q12`, defer to probe):* Default `1`; verify on hardware.
* **Q6.4 — Modbus register map** *(formerly `Q13`, defer to probe):* Lock exact registers after firmware upgrade + live probe.

### B1 Soak Baselines to Extract (Input for B2)
1. **Empirical Round-Trip Efficiency (`RTE %`):** Low-load standby (200–350 W) vs. high-load bursts (2,000–2,500 W).
2. **Native Zero-Sum Reaction Lag:** Latency (seconds) between P1 `grid_net` changes and Marstek `power_w` response, plus HomeWizard P1 double-polling stability.
3. **Nightly Standby Consumption (`22:00–07:00`):** kWh distribution per site (DS723 vs. Sofie).
4. **Monthly *Kwartierpiek* Baseline:** Running 15-minute averages and heavy-appliance/sauna signatures.

### B1 Definition of Done (DoD)
- [ ] **1 s** Marstek samples stored in never-purged table(s); survive reboot; configurable Marstek IP/unit in Settings
- [ ] Settings Save probes Marstek (`L22` / A15); `marstek_active` chip + modal + homepage banner behaviour match P1/WebBox
- [ ] Probe path + firmware note documented after first hardware smoke
- [ ] Index + analytics Battery series (charge positive); SOC visible; Balance + summary/topn per `L19`
- [ ] `/marstek` status page (`L20`): live SOC, live W, link OK/fail, Settings link; same admin unlock (`L18`); no history charts; no control
- [ ] Not configured → power UI identical to today (`L21`)
- [ ] Works with config on DS723 and Sofie (no hard-coded plant IPs in code)
- [ ] No policy/control writes in B1; operator leaves Marstek in **Auto** (not AI) for soak
- [ ] Product docs (`architecture.md` / deploy) updated on ship; Last DoD audit

### Out of Scope (B1)
* Modbus force-charge / force-discharge / schedule UI (→ **B2**)
* Euro / day-ahead optimization scoring as a product feature (→ **B3+**)
* Replacing Marstek↔P1 zero-sum link (Marstek keeps talking to HomeWizard Local API)

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, tariff arbitrage, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s B1 soak traces before enabling live writes.
* **Multi-Battery Orchestration:** Coordinated Modbus dispatch across 2+ Venus units per site.