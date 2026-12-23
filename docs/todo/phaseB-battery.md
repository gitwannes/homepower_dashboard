# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1**–**B1d** / **B2a**–**B2d** / **B2f** / **B4**–**B6** / **B99** Done. **B2i** coding (close held). **B2j** Hold coded (close held: Sofie smoke unconfirmed). **B2h** (filter UX) / **B2e** / **B2g** open. Future roadmap unlettered (no **B3+**).

**Last updated:** 2026-12-23 (**B2j** close held; BE90 Hold smoke OK; **B2i** close held)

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
* [6i3. B2i — Marstek P1 / CT drop detect + root cause (kickoff)](#6i3-b2i--marstek-p1--ct-drop-detect--root-cause-kickoff)
* [6i4. B2j — Mode Hold until time or manual de-hold (close held)](#6i4-b2j--mode-hold-until-time-or-manual-de-hold-close-held)
* [6j. B2e — Policy engine remainder (open)](#6j-b2e--policy-engine-remainder-open)
* [6k. B2f — Discharge probe + watchdog revert (Done)](#6k-b2f--discharge-probe--watchdog-revert-done)
* [6l. B2g — Budget + peak modes + force-capped submode (open, triaged)](#6l-b2g--budget--peak-modes--force-capped-submode-open-triaged)
* [7. Future roadmap](#7-future-roadmap)
* [8. B4 — Pack round-trip loss / rendement (Done)](#8-b4--pack-round-trip-loss--rendement-done)
* [9. B5 — Force-charge W steps + Pack rate / endurance (Done)](#9-b5--force-charge-w-steps--pack-rate--endurance-done)
* [10. B6 — Live sliding “now” graph (Done)](#10-b6--live-sliding-now-graph-done)
* [11. B99 — Nav: Battery link, Settings move, Poll now behind lock (Done)](#11-b99--nav-battery-link-settings-move-poll-now-behind-lock-done)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1`–`B1d` / **B2a**–**B2d** / **B2f** / **B4**–**B6** / **B99** / **A34** / **W4** / **W4b** / **W4c** / **H8** (Done) → **B2j** → **A36** → **B2e** → **B2g** → **B2h** → **W1**. **B2i** and **B2j** In progress (close held). Parallel: **H6** / **H7** / **W3** / **A35**. Future roadmap unlettered.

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
| **B2i** | coding (close held) | bugfix: Marstek lost HomeWizard P1 / CT; battery idle, grid imported. Detect + root cause. Code in clone. Deploy/smoke unconfirmed. Section 6i3. |
| **B2j** | coded (close held) | `/marstek` mode Hold until a time, or indefinite until de-hold. BE90 smoke OK 2026-12-23. Sofie smoke unconfirmed. Section 6i4. Product: [`architecture.md`](../architecture.md) § Marstek. |
| **B2e** | kickoff | Prior **B2** body: Peak Guard / Heavy-Load / BMS cal + remaining Q4.2 states. Kickoff 2026-12-22. Locks not closed. |
| **B2f** | **Done** 2026-12-22 | Discharge probe + watchdog revert on poller death. Section 6k. Product: [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) · [`probe_control.md`](../../marstek/probe_control.md). |
| **B2g** | open (triaged) | Budget + peak modes (Native / Peak shaving: Auto, Sauna prep, Force charge capped). Section 6l. |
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

**Status:** open (Sequence after **B2g**; moved 2026-12-09 on operator order). Triaged 2026-12-09. No kickoff yet.  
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

## 6i3. B2i — Marstek P1 / CT drop detect + root cause (kickoff)

**Status:** coding 2026-12-23. Not closed. Operator deploy BE90 then Sofie.  
**Size:** TBD  
**Depends on:** **B1** observe (poller + P1 + battery W). Not a reopen of **B2f**. Not folded into **B2e** or **A35**.

### Verbatim (2026-12-23, operator)

> battery was force-charged yesterday, sits at about 37% since then, why doens't it discharge to have a +-0 net?

> the battery LED for CT and BT is off -- LED for GRID is up, no WARN - app cannot connect, tried turning it off and onn again, same result
> what do i do

> wifi led is indeed on
> P1 meter (homewizard, that is the only one I have) is operational - homewizard app works ok
> P1 was disconnected in the app - i'm not sure what I did, but now it is operational again
> most important: why did this happen and how can this be avoided! triage as bugfix & kickoff

Placement answers 2026-12-23: letter **B**, new subphase; Sequence **#1** ahead of **A36**; scope **detect + alarm**, plus **find root cause of today's occurrence**.

### Verified facts (2026-12-23, live BE90 + docs)

* After force-charge cancel 2026-12-22 11:23, battery AC stayed **0 W** while grid imported. SOC drifted ~39.1% → ~36.1% (idle drain). Day discharge 2026-12-23 morning was **0.00 kWh**.
* Operator: CT LED off, GRID LED on, WARN off, WIFI LED on. Marstek app showed HomeWizard P1 **disconnected**. HomeWizard app itself stayed operational. Homepower P1 (`logger.py`) stayed Online.
* Self Consumption on Venus requires the paired meter (manual: CT LED = meter connected). Homepower does not read a Marstek CT/P1-link register (`REG_FAULT_CODE` unset). `/marstek` showed work mode Self consumption and Hold.
* After the operator restored P1 in the Marstek app: battery discharged. Brief overshoot to about **-2492 W** with grid export about **-1.9 kW**, then settled (example 09:25: battery about **-558 W**, SOC **37.0%**, Discharge). Native zero-sum is working again.
* Last prior native discharge to the 12% floor: 2026-12-17 ~15:30. From then until 2026-12-22 the pack sat at/under the floor, so a P1 drop in that window would have been invisible.
* Exact drop time is **not** verified. First warehouse evidence of idle-with-import after usable SOC returned: 2026-12-22 ~11:12 (after force-charge cancel / discharge-probe pause). Whether P1 was already down at 11:05 cancel is not verified (poller paused; battery samples null).
* Homepower and the Marstek are two separate HomeWizard clients. Homepower staying Online does **not** prove the Marstek still has the meter.
* Marstek NL install note: HomeWizard P1 needs Local API on, same LAN, IP entered in the Marstek app. FAQ: static IP recommended; if no readings, set CT to another type then re-search HW P1. Community reports HW P1 “beta” drops while the HomeWizard app still works. Those reports are **not** proof of this site’s trigger.

### Root cause (2026-12-23 investigation)

Product write-up: [`docs/architecture.md`](../architecture.md) § Marstek P1 / CT drop detect. Ops checklist: [`docs/power-notes.md`](../power-notes.md) § Marstek P1 / CT.

* **Symptom cause (Certain):** Marstek had no P1/CT session, so Self Consumption did not discharge.
* **Warehouse:** idle-with-import already at **11:12** on 2026-12-22 (Hold 0 W, ~3.5 kW import, SOC 36.2%), after the first cancel and the discharge-probe pause. Same pattern from **11:25** until **09:23** on 2026-12-23. Discharge resumed **09:24**.
* **poller.log:** poller stayed up after 11:23; Modbus reconnects only at the 11:12 and 11:18 starts. No overnight poller death.
* **Trigger of this drop (Unknown):** firmware/session drop, DHCP/IP change, Local API blip, P1 power, the 22 Dec Modbus force/revert/probe sequence, or operator app action. Not proven.
* Homepower poller holding Modbus TCP is **not** shown to have caused the drop.
* Live read-only check 2026-12-23 ~09:49: `/marstek` Modbus OK, Self consumption, Discharge about -500 W. CT LED / Marstek-app P1 pair were not re-probed from this clone.

### Locks (2026-12-23, operator)

Operator locked the Wave 1 answers, then the numeric detect values. `write code` is not the authorize verb.

| ID | Lock |
| :--- | :--- |
| **B2i.1 Detect** | All of these, held continuously: SOC **> 14%** (hardware floor **12%** + **2%** margin); `\|battery\|` **≤ 50 W** (existing Hold deadband); Homepower grid import **≥ 100 W**; hold **4 minutes**. |
| **B2i.2 Mode gate** | Evaluate only in Self Consumption. Do not raise while force-charging. Do not raise under later peak-shaving / forced override. |
| **B2i.3 Surface** | Banner on the main page (`index.php`), banner on `/marstek`, and a `system_logs` row. **A35** notifier stays out. |
| **B2i.4 Sites** | Same rule on BE90 and Sofie (L8). Operator deploys BE90 first, then Sofie. |
| **B2i.5 Root cause** | In this phase: warehouse + `poller.log` timeline, a read-only Marstek/HomeWizard probe (no writes), and an Ops checklist (static IP, Local API, firmware, CT003). |
| **B2i.6 Out** | No Marstek Modbus writes as part of detect. No `notifier.py`. No CT/fault register read (`REG_FAULT_CODE` stays unset). |
| **B2i.7 Resolve UI** | While the fault is active: banner on `index.php` and `/marstek`, and both banners show the time the current fault was detected. When OK again: remove the `index.php` banner. Leave a `/marstek` banner, changed to resolved, with detected time and restored time of the latest fault. A new fault replaces a still-visible resolved banner with the active banners. |
| **B2i.8 Ship** | Detect code and the root-cause write-up ship together. |
| **B2i.9 Detector** | `marstek/poller.py` owns detect. Persist the incident in `app_settings` for PHP. Write `system_logs` from the poller. `logger.py` stays the 1-min P1 writer. PHP only displays. No detect on page load. |
| **B2i.10 Mode signals** | Raise only when Marstek is configured and `marstek_active=1`; no open `force_charge` intent; no `marstek_forced_state`; `work_mode == 1`; watchdog is not paused. |
| **B2i.11 Stale inputs** | Do not raise or keep B2i when Homepower P1 cannot be read, poller heartbeat is stale, Modbus link is down, or battery W / SOC is null. Reset the 4-minute hold. Existing P1 fatal, A15 inactive, and `/marstek` heartbeat/link stay the surface for those faults. |
| **B2i.12 Inactive** | Suppress B2i detect and banners while Marstek is configured but inactive. |
| **B2i.13 Copy + log** | Active, both pages: `Battery idle while the grid is importing. Check the Marstek P1 / CT connection. Detected DD/MM/YYYY HH:MM. Faults: N.` Resolved, `/marstek` only: `Resolved. Battery idle while the grid was importing. Detected DD/MM/YYYY HH:MM. Restored DD/MM/YYYY HH:MM. Faults: N.` Detected time = when the 4-minute hold completes. Restored time = first later sample where the detect rule is false, or where a stale-input suppress starts after an active fault. Banner times are the current / latest fault only. Earlier occurrence times stay in `system_logs`. `system_logs`: one `WARN` at detect, one `SUCCESS` at restore. No per-tick streak. |
| **B2i.14 Resolved dismiss** | The resolved `/marstek` banner stays until the operator presses **X**. Dismiss is stored so a reload does not restore that resolved banner. **X** also resets the fault count to **0**. |
| **B2i.15 Fault count** | Each detected B2i fault increments **N** by 1 since the last **X**. Visible B2i banners show **N**. **X** is on the resolved `/marstek` banner only. |

### Hold-time check (2026-12-23)

* **100 W** is realistic. Native steady-state grid sat about **-50 to +60 W** (avg about **+40 W**). Overnight house draw is **220–333 W**. A 100 W floor sits above normal zero-sum residual and below typical night load.
* Documented native step-up lag is about **90 s**. Index refresh is **60 s**; `readings` are **1-minute**. Operator locked hold at **4 minutes** (above the earlier 2-minute proposal and the 3-minute recommendation). A Hold-to-discharge start lag is still not separately measured. Four minutes covers the known 90 s lag plus that unmeasured start lag with margin.

### Operator answers (2026-12-23, after detect locks)

* Item 1 locked as **B2i.7**.
* Items 2, 3, 4, 6: operator asked for a proposal. Not locked.
* Item 5: operator asked when configured-but-inactive happens.
* Item 7 locked as **B2i.8**.
* Later the same morning: `all ok` on proposals 2–6 (including inactive suppress). Resolved banner stays until manual **X** (**B2i.14**).
* Overlap: a new B2i fault adds the fault count on the banner. **X** resets the count to 0. Previous occurrence times are in the logs, not on the banner (**B2i.15**).

### Item 5 — configured but inactive (verified)

**Configured** means Settings has a Marstek IP. **Inactive** means `marstek_active=0`.

That flag is written on Settings Save: L22 probes Modbus; success sets `1`, fail or offline sets `0` and shows a dismissible modal. Index already shows the A15 banner `Marstek is configured but inactive. Open Settings, fix credentials if needed, and Save to re-probe.` `/marstek` shows the same inactive notice. The poller stays up, keeps the heartbeat, and skips Modbus. Index live battery UI is hidden (L21).

This is **not** the 2026-12-23 P1/CT drop. That incident kept Modbus up, `marstek_active=1`, work mode Self consumption, and Hold.

Not this state: empty IP (not configured; poller exits); poller dead while `marstek_active=1` (still Active; heartbeat stale).

### Proposals (2026-12-23; locked as B2i.9–B2i.14)

Operator confirmed these proposals (`all ok`) and locked resolved dismiss as manual **X**.

### Implement (2026-12-23)

Code is in the clone: `marstek/p1_drop.py`, `marstek/poller.py`, `marstek/p1_drop.php`, `index.php`, `marstek/index.php`. Product docs: [`architecture.md`](../architecture.md), [`deploy.md`](../deploy.md), [`power-notes.md`](../power-notes.md), root [`README.md`](../../README.md). Operator deploys BE90 first, then Sofie, then `watchdog.sh restart`.

### Close (2026-12-23) — held

Operator ordered `close phase`. Last DoD docs audit ran. Product docs match the clone. **Done is held:** BE90 then Sofie deploy, `watchdog.sh restart`, and smoke are not confirmed in this chat. No B2i migrator to delete.

* [ ] Operator confirms BE90 deploy + poller restart + smoke
* [ ] Operator confirms Sofie deploy + poller restart + smoke
* [ ] Then mark **B2i** Done in pipeline and trim this section to pointers

---

## 6i4. B2j — Mode Hold until time or manual de-hold (close held)

**Status:** product Hold coded 2026-12-23. BE90 hold/de-hold smoke OK. Close held: Sofie smoke unconfirmed.  
**Size:** M  
**Depends on:** **B1** observe, **B2b/B5** force-charge write path, **B2c** mode bar, **B2f** forced-state / failsafe, **B2i** detect. Not the same as **B1c** battery-state Hold (±50 W). Not the same as **B2e** HOLD (keep SOC until a heavy load). **B2g** owns the later mode-bar rewrite.

### Verbatim (2026-12-23, operator)

> close phase, then triage a new item: add an additional item to the mode: "Hold" - where a time can be entered untill when the battery should not charge or discharge - also, indefinite hold until manual de-hold is also possibile - kickoff this

Placement answers 2026-12-23: new letter-**B** subphase **B2j**; Sequence **#1** ahead of **A36**.

### Verified facts (2026-12-23, code + docs)

* `/marstek` mode bar today: **Native zero-sum**, **Force charge**, **Peak shaving** / **Sauna prep** (disabled, “Coming in B2e”).
* Product poller writes force-charge and reverts to Self Consumption. It does not command a timed Hold.
* `42010=0` is documented as stop/standby. **B2e O11:** a true SOC-hold register was never probed. `42010=0` is not proven to block both charge and discharge under Self Consumption.
* B2f failsafe reverts leftover forced state when the poller dies. B2j.8 locks the same pattern: revert on poller death, re-apply Hold on restart if not expired.
* **B2i** detect raises when SOC > 14%, `|battery|` ≤ 50 W, and grid import ≥ 100 W for 4 minutes in Self Consumption. An intentional Hold would match that symptom unless B2i is gated.

### Kickoff Wave 1 answers (2026-12-23; superseded by locks below)

Operator text:

> 1 what is an 011 probe? give recommendation for this Q
> 2 data & time or HH:MM until automatic unhold - give best UI recommendation for this
> 3 return to native
> 4 when force-charge (or later peak shaving or sauna prep) is active: add warning: which mode is active and that enabling this will disable that mode
> 5 when B2i is detected: all actions must be disabled until fault is restored: all modes must be disabled
> 6 yes
> 7 yes, same as force charge, confirm

| # | Answer | Status |
| :--- | :--- | :--- |
| **1** | O11 explained. Probe-first candidate `42000=0x55AA` + `42010=0`. | locked in B2j.3 / B2j.4 |
| **2** | Date+time pane + indefinite de-hold. | locked in B2j.5 |
| **3** | At until-time: return to Native zero-sum. | locked in B2j.6 |
| **4** | Warn which mode is active; confirm cancels that mode and starts Hold. | locked in B2j.7 |
| **5** | B2i cancels all modes; restore returns to Self Consumption. | locked in B2j.10 |
| **6** | BE90 and Sofie (L8). | locked in B2j.1 |
| **7** | Persist Hold same as force-charge, including the one-minute Native gap. | locked in B2j.8 |

#### What O11 is

**O11** is an open kickoff item from the original B2 policy, not a Marstek register number. It means: probe the hardware for a dedicated **HOLD** write that keeps charged SOC until a heavy load starts (Q4.2 state `HOLD`). That HOLD is for Sauna prep. It is not B2j Hold (no charge and no discharge until a time). Community maps document `42010=0` as stop/standby. Product revert uses `42010=0` only as part of `42000=0x55BB` + `43000=1`, which returns **Self Consumption**, and Self Consumption **does** charge and discharge. `42010=0` with RS485 still enabled (`42000=0x55AA`) has never been probed as AC idle.

#### Recommendation for Q1

Do **not** wait for B2e O11. Do **not** ship B2j on the revert sequence. Probe one candidate on BE90 before product code: RS485 enable + `42010=0` (setpoints 0), poller paused, watch battery W in sun (would otherwise charge) and under house load (would otherwise discharge). Pass only if `|battery|` stays within the B1c Hold deadband (±50 W) for the hold window. If that write fails, hunt another register then, including an O11-style HOLD if one exists. Product Hold uses the proven write only.

#### Recommendation for Q2 UI

On `/marstek`, Hold is a fifth mode button plus a pane, same pattern as Force charge. The pane has two exclusive choices:

* **Until date and time** — one `datetime-local` field, Europe/Brussels, must be in the future.
* **Until I de-hold** — indefinite; no clock.

Do not use HH:MM alone: at 22:00, `07:00` is overnight and needs a date. While Hold is active, show the until-stamp or “until de-hold”, plus **De-hold** (returns to Native). Start and De-hold use the existing in-page confirm modal. No admin password (same as Force charge).

#### Force-charge persist (Q7 confirm)

Verified product behaviour, not Q1.3 hardware:

* The `force_charge` intent row survives poller restart and NAS reboot.
* Clean SIGTERM / `watchdog.sh stop`: poller reverts to Self Consumption first.
* Dead poller with a forced-state record: watchdog failsafe reverts to Self Consumption.
* Next poller start: if the intent is still open, force-charge is **re-applied**. The pack is Native for about one watchdog minute, then charging resumes.

“Same as force-charge” for Hold means: persist the Hold intent; on poller death revert to Native (battery may charge/discharge for about a minute); on restart re-apply Hold if the until-time has not passed (or if indefinite). It does **not** mean the pack stays at 0 W the whole time the poller is down.

### Kickoff Wave 2 answers (2026-12-23; superseded by locks below)

Operator text:

> all ok/yes
> 6: B2i cancels all modes: when B2i is restored: revert to default (self consumption)

| # | Answer | Status |
| :--- | :--- | :--- |
| **1** | Accept probe-first. | locked in B2j.3 / B2j.4 |
| **2** | Accept date+time pane + indefinite de-hold. | locked in B2j.5 |
| **3** | Confirm cancels the other mode and starts Hold. | locked in B2j.7 |
| **4** | Suppress B2i while Hold is active. | locked in B2j.9 |
| **5** | B2j ships B2i mode-cancel on `/marstek`. Revises B2i.6. | locked in B2j.10 |
| **6** | B2i cancels all modes; restore returns to Self Consumption. | locked in B2j.10 |
| **7** | Accept the one-minute Native gap on poller death. | locked in B2j.8 |
| **8** | Manual De-hold returns to Native. | locked in B2j.6 |
| **9** | Refuse Start if until-time is already in the past. | locked in B2j.6 |

Wave 1 items **3**, **4**, **6**, **7** stay as answered, pending the same lock pass.

#### Hold vs B2i (closed 2026-12-23)

Operator selected: suppress B2i only while Hold is active. If B2i is active otherwise: cancel all modes, disable the mode bar, restore to Self Consumption. Cost accepted: a P1/CT drop during Hold stays hidden until Hold ends.

### Locks (2026-12-23)

| ID | Lock |
| :--- | :--- |
| **B2j.1 Scope** | `/marstek` mode **Hold**: battery must not charge or discharge until a chosen date+time, or indefinitely until manual De-hold. Sites BE90 and Sofie (L8). |
| **B2j.2 Not these** | Not B1c observe Hold (±50 W classification). Not B2e / O11 sauna SOC-hold. |
| **B2j.3 Control path** | Do not wait for O11. Do not use the Self Consumption revert sequence as Hold. Candidate write: `42000=0x55AA`, setpoints 0, `42010=0`. Product Hold uses only a write that has passed the BE90 probe. If the candidate fails, hunt another register then. |
| **B2j.4 Probe gate** | Before product `implement`: operator probe on BE90, poller paused. Pass = `|battery|` stays within ±50 W while the candidate write is held, covering a charge-risk interval (sun) and a discharge-risk interval (house load). Agent does not deploy or run the probe. Sofie uses the same proven write at deploy smoke. |
| **B2j.5 UI** | Fifth mode button **Hold** plus a pane, same pattern as Force charge. Exclusive choices: **Until date and time** (`datetime-local`, Europe/Brussels, must be in the future) or **Until I de-hold**. While active: show until-stamp or “until de-hold”, plus **De-hold**. Start / De-hold / mode switch use the in-page confirm modal. No admin password. |
| **B2j.6 End** | At until-time, or on De-hold: return to Native zero-sum (Self Consumption). Refuse Start if until-time is already in the past. |
| **B2j.7 Mode switch** | If Force charge (or later Peak shaving / Sauna prep) is active, warn which mode is active and that enabling Hold will disable that mode. Confirm **cancels** that mode and starts Hold. |
| **B2j.8 Persist** | Same as force-charge: Hold intent survives poller restart and NAS reboot. Poller death / SIGTERM / failsafe reverts to Self Consumption (about one watchdog minute Native). Restart re-applies Hold if still open and not expired; if expired, stay Native. |
| **B2j.9 B2i during Hold** | Suppress B2i detect while B2j Hold is active. Reset the 4-minute hold. After Hold ends, B2i may raise on the normal rule. |
| **B2j.10 B2i cancel** | When B2i is active: cancel all modes (Hold, Force charge, later Peak / Sauna), disable the mode bar, write Self Consumption. When B2i is restored: stay / revert to default Self Consumption. Revises **B2i.6** (detect may cause a revert write). |
| **B2j.11 Out** | No index Hold banner unless later asked. No Hold-drift alarm. No B2e policy engine. Peak / Sauna stay placeholders. |

### DoD (before code / at ship)

* [x] Hold probe CLI in clone (`probe_control.py hold`); operator deploys it, then confirms BE90 Hold probe PASS (B2j.4) — run 21 discharge-stop and run 25 charge-stop, both `|battery|=0 W`
* [x] Operator says `implement`
* [x] Product code + docs match locks B2j.1–B2j.11
* [x] Operator confirmed BE90 hold/de-hold, both indefinite and timed (2026-12-23). Live `/marstek` shows the Hold pane and remaining-time script.
* [ ] Operator confirms Sofie Hold smoke

### Close (2026-12-23) — held

Operator ordered `close phase`. Last DoD docs audit ran. Product docs match the shipped Hold behaviour. **Done is held:** Sofie Hold smoke is not confirmed in this chat. No B2j migrator to delete.

---

## 6j. B2e — Policy engine remainder (kickoff)

**Status:** kickoff 2026-12-22 (operator proceeded out of Sequence; **A36** remains #1). Locks not closed.  
**Size:** L  
**Id note:** Operator ordered expand slice “B2c” = prior **B2** body → **B2e**. Design locks `Q1.x`–`Q5.x`, `Q6.1`–`Q6.2` remain the starting point. Later **B2f** / **B2g** / **W3** cuts can revise them at this kickoff.

### Scope (placement; not locked)

* Full policy engine + Modbus control + homepower contract: Peak Guard / Heavy-Load (Sauna) state machine / BMS calibration / remaining Q4.2 states.
* Older text said B2e fills the **B2c** Peak shaving and Sauna prep placeholders. **B2g** later claimed the mode bar and Auto / Sauna prep / Force submodes. Boundary is open.
* Was the single Sequence row **B2** before the 2026-12-07 expand.
* Stale gate “after **W1**” is superseded by the current pipeline (B2e is Sequence #2; W1 is #5).

### Verbatim (2026-12-22, operator)

> kickoff B2e

Operator then selected: proceed with B2e kickoff now (reorder / skip A36 for this kickoff). Sequence row order was not changed.

### Verified facts (2026-12-22, code + docs)

* **Prereqs Done:** B2a write map, B2b/B5 force-charge, B2c placeholders, B2f forced-state / failsafe / ops discharge probe, H8 heartbeat. Poller product path applies `force_charge` and reverts leftover `force_discharge`. It does not command discharge.
* **UI:** `/marstek` Peak shaving and Sauna prep are disabled, title “Coming in B2e”.
* **Settings:** `site_lat` / `site_lon` exist. Q2.3 policy flags and Open-Meteo fetch do not exist in code. `expected_monthly` has `expected_kwh` and `expected_irr`.
* **Intent table:** `marstek_intent` already has `target_start_ts` and `duration_min`. Product poller only consumes `force_charge`.
* **Quarter inputs already live:** index Capacity Peak uses P1 `active_power_average_w`, `montly_power_peak_w`, and a clock-aligned 15-minute projection. A12 stores monthly Fluvius `piekvermogen`.
* **HOLD (O11):** never probed. `42010=0` is documented as stop/standby, not as SOC hold.
* **Control path conflict:** Q4.2 `ACTIVE_SHAVE` returns to native Self Consumption. B2f proved forced discharge (`42010=2` / `42021`) up to about 2492 W.
* **Peak Guard vs reserve:** Q4.2 IDLE intervenes only if `marstek_peak_reserve_soc_pct > 0`. Q3.1 default is 0% on heavy-load sites.
* **Numeric holes still open:** O8 `lead_h`, O9 “ceiling threatened”, Q4.3 `safety_margin_w`, BMS 30-day / ~1000 W / 1–2 h hold, Tonight / Tomorrow clock times, heavy-load duration, heavy-load `target_soc`.
* **W3** is Parallel and open. Sauna cap write cannot ship without it. **B2g** owns the budget arbiter in the later triage text.

### Open for kickoff

Wave 1 (asked 2026-12-22; answers not locked):

* What B2e ships versus what stays in **B2g**.
* Whether Sauna prep / cap waits for **W3**.
* HOLD: probe O11 in this phase, drop HOLD, or ship without a probed hold register.
* Peak Guard / heavy-load shave: native Self Consumption, forced discharge, or mixed.

No product code until locks are in this section and the operator says `implement`.

---

## 6k. B2f — Discharge probe + watchdog revert (Done)

**Status:** **Done** **2026-12-22** (Last DoD; operator `close phase`).  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md) · [`marstek/probe_control.md`](../../marstek/probe_control.md).

### Shipped summary

* Ops discharge probe: `probe_control.py discharge --export-guard-w 50`, steps 500 / 1000 / 2000 W, house-load cap, pause window. DS723 PASS run 19.
* `marstek_forced_state` before forced writes; failsafe revert without the poller; SIGTERM/SIGINT revert; leftover discharge not resumed.
* Watchdog `pause` / `resume`; during a pause, failsafe runs only when the probe heartbeat is stale. Kill of a live discharge probe: DS723 PASS run 20.
* Operator 2026-12-22: discharge at **-2492 W** is already smoked; **B2f.2** closed on that statement. The 70-100% forced-path sample was non-blocking and was not re-queried in this close.
* Operator 2026-12-22: timestamp and failsafe heartbeat-cleanup smokes OK.

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `deploy.md` / `roadmap.md` / `power-notes.md` / `probe_control.md` / `pipeline.md`).
* [x] Pipeline **Done**; carry-over clear of **B2f**. **B2e** unblocked.
* [x] Phase section keeps the delivery record below; product behaviour lives in the product docs.
* [x] Operator accepted via `close phase`.
* [x] No B2f migrator files.

### Delivery record (kept)

**Implementation status (2026-12-09, operator `implement`):**
* **B2f.3 (done in code):** `app_settings.marstek_forced_state` is written before every forced write (charge apply) and deleted only after a verified revert. A failed revert at goal no longer marks the intent `completed`; it stays open and retries each tick. `_fetch_open_intent` takes an `intent_type` argument; `force_discharge` is read by startup reconcile. Discharge writes shipped later in B2f.1.
* **B2f.4 (done in code):** `marstek/failsafe_revert.py` reverts without the poller and reads back 42010 / 43000. `marstek/watchdog.sh` runs it from `ensure` (before restart), `stop` and `start` only when the record exists. A failed revert keeps the record.
* **B2f.5 (done in code):** SIGTERM / SIGINT unwind to `run_forever` and revert Modbus state in `finally`. Startup reconcile runs once per process after the first good read: leftover discharge reverted and closed as failed; no open charge reverts (idempotent, Q2); open charge resumes with the record kept.
* **B2f.7 smoke test (DS723, 2026-12-09 16:33 to 16:36):** PASS for `stop`, `start`, `restart`, `pause 2`, `resume` and `ensure` during and after the pause; `src=cli`, `src=ensure-cli` and `src=dsm` tags confirmed in `poller.log` (the `src=dsm` tag on the 16:32 DSM tick). One `not_ok` (orphan without lock) at about 16:32, self-healed by `watchdog_sweep_orphans`. Cause [Likely] (log timeline): the DSM minute task and the manual stop/start interleaved, and the lock file was removed while a poller was alive. Fixed in B2f.8. B2f.5 SIGTERM with an open charge: PASS 2026-12-22 (see below).
* **B2f.8 smoke test (DS723, 2026-12-09 16:40):** PASS for serial `stop`, `ensure`, and `start` (no overlap, one poller, no `poller.lock kept`). Open: the busy-skip path (`ensure` during a manual command) and the 30 s orphan grace.
* **B2f.8 (written 2026-12-09):** `watchdog.sh` takes a watchdog-wide mutex (`watchdog.lock.d`, mkdir) for every state-changing command; `ensure` skips the tick if the mutex is busy. `clear_lock` keeps `poller.lock` while any poller process is alive. The orphan sweep skips Python pollers younger than 30 s (still starting). Note: `pause` during an active charge ends the charge via the shutdown revert; the startup path resumes it after expiry.
* **B2f.7 (written 2026-12-09):** `watchdog.sh pause <min>` (1-120 min) writes `marstek/watchdog.pause` (epoch expiry), stops the poller, runs the failsafe if a record exists, and blocks `ensure`/`start` until expiry or `resume`. `poller.py` refuses to start while the flag is active. `log()` writes stdout and `poller.log` with a source tag (`src=cli`, `src=ensure-cli`, `src=dsm`). `ensure` logs only when it acts. The startup wording is fixed (`forced-state record re-set on re-apply`).
* **B2f.1 (written 2026-12-09; smoke-tested on DS723 2026-12-09, runs 8-13; PASS at 50 W on run 19, 2026-12-17):** `marstek/probe_control.py discharge --export-guard-w <W>` runs steps 500 / 1000 / 2000 W (`--discharge-hold-s`, default 60). Each setpoint is capped at `floor((solar + P1 - battery_L6 - 100 W) / 50) * 50` (house = solar + grid - battery, solar from the latest `readings.solar_power`, same source as the poller). Ramp limit 500 W per 10 s in both directions. Abort on SOC <= 20 %, P1 unreadable for 3 polls, or P1 export beyond `--export-guard-w`. Start gate SOC >= 25 %. Refuses `--force`, and refuses unless `watchdog.sh pause` has at least planned length + 120 s left (planned = 260 s at 60 s holds). Writes `marstek_forced_state` (kind `force_discharge`) before the first write. Normal end ramps down to 0 W first. Abort reverts immediately (no ramp). The record is deleted only after readback of 42010=0, 42021=0, 42000=0x55BB, 43000=1. A failed readback keeps the record for the failsafe. `watchdog.sh` `kill_all_pollers` now polls up to `KILL_WAIT_SEC=10` for TERM'd pollers to exit before SIGKILL (replaces the fixed 2 s sleep). Offline simulation (fake Venus, temp folder, not in repo): cap holds 2000 W at 1400 W on a 1500 W house; house drop aborts on export and reverts with the record cleared; a failed 43000 readback keeps the record; pause expiry aborts. Added after the first review (same day): `P1Reader` thread (1 s poll, value older than 3 s treated as unknown); fast sampling on 9 of 10 ticks (2 Modbus chunks, full read on tick 1 and every 10th); compensated sleep so the loop period is `interval_s` minus the tick time; pre-flight gate (polls P1 up to 5 s before any write, rc 2 if P1 is already beyond the guard or unreadable). The pre-flight gate only checks before arming; it does not stop an export swing after arming. Step skipped (not aborted) when the cap leaves no headroom. **Export guard acceptance value: 50 W** (operator decision 2026-12-09). The 42000 = 0x55BB readback is closed by the DS723 runs (record cleared only after the readback matches). Open: solar freshness is unverified (`readings` timestamp is text and not checked). Operator run (DS723, operator runs it; agents do not deploy): `./watchdog.sh pause 8`, then `marstek/probe_control.py discharge --export-guard-w 50` with a steady house load on, then `./watchdog.sh resume`.
* **B2f.1 DS723 smoke (operator, 2026-12-09, runs 8-13):**
  * Run 8, guard 50 W: 500 / 1000 / 2000 W held, clean pass (code before the P1 thread and fast reads; loop time not recorded).
  * Run 9, guard 50 W: abort in `discharge_500W` at arming, P1 -66 W, setpoint 0 W (no setpoint written). Revert verified per operator console.
  * Run 10, guard 100 W: pass, loop_avg 2.48 s (P1 thread in, full Modbus reads every tick).
  * Run 11, guard 50 W: pass, loop_avg 1.29-1.31 s (fast reads in).
  * Run 12, guard 50 W: abort in `discharge_500W` at arming, P1 -75 W, setpoint 0 W. Revert verified per operator console.
  * Run 13, guard 100 W: pass, loop_avg 1.04-1.05 s (compensated sleep in).
  * Cause of the 50 W arming aborts (operator statement): ironing caused multi-kW load swings (1-minute history from -61 W to +4242 W). Not a cap or code fault.
  * **Acceptance threshold: 50 W.** Passes at 50 W exist (runs 8 and 11), but no 50 W run on the sleep-fix code. Run 19 (below) is the first full pass on the final code.
  * Run 17, guard 50 W, final code: 500 and 1000 W passed capped at 400 and 350 W; 2000 W aborted on export breach (P1 -56 W at setpoint 900 W, after a 600 W house-load rise). Revert verified. Rises need a fix (slow rises), not yet implemented.
  * Run 18, guard 50 W, final code: rc=0. All steps held but capped at 400-500 W; 1000 and 2000 W setpoints not reached. Controller, hold and revert verified; the step targets were not exercised.
  * **Run 19, guard 50 W, final code: PASS (rc=0).** 500, 1000 and 2000 W held uncapped (`capped=False`), loop_avg 1.04-1.05 s, ramp-down to 0 W, revert verified and record cleared. House load during the run: not recorded (operator to confirm; the uncapped 2000 W hold implies at least about 2.1 kW of house load). Run output: `probe_out/run-20261217-090154-19`. This closes the 50 W acceptance item for B2f.1.
  * Run 14, guard 50 W: 500 W step passed (loop_avg 1.07 s); 1000 W step aborted at setpoint 600 W, P1 -94 W; revert verified and record cleared (first abort at a non-zero setpoint).
  * Run 15, guard 50 W: fail, step 500 W exceeded its time budget. The cap hunted 300-400 W, and each 50 W change reset the exact-equality hold timer. No export breach; revert verified.
  * **Fix (operator `implement`, 2026-12-09; DS723 runs 17-19):** the hold timer runs while the setpoint is within 100 W of the cap (`DISCHARGE_HOLD_BAND_W`). The house load is the smaller of the raw estimate and a 20 s rolling median (`HouseLoadWindow`, min 5 samples): drops follow at once, rises need the median. The exact-zero rule stays for the no-headroom case. Trade-off: a rise is followed about 10 s later, so a fast house load drop can trip the 50 W guard more often.
  * **Pause gap fix (operator `implement`, 2026-12-17; DS723 PASS 2026-12-22 run 20):** while a pause is active, `ensure` reverted nothing, so a dead probe (kill -9, dropped SSH) held forced discharge until pause expiry. Now the probe writes `marstek/probe_discharge.heartbeat` every tick (removed after the revert), and during a pause `ensure` runs `failsafe_if_forced` only when a forced-state record exists and the heartbeat is missing or older than 30 s. A live probe is never reverted underneath. Run 20: operator `kill -9` pid 31584 during the 2000 W hold; DSM tick 11:10:03 failsafe reverted (`42010=0`, `43000=1`); `marstek_forced_state` absent; poller `health=ok` after resume. Heartbeat file leftover dated 11:08 (expected after kill -9).
  * **Follow-up (operator `implement`, 2026-12-22; smokes OK, operator 2026-12-22):** successful failsafe removes leftover `probe_discharge.heartbeat` after the record is cleared. Watchdog console `log`/`vlog`/`status` and all `probe_control.py` console lines are timestamped `YYYY-MM-DD HH:MM:SS`.
  * **B2f.5 SIGTERM (DS723, 2026-12-22):** PASS. Charge id=10 active 2000 W, goal 80%, SOC 36.2. `watchdog.sh stop` at 11:17:55. Log: `marstek poller stopped (SIGTERM)`, then `shutdown: reverted to Self Consumption`. DSM `ensure` restarted the poller at 11:18:07 because `stop` does not hold a pause. Startup resumed open charge id=10 and re-set the forced-state record. Later `start` was a no-op (`already healthy`).
  * Known limit, not a close blocker: the guard is a single-sample trip (no debounce). Debounce was not added. High-setpoint abort was seen on run 14 (600 W, P1 -94 W) and run 17 (900 W, P1 -56 W).
* **B2f.2:** closed 2026-12-22 on operator statement that discharge at -2492 W is already smoked. B2f.6 discharge case PASS 2026-12-22 (run 20). Charge case PASS 2026-12-09 15:52.
* **Behaviour (confirmed by operator 2026-12-09, option "resume"):** every poller start writes the Self Consumption revert when no charge is open, so a native work-mode change is reset on each restart (locked Q2). A watchdog revert during an open charge is followed by a re-apply on restart, so the failsafe pauses a charge for about one minute rather than stopping it. **B2f.6 test expectation:** revert in the log, then re-apply after restart while the charge intent is open.
* **Failsafe test run (2026-12-09, DS723, charge id=7 500 W goal 75%):** `kill -9` on the poller at about 15:51. Watchdog restarted it at 15:52:05. `[failsafe] OK revert: force_mode 42010=0 work_mode 43000=1`. Startup resumed id=7 at 15:52:07 (soc 70.0). **PASS for the revert-then-resume path.** Startup wording fixed 2026-12-09 (see B2f.7 above). **Completion PASS (2026-12-09, DS723):** charge id=7 reached soc 75.0 at 16:27:46 and logged `completed`; the completed line is written only after the revert succeeds and the forced-state record is deleted. The `marstek_forced_state` row is absent in `app_settings` (operator query, empty result). Clean SIGTERM (B2f.5) PASS 2026-12-22 (see above).

**Status:** **Done** **2026-12-22**. Kickoff history below is the delivery record.  
**Size:** S (probe) + M (watchdog subphases)  
**Id note:** Operator order 2026-12-09 was `B3`. `B4` was already Done, so the operator confirmed re-lettering to **B2f** (2026-12-09). Former **B3+** backlog is now unlettered **Future roadmap**.

**Verbatim (2026-12-09, operator):**

> B3 = discharge probe+watchdog event

> triage all watchdog tasks as subphase

### Verified facts (2026-12-09, operator DB query)

* Native discharge: `MIN(ac_power_w)` = **-2492 W** over 11,479 samples where `ac_power_w < 0` (`marstek_samples_1s`).
* The same -2492 W floor appears in SOC bands 10–60%. No discharge sample exists at SOC 70–100%.
* **Correction (operator, 2026-12-09 12:35):** the peak SOC for the **be90** pack is **68%** (CSV below). The "51%" figure from earlier was sofie-side and is superseded. The site the -2492 W query ran on is not recorded here; operator to confirm.
* **Not yet proven:** forced discharge write path (`42010=2` / `42021`). Native discharge does not prove that path.

### BE90 evidence (2026-12-09, operator CSV `C:\data\downloads\0diak4fzj.csv`, Sun 6 Dec)

* Source: **be90** (DS723), the B2f pack. Operator confirmed 2026-12-09 12:35 that the sauna is on be90 only. 1440 rows at 1-minute resolution, columns Grid total / Home / Solar / Battery / SOC. No timestamp column, so clock times are not verified. No mode column, so the sauna discharge mode is not verified.
* **Peak SOC on this day: 67.7%.** Sofie data is disregarded here (its own max was about 50%, operator).
* **Charge:** about 1992 W, SOC 9.4% to 67.7% over about 105 min. Stored energy about 3.0 kWh from about 2.0 kW in, roughly 80–85% charge efficiency [Likely].
* **Sauna discharge (the sauna was the operator's load):** Home peaked at about 9.2 kW. Battery held at -2492 W for about 60 min, from SOC 65.8% to 12.8%. Grid stayed about 6.2–6.4 kW during the sauna. [Certain for the CSV values]
* **Ramp export:** at minute 780 Home was about 1.3 kW while the battery was already at -2492 W. Grid went to -917 W, then +28 W and -5 W over the next two minutes. About 0.02 kWh exported in total. [Certain for the values; cause Likely: discharge started before the load arrived]
* **Implication 1:** the 2492 W ceiling was sustained for 60 min under a 9 kW load. This is measured evidence for the ceiling, independent of a probe.
* **Implication 2:** an overshoot ramp exports even in native mode. A load-cap alone does not prevent transient export. The forced path needs a ramp limit.
* **Implication 3:** with the battery at full output, grid import sat at about 6.3 kW, right at the 6.25 kW planning ceiling. B2g needs full battery output at every sauna start.
* **Open:** the CSV has no timestamps, so the sauna and charge clock times are unverified. Cross-check against `marstek_raw` on be90.
* **Operator confirmations (2026-12-09 12:37):** the Sofie unit is the same model and firmware as be90 (Sofie data remains disregarded for this CSV). The -2492 W query ran on be90. be90 has the sauna load.
* **SOC during Sun 6 Dec:** the CSV holds 11.8–12.5% with battery at 0 W from about row 880 to 1436, so the device held the floor through the day. The last valid value is 12.0%.
* **Open (safety-relevant): SOC 12.0% to 6.8% with the pack idle.** Operator reports the pack idle. Nothing in the repo commands a discharge at that level. Native Self Consumption should stop near 12%. Drop of 5.2 points = about 0.27 kWh over about 60 h, so about 4–5 W average. [Likely: standby draw or a SOC estimate change; not verified]

### Investigation results (2026-12-09 13:25, DB pull on be90)

* **AC side is idle:** `ac_power_w` averages 0.01 W over 127,112 rows with |AC| ≤ 50 W and SOC < 12.5%. Hourly AC is 0.0 from Dec 7 18:00 onward. Work mode stays 1 (Self consumption). `fault_code` is NULL on every row.
* **Lifetime counters are flat:** `total_dis_kwh` = 5.48 and `total_chg_kwh` = 5.32 from Dec 7 17:00 to Dec 9 13:00. No AC energy left the pack in that window.
* **DC side is not idle:** `dc_power_w` averages +4.82 W in the same idle rows. Energy check: 4.82 W × 44.4 h ≈ 214 Wh. SOC fell 12.9% → 8.6% = 4.3 pp × 51.2 Wh/pp (capacity from `marstek_charge_cycles`, 5.12 kWh) ≈ 220 Wh. Match within SOC rounding. [Likely: internal standby draw of BMS/inverter. DC sign convention not verified.]
* **The drain predates the Dec 7 cycles:** SOC drifts about 0.1 pp/h from Dec 6 20:00 (12.3%) with AC at 0 W. The 12% "floor" does not stop this internal draw.
* **Cells are weak evidence:** `cell_min_v` moves 3.26 → 3.254 V over the same span. LFP plateau is flat there, so voltage does not separate real depletion from estimator drift.
* **Sample coverage is ~64%:** 151,203 rows over 235,438 s. Hourly rows are about 2,300 of 3,600. Raw AC integrals undercount by about 1.56×. Corrected, Dec 7 discharge is about 0.94 kWh vs the counter's 1.04 kWh (about 10% apart). Charge shows the same ~10% gap.
* **Side issues:** `temp_c` is NULL on all rows. `inv_state` reads 39xxx values from Dec 7 13:15 to 17:13 (looks like a register misread; not related to the idle drain). Last charge cycle ended Dec 7 ~13:55; no intent is open (all `force_charge` rows are `cancelled`, last Dec 7 17:12).
* **Manual read resolved:** operator's manual SOC now reads 8.6%, matching the DB (8.6% at 13:00). The earlier "50,6%" is treated as a typo or stale entry (not confirmed). No charge appears in the DB on Dec 8–9 (AC 0.0 all hours). Dashboard 6.8% quoted earlier is not in the DB.
* **Open:** read source (app vs display) and charging status were not answered.

### Investigation: where did 12% → 6.8% go (proposed, not run)

Data sources, on be90 (`/volume1/web/`):
* `marstek_raw.db`: `marstek_samples_1s` (`ts` epoch seconds, `soc_pct`, `ac_power_w` where negative = discharge, `dc_power_w`, `work_mode`, `inv_state`, `fault_code`); `marstek_diag_60s` (`total_chg_kwh`, `total_dis_kwh` lifetime counters, `cell_min_v`, `cell_max_v`, `temp_c`). 30-day rolling window, so Dec 6 is still available.
* Web DB (same DB as the `/marstek` page; verify with `.tables`): `marstek_intent` (open intents) and `marstek_charge_cycles` (Discharge state).

Steps, in order:
1. **Gaps:** confirm the 1 s rows cover the window. `_flush_samples` returns False on a SQLite lock; whether those rows are retried is not verified in code. A gap can hide real discharge.
2. **AC energy:** sum `ac_power_w` over the window. Negative sum = energy left at AC.
3. **Lifetime counter:** the change in `total_dis_kwh` over the same window. Compare with step 2.
   * Counter rose by about 0.27 kWh: energy left the pack through AC. The 1 s stream missed it (gap) or the discharge was not in `ac_power_w`.
   * Counter flat: the loss is internal (standby, BMS, or SOC estimator).
4. **Cells:** `cell_min_v` and `cell_max_v` at the 12% plateau (Dec 6) vs now. A real depletion shows cell sag. Flat cells with SOC down points to the SOC estimate.
5. **Modes and faults:** group `work_mode`, `inv_state`, `fault_code` over the window. Any change to Discharge or Hold, or any fault, is a lead.
6. **Intents:** any open `marstek_intent` or charge cycle since Dec 6 20:00.
7. **Independent SOC:** read SOC on the Marstek device display or app and compare with the dashboard. Rules out a poller or display error.
8. **Idle draw:** mean `ac_power_w` while `|ac_power_w|` is under 50 W. A mean near -4 W would match the observed drop.

Epoch for Dec 6 20:00 CET is 1796583600 (use for `ts >= ...` in SQL).

### Kickoff facts (2026-12-09, code read; not locked)

* **Prereqs:** B2a probe CLI, B2b/B5 force-charge path, H2/H3 watchdog and heartbeat: all Done. No blocking prereq.
* **[Stale at close 2026-12-22]** Discharge probe did not exist at kickoff. It shipped in B2f.1.
* **Revert helper exists:** `marstek/control.py` `revert_self_consumption` writes `42010=0`, `42021=0`, `42000` disable, `43000=1`. Reusable.
* **[Stale at 2026-12-09 kickoff close; superseded by B2f.4 / B2f.5]** the poller had no SIGTERM handler and the watchdog killed without revert; startup did not revert. Current state: SIGTERM / SIGINT handler and `finally` revert are in `poller.py`; the failsafe runs from `watchdog.sh`; startup reconcile handles leftover discharge.
* **Resolved in B2f.1:** `kill_all_pollers` waits up to `KILL_WAIT_SEC=10` (bounded poll) before SIGKILL, replacing the fixed 2 s sleep.
* **Watchdog is bash.** It cannot write Modbus itself. Revert needs a Python entry point via `run_python.sh` (already a variable in `watchdog.sh`).
* **Forced discharge is not zero-sum.** Forced charge imports from the grid at setpoint. By the same logic, forced discharge at 2500 W with 300 W house load exports about 2.2 kW to the grid. `[Likely]`, not yet measured.

### Kickoff answers (2026-12-09, operator)

* **Q2 — revert when no intent is open:** always write Self Consumption (`42010=0`, `42021=0`, `42000` disable, `43000=1`) when the poller is found dead. The write is idempotent.
* **Q3 — manual `watchdog.sh stop`:** revert on stop as well as on restart and sweep.
* **Q4 — probe export:** capped. Discharge setpoint must not exceed measured house load, so no energy is pushed into the grid.
* **Q6 — tests:** the operator performs the probe and the kill test on the NAS.
* **Q7 — scope:** one item, B2f. Watchdog subphases first, then the probe.

### Kickoff pending (operator ack needed)

* **Q1 — feasibility (locked 2026-12-09):** yes on DSM (Linux). Python `signal.signal(SIGTERM, ...)` works on DSM, and the watchdog already runs under bash as a DSM task. Recommended design: poller TERM handler **and** a watchdog-side revert after the kill sweep. SIGKILL cannot be caught, so the watchdog must revert after the process is dead.
  * **Kill-wait ack (locked 2026-12-09):** replace the fixed 2 s wait with a bounded poll (about 10 s) for poller exit, then SIGKILL, then the watchdog revert regardless.
  * **Timing constraint:** `kill_all_pollers` waits 2 s before SIGKILL. A Modbus write with a 2.5 s client timeout can exceed that. The wait must be extended (bounded) so the in-process revert can finish, and the watchdog revert is the fallback.
* **Q5 — measurement plan (locked 2026-12-09, operator "all ok"; see the export-cap conflict under Open for kickoff):**
  * **Discharge probe:** for each setpoint step (proposed 500, 1000, 2000, 2500 W, about 60 s each) record commanded setpoint (`42021`), AC power (`30006`), SOC before and after, P1 grid W, house load, and the work-mode / fault registers. Derive: achieved discharge vs setpoint, settle time, export to grid (must stay about 0 under Q4), and the sustained ceiling at the SOC tested.
  * **Revert check:** readback of `42010=0`, `42000` disabled, `43000=1`, `42021=0`.
  * **Watchdog kill test:** time from poller kill to device revert, and whether the device is back in Self Consumption afterwards.
  * **Safety stop (locked 2026-12-09):** abort the probe at SOC 20% (hardware floor is 12%), revert to Self Consumption.

### Kickoff update (2026-12-09, operator)

* **Maintenance pause:** approved (`watchdog.sh pause <minutes>`, expiring flag; `ensure` and poller respect it).
* **Battery state (superseded 2026-12-09 15:10):** the 6.8% reading (operator screenshot, earlier 2026-12-09) is superseded. The DB showed 8.6% at 13:00, and the operator confirmed 8.6% manually. The pack was then force-charged to 80% (intent 6, completed 15:10:44), and it is now about 73% after the heater test. The blocker no longer applies.
  * **Historical note:** the 6.8% reading and the "Hold, 0.00 kWh useful" panel state were never read from the DB. The idle-drain investigation (§6k) explains the drop: about 4.8 W of internal standby draw, not AC output.
* **Probe start gate (locked 2026-12-09):** start only at SOC ≥ 25%. Full ladder (500 / 1000 / 2000 / 2500 W, about 60 s each) uses about 0.1 kWh, about 2% SOC on a 5.12 kWh pack, so 25% leaves margin above the 20% abort.

### Kickoff Q&A (2026-12-09, watchdog cadence and probe interaction)

* **Watchdog `ensure` every minute: still needed.** It is the only component that runs when the poller is dead, so it is the only place a post-SIGKILL or crash revert can happen. The 1-minute DSM Task Scheduler interval is the floor, so worst-case revert latency is about 60 s plus revert time. Healthy path stays exit 0 with no Modbus traffic. The revert branch fires only on a dead-poller transition.
* **Probe vs watchdog conflict (new, pending ack):** `probe_control.py` refuses to run while the poller heartbeat or lock looks live. Its documented fix is `watchdog.sh stop`, but the minute `ensure` then restarts the poller within about 60 s. Proposal: a maintenance pause (`watchdog.sh pause <minutes>`) that writes an expiring flag. `ensure` and the poller respect it, and the probe and kill test run inside that window. Approved 2026-12-09 (see Kickoff update).

### B2f.1 kickoff answers (2026-12-09, operator)

* **2500 W step:** dropped. The probe runs up to 2000 W. The sustained 2492 W ceiling rests on the Dec 6 native data. The sauna rule stands.
* **Export margin:** the discharge setpoint must stay at least 100 W below measured house load.
* **Export guard breach:** abort. Revert to Self Consumption and end the probe.
* **Ramp limit:** setpoint changes are capped at 500 W per 10 s.
* **Kill-wait fix (locked 2026-12-09):** included in B2f.1. The fixed 2 s wait in `kill_all_pollers` becomes a bounded poll of about 10 s, then SIGKILL, then the watchdog revert.

* **Persistence:** `marstek_forced_state` (kind `force_discharge`) is written before every discharge write and cleared only after a verified revert. The B2f.4 failsafe and B2f.5 startup reconcile rely on it.
* **Results storage:** the existing `probe_store.ProbeCapture`.
* **CLI shape:** new subcommand `discharge` in `marstek/probe_control.py`, reusing `ProbeSession`.
* **Window:** operator runs `watchdog.sh pause N`, then the probe, then `resume`. No bare `stop`.
* **Not verified until device test:** the discharge write path (`42010=2`, `42021`). Code can be written and unit-checked, but the operator must confirm on the device.

### Scope (subphases; design locked at kickoff)

* **B2f.1** Discharge probe CLI (mirror B2a): `42000=0x55AA`, `42010=2`, `42021=W` steps, read back `30006` and SOC; stop with `42010=0`; restore `43000=1`.
* **B2f.2** Close the SOC 70–100% gap (sample max discharge at high SOC).
* **B2f.3** Persist forced-state intent before any forced write so the watchdog knows what to revert.
* **B2f.4** Watchdog revert when the poller is dead or its heartbeat is stale: restore `43000=1` and `42010=0`. Runs in `marstek/watchdog.sh` (DSM minute task, see H2). It must work with the poller down.
* **B2f.5** Poller SIGTERM / SIGINT handler: revert Modbus state on clean exit.
* **B2f.6** Watchdog self-test: kill poller in a test window; verify revert and restart within the watchdog cadence (1 min).
* **B2f.7** Logging to `poller.log` (added 2026-12-09, operator order: fold into this phase):
  * Watchdog `stop` and `restart` requests and their execution (PIDs killed, sweep result, revert result), each with a timestamp.
  * Poller SIGTERM receipt and clean exit (`poller stopped (SIGTERM)`).
  * Current state: `poller.log` only records `start` (`launch_poller`). `stop` and sweep kills write to stdout only.
  * Scope and format pending the questions below.

### Kickoff decisions (2026-12-09, operator, locked)

* **B2f.7 logging:**
  * Log `pause` and `resume` requests and their execution, in addition to `stop` and `restart`.
  * `ensure` logs only when it acts (no healthy-cycle line).
  * Every line carries the request source (CLI, DSM minute task, `ensure`).
  * Revert results are logged with readback values and OK/FAIL.
  * Unbounded log growth is accepted for now. Future logging approach is a separate triage item (placement pending, see Open).
* **`marstek/poller.py` `_log` stderr change** (write failure printed to stderr): kept as-is. It is a product edit made before `implement`; it stays pending until `implement` is given.
* **Battery state:** the 6.8% reading previously listed here is superseded; see "Battery state (superseded 2026-12-09 15:10)" below.

### Locked proposals (2026-12-09, operator ack "ack both")

* **SOC 70–100% probe method (B2f.2), acked:**
  * Do not block B2f on it. The 25–70% range is already proven by native discharge (-2492 W in SOC bands 10–60%).
  * Operator data 2026-12-09: highest be90 SOC recorded is **68%** (CSV, Sun 6 Dec). The 70–100% band has never been reached on be90, so the "no discharge samples at 70–100%" result means no data, not a measured limit.
  * The PV-surplus route is impractical until spring (low December PV, pack only a few days old). Fallback: a grid-funded charge (the operator is charging to 80% now) followed by the capped ladder down to 70%. Fallback still needs operator confirmation.
  * Passive sampling: native discharge at SOC ≥ 70% will be captured in `marstek_samples_1s` when the house load requires it. A forced-path test at high SOC still needs a probe.
* **Revert on poller startup (acked):**
  * Read the persisted intent (B2f.3) on start.
  * Open `force_charge` intent: resume it, as today.
  * Open `force_discharge` intent: do **not** resume. Revert to Self Consumption, close the intent as failed, and log it.
  * No open intent: write the revert (idempotent, same as Q2).
  * Insight: this is the main crash risk. A discharge that silently resumes after a restart is the failure this phase exists to prevent. `_fetch_open_intent` filters `force_charge` only, so a discharge intent kind must be added in B2f.3 before this works.
  * Insight: a startup revert is a Modbus write on every restart. A `force_charge` started without a persisted intent would be cancelled. B2f.3 must land before B2f.5.

### Insights (2026-12-09)

* **Export cap vs. the probe ladder (conflict, needs a decision):** Q4 caps the discharge setpoint at measured house load. At night the house draws about 320 W, so a 500–2500 W ladder is capped at about 320 W. The 2500 W sustained-ceiling goal is not reachable on a low-load night. [Certain]
  * Options: (a) define house load and run the ladder only while load is high, (b) revise Q4 to allow a bounded export for the probe only, or (c) measure only up to the load present.
* **Charge from 6.8% to the 25% gate (operator question "should I force charge first?"):**
  * Stored energy needed: 18.2 pp × 5.12 kWh ≈ 0.93 kWh, about 1.1 kWh from grid at the 81.5% lifetime RTE. [Likely]
  * Time: about 27 min at 2500 W, about 70 min at 1000 W. [Likely]
  * Peak risk: forced charge adds grid import on top of house load. The sauna (about 8.4 kW element sum) must not run during a charge; the capacity ceiling is about 6.25 kW. Charge at night, at a rate that keeps the sum under that ceiling. [Likely]
  * Failsafe: until B2f.4 exists, a charge left running stays running if the poller dies. Keep the first charge short and check it. [Certain]
  * Superseded 2026-12-09: the operator started at 2500 W to goal 80% without the 500 W check step. Check `30006` power and SOC movement on the next status refresh. [Likely]
  * The agent cannot reach the NAS. Any charge is an operator action.
* **Monthly register mismatch (not B2f scope, observed on the panel):** month charge EMS 0.58 kWh vs Homepower 3.370 kWh; month discharge EMS 1.83 kWh vs Homepower 3.700 kWh. The source of the difference is not verified. [Guessing]

### Operator actions (2026-12-09)

* **Force charge (complete):** intent 6, 2500 W to goal 80%, applied 13:30:04, completed 15:10:44 at SOC 80.0 (`poller.log`). Charge cycle 19 closed with `end_cause` = goal, `soc_end` 80.0, no overshoot.
  * The revert was poller-side: AC went to 0 within about 1 s of completion. Confirmed on the 1 s data. [Certain]
  * **[Stale at close 2026-12-22]** The completion-revert gap and missing failsafe were kickoff findings. B2f.3 / B2f.4 shipped the retry and the watchdog revert.
  * **Post-completion:** the pack discharged to house load under Self Consumption. Grid export was about 50 to 90 W at that point. [Certain, from 1 s data]

### Locked decisions (2026-12-09, operator)

* **Q5 export cap vs probe ladder (locked: option (a) + (c)):**
  * The discharge ladder (500 / 1000 / 2000 / 2500 W) runs only under a real load present, with each setpoint capped at measured house load minus a margin. Zero export by design. Q4 stands.
  * The 2,500 W ceiling is taken from the Dec 6 native data (`marstek_samples_1s`, 2492 W held about 60 min under about 9 kW home load, no sustained export). It is not re-proved with the probe.
  * Option (b) (bounded probe-only export) was rejected: it revises the no-flush rule.
  * Load sources for the ladder: the 1.9 kW electric heater (measured at the meter, 2026-12-09 15:17) covers 500 to 2000 W steps. The sauna covers 2500 W, but the sauna is not used during tests (next bullet).
* **House-load definition (locked, operator):** P1 import plus battery discharge, as the poller computes it. The sauna counts as house load.
  * **Wording confirmed (operator, 2026-12-09):** "minus PV" was dubious. The correct formula is `house = solar + grid - battery` (PV is added; battery positive when charging, negative when discharging; grid positive = import). Matches `index.php`, `logger.py`, and `marstek/poller.py`. Closed.
* **Sauna rule (locked, operator):** the sauna is not used during a test, whether charge or discharge. A probe run never includes a sauna load.

### Heater test (2026-12-09, 15:16 to 15:31, manual, Self Consumption)

Load step: 1.9 kW electric heater, measured at the meter (grid step +1,889 W at 15:17:25). No Modbus writes; the test used the native mode only.

| Time | Event | Battery (W) | Grid (W) | House (W) |
|---|---|---|---|---|
| 15:16:25 | Pre-test ramp-down | -1,296 | -881 (export) | 483 |
| 15:17:05–15:17:15 | Baseline | -358 to -350 | -67 to -9 | 359–440 |
| 15:17:25 | Heater on | -350 | +1,889 | 2,338 |
| 15:18:45 | Battery still at baseline | -350 | +1,842 | 2,277 |
| 15:18:50 | Battery responds | -2,067 | +497 | 2,649 |
| 15:19:05–15:22:45 | Steady state | -2,177 to -2,313 | +20 to +60 (avg about +40) | 2,260–2,410 |
| 15:23:00–15:23:15 | Heater off, battery still discharging | -2,341 | -1,861 to -1,915 | 455–519 |
| 15:23:20 | Battery ramp-down | -526 | -519 | 36 |
| 15:23:25–15:31:20 | Baseline | -465 to -403 | -50 to +95 | 370–450 |

* **Step-up lag:** about 90 s with the battery at baseline. Grid carried about 1.9 kW, roughly 46 Wh imported.
* **Steady state:** grid stayed between -50 and +60 W, average about +40 W import.
* **Step-down export:** the battery was still at about 2.3 kW for about 20 s after the heater went off. Grid exported about 1.9 kW for that time, roughly 10 Wh. This breaks the no-export rule for that window.
* **SOC:** 78.3% at the start, 74.7% at 15:23, 73.3% at 15:31.
* **Design implication:** native Self Consumption does not hold a clean zero-grid balance on load steps in either direction. The forced path needs a ramp limit and an export guard. This feeds the B2f.1 design.

### Open for kickoff

* **Probe kickoff remaining:** no open decisions in this phase file after the Q5 and house-load locks above (house-load wording confirmed 2026-12-09).
* **Sauna during a charge:** resolved above (sauna not used during any test).
* Placement of the future-logging triage item: decided (H6, after B2g; see `pipeline.md`).

No product code until `implement`.

---

## 6l. B2g — Budget + peak modes + force-capped submode (open, triaged)

**Status:** open (Sequence #4 after **B2e**). Triaged 2026-12-09. No kickoff yet.  
**Size:** L  
**Id note:** Operator order 2026-12-09 was `B4`. `B4` is Done, so the operator confirmed re-lettering to **B2g** and keeping it separate from **B2e** (2026-12-09).

**Verbatim (2026-12-09, operator):**

> B4 = budget + peak modes + force-capped submode

> Top-level structure for the /marstek mode bar: Native (default: Self Consumption, Modbus released) / Peak shaving / Auto / Sauna prep / Force charge (manual goal SOC; charge capped by the same quarter budget). Battery state derived each tick: CHARGE | DISCHARGE | HOLD | NATIVE.

### Verified inputs (2026-12-09)

* Sauna learned element sum **8424 W** (`w_u + w_v + w_w`, WanOS). Passed in via **W3**. Not kWh.
* Battery max discharge **2492 W** (see 6k). Planning value is 2.5 kW.
* Standby baseline: align to **A34** (Done) — mean of nightly medians of house load, 01:00–05:00 local, last **21** kept nights; \(H =\) solar + P1 − battery. Product page `standby.php` / table `standby_nightly`. Do not fork a second formula in **B2g**.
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

## 7. Future roadmap

Unlettered (no **B3+** / no phase id). Listed under **Future roadmap** in [`pipeline.md`](pipeline.md). Not Sequence / Parallel.

* **Euro & ROI reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-run / shadow simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.
* **Pack lifetime RTE note:** Pack lifetime round-trip loss / RTE on `/marstek` shipped as **B4** (Done). Period/warehouse loss accounting stays out unless re-triaged.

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