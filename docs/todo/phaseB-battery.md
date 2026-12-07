# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1**–**B1d** / **B2a** / **B2b** / **B4**–**B6** / **B99** Done. **B2c** shipped (await smoke). **B2d** / **B2e** open (`Q1.x`–`Q5.x`, `Q6.1`–`Q6.2` still apply to **B2e**). **B3+** queued. **H5** Parallel.

**Last updated:** 2026-12-07 (**B2c** implement)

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
* [6h. B2c — Mode switch + status pane (open)](#6h-b2c--mode-switch--status-pane-open)
* [6i. B2d — Charge-cycle history table (open)](#6i-b2d--charge-cycle-history-table-open)
* [6j. B2e — Policy engine remainder (open)](#6j-b2e--policy-engine-remainder-open)
* [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)
* [8. B4 — Pack round-trip loss / rendement (Done)](#8-b4--pack-round-trip-loss--rendement-done)
* [9. B5 — Force-charge W steps + Pack rate / endurance (Done)](#9-b5--force-charge-w-steps--pack-rate--endurance-done)
* [10. B6 — Live sliding “now” graph (Done)](#10-b6--live-sliding-now-graph-done)
* [11. B99 — Nav: Battery link, Settings move, Poll now behind lock (Done)](#11-b99--nav-battery-link-settings-move-poll-now-behind-lock-done)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1`–`B1d` / **B2a** / **B2b** / **B4**–**B6** / **B99** / **A30** (Done) → **B2c** (kickoff locked; ahead of W1) → `W1` → **B2d** → **B2e** → `B3+` → `Ops9` → `Ops7`. Parallel: **H5**.

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | **Done** 2026-12-01 | Observe: poller/watchdog, `marstek_raw.db`, dual-write, `/marstek`, index G1/G3/G5/G6/G9. No policy writes. |
| **B1b** | **Done** 2026-12-01 | Analytics G2/G4/G5 + summary G7 + top-n G8; inactive history + `Battery inactive` chip. |
| **B1c** | **Done** 2026-12-01 | Rich `/marstek` + collapsed 1 s graph (Battery / P1 grid / SOC). |
| **B1c2** | **Done** 2026-12-01 | Index hero equation + share bars + fixed role palette. |
| **B1d** | **Done** 2026-12-03 | Logger snap upsert + analytics/index SOC paint. Product: [`architecture.md`](../architecture.md) § Marstek observe. |
| **B2a** | **Done** 2026-12-06 | Probe CLI + dual capture; Q6.4 write map; Q1.3 stays charging. Ops: [`probe_control.md`](../../marstek/probe_control.md). |
| **B2b** | **Done** 2026-12-06 | Force-charge product. Product: [`architecture.md`](../architecture.md) § Marstek · [`deploy.md`](../deploy.md). |
| **B2c** | coding | `/marstek` mode UI + **B2c.13–15** shipped; **B2c.16** Work mode → Technical open. |
| **B2d** | open | Charge-cycle history table (start/end, reason, SOC, other useful fields — kickoff). |
| **B2e** | open | Prior **B2** body: Peak Guard / Heavy-Load / BMS cal + remaining Q4.2 states (design locks `Q1`–`Q5` / `Q6.1`–`Q6.2`). |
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

## 6h. B2c — Mode switch + status pane (open)

**Status:** coding 2026-12-07 — **B2c.13–16** shipped + 13–15 smoked; await **B2c.16** smoke / `close B2c`.  
**Size:** M  
**Id note:** Operator ordered expand slice “B2a”; Done **B2a** (probe CLI) keeps that id → this slice is **B2c**.

### Locked decisions (operator 2026-12-07)

| # | Topic | Lock |
| :--- | :--- | :--- |
| **B2c.1** | Sequence vs W1 | Implement **now** (ahead of **W1**). |
| **B2c.2** | Default mode label | **`Native zero-sum`** |
| **B2c.3** | Mode control | Segmented **4** buttons (top of `/marstek`). |
| **B2c.4** | Peak shaving / Sauna prep | **Visible-disabled** placeholders (real behaviour → **B2e**). |
| **B2c.5** | Force charge mode | Force-charge is **not** zero-sum. Relocate the **existing B2b/B5** Force-charge product (goal SOC, ±500 W, Start/Cancel, confirm modal, poller intent) as **mode 2** — same method, new chrome. Do not invent a second force path. |
| **B2c.5b** | Leave Force → Native | Selecting **Native zero-sum** while a force intent is open = same action as **Cancel** (revert to Self Consumption), **with confirmation modal** before applying. |
| **B2c.6** | Force UI visibility | Start / goal / W controls visible **only** when mode = Force charge. |
| **B2c.7** | Status Live | Checkbox on main status; poll every **5 s**; **default off** (AJAX / `marstek_live_json` tiles only — not the Live now chart). |
| **B2c.8** | Day / month chg–dis | Show **both** Marstek EMS and Homepower warehouse sources on the main status panel; **re-assess after smoke**. |
| **B2c.9** | Today pane | **Remove** after metrics are **moved** into status (move = not copy). |
| **B2c.10** | Unit ID + RS485 raw | **Move both** into Technical info (not Pack status). |
| **B2c.11** | Battery W in Technical | **Both** AC (`ac_power_w` L6) and DC (`dc_power_w`). |
| **B2c.12** | Auth | Mode switch + Force charge: **no** Settings password / unlock. |

**Also locked from triage (unchanged):**

* Remove **Power flows** pane (already on dashboard).
* **Pack status & statistics:** Modbus link, poller heartbeat, sample age, last poller start/restart, config IP. Drop `marstek/registers.py` link and that Config text line.
* **Technical info** pane: default **collapsed**. Contents: AC + DC battery W, pack capacity, pack V/A, cycles, cell min/max, unit ID, RS485, **Work mode (EMS) + inv_state** (**B2c.16**).
* Main status fields: SOC, battery state, remaining total, useful remaining, headroom, charge/discharge speed, Endurance, Lifetime RTE/loss/chg/dis, Month/day (both sources). No Work mode on Status.

**Leave-mode (B2c.5b):** stopping an active force-charge stays the existing **Cancel** path inside mode 2. Selecting **Native zero-sum** while a force intent is open = **Cancel** semantics + **confirmation modal** (no orphaned intent).

### Verbatim (operator) — intake 2026-12-07

> inside /marstek, but "mode" on top - default = "no control, sum-phase zeroing" (propose button label) - other mode: "force charge": already coded: change UI / 3rd mode "peak shaving" (to code, but placeholder) / 4th mode "sauna prep" (to code, but placeholder)
> - main panel in /marstek status:
> live checkbox (updates every 5s): default off
> add: SOC, battery state, remaining total, usefull remaining, work mode, headroom to 100%, charge/discharge speed, Endurance @ max discharge, Lifetime RTE, 
> 	lifetime los, Lifetime dis/charge, Month dis/charge, day dis/charge
> remove power flows pane (this is already visivle on dashboard)
> move to pack status & statistics pane
> 	modbus link
> 	poller heartbeat
> 	sample age
> 	last poller start/restart
> 	config IP
> 	is unit ID & RS485 control raw usefull?
> 	remove link to marstek/registers.py and other info in that textline
> move to technical info pane - default not visible (same as the "Live now" graph)
> 	battery W
> 	pack capacity
> 	pack V/A
> 	cycles
> 	cell min/max

### Kickoff answers (verbatim summary) — 2026-12-07

> 1: now / 2: Native zero-sum / 3: segmented 4 buttons / 4: visible-disabled / 5: force-charge is NOT zero-sum: take current method and place it as this 2nd mode / 6: yes / 7: yes / 8: both, to re-assess after smoke / 9: remove after move (move = not copy!) / 10: move both to technical info pane / 11: both / 12: no password needed

### Shipped summary (2026-12-07) — UI slice

* `/marstek`: Mode bar (Native zero-sum default; Force charge; Peak/Sauna visible-disabled); Force pane only in Force mode; Native-while-force = Cancel + confirm (**B2c.5b**).
* Status pane with Live (5 s) default off (`?ajax=status`); day/month chg–dis both EMS + Homepower.
* Removed Power flows + Today (moved into Status). Pack status & statistics + collapsed Technical info (AC+DC W, unit ID, RS485).
* Product docs: [`architecture.md`](../architecture.md) § Marstek / UI map (will revise again when RTE / day-month follow-ups ship).

### Smoke follow-ups — kickoff 2026-12-07

**Verbatim (operator):**

> move that B4 item for RET>100% into this phase and kickoff: I need this to be a real valid value
> Day Homepower 0.000: investigate
> Month Homepower 4.03 / 4.44 vs EMS 5.32 / 5.48: investigate

#### B2c.13 — Lifetime RTE must be a real valid value *(moved from B4 known limitation)* — **locked**

* **B4 shipped:** `rte_pct = 100 × dis / chg` from EMS lifetime Modbus; when `dis > chg` UI could show **>100%** and lost clamps to 0.
* **Operator requirement:** RTE on `/marstek` Status must be a **physically valid** value.

| Id | Lock (operator accepted proposal 2026-12-07) |
| :--- | :--- |
| **B2c.13** | Display RTE = `min(100, 100 × dis / chg)` when `chg > 0`. Lifetime chg/dis tiles stay **raw EMS**. When `dis > chg`: show chip **EMS counters inconsistent**. |
| **B2c.13b** | Lifetime loss stays `max(0, chg − dis − usable)` (12% floor usable). |
| **B2c.14** | **Open local day Homepower:** live lifetime delta from `readings` (`MAX−MIN` of `battery_chg_kwh` / `battery_dis_kwh` since local midnight; same spirit as `apply_battery_day_volumes`). Finished days: `daily_history`. Do **not** prefer warehouse `0` over a live today delta. W-integral only if lifetime counters missing. |
| **B2c.15** | **Keep** dual month tiles. Labels: **Month (EMS)** = device monthly registers; **Month (Homepower)** = warehouse sum (`monthly_history` / from daily_history) — tighten subtext so SoT is obvious. |

#### Investigation record — Day Homepower 0.000 *[Certain]*

Smoke: **Day EMS 1.43 / 1.04** vs **Day Homepower 0.000** (`daily_history`). Cause: Status preferred non-null warehouse **0** (stale post-`-daily` midnight delta) over live `readings` math. Fixed by **B2c.14**.

#### Investigation record — Month EMS vs Homepower *[Likely]*

Different SoTs (device month vs sum of warehouse days); gap from pre-observe NULLs + open-day 0. Keep both tiles (**B2c.15**); expect closer after **B2c.14**.

**Kickoff answers (verbatim):** `all proposals ok` (2026-12-07).

### Shipped — B2c.13–15 (2026-12-07)

* **RTE:** `min(100, 100×dis/chg)`; chip when `dis > chg`; lifetime chg/dis stay raw EMS; loss unchanged.
* **Open-day Homepower:** live `readings` lifetime counter delta (`live lifetime delta`); W-integral fallback; finished days still `daily_history`.
* **Month labels:** EMS = device monthly register; Homepower = warehouse sum.
* Poller also caps RTE + sets `ems_counters_inconsistent` (restart poller after sync). PHP recomputes capped RTE even on stale live JSON.

**Operator:** sync → restart Marstek poller → smoke Status (RTE ≤100% + chip; Homepower day ≠ stale 0) → then **B2c.16** → `close B2c`.

### B2c.16 — Work mode → Technical info — **shipped** 2026-12-07

**Verbatim (operator):**

> move work mode out of the status pane on top and move it to to Technical info - if it is anything other than "Self consumption": but put it bold and red and give tooltip that that should not be the case
> assess
> triage into B2c, then list open items if any
> 1: I already asked to move it, what is this question?
> other smokes done

**Locks:**

| Id | Lock |
| :--- | :--- |
| **B2c.16** | Remove **Work mode** from Status; place under **Technical info**. |
| **B2c.16b** | **`inv_state`** moves **with** Work mode. |
| **B2c.16c** | **Self consumption** → normal style; else **bold + red** + tooltip (expected Self consumption; Modbus overrides on top). |
| **B2c.16d** | Status Live (5 s) refreshes Technical Work mode / inv_state. |
| **B2c.16e** | **B2c.13–15** operator smoke **done** (2026-12-07). |

**Shipped:** Status no longer shows Work mode; Technical info has Work mode (EMS) + inv_state; anomaly styling + Live update.

**Operator:** smoke Technical info Work mode → `close B2c`.

---

## 6i. B2d — Charge-cycle history table (open)

**Status:** open (Sequence after **B2c**)  
**Size:** M (triage)  
**Id note:** Operator ordered expand slice “B2b” for remaining triage items; Done **B2b** (Force-Charge) keeps that id → this slice is **B2d**. Settings LAN detect stayed **H5** (Parallel).

### Scope (triage — locks at kickoff)

* Table of every charge-cycle: start–end + reason why.
* Include: timestamp start/end + elapsed, SOC start/end, max net draw, plus other useful fields (kickoff).
* Candidate columns (not locked): reason/source, ΔSOC, energy in/out kWh, avg/max charge W, peak 15-min contribution, mode/intent id, end cause (goal / cancel / fault / mode change).

### Verbatim (operator) — intake 2026-12-07

> table with every charge-cycle start-end and the reason why, including timestamp start-end+elapsed time, SOC start-end, max net draw, etc which are other usefull fields?

No product code until `kickoff B2d` + `implement`.

---

## 6j. B2e — Policy engine remainder (open)

**Status:** open (Sequence after **B2d**)  
**Size:** L  
**Id note:** Operator ordered expand slice “B2c” = prior **B2** body → **B2e**. Design locks `Q1.x`–`Q5.x`, `Q6.1`–`Q6.2` remain authoritative here.

### Scope

* Full policy engine + Modbus control + homepower contract: Peak Guard / Heavy-Load (Sauna) state machine / BMS calibration / remaining Q4.2 states.
* Fills the **B2c** peak-shaving and sauna-prep placeholders with real behaviour.
* Was the single Sequence row **B2** before the 2026-12-07 expand.

No product code until `kickoff B2e` + `implement` (after **B2c** / **B2d** unless operator reorders).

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
* **Known limitation (moved):** Venus EMS lifetime counters can show `dis > chg` (RTE &gt; 100%, lost clamped to 0). **Follow-up pulled into B2c.13** (operator 2026-12-07: RTE must be a real valid value).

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