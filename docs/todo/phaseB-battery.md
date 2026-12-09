# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1**–**B1d** / **B2a**–**B2d** / **B4**–**B6** / **B99** Done. **B2h** (filter UX) / **B2e** / **B2f** / **B2g** open. **B3+** queued. **H5** Parallel.

**Last updated:** 2026-12-09 (**B2d** close-out; triage **B2h**)

**Product reference (observe / graphs):** [`docs/architecture.md`](../architecture.md) § Marstek observe · [`docs/deploy.md`](../deploy.md) (poller + watchdog tasks).

---

## Index

* [0. Architectural Context & Active Locks](#0-architectural-context--active-locks)
* [1. General — Data, Storage, Infrastructure & Software Architecture (Q1.x — Locked)](#1-general--data-storage-infrastructure--software-architecture-q1x--locked)
* [2. General — Electrical & Multi-Tenant Defaults (Q2.x — Locked)](#2-general--electrical--multi-tenant-defaults-q2x--locked)
* [3. Scenario 1 — Solar Self-Consumption & Standby (Q3.x — Locked)](#3-scenario-1--solar-self-consumption--standby-q3x--locked)
* [4. Scenario 2 — Peak Shaving & Heavy Load / Sauna (Q4.x — Locked)](#4-scenario-2--peak-shaving--heavy-load--sauna-q4x--locked)
* [5. Scenario 3 — Tariffs & Grid-Charging (Q5.x — Locked)](#5-scenario-3--tariffs--grid-charging-q5x--locked)
* [6. B1 — Observe (Done)](#6-b1--observe-done)
* [6b. B1b — Remaining graphs (Done)](#6b-b1b--remaining-graphs-done)
* [6c. B1c — Richer `/marstek` live status (Done)](#6c-b1c--richer-marstek-live-status-done)
* [6d. B1c2 — Index hero Battery + chart colors (Done)](#6d-b1c2--index-hero-battery--chart-colors-done)
* [6e. B1d — Warehouse SOC into analytics (Done)](#6e-b1d--warehouse-soc-into-analytics-done)
* [6f. B2a — Modbus force-charge probe CLI (Done)](#6f-b2a--modbus-force-charge-probe-cli-done)
* [6g. B2b — Manual Force-Charge product (Done)](#6g-b2b--manual-force-charge-product-done)
* [6h. B2c — Mode switch + status pane (Done)](#6h-b2c--mode-switch--status-pane-done)
* [6i. B2d — Charge-cycle history table (Done)](#6i-b2d--charge-cycle-history-table-done)
* [6i2. B2h — Charge-cycle filter UX (open, triaged)](#6i2-b2h--charge-cycle-filter-ux-open-triaged)
* [6j. B2e — Policy engine remainder (open)](#6j-b2e--policy-engine-remainder-open)
* [6k. B2f — Discharge probe + watchdog revert (open, triaged)](#6k-b2f--discharge-probe--watchdog-revert-open-triaged)
* [6l. B2g — Budget + peak modes + force-capped submode (open, triaged)](#6l-b2g--budget--peak-modes--force-capped-submode-open-triaged)
* [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)
* [8. B4 — Pack round-trip loss / rendement (Done)](#8-b4--pack-round-trip-loss--rendement-done)
* [9. B5 — Force-charge W steps + Pack rate / endurance (Done)](#9-b5--force-charge-w-steps--pack-rate--endurance-done)
* [10. B6 — Live sliding “now” graph (Done)](#10-b6--live-sliding-now-graph-done)
* [11. B99 — Nav: Battery link, Settings move, Poll now behind lock (Done)](#11-b99--nav-battery-link-settings-move-poll-now-behind-lock-done)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1`–`B1d` / **B2a**–**B2d** / **B4**–**B6** / **B99** / **A30** / **A31** (Done) → **B2h** → **B2f** → `W1` → **B2e** → `W3` → **B2g** → `B3+` → `Ops7`. Parallel: **H5**.

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | **Done** 2026-12-01 | Observe: poller/watchdog, `marstek_raw.db`, dual-write, `/marstek`, index G1/G3/G5/G6/G9. No policy writes. |
| **B1b** | **Done** 2026-12-01 | Analytics G2/G4/G5 + summary G7 + top-n G8; inactive history + `Battery inactive` chip. |
| **B1c** | **Done** 2026-12-01 | Rich `/marstek` + collapsed 1 s graph (Battery / P1 grid / SOC). |
| **B1c2** | **Done** 2026-12-01 | Index hero equation + share bars + fixed role palette. |
| **B1d** | **Done** 2026-12-03 | Logger snap upsert + analytics/index SOC paint. Product: [`architecture.md`](../architecture.md) § Marstek observe. |
| **B2a** | **Done** 2026-12-06 | Probe CLI + dual capture; Q6.4 write map; Q1.3 stays charging. Ops: [`probe_control.md`](../../marstek/probe_control.md). |
| **B2b** | **Done** 2026-12-06 | Force-charge product. Product: [`architecture.md`](../architecture.md) § Marstek · [`deploy.md`](../deploy.md). |
| **B2c** | **Done** 2026-12-07 | `/marstek` mode switch + status/pack/technical restructure; RTE cap; open-day Homepower delta; Work mode in Technical. Product: [`architecture.md`](../architecture.md). |
| **B2d** | **Done** 2026-12-09 | Charge-cycle history + Option D filters + ΔSOC&lt;1%. Product: [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md). |
| **B2h** | open (triaged) | Edit / refine Charge cycles table filters on `/marstek`. Section 6i2. |
| **B2e** | open | Prior **B2** body: Peak Guard / Heavy-Load / BMS cal + remaining Q4.2 states (design locks `Q1`–`Q5` / `Q6.1`–`Q6.2`). |
| **B2f** | open (triaged) | Discharge probe (`42010=2` / `42021`) + watchdog revert on poller death. Section 6k. |
| **B2g** | open (triaged) | Budget + peak modes (Native / Peak shaving: Auto, Sauna prep, Force charge capped). Section 6l. |
| **B3+** | Queued | Euro / ROI scoring, dry-run backtesting. |
| **B4** | **Done** 2026-12-06 | Pack lifetime lost + RTE on `/marstek`. Product: [`architecture.md`](../architecture.md) § Marstek. |
| **B5** | **Done** 2026-12-06 | Force W ±500; Pack %/h + endurance. Product: [`architecture.md`](../architecture.md) § Marstek. |
| **B6** | **Done** 2026-12-06 | Live sliding now on `/marstek`. Product: [`architecture.md`](../architecture.md) § Marstek. |
| **B99** | **Done** 2026-12-07 | Battery header link; Settings to dashboard status bar; Poll now to Settings behind unlock. Product: [`architecture.md`](../architecture.md) (Poll now / Navigation rows). |

### Active Cross-Cutting Locks (Apply to B1 & B2+)

| ID | Status | Lock |
| :--- | :--- | :--- |
| **L3** | Active | **Same git repo** (`homepower_dashboard`). Engine code lives in **`marstek/`** (`Q6.2`) and is served at URL path **`/marstek`** (integrated into the existing PHP app). |
| **L4** | Active | After B1, policy owner = **own local Synology engine** via Modbus TCP (not Marstek cloud AI as source of truth). |
| **L5** | Active | Engine UI at **`/marstek`** reads device config from **homepower Settings** (`app_settings` / `settings.php`). History/charts remain in homepower. |
| **L6** | Active | Graph sign convention everywhere: **battery charge = positive (+)**, **discharge = negative (−)**. |
| **L8** | Active | **Multi-tenant product goal:** user-configurable and deployable to any site with HomeWizard P1 + Marstek (currently **`be90`** / DS723 and **`sofie`**, 1 Marstek each; no hardcoded site values). |
| **L10** | **Revised (`Q1.1`; H3 2026-12-04; B6 2026-12-06)** | High-speed 1 s Marstek telemetry (+ **1 s** P1; ~**5 s** `solar_w`) lives in **`marstek_raw.db`** on a 30-day rolling window (**1 s** flush for Live now). **Backup:** `meter_history` daily (Ops5 **D**/**M**); **`marstek_raw` weekly** (Ops5 **W** / Sunday) — **H3** Q2=D. Permanent **1-min / 5-min** rollups live in `meter_history.db`. |
| **L17** | Active | Marstek IP, unit ID, active/probe flags, site Location (`lat`/`lon`), and B2 policy feature flags (`Q2.3`, `Q3.1`) are configured in **homepower Settings** (same pattern as P1 / SMA). |
| **L18** | Active | `/marstek` uses the same **power admin unlock** as homepower Settings (no separate password). |
| **L21** | Active (B1b revise) | **Never configured / no battery data in range:** hide battery UI. **Index live (G1/G3):** hide when inactive. **History pages (analytics / summary / top-n):** if inactive but warehouse has battery data in range → show series + chip `Battery inactive` (§6b Q8*). |
| **L22** | Active | **Settings Save** probes Modbus (A15 pattern): atomic validation, sets `marstek_active=1` on success, `0` + dismissible modal on fail. |

---

## 1. General — Data, Storage, Infrastructure & Software Architecture (`Q1.x` — Locked)

### Q1.1 — High-speed 1 s DB separation & backup *(Revises `L10`)*
* **Status:** `Decided` (flush/P1 cadence revised **B6** 2026-12-06)
* **Decision:**
  * Store 1 s raw Marstek telemetry (+ **1 s** P1; ~**5 s** `solar_w`) in a **separate SQLite file (`marstek_raw.db`)** with a **rolling 30-day retention window** (min 2 weeks, max 1 month). **B6:** **1 s** flush (was 15–30 s batch) so Live now stays wall-clock tight.
  * **Backup lock (revised H3 2026-12-04):** Ops5 `power_db_backup.sh` — `meter_history.db` on every run (**D**/**M**); `marstek_raw.db` on **weekly W** (Sunday) only. Settings `db_backup.py` encrypted download remains whole-warehouse-oriented (product docs on ship).
  * Permanent post-B2 storage matches the existing warehouse spine in `meter_history.db` (already in SQLite WAL mode): **1-minute** rows (`readings`) and **5-minute** rollups (`history_5min` + `daily_history` / `monthly_history`).

### Q1.2 — SD card wear vs. USB stick for DB and logs
* **Status:** `Closed (N/A)`
* **Decision:** Not applicable — both hosts (`be90` and `sofie`) run on **Synology NAS**, not Raspberry Pi SD cards. Write optimization is handled by the 15–30 s batched commits in `Q1.1`.

### Q1.3 — B2 control loop architecture & fail-safe fallback
* **Status:** `Decided`
* **Decision:** **Option A — Hybrid Override.** Keep the Marstek in native **Self Consumption (P1 zero-sum)** as its safe default baseline, and push Modbus overrides only during active policy windows (heavy-load prep, peak guard, LFP calibration). Both sites (`be90`, `sofie`) run 1 Marstek unit, and reverting to native zero-summing on host crash is the desired fail-safe.
  * *Hardware Gate:* Verify clean Self Consumption↔Modbus handoff and check for an internal Modbus watchdog timeout during the B1 hardware probe (see §6 Carry into B2).

### Q1.4 — Homepower ↔ `/marstek` boundary contract *(formerly `Q7`)*
* **Status:** `Decided`
* **Decision:** **Option 1 — SQLite intent table (`marstek_intent` in `meter_history.db`).**
  * The Python daemon is the **sole Modbus TCP owner** (PHP never opens Modbus sockets directly, except via the existing `integration_probes.py` Save-probe pattern).
  * PHP reads live battery state from SQLite and writes stateful intents to `marstek_intent`; the Python daemon picks them up on its next 1–2 s tick and writes back `status` / `applied_at`. Survives reboots cleanly with zero extra HTTP ports on Synology.

### Q1.5 — Solar forecast & dynamic tariffs
* **Status:** `Decided`
* **Decision:**
  * **Dynamic 15-min tariffs:** Dropped from B2 (neither `be90` nor `sofie` has a 15-min dynamic contract).
  * **Solar forecast:** Kept in B2 (e.g., to decide whether to wait for afternoon sun before a sauna). Add **Location (`lat`/`lon`)** to homepower Settings and fetch next-day hourly solar radiation from **Open-Meteo** (free, no API key), scaled by each site's existing monthly `Expected generation (kWh)` baseline — no panel count, tilt, or azimuth needed.

---

## 2. General — Electrical & Multi-Tenant Defaults (`Q2.x` — Locked)

### Q2.1 — Phase selection for Marstek connection
* **Status:** `Decided`
* **Decision:** Document as the multi-tenant installation guideline:
  * **1-phase PV inverter:** Connect the Marstek to the **same phase** as the PV inverter (reduces local 253 V voltage rise on sunny afternoons).
  * **3-phase PV inverter:** Connect to the **highest-load phase** (reduces peak current through the main breaker).
  * Explicitly note that **any existing dedicated 16 A / 20 A circuit works identically for Fluvius billing and ROI** (3-phase algebraic summing); users do not need to rewire solely to switch phases.

### Q2.2 — Universal default policy for multi-tenant sites
* **Status:** `Decided`
* **Decision:** Keep native **Self Consumption (0 W zero-sum)** as the universal default for all sites. Do **not** use a `150 W` net grid offset — it would break `Q1.3` Option A (Hybrid Override) and sacrifice ~€175–€200/year in solar self-consumption.

### Q2.3 — Multi-tenant tariff & feature flags
* **Status:** `Decided`
* **Decision:** Use capability-based feature flags in `app_settings` (all active policies default to `0` / off on a fresh install; zero site-specific hardcoding):
  * `marstek_policy_mode`: `observe` (B1) | `auto_hybrid` (B2)
  * `marstek_peak_guard_enabled` (`0`/`1`) + `marstek_peak_target_w` + `marstek_peak_reserve_soc_pct` (`Q3.1`)
  * `marstek_heavy_load_enabled` (`0`/`1`) + `marstek_heavy_load_name` (user-configurable label, e.g., `"Sauna"`) + `marstek_heavy_load_w` (configurable power in W, e.g., `9000`)
  * `marstek_solar_forecast_enabled` (`0`/`1`) (uses `site_lat` / `site_lon`)

---

## 3. Scenario 1 — Solar Self-Consumption & Standby (`Q3.x` — Locked)

### Q3.1 — 5 kWh capacity priority: Peak shaving vs. immediate zero-sum
* **Status:** `Decided`
* **Hardware Floor (`Venus E 3.0`):** The Marstek App enforces a maximum **88% Depth of Discharge (DoD)**, leaving a mandatory **12% Backup Reserve (`min_soc_pct = 12%`)** — i.e., **~4.5 kWh usable** out of `5.12 kWh` nominal. All B2 SOC/kWh math (`needed_kwh`, `peak_reserve_soc_pct`) must treat **`12%` as empty** (not `0%`).
* **Decision:** **Immediate zero-sum by default**, with a user-configurable **`marstek_peak_reserve_soc_pct`** option in homepower Settings (reserve *above* the 12% hardware floor; default `0%` on heavy-load sites like `be90`, optional `15–20%` on sites like `sofie` to hold ~0.8–1.0 kWh for unexpected 15-minute peaks).

### Q3.2 — Solar forecast scaling & confidence
* **Status:** `Decided`
* **Decision:** Fetch hourly `shortwave_radiation` (W/m²) from Open-Meteo once nightly (with optional 10:00 refresh) and scale using each site's existing monthly `Expected generation (kWh)` / irradiance baseline. Compute `needed_kwh` from current SOC to `target_soc` using the `5.12 kWh` pack / `12%` floor (`~4.5 kWh` usable span), and compare `est_remaining_kwh` against `needed_kwh` using 3 tiers:
  * **High (`est ≥ 1.3 × needed`):** Wait for solar; do not grid-charge.
  * **Medium (`0.6 × needed ≤ est < 1.3 × needed`):** Delay grid-charge until the final lead window, then top up only the actual shortfall.
  * **Low (`est < 0.6 × needed`):** Dark day; allow early throttled pre-charge without waiting for sun.

### Q3.3 — Low-load deadband & LFP BMS calibration
* **Status:** `Decided`
* **Decision:**
  * **Low-load deadband:** Skipped — rely on Marstek's native `Self Consumption` firmware (both `be90` and `sofie` draw 220–333 W overnight, well above the inefficient zone).
  * **LFP BMS calibration (Option A — Automatic):** Track `last_100pct_soc_ts` in SQLite. If `> 30 days` (configurable) pass without hitting 100% SOC, B2 automatically triggers a single throttled grid-charge (e.g., `1,000 W` so it never creates a *kwartierpiek*) to 100% + 1–2 h cell-balancing hold, then returns to `Self Consumption`.

---

## 4. Scenario 2 — Peak Shaving & Heavy Load / Sauna (`Q4.x` — Locked)

### Q4.1 — Shaving 3 kW peaks when a heavy load (e.g., 9 kW sauna) sets the monthly floor
* **Status:** `Decided`
* **Decision:** Merged with `Q4.3`. Only discharge *existing* SOC above the 12% hardware floor (plus optional `marstek_peak_reserve_soc_pct` from `Q3.1`) to shave peaks; never grid-charge or reserve the bulk of SOC for generic peaks below the site's expected monthly peak ceiling. Heavy-Load Prep (`Q4.2`) and BMS calibration (`Q3.3`) are the sole triggers allowed to grid-charge. Optional `marstek_peak_target_w` floor in Settings (default `2500 W`).

### Q4.2 — Heavy-load prep ("Sauna Mode") button behavior
* **Status:** `Decided`
* **Decision:** Single 4-state engine (**`WAIT_FOR_SOLAR` → `PRE_CHARGE` → `HOLD` → `ACTIVE_SHAVE`**) driven by `target_start_ts` in `marstek_intent`, supporting preset buttons (*In 1 h / In 2 h / Tonight / Tomorrow / Cancel*). Accounts for the **12% hardware SOC floor** (`12% → 100%` ≈ `4.5 kWh` usable).

#### Acronyms & Shorthand
* **SOC:** State of Charge — battery fill percentage (`12%` hardware floor = empty, `100%` = full).
* **P1:** Digital meter P1 port (read via HomeWizard P1 meter) providing live grid import/export power.
* **Modbus (TCP):** Local network protocol (`:502`) used by our Python daemon to read/override the Marstek Venus.
* **ts:** Unix epoch timestamp (seconds), e.g., `target_start_ts` = scheduled heavy-load start time.
* **lead_h:** Dynamic lead-time window (hours) required to charge `needed_kwh` at the throttled charge rate.
* **est_remaining_kwh / needed_kwh:** Open-Meteo estimated remaining solar generation vs. kWh needed to reach `target_soc`.
* **W / kWh:** Watts (instantaneous power) / Kilowatt-hours (energy).
* **Q3.2 / Q4.3:** Locked policy section references in this document.
* **O8 / O9 / O11:** Open-item tracking IDs (dynamic lead window, Peak Guard trigger, and `HOLD` register probe).

#### State Machine Flowchart (Blocks 1–15)

```mermaid
---
config:
  layout: elk
---
flowchart TD
    subgraph S1 ["A. Trigger & Lead Check"]
        direction LR
        IDLE["1. IDLE<br/>Self Consumption +<br/>App Peak Guard"]
        BTN{"2. Heavy-Load<br/>Button"}
        LEAD{"3. Inside<br/>lead_h?"}
        SOC_SHORT{"4. SOC >=<br/>target?"}

        IDLE --> BTN
        BTN -->|"Cancel / Clear"| IDLE
        BTN -->|"Preset"| LEAD
        LEAD -->|"Yes"| SOC_SHORT
    end

    subgraph S2 ["B. Solar Wait & Forecast"]
        direction LR
        WAIT["5. WAIT_FOR_SOLAR<br/>Self Consumption"]
        CHECK_SOC{"6. SOC >=<br/>target?"}
        FORECAST{"7. Solar Forecast<br/>(Open-Meteo)"}
        MED_WIN{"8. now >=<br/>start - lead_h?"}
        LOW_WIN{"9. Low-load or<br/>start - lead_h?"}

        WAIT --> CHECK_SOC
        CHECK_SOC -->|"No"| FORECAST
        FORECAST -->|"High (>= 1.3x)"| WAIT
        FORECAST -->|"Med (0.6-1.3x)"| MED_WIN
        FORECAST -->|"Low (< 0.6x)"| LOW_WIN
        MED_WIN -->|"No"| WAIT
        LOW_WIN -->|"No"| WAIT
    end

    subgraph S3 ["C. Pre-Charge & Hold"]
        direction LR
        PRE_CHARGE["10. PRE_CHARGE<br/>Modbus Force-Charge"]
        PC_CHECK{"11. SOC >= target<br/>OR start?"}
        HOLD["12. HOLD<br/>Modbus Hold +<br/>App Peak Guard"]
        HOLD_CHECK{"13. Start<br/>reached?"}

        PRE_CHARGE --> PC_CHECK
        PC_CHECK -->|"No"| PRE_CHARGE
        PC_CHECK -->|"SOC reached"| HOLD
        HOLD --> HOLD_CHECK
        HOLD_CHECK -->|"No"| HOLD
    end

    subgraph S4 ["D. Active Shave"]
        direction LR
        ACTIVE["14. ACTIVE_SHAVE<br/>Release to Self Consumption"]
        EXP{"15. Elapsed >= duration<br/>OR Done/Cancel?"}

        ACTIVE --> EXP
        EXP -->|"No"| ACTIVE
    end

    %% Cross-band transitions
    LEAD -->|"No"| WAIT
    SOC_SHORT -->|"Yes"| HOLD
    SOC_SHORT -->|"No"| PRE_CHARGE
    CHECK_SOC -->|"Yes"| HOLD
    MED_WIN -->|"Yes"| PRE_CHARGE
    LOW_WIN -->|"Yes"| PRE_CHARGE
    PC_CHECK -->|"Start reached"| ACTIVE
    HOLD_CHECK -->|"Yes"| ACTIVE
    EXP -->|"Yes"| IDLE
```

#### Block-by-Block Reference

| # | Block | Explanation |
| :--- | :--- | :--- |
| **1** | `IDLE` | **Default resting state.** Marstek runs native **Self Consumption (0 W zero-sum)** as the baseline. **Peak Guard (our app's B2 policy engine)** only intervenes via Modbus if a peak reserve (`> 0%`) is held and the current clock-aligned 15-minute ceiling is threatened (`O9`). |
| **2** | `BTN` | User taps a Heavy-Load preset (*In 1 h / 2 h / Tonight / Tomorrow*) or *Cancel / Clear* in `/marstek`, writing `target_start_ts` to `marstek_intent`. |
| **3** | `LEAD` | Checks whether `now` is already inside the dynamic `lead_h` charging window (`O8`), calculated from `needed_kwh` and the throttled charge rate. |
| **4** | `SOC_SHORT` | Short-lead check: if SOC is already `>= target_soc` (e.g., `95%`), skip charging and go to `HOLD`; otherwise start `PRE_CHARGE` immediately. |
| **5** | `WAIT_FOR_SOLAR` | Enough lead time exists. Battery stays in native **Self Consumption** to let solar surplus charge it naturally before using grid power. |
| **6** | `CHECK_SOC` | Checks if the sun has already filled the battery to `target_soc`. If yes, lock the charge in `HOLD`. |
| **7** | `FORECAST` | Compares Open-Meteo `est_remaining_kwh` against `needed_kwh` (`Q3.2`) into three confidence tiers: High (`>= 1.3x`), Medium (`0.6x–1.3x`), or Low (`< 0.6x`). |
| **8** | `MED_WIN` | Medium-sun gate: stays in `WAIT_FOR_SOLAR` until `now >= target_start_ts - lead_h`, then triggers `PRE_CHARGE` for only the remaining shortfall. |
| **9** | `LOW_WIN` | Dark-day gate: triggers `PRE_CHARGE` early as soon as a low-load window opens, or at the latest when `now >= target_start_ts - lead_h`. |
| **10** | `PRE_CHARGE` | **Modbus Force-Charge** via our app's daemon, dynamically throttled to stay within the remaining clock-aligned 15-minute quarter budget (`Q4.3`) so pre-charging never creates a new monthly peak. |
| **11** | `PC_CHECK` | Monitors charge progress. Loops in `PRE_CHARGE` until `SOC >= target_soc` (moves to `HOLD`) or `target_start_ts` arrives (moves straight to `ACTIVE_SHAVE`). |
| **12** | `HOLD` | **Modbus Hold** (exact register semantics gated on hardware probe `O11`) to preserve the charged SOC until the heavy load starts. **Peak Guard (our app's B2 policy engine)** can still override `HOLD` if the monthly 15-minute ceiling is threatened. |
| **13** | `HOLD_CHECK` | Waits until `now >= target_start_ts`, then transitions to `ACTIVE_SHAVE`. |
| **14** | `ACTIVE_SHAVE` | Releases Modbus override back to native **Self Consumption**, allowing the battery to discharge up to `2,500 W` to shave the heavy load. |
| **15** | `EXP` | Stays in `ACTIVE_SHAVE` until the configured duration (e.g., `2–3 h`) elapses or the user taps *Done / Cancel*, then returns to `IDLE`. |

### Q4.3 — Dynamic monthly peak ceiling & pre-charge throttling
* **Status:** `Decided`
* **Decision:**
  * **Peak ceiling:** Compute `effective_peak_target_w = max(2500 W, month_max_15m_w, marstek_peak_target_w)`, automatically resetting on the 1st of each calendar month.
  * **Pre-charge throttling:** Dynamically cap grid-charging at `min(2500, max(0, effective_peak_target_w − house_load_w − safety_margin_w))` so `PRE_CHARGE` or LFP calibration never creates a new monthly *kwartierpiek*.

---

## 5. Scenario 3 — Tariffs & Grid-Charging (`Q5.x` — Locked)

### Q5.1 — Single-tariff reality (Bolt Plenty Variabel Online)
* **Status:** `Decided`
* **Decision:** **No grid-charging for energy shifting** on single-tariff sites (flat tariff + ~18% round-trip conversion loss = net money-losing).

### Q5.2 — Low-power grid trickle-charging (e.g., 500 W) when idle
* **Status:** `Decided`
* **Decision:** **No idle 500 W trickle-charging.** Grid-charging is strictly restricted to **Heavy-Load Prep (`Q4.2`)** and **30-Day LFP BMS Calibration (`Q3.3`)**.

### Q5.3 — Future-proofing for dynamic quarter-hourly contracts
* **Status:** `Decided`
* **Decision:** **No dynamic tariff module for now.** Keep the B2 policy engine focused solely on `Peak Guard` → `Heavy-Load Prep` → `BMS Calibration` → `Self Consumption`.

---

## 6. B1 — Observe (Done)

**Status:** **Done** **2026-12-01** (software ship closed).  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe · [`docs/deploy.md`](../deploy.md) (DSM poller + watchdog).

### Shipped summary
* Observe-only Modbus: `marstek/poller.py` + `marstek/watchdog.sh`; `marstek_raw.db` (1 s + 2 s P1); minute snap → `readings` via logger; Settings probe → `marstek_active`.
* `/marstek` status (SOC/W/link/faults/heartbeat); index battery when active (G1/G3/G5/G6/G9). No policy writes.
* Schema / folder locks: `Q6.1` / `Q6.2` decided. Intent table scaffold present for **B2**.

### Carry into B2 (not closed by B1)
* **Q6.3** Unit ID / **Q6.4** register map live lock; **Q1.3** Self Consumption↔Modbus handoff/watchdog on hardware.
* Operator soak / install checklist (electrical, Fluvius, insurer) and soak baselines (RTE, lag, nightly standby, kwartierpiek) — still operator work while Marstek runs Self Consumption.

### Graphs
Index live battery Done in B1; analytics/summary/top-n → **B1b** (also Done).

---

## 6b. B1b — Remaining graphs (Done)

**Status:** **Done** **2026-12-01**.  
**Product home:** [`docs/architecture.md`](../architecture.md) (analytics / summary / top-n battery behaviour).

### Shipped summary
* **G2/G4/G5:** analytics Battery W + SOC% secondary axis; Balance with battery; Q4 gaps; `Battery inactive` when inactive + history.
* **G7/G8:** summary Battery charge/discharge/net; top-n highest charge + discharge days (months if data).
* **Q8c:** index live unchanged (hide when inactive).

### Verbatim (operator) — intake
> **2026-12-01** — kickoff B1b … → lock answers → `implement` → `close B1 & B1b`

---

## 6c. B1c — Richer `/marstek` live status (Done)

**Status:** **Done** **2026-12-01** (Last DoD close-out).  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe · [`docs/deploy.md`](../deploy.md) (poller/watchdog).

### Shipped (archive)
* Rich `/marstek` (English): pack energy (32105 / 5.12; 12% floor), Charge/Discharge/Hold **±50 W**, flows (`house = solar + grid − battery`), today dual sources, link/health.
* Collapsed **Live 1 s graph** from `marstek_raw`: Battery L6 + P1 grid + SOC (2/5/10 min; Live 5 s / auto-off 10 min).
* Poller: rich `marstek_live_json` + soft-fail optional Modbus chunks.

### DoD (close-out)
* [x] Ship list rows on `/marstek` (null/omit when input missing)
* [x] Product docs match shipped (`architecture.md` / `deploy.md` / `roadmap.md`)
* [x] Out of scope held: house cartoon, €, control writes, app net-vs-PV split
* [x] Last DoD docs audit **2026-12-01**

**Locks (delivery):** English UI; Hold ±50 W shown; remaining kWh = SOC×capacity (no remaining-kWh register); today = Modbus daily + warehouse/reconstruction (not app net-vs-PV).

> Verbatim intake **2026-12-01:** richer `/marstek` like the Marstek app (pack / laden-ontladen-hold / flows) — assess then triage/kickoff.

---

## 6d. B1c2 — Index hero Battery + chart colors (Done)

**Status:** **Done** **2026-12-01** (Last DoD close-out). Fold into **B1c** family.  
**Product home:** [`docs/architecture.md`](../architecture.md) (index hero + `hp_chart_palette()`).

### Shipped (archive)
* Index hero **Solar + Grid − Battery = Home** (signed W; gutter ops); Home/Solar **100% share bars**; no `% Solar powered` pill on Home.
* Fixed role palette (Home/Self Blue, Grid Red, Surplus Green, Battery Orange, Solar Purple, SOC Black; Phases Sum/L1/L2/L3 = Blue/Red/Green/Orange) on index + analytics.

### DoD (close-out)
* [x] Hero Battery when Marstek active; shared palette on explorer
* [x] Product docs match shipped
* [x] Last DoD docs audit **2026-12-01**

> Verbatim intake **2026-12-01:** battery on top dashboard status + distinguishable chart colors — fold into B1c.

---

## 6e. B1d — Warehouse SOC into analytics (Done)

**Status:** **Done** **2026-12-03** (Last DoD; operator close).  
**Size:** S–M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe / UI map (index + analytics Battery/SOC).  
**Out of scope (still):** Pointing analytics at `marstek_raw` 1 s; new 1 s→5 min aggregator; B2 control; changing L6; historical backfill from 1 s raw.

### Verbatim (operator) — intake
> **2026-12-01** — close B1C and triage/kickoff B1d with this "getting 1 s SOC into analytics"

### Delivery locks (summary)
* SoT = warehouse only: `marstek_minute_snap` → `logger.py` → `readings` → explorer / rollup (**not** `marstek_raw`).
* Logger **UPDATE**s null `battery_*` when the minute row already exists (`INSERT OR IGNORE` hole).
* Analytics explorer **and** index 2 h pulse: Battery W + SOC% dual-axis when samples exist.
* No 1 s→historical `readings` backfill (default).

### Shipped summary
* `logger.py` snap upsert; `index.php` `appendLiveBatterySoc`; `chart_yaxis.js` dual-axis + stroke-only Battery/SOC areas; Apex `@3.54.1`.
* NAS warehouse path smoked 2026-12-01 (SOC/W on nearly all recent `readings`); paint/sync closed with operator **close B1d** 2026-12-03.

### DoD (Last)
* [x] Product docs match shipped path (architecture Marstek / UI map).  
* [x] Pipeline **Done**; Sequence no longer lists **B1d**.  
* [x] Phase section trimmed to delivery record + product pointer.

---

## 6f. B2a — Modbus force-charge probe CLI (Done)

**Status:** **Done** **2026-12-06** (Last DoD; operator `close B2a`).  
**Size:** S  
**Product / ops home:** [`marstek/probe_control.md`](../../marstek/probe_control.md) · write map in `marstek/registers.py` · [`docs/deploy.md`](../deploy.md) (stop poller + disable ensure before probe) · [`docs/architecture.md`](../architecture.md) § Marstek.

### Shipped summary

* Ops CLI `marstek/probe_control.py`: ladder / status / failsafe / charge-soc / revert; FC6/FC16; dual capture `marstek_probe.db` + `marstek/probe_out/run-…/`.
* **Q6.4** live lock (be90): `42000=0x55AA` → `42020=W` → `42010=1`; revert stop/clear/`0x55BB`/`43000=1`.
* **Q1.3:** pack **keeps charging** if Modbus client dies — product poller must own revert (shipped in **B2b**).

### DoD (Last)

* [x] Product/ops docs point at probe guide + register lock + deploy restart/stop rules.
* [x] Pipeline **Done**; Sequence no longer lists **B2a**.
* [x] Phase section trimmed to delivery record + pointers.

---

## 6g. B2b — Manual Force-Charge product (Done)

**Status:** **Done** **2026-12-06** (Last DoD close-out; operator `close B2b`).  
**Size:** S–M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md) (restart poller after sync) · ops probe [`marstek/probe_control.md`](../../marstek/probe_control.md).

### Shipped summary

* `/marstek` Force-charge pane under Live: admin Unlock (Settings password, timed), goal SOC **40–95%**, **Start charging** / **Cancel**; Start disabled when goal &lt; live SOC.
* PHP → `marstek_intent` (`force_charge`); poller sole Modbus writer @ fixed **2000 W** (B2a registers); re-apply on poller restart; revert on goal / Cancel → Self Consumption.
* Full Heavy-Load / Peak Guard / HOLD / forecast remain **B2e** (was **B2**; UI shell / placeholders → **B2c**).

### Delivery locks (record)

**B2b.1–B2b.9** as locked in kickoff (option A; pane under Live; 40–95%; Start gate vs live SOC; Q1.4 intent; 2000 W; restart=continue; probe CLI stays ops-only).  
**Revise 2026-12-06:** no admin Unlock/password; Start/Cancel use an **in-page confirmation modal** (not `window.confirm` / browser prompt).

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `deploy.md` / `roadmap.md`).
* [x] Pipeline **Done**; Sequence no longer lists **B2b**.
* [x] Phase section trimmed to delivery record + product pointer.
* [x] Out of scope held (Q4.2 / Peak Guard / HOLD / solar wait).

---

## 6h. B2c — Mode switch + status pane (Done)

**Status:** **Done** **2026-12-07** (Last DoD; operator `close B2c`).  
**Size:** M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · UI map `marstek/index.php`.

### Shipped summary

* **Mode** bar: **Native zero-sum** (default) / **Force charge** / Peak shaving & Sauna prep **visible-disabled** (→ **B2e**). No Settings password.
* Force = relocated **B2b/B5** UI (only in Force mode); Native while force open = Cancel + confirm.
* **Status:** Live (5 s) default off; SOC/state/remaining/usable/headroom/speed/endurance; lifetime RTE **capped 100%** + EMS inconsistency chip; loss `max(0, chg−dis−usable)`; day/month **EMS + Homepower** (open-day Homepower = live lifetime delta).
* Removed Power flows + Today. **Pack status & statistics** (link/HB/sample age/restart/IP). **Technical info** (collapsed): AC+DC W, capacity, V/A, cycles, cells, unit ID, RS485, **Work mode (EMS) + inv_state** (bold red + tooltip if not Self consumption).
* B4 RTE>100% follow-up closed here as **B2c.13**.

### Delivery locks (record)

**B2c.1–B2c.16** (+ 5b, 13b, 16b–e) as kickoff-locked in this phase.

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `roadmap.md` / `pipeline.md`).
* [x] Pipeline **Done**; Sequence clear of **B2c**.
* [x] Phase section trimmed to delivery record + product pointer.
* [x] Operator smoke accepted via `close B2c`.

---

## 6i. B2d — Charge-cycle history table (Done)

**Status:** **Done** **2026-12-09** (Last DoD; operator `close phase`).  
**Size:** M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md).

### Shipped summary

* Durable `marstek_charge_cycles` in `meter_history.db`; poller open/close on Charge↔Hold/Discharge; discard &lt;60 s **or** ΔSOC &lt;1% at close; 1-year prune; abandon open on restart.
* `/marstek` Charge cycles pane (`max-w-6xl`): in-progress above table; closed newest-first; 100/page; **Option D** filters (global search + typed columns); `ajax=cycles`.
* One-shot: `helpers/migrate_b2d_charge_cycles.py` (backfill; gates match live); `helpers/migrate_b2d_purge_low_soc_delta_cycles.py` (ΔSOC&lt;1% purge). Filter UX polish → **B2h**.

### Delivery locks (record)

**B2d.1–B2d.17** (incl. Option D **B2d.15**, purge **B2d.16**, ΔSOC discard **B2d.17**).

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `deploy.md` / `roadmap.md` / `pipeline.md`).
* [x] Pipeline **Done**; Sequence clear of **B2d**.
* [x] Phase section trimmed to delivery record + product pointer.
* [x] Operator accepted via `close phase`.
* [ ] Migrator delete — **await explicit operator confirmation** (both sites migrated; scripts still in repo until you say delete).

### Verbatim (operator) — intake / reopen 2026-12-07

> table with every charge-cycle start-end and the reason why…
> reopen B2d: filter on all columns… oneoff script… SOC &lt;1%…

---

## 6i2. B2h — Charge-cycle filter UX (open, triaged)

**Status:** open (Sequence **#1**, ahead of **B2f**). Triaged 2026-12-09. No kickoff yet.  
**Size:** S (triage)  
**Depends on:** **B2d** Done (Option D filters shipped).

### Verbatim (operator) — intake 2026-12-09

> close phase - triage another phase for editing filters on this table

### Scope (placement only — design at kickoff)

* Edit / refine the Charge cycles **filters** UI and/or behaviour on `/marstek` (built in **B2d.15** Option D).
* Exact UX changes (which controls, layout, defaults, URL persistence, etc.) locked at **`kickoff B2h`**.

### Out of scope (unless kickoff expands)

* New cycle metrics / detection rules (that stays B2d product + **B2e** policy).
* Discharge probe / budget modes (**B2f** / **B2g**).

No product code until `kickoff B2h` + `implement`.

---

## 6j. B2e — Policy engine remainder (open)

**Status:** open (Sequence after **W1** unless reordered)  
**Size:** L  
**Id note:** Operator ordered expand slice “B2c” = prior **B2** body → **B2e**. Design locks `Q1.x`–`Q5.x`, `Q6.1`–`Q6.2` remain authoritative here.

### Scope

* Full policy engine + Modbus control + homepower contract: Peak Guard / Heavy-Load (Sauna) state machine / BMS calibration / remaining Q4.2 states.
* Fills the **B2c** peak-shaving and sauna-prep placeholders with real behaviour.
* Was the single Sequence row **B2** before the 2026-12-07 expand.

No product code until `kickoff B2e` + `implement` (after **W1** unless operator reorders).

---

## 6k. B2f — Discharge probe + watchdog revert (open, triaged)

**Status:** open (Sequence after **B2h**, before **W1**). Triaged 2026-12-09. No kickoff yet.  
**Size:** S (probe) + M (watchdog subphases)  
**Id note:** Operator order 2026-12-09 was `B3`. `B3` is taken by queued **B3+** and `B4` is Done, so the operator confirmed re-lettering to **B2f** (2026-12-09).

**Verbatim (2026-12-09, operator):**

> B3 = discharge probe+watchdog event

> triage all watchdog tasks as subphase

### Verified facts (2026-12-09, operator DB query)

* Native discharge: `MIN(ac_power_w)` = **-2492 W** over 11,479 samples where `ac_power_w < 0` (`marstek_samples_1s`).
* The same -2492 W floor appears in SOC bands 10–60%. No discharge sample exists at SOC 70–100%.
* **Not yet proven:** forced discharge write path (`42010=2` / `42021`). Native discharge does not prove that path.

### Scope (subphases; design locked at kickoff)

* **B2f.1** Discharge probe CLI (mirror B2a): `42000=0x55AA`, `42010=2`, `42021=W` steps, read back `30006` and SOC; stop with `42010=0`; restore `43000=1`.
* **B2f.2** Close the SOC 70–100% gap (sample max discharge at high SOC).
* **B2f.3** Persist forced-state intent before any forced write so the watchdog knows what to revert.
* **B2f.4** Watchdog revert when the poller is dead or its heartbeat is stale: restore `43000=1` and `42010=0`. Runs in `marstek/watchdog.sh` (DSM minute task, see H2). It must work with the poller down.
* **B2f.5** Poller SIGTERM / SIGINT handler: revert Modbus state on clean exit.
* **B2f.6** Watchdog self-test: kill poller in a test window; verify revert and restart within the watchdog cadence (1 min).

### Open for kickoff

* Probe method for SOC 70–100% (needs a high-SOC state or a controlled test).
* Whether revert runs from `watchdog.sh` only or also from the poller on startup.

No product code until `kickoff B2f` + `implement`.

---

## 6l. B2g — Budget + peak modes + force-capped submode (open, triaged)

**Status:** open (Sequence after **W3**, before `B3+`). Triaged 2026-12-09. No kickoff yet.  
**Size:** L  
**Id note:** Operator order 2026-12-09 was `B4`. `B4` is Done, so the operator confirmed re-lettering to **B2g** and keeping it separate from **B2e** (2026-12-09).

**Verbatim (2026-12-09, operator):**

> B4 = budget + peak modes + force-capped submode

> Top-level structure for the /marstek mode bar: Native (default: Self Consumption, Modbus released) / Peak shaving / Auto / Sauna prep / Force charge (manual goal SOC; charge capped by the same quarter budget). Battery state derived each tick: CHARGE | DISCHARGE | HOLD | NATIVE.

### Verified inputs (2026-12-09)

* Sauna learned element sum **8424 W** (`w_u + w_v + w_w`, WanOS). Passed in via **W3**. Not kWh.
* Battery max discharge **2492 W** (see 6k). Planning value is 2.5 kW.
* Standby baseline: planned as mean of nightly medians of house load, 01:00–05:00 local, over the last 20 nights. House load = solar + P1 − battery (charge positive; same definition as `logger.py`). Confirm the 20-night data exists on the NAS at kickoff.
* Planning ceiling: T = 8424 + S − 2492. S = 320 W gives about 6.25 kW.
* Sauna pre-charge: 1 h 20 min heat-up at 2.5 kW shave needs about 3.3 kWh, which is about 77% SOC on a 5.12 kWh pack with a 12% floor.

### Scope (triage only; decisions at kickoff)

* Mode bar: Native (default) and Peak shaving with submodes Auto, Sauna prep, Force charge (force moves under Peak shaving, a UI and behaviour change).
* Quarter budget arbiter: planned T above, and a live cap formula. Proposal, not locked: S_budget = T + B_avail − H_nonsauna, where B_avail = 2.5 kW when SOC ≥ reserve, otherwise 0, and S_budget is clamped to [0, 8424 W].
* Derived battery state: CHARGE | DISCHARGE | HOLD | NATIVE.
* Force charge sub-mode: charge capped by the quarter budget.
* Sauna cap write to WanOS: delivered via **W3** (budget in W, WanOS converts to modulation).

### Boundary with B2e (open)

* **B2e** keeps Peak Guard / Heavy-Load / BMS calibration and the remaining Q4.2 states.
* **B2g** owns the budget arbiter, mode bar, and the Auto / Sauna prep / Force submodes. Where Peak Guard overlaps the submodes, the boundary is decided at kickoff.

### Open for kickoff

* Confirm the budget formula and the SOC reserve value.
* Confirm the standby window and statistic (mean of nightly medians vs other).
* Confirm the B2e / B2g boundary above.

No product code until `kickoff B2g` + `implement`.

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.
* **Note:** Pack lifetime round-trip loss / RTE on `/marstek` shipped as **B4** (Done). Period/warehouse loss accounting stays out unless re-triaged.

---

## 8. B4 — Pack round-trip loss / rendement (Done)

**Status:** **Done** **2026-12-06** (Last DoD; operator `close B4`).  
**Size:** S  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek (`/marstek` Pack pane).

### Shipped summary

* `/marstek` Pack: lifetime **charge**, **discharge**, **lost** (`chg − dis − usable_kWh`, 12% floor; clamp ≥ 0), **RTE %** = `100 × dis / chg` (calculated).
* Poller live JSON includes `roundtrip_lost_kwh` / `rte_pct`.
* **EMS counter quirk (display):** Venus lifetime counters can show `dis > chg`. **B2c.13** capped displayed RTE at 100% + inconsistency chip (closed with **B2c**).

### Delivery locks (record)

**B4.1–B4.6** as kickoff-locked (lifetime Modbus SoT; usable subtraction; RTE calculated; `/marstek` only; no summary/€).

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `roadmap.md` / `pipeline.md`).
* [x] Pipeline **Done**; Parallel band clear of **B4**.
* [x] Phase section trimmed to delivery record + product pointer + known counter limitation.

---

## 9. B5 — Force-charge W steps + Pack rate / endurance (Done)

**Status:** **Done** **2026-12-06** (Last DoD; operator `close B5` / `close phase`).  
**Size:** S  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md) (restart poller after sync so `charge_w` loads).

### Shipped summary

* Force pane: **±500 W** (500–2500, default 2000) on intent `charge_w`; live W change re-applies; poller sole writer.
* Pack: usable-SOC **%/h** (12→100% span; Hold → `—`); **endurance HH:MM** @ **2500 W** from usable.
* **Ops note:** sync alone is not enough — restart poller after B5 deploy (stale process kept fixed 2000 W).

### Delivery locks (record)

**B5.1–B5.10** as kickoff-locked (Q1=A, Q2=B, Q3=A, Q4=C).

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `roadmap.md` / `pipeline.md` / `deploy.md`).
* [x] Pipeline **Done**; Parallel band clear of **B5**.
* [x] Phase section trimmed to delivery record + product pointer + restart caveat.

---

## 10. B6 — Live sliding “now” graph (Done)

**Status:** **Done** **2026-12-06** (Last DoD; operator `close phase` / close B6).  
**Size:** S–M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md) (restart poller after sync for `solar_w` / 1 s flush).

### Shipped summary

* Replaces `/marstek` Live 1 s graph with HW-style sliding **now**: windows **1 / 2 / 5** (default **1**); Live **1 s** poll + RAF wall-clock scroll; tip held to now; Apex **smooth** curve; **100 W** Y clip; live **W counters**.
* Series: **Grid** + **Battery** default on; optional **Solar**; **no SOC / no phases**.
* Poller: **1 s** flush, **1 s** P1, `solar_w` ~**5 s** from `readings` into `marstek_samples_1s`; chart hold-fills continuous lines.
* **Ops note:** restart poller after B6 deploy so flush / P1 / `solar_w` load.

### Delivery locks (record)

**B6.1–B6.10** as kickoff-locked (replace Live 1 s; 1/2/5; sliding now; 1 s Live; Grid+Battery; no SOC/phases; solar ~5 s continuous). Ship revise: P1 poll **1 s** (was ~2 s); RAF smooth scroll + tip; smooth stroke; 100 W Y; W counters.

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `roadmap.md` / `pipeline.md` / `deploy.md`).
* [x] Pipeline **Done**; Parallel band clear of **B6**.
* [x] Phase section trimmed to delivery record + product pointer + restart caveat.
* [x] Operator smoke accepted via `close phase`.

---

## 11. B99 — Nav: Battery link, Settings move, Poll now behind lock (Done)

**Status:** **Done** **2026-12-07** (Last DoD; operator `close B99`). Triage ID **B99** per operator.  
**Size:** not sized (never answered).  
**Product home:** [`docs/architecture.md`](../architecture.md) (Settings table **Poll now (B99)** row; pages table **Navigation (B99)** row).

### Shipped summary

* **Battery** header pill (`hp_nav_battery()` → `marstek/`, lucide `battery`, always shown) on `index` / `analytics` / `summary` / `topn` / `weather`.
* **Settings** removed from every header nav (also `import_dashboard.php`, `powertests.php`); plain link in the `index.php` status bar right of `DB:`.
* **Poll now** moved from the dashboard header to the Settings header row (right of Live Dashboard): disabled until unlock, POST `poll_now` with server-side `hp_admin_ok()`, inline AJAX result (Settings stays unlocked). Shared runner `hp_run_logger_poll()` in `site_settings.php`.
* Dashboard fatal card **Run Poller Now** unchanged (operator decision).

### Verbatim (operator) — intake 2026-12-07

> add 'Battery" as seperate top-page link, next to Analytics, Summary Top-N, Weather & Raw readings
> - move Settings to bottom of page
> - move Poll now to settings page and put behind existing password lock
> triage & kickoff

### Locked (operator answers 2026-12-07)

| Item | Decision |
| :--- | :--- |
| Battery link | Header nav on every page that shows the header nav (`index`, `analytics`, `summary`, `topn`, `weather`). Label `Battery`, icon `battery` (lucide), target `marstek/`. Always visible (not gated on Marstek active). Sits with Analytics / Summary / Top-N / Weather / Raw readings. |
| Settings | Removed from the header nav on all pages (including `import_dashboard.php`, `powertests.php`). Single link on `index.php` status bar, right of the `DB:` button, plain icon + text. |
| Poll now | Removed from the `index.php` header. Moves to the Settings page top row, right of `Live Dashboard`. Works only inside the existing unlock window (`HP_SETTINGS_UNLOCK_SECONDS` = 300 s); disabled while Settings is locked (existing `js-lock-ctrl` pattern). Must be POST, not GET. |
| Fatal card "Run Poller Now" (`index.php`, P1 unavailable) | Unchanged (operator decision). |

### Delivery notes (record)

* **Post-poll feedback** was never answered before `implement`. Shipped as an inline AJAX result: unlock state lives only in browser memory (`unlockPassword`), so a redirect would have re-locked Settings.
* **Known risk (operator accepted):** the fatal-card `GET index.php?action=poll` stays an unauthenticated path that runs `logger.py`. Revisit if exposure matters.
* **Navigation consequence:** with Settings gone from every header, other pages reach Settings only via the dashboard status bar.

### DoD (Last)

* [x] Kickoff answers locked in this section; `implement` done 2026-12-07.
* [x] Product docs match shipped (`architecture.md` / `roadmap.md` / `pipeline.md`).
* [x] Pipeline **Done**; Sequence clear of **B99**.
* [x] Phase section trimmed to delivery record + product pointer.
* [x] Operator smoke accepted via `close B99`.