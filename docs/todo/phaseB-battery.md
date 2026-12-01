# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1** kickoff locked (ready for `implement` / `patch`). **B2** architecture & policy design **100% locked** (`Q1.x`–`Q5.x`, `Q6.1`–`Q6.2`). Only live hardware-probe items (`Q6.3`, `Q6.4`, and `Q1.3` firmware gate) remain open until the Venus E 3.0 arrives.

**Last updated:** 2026-12-01

---

## Index

* [0. Architectural Context & Active Locks](#0-architectural-context--active-locks)
* [1. General — Data, Storage, Infrastructure & Software Architecture (Q1.x — Locked)](#1-general--data-storage-infrastructure--software-architecture-q1x--locked)
* [2. General — Electrical & Multi-Tenant Defaults (Q2.x — Locked)](#2-general--electrical--multi-tenant-defaults-q2x--locked)
* [3. Scenario 1 — Solar Self-Consumption & Standby (Q3.x — Locked)](#3-scenario-1--solar-self-consumption--standby-q3x--locked)
* [4. Scenario 2 — Peak Shaving & Heavy Load / Sauna (Q4.x — Locked)](#4-scenario-2--peak-shaving--heavy-load--sauna-q4x--locked)
* [5. Scenario 3 — Tariffs & Grid-Charging (Q5.x — Locked)](#5-scenario-3--tariffs--grid-charging-q5x--locked)
* [6. B1 — Observe (Telemetry, DB Schema, Graphs, Operator Checklist & DoD)](#6-b1--observe-telemetry-db-schema-graphs-operator-checklist--dod)
* [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1` (Observe) → `W1` (Power → WanOS bridge) → `B2` (Policy Engine) → `B3+` (Euro/ROI) → `Ops9` → `Ops7`.  
*(Note: B2 depends on the B1 2-week soak, not on W1.)*

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | Kickoff locked | Observe: 2-week soak reading Marstek Modbus telemetry (1 s) + P1 (2 s) → `marstek_raw.db` + G1–G9 graphs + `/marstek` status page. No policy writes. |
| **B2** | Design locked (queued) | Own policy engine UI at `/marstek` (integrated PHP frontend + Python Modbus daemon) + SQLite intent contract. Starts after B1 soak. |
| **B3+** | Queued | Euro / ROI scoring, dry-run backtesting. |

### Active Cross-Cutting Locks (Apply to B1 & B2+)

| ID | Status | Lock |
| :--- | :--- | :--- |
| **L3** | Active | **Same git repo** (`homepower_dashboard`). Engine code lives in **`marstek/`** (`Q6.2`) and is served at URL path **`/marstek`** (integrated into the existing PHP app). |
| **L4** | Active | After B1, policy owner = **own local Synology engine** via Modbus TCP (not Marstek cloud AI as source of truth). |
| **L5** | Active | Engine UI at **`/marstek`** reads device config from **homepower Settings** (`app_settings` / `settings.php`). History/charts remain in homepower. |
| **L6** | Active | Graph sign convention everywhere: **battery charge = positive (+)**, **discharge = negative (−)**. |
| **L8** | Active | **Multi-tenant product goal:** user-configurable and deployable to any site with HomeWizard P1 + Marstek (currently **`be90`** / DS723 and **`sofie`**, 1 Marstek each; no hardcoded site values). |
| **L10** | **Revised (`Q1.1`)** | High-speed 1 s Marstek telemetry (+ 2 s P1 snapshot) lives in a **separate SQLite file (`marstek_raw.db`)** on a 30-day rolling window (15–30 s RAM-batched commits), **included in daily backups**. Permanent **1-min / 5-min** rollups live in `meter_history.db`. |
| **L17** | Active | Marstek IP, unit ID, active/probe flags, site Location (`lat`/`lon`), and B2 policy feature flags (`Q2.3`, `Q3.1`) are configured in **homepower Settings** (same pattern as P1 / SMA). |
| **L18** | Active | `/marstek` uses the same **power admin unlock** as homepower Settings (no separate password). |
| **L21** | Active | When Marstek is **not configured / inactive**, homepower UI remains identical to today (no battery series, SOC tile, or error banner). |
| **L22** | Active | **Settings Save** probes Modbus (A15 pattern): atomic validation, sets `marstek_active=1` on success, `0` + dismissible modal on fail. |

---

## 1. General — Data, Storage, Infrastructure & Software Architecture (`Q1.x` — Locked)

### Q1.1 — High-speed 1 s DB separation & backup *(Revises `L10`)*
* **Status:** `Decided`
* **Decision:**
  * Store 1 s raw Marstek telemetry (+ 2 s P1 snapshot) in a **separate SQLite file (`marstek_raw.db`)** with a **rolling 30-day retention window** (min 2 weeks, max 1 month) using **15–30 s RAM-batched commits** to minimize NAS IOPS.
  * **Daily backup lock:** `backup/power_db_backup.sh` / `db_backup.py` must back up `marstek_raw.db` daily alongside `meter_history.db`.
  * Permanent post-B2 storage matches the existing warehouse spine in `meter_history.db` (already in SQLite WAL mode): **1-minute** rows (`readings`) and **5-minute** rollups (`history_5min` + `daily_history` / `monthly_history`).

### Q1.2 — SD card wear vs. USB stick for DB and logs
* **Status:** `Closed (N/A)`
* **Decision:** Not applicable — both hosts (`be90` and `sofie`) run on **Synology NAS**, not Raspberry Pi SD cards. Write optimization is handled by the 15–30 s batched commits in `Q1.1`.

### Q1.3 — B2 control loop architecture & fail-safe fallback
* **Status:** `Decided`
* **Decision:** **Option A — Hybrid Override.** Keep the Marstek in native **Self Consumption (P1 zero-sum)** as its safe default baseline, and push Modbus overrides only during active policy windows (heavy-load prep, peak guard, LFP calibration). Both sites (`be90`, `sofie`) run 1 Marstek unit, and reverting to native zero-summing on host crash is the desired fail-safe.
  * *Hardware Gate:* Verify clean Self Consumption↔Modbus handoff and check for an internal Modbus watchdog timeout during the B1 hardware probe (see Section 6 Operator Checklist).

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

## 6. B1 — Observe (Telemetry, DB Schema, Graphs, Operator Checklist & DoD)

**Status:** Kickoff **locked** (awaiting `implement` / `patch` + hardware Modbus probe).  
**Size:** L · **Depends on:** Venus on LAN + Ethernet Modbus; HomeWizard Local API for Marstek zero-sum. Not blocked by W1.

### Summary & Locked Scope
* **Observe Only (`L9`, `L16`):** Read Marstek over Modbus TCP, store telemetry, and render graphs. Zero charge/discharge setpoints written by our code in B1. Marstek runs in native **Self Consumption (P1 zero-sum)** mode—not Marstek AI—for the ~2-week soak.
* **Granularity & Storage (`L10`, `L15`, `Q1.1`, `Q6.1`):** Store **1-second** Marstek samples + **2-second** P1 snapshots in `marstek_raw.db` (30-day rolling, 15–30 s batched commits, daily backup included); fall back to **5 s** only if probe proves 1 s unsustainable. Homepower charts derive 1-min pulse / 5-min history in `meter_history.db`.
* **Repo Folder (`Q6.2`):** **`marstek/`** at the root of `homepower_dashboard` (`marstek/index.php` served at `/marstek`; `marstek/poller.py`, `marstek/registers.py`, and B2 `marstek/engine.py`).
* **`/marstek` in B1 (`L20`):** Light status page only (live SOC, live W with L6 sign, link OK/fail, decoded fault alerts, link to Settings). No history charts; no policy controls.

### Hardware Reference & Diagnostic Fault Codes (`Venus E 3.0`)
* **Ratings:** `51.2 V` (`16S`, `100 Ah`, `5,120 Wh` nominal, `88%` app-enforced DoD / `12%` Backup Reserve → `~4.5 kWh` usable), `2.5 kW` (`10.9 A`) AC in/out, `187–253 V` grid range, `60 ± 0.5 kg`.
* **Key Fault Codes (map in `marstek/registers.py` for `/marstek` status):**
  * `5D2` — CT / P1 meter connection abnormality (critical for spotting P1 Wi-Fi drops)
  * `5C8–5CB` — Home network abnormal
  * `559` — Low temperature limit (cold LFP throttling)
  * `400` / `530` / `558` — Overheat / over-temperature limit
  * `440` / `441` — Grid overvoltage (`> 253 V`)
  * `560` — Low battery

### Database Schema (`Q6.1` — Locked)

#### 1. `marstek_raw.db` *(30-day rolling, WAL mode, 15–30 s batched commits, daily backup included)*
```sql
-- High-frequency 1 s telemetry (+ 2 s P1 snapshot on alternating seconds)
CREATE TABLE IF NOT EXISTS marstek_samples_1s (
    ts          INTEGER PRIMARY KEY,  -- Unix epoch seconds
    ac_power_w  INTEGER,              -- L6 sign: (+) charge, (-) discharge
    dc_power_w  INTEGER,              -- Battery DC power (for live conversion loss)
    soc_pct     REAL,                 -- State of Charge (%)
    batt_v      REAL,                 -- Battery voltage (V)
    inv_state   INTEGER,              -- Raw inverter state (sleep/standby/charge/discharge/...)
    work_mode   INTEGER,              -- Raw work mode (manual/self-consumption/AI)
    fault_code  INTEGER,              -- Raw fault/alarm code (decoded via registers.py)
    p1_grid_w   INTEGER               -- HomeWizard P1 active_power_w polled every 2 s (NULL on off-seconds)
);

-- Slow-changing 60 s diagnostics & cumulative energy counters
CREATE TABLE IF NOT EXISTS marstek_diag_60s (
    ts            INTEGER PRIMARY KEY,
    temp_c        REAL,               -- Battery / inverter temperature (°C)
    total_chg_kwh REAL,               -- Cumulative charge counter (for empirical RTE %)
    total_dis_kwh REAL,               -- Cumulative discharge counter (for empirical RTE %)
    cell_min_v    REAL,               -- Lowest individual cell voltage (V)
    cell_max_v    REAL,               -- Highest individual cell voltage (V)
    cycles        INTEGER             -- Battery cycle count
);
```

#### 2. `meter_history.db` *(Permanent warehouse extensions + B2 intent contract)*
* **Extend existing tables with nullable columns** (remain `NULL` when Marstek is not configured / inactive per `L21`):
  * `readings` & `history_5min`: `battery_power_w REAL`, `battery_soc_pct REAL`
  * `daily_history` & `monthly_history`: `battery_charge_kwh REAL`, `battery_discharge_kwh REAL`
* **Add `marstek_intent` table** (`Q1.4` — PHP writes intents, Python daemon executes & updates status):
```sql
CREATE TABLE IF NOT EXISTS marstek_intent (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    intent_type     TEXT NOT NULL,     -- e.g. 'heavy_load_prep', 'bms_calibration', 'cancel'
    target_start_ts INTEGER,           -- Unix epoch target start time
    target_soc_pct  REAL,              -- Target SOC (e.g. 95.0)
    duration_min    INTEGER,           -- Active shave duration (e.g. 150)
    status          TEXT NOT NULL,     -- 'pending', 'wait_solar', 'pre_charge', 'hold', 'active', 'done', 'cancelled'
    created_at      INTEGER NOT NULL,
    applied_at      INTEGER
);
```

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

### Operator Checklist — Hardware, Network & Soak *(Merged from `operator-b1-marstek.md` & Venus E 3.0 Manual)*

**1. Electrical & Placement**
- [ ] Dedicated circuit / breaker **16 A** (or 20 A) — unlocks **2,500 W** (no shared socket / 800 W limit). Recommended phase (`Q2.1`): same phase as 1-phase PV inverter (e.g., L1 on `be90`), or highest-load phase if 3-phase PV (any existing dedicated circuit works identically for Fluvius billing)
- [ ] Placed **upright** on concrete/brick or a flame-retardant load-bearing surface, **indoors**, ideally **> 15 °C** (LFP charging throttles in cold)
- [ ] Maintain passive-cooling clearances: **≥ 200 mm** top, **≥ 150 mm** left/right sides, **≥ 20 mm** rear
- [ ] Two people for physical placement (**60 ± 0.5 kg**, no wheels)

**2. Network (Required for B1)**
- [ ] **Wired Ethernet (RJ45)** into the **LAN** port (do **not** plug into the adjacent **RS485** RJ45 port)
- [ ] Assign a **static IP** (DHCP reservation on router or static IP on device)
- [ ] Verify **Synology** reaches `Marstek-IP:502` (Modbus TCP); no port-forwarding to the internet

**3. Marstek App — Initial Setup & Firmware Gate**
- [ ] Select **European Union** server during account login/registration
- [ ] Pair via **Bluetooth** (keep BT connected during 2.4 GHz Wi-Fi setup and **Device Firmware** upgrades; Communication Module upgrades work over Wi-Fi or BT) and **update to latest firmware** before locking the Modbus register map
- [ ] Meter / CT: under *Third-party CT*, select **P1 Meter (Beta)** (phone, HomeWizard P1, and Venus must be on the same LAN; ensure P1 Local API is enabled)
- [ ] CT Phase mode: **Three-phase sum (Phase A+B+C)**
- [ ] **Grid Power Configuration:** switch from default **800 W** to **2500 W**
- [ ] **Depth of Discharge (DoD):** verify set to maximum **88%** (**12% Backup Reserve**)
- [ ] Operating mode: **Self Consumption** (P1 zero-sum) — **not** AI Optimization
- [ ] Keep **Local API / Open API** (UDP port 30000) **disabled** to avoid P1/Modbus conflicts
- [ ] *(Optional security)* Enable **Bluetooth Lock** once commissioning & firmware updates are complete (restarting the unit re-enables BT for 10 min if ever needed)
- [ ] **B2 Hardware Gate (`Q1.3`):** During initial Modbus probe, verify that releasing a Modbus override cleanly reverts the battery to native **Self Consumption (P1 zero-sum)** and document whether the firmware has an internal Modbus watchdog timeout if Synology disconnects mid-override

**4. Administration (Belgium / Flanders)**
- [ ] Register within **30 days** on **Mijn Fluvius** (decentralized storage **2.5 kW**, Synergrid C10/26)
- [ ] Notify **fire insurer** (*brandverzekeraar*) by email

**5. B1 Software Go-Live & 2-Week Soak**
- [ ] Enter Marstek IP in **homepower Settings** (Save probe green) and verify `/marstek` status page
- [ ] Leave Marstek in **Self Consumption** during the ~2-week soak (no AI, no manual force-charge unless needed)
- [ ] Verify 1 s logging (`marstek_raw.db`), graphs (`G1–G9`), and note anomalies (empty evening battery, peaks, link drops)

### Remaining Open Hardware-Probe Items (`Q6.x`)

* **Q6.1 — Marstek DB schema:** `Decided` *(locked above)*.
* **Q6.2 — Repo folder name:** `Decided` — **`marstek/`** at repo root.
* **Q6.3 — Modbus Unit ID** *(defer to hardware probe):* Default `1`; verify on live Venus E 3.0.
* **Q6.4 — Modbus register map** *(defer to hardware probe):* Isolate in `marstek/registers.py`; lock exact read/write addresses and sign conventions after firmware upgrade + live probe.

### B1 Soak Baselines to Extract (Input for B2)
1. **Empirical Round-Trip Efficiency (`RTE %`):** Low-load standby (200–350 W) vs. high-load bursts (2,000–2,500 W) using `total_chg_kwh` / `total_dis_kwh` and `ac_power_w` vs. `dc_power_w`.
2. **Native Zero-Sum Reaction Lag:** Latency (seconds) between `p1_grid_w` (2 s) changes and `ac_power_w` (1 s) response, plus HomeWizard P1 double-polling stability.
3. **Nightly Standby Consumption (`22:00–07:00`):** kWh distribution per site (`be90` vs. `sofie`).
4. **Monthly *Kwartierpiek* Baseline:** Running 15-minute averages and heavy-appliance/sauna signatures.

### B1 Definition of Done (DoD)
- [ ] **1 s** Marstek samples + **2 s** P1 snapshots stored in `marstek_raw.db` (30-day rolling, 15–30 s batched commits, included in daily backup); survive reboot; configurable Marstek IP/unit in Settings
- [ ] Settings Save probes Marstek (`L22` / A15); `marstek_active` chip + modal + homepage banner behaviour match P1/WebBox
- [ ] Probe path (`marstek/registers.py`) + firmware note + `Q1.3` Self Consumption↔Modbus handoff/watchdog check documented after first hardware smoke
- [ ] Index + analytics Battery series (charge positive); SOC visible; Balance + summary/topn per `L19`
- [ ] `/marstek` status page (`L20`): live SOC, live W, link OK/fail, decoded fault codes, Settings link; same admin unlock (`L18`); no history charts; no control
- [ ] Not configured → power UI identical to today (`L21`)
- [ ] Works with config on `be90` (DS723) and `sofie` (no hard-coded plant IPs in code)
- [ ] No policy/control writes in B1; operator leaves Marstek in **Self Consumption** (not AI) for soak
- [ ] Product docs (`architecture.md` / deploy) updated on ship; Last DoD audit

### Out of Scope (B1)
* Modbus force-charge / force-discharge / schedule UI (→ **B2**)
* Euro / ROI scoring as a product feature (→ **B3+**)
* Replacing Marstek↔P1 zero-sum link (Marstek keeps talking to HomeWizard Local API)

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.