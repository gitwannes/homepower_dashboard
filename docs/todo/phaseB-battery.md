# --- file: docs/todo/phaseB-battery.md ---
# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1**–**B1d** Done. **B2b** **Done** 2026-12-06. **B2a** hardware Done (await `close B2a` docs trim). **B4** kickoff (parallel). **B2** design locked (`Q1.x`–`Q5.x`, `Q6.1`–`Q6.2`).

**Last updated:** 2026-12-06 (**B2b** close-out; **B4** kickoff)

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
* [6f. B2a — Modbus force-charge probe CLI (kickoff locked)](#6f-b2a--modbus-force-charge-probe-cli-kickoff-locked)
* [6g. B2b — Manual Force-Charge product (kickoff locked)](#6g-b2b--manual-force-charge-product-kickoff-locked)
* [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)
* [8. B4 — Pack round-trip loss / rendement (Parallel, kickoff)](#8-b4--pack-round-trip-loss--rendement-parallel-kickoff)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1`–`B1d` / **B2b** (Done) → **`B2a`** (await close) → `A30` → `W1` → `B2` → `B3+` → `Ops9` → `Ops7`. **Parallel:** **B4** kickoff.

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | **Done** 2026-12-01 | Observe: poller/watchdog, `marstek_raw.db`, dual-write, `/marstek`, index G1/G3/G5/G6/G9. No policy writes. |
| **B1b** | **Done** 2026-12-01 | Analytics G2/G4/G5 + summary G7 + top-n G8; inactive history + `Battery inactive` chip. |
| **B1c** | **Done** 2026-12-01 | Rich `/marstek` + collapsed 1 s graph (Battery / P1 grid / SOC). |
| **B1c2** | **Done** 2026-12-01 | Index hero equation + share bars + fixed role palette. |
| **B1d** | **Done** 2026-12-03 | Logger snap upsert + analytics/index SOC paint. Product: [`architecture.md`](../architecture.md) § Marstek observe. |
| **B2a** | Hardware Done 2026-12-06 (close when commanded) | Probe CLI + dual capture; Q6.4 write map; **Q1.3: pack keeps charging if writer dies** (engine must always revert). |
| **B2b** | **Done** 2026-12-06 | Force-charge product. Product: [`architecture.md`](../architecture.md) § Marstek · [`deploy.md`](../deploy.md). |
| **B2** | Design locked (queued) | Full policy engine (Peak Guard / Heavy-Load / BMS cal) + remaining Q4.2 states. |
| **B3+** | Queued | Euro / ROI scoring, dry-run backtesting. |
| **B4** | Kickoff 2026-12-06 (parallel) | Cumulative kWh lost to pack charge/discharge inefficiency (rendement / RTE). |

### Active Cross-Cutting Locks (Apply to B1 & B2+)

| ID | Status | Lock |
| :--- | :--- | :--- |
| **L3** | Active | **Same git repo** (`homepower_dashboard`). Engine code lives in **`marstek/`** (`Q6.2`) and is served at URL path **`/marstek`** (integrated into the existing PHP app). |
| **L4** | Active | After B1, policy owner = **own local Synology engine** via Modbus TCP (not Marstek cloud AI as source of truth). |
| **L5** | Active | Engine UI at **`/marstek`** reads device config from **homepower Settings** (`app_settings` / `settings.php`). History/charts remain in homepower. |
| **L6** | Active | Graph sign convention everywhere: **battery charge = positive (+)**, **discharge = negative (−)**. |
| **L8** | Active | **Multi-tenant product goal:** user-configurable and deployable to any site with HomeWizard P1 + Marstek (currently **`be90`** / DS723 and **`sofie`**, 1 Marstek each; no hardcoded site values). |
| **L10** | **Revised (`Q1.1`; again by H3 2026-12-04)** | High-speed 1 s Marstek telemetry (+ 2 s P1 snapshot) lives in a **separate SQLite file (`marstek_raw.db`)** on a 30-day rolling window (15–30 s RAM-batched commits). **Backup:** `meter_history` daily (Ops5 **D**/**M**); **`marstek_raw` weekly** (Ops5 **W** / Sunday) — **H3** Q2=D. Permanent **1-min / 5-min** rollups live in `meter_history.db`. |
| **L17** | Active | Marstek IP, unit ID, active/probe flags, site Location (`lat`/`lon`), and B2 policy feature flags (`Q2.3`, `Q3.1`) are configured in **homepower Settings** (same pattern as P1 / SMA). |
| **L18** | Active | `/marstek` uses the same **power admin unlock** as homepower Settings (no separate password). |
| **L21** | Active (B1b revise) | **Never configured / no battery data in range:** hide battery UI. **Index live (G1/G3):** hide when inactive. **History pages (analytics / summary / top-n):** if inactive but warehouse has battery data in range → show series + chip `Battery inactive` (§6b Q8*). |
| **L22** | Active | **Settings Save** probes Modbus (A15 pattern): atomic validation, sets `marstek_active=1` on success, `0` + dismissible modal on fail. |

---

## 1. General — Data, Storage, Infrastructure & Software Architecture (`Q1.x` — Locked)

### Q1.1 — High-speed 1 s DB separation & backup *(Revises `L10`)*
* **Status:** `Decided`
* **Decision:**
  * Store 1 s raw Marstek telemetry (+ 2 s P1 snapshot) in a **separate SQLite file (`marstek_raw.db`)** with a **rolling 30-day retention window** (min 2 weeks, max 1 month) using **15–30 s RAM-batched commits** to minimize NAS IOPS.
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

## 6f. B2a — Modbus force-charge probe CLI (kickoff locked)

**Status:** Probe hardware gates **met** **2026-12-06** (ladder PASS + Q6.4 lock + Q1.3: stays charging after client kill). Ready to **close B2a** when operator says so (Last DoD / product doc pointer).  
**Size:** S  
**Sequence:** **#1**.  
**Depends on:** live Venus reachable; poller stoppable. Does **not** depend on B2b / W1 / A30 / full Q4.2.  
**Blocks:** **B2b** (and later B2 write path).

### Verbatim (operator) — intake (shared with B2b)

> **2026-12-06** — as a PIECE of B2, what is needed to write something that allows me to override the default behaviour and have the battery charge to a certain level, taking into account a max amount of power that can be drawn from the net. goal is to have it charged to 5kW for a sauna that we are going to do later today - give options - kickoff

> **2026-12-06** answers: (1) sauna 9kW / ~1h20 → peak ~9.5 kW → ~7 kW with battery (2) D+A (3) charge with 2kW fixed (4) auto-release Self Consumption (5) Start + goal SOC field (6) hardware not confirmed — how to test? (7) pull ahead now

> **2026-12-06** follow-up: (1) Cancel OK (2) goal SOC max **95%**, min **40%** (3) yes — **B2a** = test/probe code, **B2b** = product build

> **2026-12-06** — gather as much data as possible: into a csv, or DB, or whatever - this has to be locked first: think - goal is to analyse this data later

### Scope (B2a only)

Probe / test code that proves Modbus **writes** on this Venus **and** records a full analysis corpus for each run. No `/marstek` control UI. No poller intent loop. No PHP.

### Delivery locks (B2a)

| ID | Lock |
| :--- | :--- |
| **B2a.1** | Deliverable = **CLI probe** under `marstek/` (+ FC6/FC16 on Modbus client). ASCII console is a **progress/summary** only — not the SoT. |
| **B2a.2** | Operator must **stop poller** before probe runs (single Modbus owner). |
| **B2a.3** | Probe ladder: baseline read → enable RS485 → Manual → charge setpoint ramp **500 W** then **2000 W** → revert Self Consumption → **fail-safe kill test** → optional small SOC+ target charge → restart poller checklist. |
| **B2a.4** | Pass = Battery W ≈ +setpoint (tolerance), grid moves sensibly, no fault, unit reachable; revert restores Self Consumption. |
| **B2a.5** | On success: lock Unit ID + write/revert register map into `marstek/registers.py` (**Q6.3** / **Q6.4**). Record **Q1.3** kill-test result in this phase file. |
| **B2a.6** | Charge-setpoint register address starts **TBD**; community candidates only until proven. Do not put addresses in Settings. |
| **B2a.7** | Same-day sauna stays **Ops / Marstek app** — not gated on B2a Done. |
| **B2a.8** | **Capture SoT (dual-write, locked):** every probe run writes (1) **SQLite** `marstek_probe.db` (durable, queryable) **and** (2) a **run export folder** with CSVs + `run.json` for offline analysis. Neither `meter_history.db` nor `marstek_raw.db` — probe experiments must not mix into warehouse / 30-day raw roll. |
| **B2a.9** | **Paths:** DB = app root `marstek_probe.db` (NAS: `/volume1/web/marstek_probe.db`). Export = `marstek/probe_out/run-YYYYMMDD-HHMMSS-<id>/` (`run.json`, `events.csv`, `samples.csv`, `registers_long.csv`). |
| **B2a.10** | **Schema (minimum):** `probe_run` (meta: id, started/ended ts, host, unit_id, cli argv, overall status, kill_test_result, notes); `probe_event` (ts, run_id, step, kind=read/write/pass/fail/note, detail JSON/text, addr, value); `probe_sample` (ts_ms, run_id, step, commanded_w, decoded fields, `regs_json` full addr→raw dump). CSVs mirror those tables 1:1 for the run. |
| **B2a.11** | **Sample density:** during active steps, poll **≥ 1 Hz** (default **1.0 s**; CLI may allow faster, e.g. 0.5 s). Each sample stores **all readable holding registers** from the probe read plan (current observe chunks **plus** any candidate write/control regs under test) **and** decoded SOC / Battery W L6 / work_mode / rs485 / P1 grid when available / commanded setpoint. Prefer **wide decoded columns + `regs_json`** on samples, plus **`registers_long.csv`** (run_id, ts_ms, addr, raw) for max fidelity. |
| **B2a.12** | **Retention:** no auto-prune in B2a. Operator deletes runs/DB when analysis is done. Not part of Ops5 backup unless later Ops says so. |
| **B2a.13** | Console still prints PASS/FAIL + path to the run folder/DB so the operator knows where the corpus landed. |

### Why this shape (decision record)

* **CSV-only** — easy Excel, weak multi-run query / join of events↔samples.  
* **Warehouse / `marstek_raw`** — wrong retention and mixes experiment writes with production observe.  
* **Dual SQLite + per-run CSV** — SoT for SQL later; folder scp’d off-box for pandas/Excel without tooling fights.

### Out of scope (B2a)

* `/marstek` Start/Cancel UI; `marstek_intent` consumer; goal SOC validation UI; Peak Guard / Q4.2 / HOLD / ACTIVE_SHAVE; Ops5 backup of probe DB; product docs beyond probe notes + register lock.

### Probe ladder (detail)

**Primary write path (community Venus E / Duravolt / HA — confirm on unit):** RS485 force block, **not** User Work Mode at the same time (they cancel each other):

1. Baseline / `status` with poller stopped.  
2. `ladder`: `42000=0x55AA` → `42020=W` → `42010=1` (charge) at **500 W** then **2000 W** → revert (`42010=0`, setpoints 0, `42000=0x55BB`, best-effort `43000=1`).  
3. `failsafe-arm`: low-W charge, kill process, **leave forced**; operator watches; then `revert`.  
4. Optional `charge-soc --goal N` (40–95) at 2000 W + auto-revert.  
5. Restart poller; observe healthy.

**CLI:** `marstek/probe_control.py` via `/volume1/web/run_python.sh`. Capture: `marstek_probe.db` + `marstek/probe_out/run-…/`. Operator guide (kept tool): [`marstek/probe_control.md`](../../marstek/probe_control.md).

### Live probe record (be90 / DS723 — 2026-12-06)

| Run | Cmd | Result |
| :--- | :--- | :--- |
| 2 | `status` | **PASS** — SOC 8.4%, batt_l6=0, mode=1, rs485=0x55BB, force=0/0, unit=1 @ 10.32.251.43 |
| 3 | `ladder` | **PASS** — 500 W → batt≈497 W; 2000 W → batt≈1992 W; revert sequence OK |
| 4 | `failsafe-arm` | Ctrl+C left forced; **operator: pack kept charging** until explicit `revert` |
| 5 | `revert` | **PASS** — stop/clear/disable/work_mode=1 |
| — | poller | `watchdog.sh start` → health=ok |

**Q6.3 / Q6.4 lock (from run 3):** Unit ID **1**; write path `42000=0x55AA` → `42020=W` → `42010=1`; revert `42010=0`, `42020=0`, `42021=0`, `42000=0x55BB`, `43000=1`.

**Q1.3 kill-test (locked):** Venus **does not** self-clear force-charge when the Modbus client dies. Pack **kept charging** after `failsafe-arm` Ctrl+C until `revert`. B2b/B2 engine **must** own revert on cancel, SOC goal, crash recovery, and poller restart — firmware is not a fail-safe.

### Open for B2a

**None.** Say `close B2a` for Last DoD / archive trim, or `implement` **B2b** for the product UI + intent loop.

### DoD (B2a)

* [x] FC6/FC16 in `modbus_tcp.py`
* [x] Probe CLI (`marstek/probe_control.py`) ladder/status/failsafe/charge-soc/revert; PASS/FAIL ASCII-safe
* [x] Each run dual-writes `marstek_probe.db` + `marstek/probe_out/run-…/` (`run.json`, `events.csv`, `samples.csv`, `registers_long.csv`)
* [x] Samples ≥ 1 Hz with full register dump + decoded fields during active steps
* [x] Live Venus: 500 W + 2000 W charge observed; clean Self Consumption revert (run 3)
* [x] Kill-test device behaviour recorded: **stays charging** (O-B2a.4 closed)
* [x] `registers.py` locks proven write/revert map + Unit ID (be90 2026-12-06)
* [x] No product UI / intent consumer in this phase
* [ ] Last DoD product-doc pointer (`architecture.md` / `deploy.md`) on `close B2a`

---

## 6g. B2b — Manual Force-Charge product (Done)

**Status:** **Done** **2026-12-06** (Last DoD close-out; operator `close B2b`).  
**Size:** S–M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek · [`docs/deploy.md`](../deploy.md) (restart poller after sync) · ops probe [`marstek/probe_control.md`](../../marstek/probe_control.md).

### Shipped summary

* `/marstek` Force-charge pane under Live: admin Unlock (Settings password, timed), goal SOC **40–95%**, **Start charging** / **Cancel**; Start disabled when goal &lt; live SOC.
* PHP → `marstek_intent` (`force_charge`); poller sole Modbus writer @ fixed **2000 W** (B2a registers); re-apply on poller restart; revert on goal / Cancel → Self Consumption.
* Full Heavy-Load / Peak Guard / HOLD / forecast remain **B2**.

### Delivery locks (record)

**B2b.1–B2b.9** as locked in kickoff (option A; pane under Live; 40–95%; Start gate vs live SOC; Q1.4 intent; 2000 W; restart=continue; probe CLI stays ops-only).

### DoD (Last)

* [x] Product docs match shipped (`architecture.md` / `deploy.md` / `roadmap.md`).
* [x] Pipeline **Done**; Sequence no longer lists **B2b**.
* [x] Phase section trimmed to delivery record + product pointer.
* [x] Out of scope held (Q4.2 / Peak Guard / HOLD / solar wait).

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.
* **Note:** Pack round-trip **kWh loss** display/accounting is **B4** (parallel), not folded into B3+ unless later merge is commanded.

---

## 8. B4 — Pack round-trip loss / rendement (Parallel, kickoff)

**Status:** **Kickoff** **2026-12-06** (`kickoff B4`). Parallel — does not block Sequence. No product code until locks + `implement`.  
**Size:** S–M (pending formula/surface locks)  
**Prereqs:** Marstek observe Done (lifetime chg/dis + warehouse battery kWh exist). Does **not** depend on B2a close, B2, or W1.  
**Detail:** this section · pipeline **Parallel**

### Verbatim (operator) — intake

> **2026-12-06** — can you add a cumulative number of kWh that is lost due to charging and discharging of the pack due to the % effectiveness (rendement) - triage as parallel phase

> **2026-12-06** — close B2b and kickoff B4

### Placement (locked by triage + kickoff command)

* Letter **B**, id **B4**, **Parallel** (not folded into **B3+**).

### Verified facts (code / docs)

* Poller already reads Modbus lifetime **total charge / total discharge** kWh and computes **`rte_pct = 100 × dis / chg`** into live JSON / sample (`marstek/poller.py`).
* Warehouse has period **`battery_charge_kwh` / `battery_discharge_kwh`** on `daily_history` / `monthly_history` (rollup); summary/top-n Battery modes exist.
* `/marstek` Today pane already shows Marstek daily + Homepower day charge/discharge.
* Q5.1 design note used ~**18%** round-trip loss as economics context — **not** a product SoT.

### Gaps (do not invent)

* Exact **loss formula** (e.g. lifetime `chg − dis`, or `chg × (1 − RTE)`, or period-sum of daily losses).
* **SoT**: Modbus lifetime counters vs warehouse days/months vs both.
* **UI surface(s)** and whether to show **RTE %** beside lost kWh.
* Reset / baseline (lifetime from device install vs “since homepower” vs calendar periods).

### Open questions (need answers before locks / `implement`)

| # | Question |
| :--- | :--- |
| **Q1** | **Formula for “lost kWh”?** A) `charge_kWh − discharge_kWh` (same window). B) `charge_kWh × (1 − RTE)` with RTE = dis/chg. C) something else (specify). |
| **Q2** | **Window / SoT?** A) Modbus **lifetime** totals only. B) Warehouse **today / week / month / year / all** from `daily_history`/`monthly_history`. C) Both (lifetime on `/marstek` + periods on summary). |
| **Q3** | **Where to show?** A) `/marstek` only. B) `summary.php` Battery metric. C) Both. D) other. |
| **Q4** | Also show **RTE %** next to lost kWh? (yes/no) |