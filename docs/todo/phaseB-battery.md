# Phase B — Battery (Marstek Venus) + Policy Engine

**Status:** **B1** / **B1b** / **B1c** / **B1c2** **Done** (2026-12-01). **B1d** kickoff (warehouse SOC → analytics). **B2** design locked (`Q1.x`–`Q5.x`, `Q6.1`–`Q6.2`); hardware-probe items remain for **B2**.

**Last updated:** 2026-12-01 (**B1c** family closed; **B1d** kickoff)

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
* [6e. B1d — Warehouse SOC into analytics (kickoff)](#6e-b1d--warehouse-soc-into-analytics-kickoff)
* [7. B3+ — Future Roadmap (Queued)](#7-b3--future-roadmap-queued)

---

## 0. Architectural Context & Active Locks

**Global Pipeline:** `B1` / `B1b` / `B1c` / `B1c2` (Done) → **`B1d`** (warehouse SOC → analytics) → `W1` → `B2` → `B3+` → `Ops9` → `Ops7`.  
*(Note: B2 depends on soak baselines + hardware Modbus probe, not on W1.)*

| Phase | Status | Summary |
| :--- | :--- | :--- |
| **B1** | **Done** 2026-12-01 | Observe: poller/watchdog, `marstek_raw.db`, dual-write, `/marstek`, index G1/G3/G5/G6/G9. No policy writes. |
| **B1b** | **Done** 2026-12-01 | Analytics G2/G4/G5 + summary G7 + top-n G8; inactive history + `Battery inactive` chip. |
| **B1c** | **Done** 2026-12-01 | Rich `/marstek` + collapsed 1 s graph (Battery / P1 grid / SOC). Family closed. |
| **B1c2** | **Done** 2026-12-01 | Index hero equation + share bars + fixed role palette. |
| **B1d** | **Implemented** 2026-12-01 | Logger snap upsert + analytics/index SOC paint (`a30f`). Sync/smoke. |
| **B2** | Design locked (queued) | Own policy engine UI at `/marstek` + Modbus control + SQLite intent. |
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
| **L21** | Active (B1b revise) | **Never configured / no battery data in range:** hide battery UI. **Index live (G1/G3):** hide when inactive. **History pages (analytics / summary / top-n):** if inactive but warehouse has battery data in range → show series + chip `Battery inactive` (§6b Q8*). |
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

**Status:** **Done** **2026-12-01**.  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe.  
**Depends on:** **B1** Done. Shipped on operator `implement` (ahead of queued **W1**).  
**Out of scope:** house diagram; €; control writes; app net-vs-PV charge split.

### Shipped summary
* `marstek/registers.py`: capacity **32105**, daily/monthly energy, batt I, work mode **43000**, Hold deadband **±50 W**, pack-energy helpers; soft-fail optional Modbus chunks.
* `marstek/poller.py`: rich `marstek_live_json` (state, remaining/usable/headroom, counters, P1 + latest `readings.solar_power`, house derived); 1 s raw + minute snap.
* `marstek/index.php`: Live / Pack / Power flows / Today / Config; English; **no meta-refresh** (reload for tiles); deadband shown; today = Modbus daily + `daily_history` / readings integral.
* Collapsed **Live 1 s graph**: Battery L6 + **P1 grid total** + SOC from `marstek_raw` (2/5/10 min; Refresh + Live 5 s / auto-off 10 min; destroy on collapse).

**Close-out (2026-12-01):** B1c observe-UI family complete with B1c2. Product truth in [`architecture.md`](../architecture.md). **B1d** takes warehouse SOC→analytics (separate). Operator may archive phase sections 6/6b/6c/6d offline when convenient (file still holds B2+).

### Verbatim (operator) — intake
> **2026-12-01** — can you add info like this (this is the marstek app) to the marstek status page  
> not the house, but at least  
> - how much power is in the battery  
> - laden or ontladen or hold  
> - how much is pulled from the net / from PV / sent to house (for zero-summing)  
> - etc  
> - which others?  
> - no code, assess first  
> - triage & kickoff

### Assess — verified vs gaps

**Already on `/marstek` today:** SOC %, Battery W (L6), Modbus link, poller heartbeat / restart, fault label when known.

**Already sampled by poller / provisional registers (often not shown on status page):** DC W, pack V, lifetime charge/discharge kWh totals, cycles, cell min/max V, `work_mode` / `inv_state` (map unconfirmed — **Q6.4**), P1 grid W every 2 s into `marstek_live_json` / 1 s raw.

**Marstek app fields (from operator screenshot) vs our stack:**

| App field | Feasible in B1c? | Notes |
|---|---|---|
| SOC % | Yes (already) | Live from Modbus |
| Energy in pack (kWh) | **Derive or probe** | App shows remaining kWh. We can derive from SOC × pack capacity (lock capacity; Venus E 3.0 nominal **5.12 kWh**, usable above **12%** floor). Prefer a Modbus remaining-kWh register if **Q6.4** finds one. |
| Laden / ontladen / hold | **Derive** | From signed Battery W (L6) + deadband → Charge / Discharge / Hold (idle). Optional decode of `inv_state` if hardware probe confirms. |
| Mode (Zelfconsumptie / …) | **Maybe** | Needs confirmed `work_mode` map (**Q6.4**). Until then show raw or omit. |
| Grid W (live) | Yes | Poller already has P1 `active_power_w` (signed). |
| Solar W (live) | **Site-dependent** | From active SMA / WebBox / (later) warehouse — not from Marstek alone. |
| House / load W | **Derive** | Balance rule already locked: `house ≈ solar + grid_net − battery_w` (L6). Null solar ⇒ show partial / gap. |
| Backup W | **Unknown** | App-specific; no confirmed register yet. |
| Today charged (net vs PV split) | **Hard / probably out** | App-internal day counters. Lifetime Modbus totals ≠ today. Day charge/discharge from warehouse after rollup is summary/top-n territory, not live zero-sum. Reconstructing “from grid vs PV” for charge needs continuous solar+grid+batt and still won’t match the app. |
| Today discharged | Same | Prefer summary Battery day, not fake on status. |
| Savings € | **Out → B3+** | Already queued under euro/ROI. |
| CT indicator | **Maybe** | Fault map already has CT/P1 abnormality codes; green CT lamp may be app-only. |

**Candidate extras (ask which to include):** pack V, cycles, cell min/max ΔV, lifetime chg/dis kWh, usable SOC above 12% floor, link age / last sample ts, auto-refresh, P1 vs Marstek CT disagreement (soak).

### Kickoff Q&A

| # | Topic | Decision | Lock? |
|---|---|---|---|
| **1** | Sequence | Initially keep after W1; **superseded** by operator `implement` — **B1c shipped ahead of W1**. | **locked** (shipped) |
| **2** | Today | **Both** sources: (a) Modbus daily chg/dis `33004`/`33006`, (b) P1+solar+battery reconstruction / warehouse day. No claim to match app net-vs-PV split. | **locked** |
| **3** | Remaining kWh | **No dedicated remaining-kWh register** — do **not** wait for one. **Derive:** `remaining_kWh = SOC/100 × capacity`. Prefer live **32105** capacity; fallback **5.12 kWh** if register missing/bogus. Verify **32105** on unit when implementing. | **locked** |
| **4** | Hold deadband | Start **±50 W** (L6). **Show the deadband on the status page** (operator-visible). Charge / Discharge / Hold from signed Battery W. | **locked** |
| **5** | First-patch rows | **Ship all** measurable / calculated / derived rows listed in **Ship list** below (null/omit only when input missing or register smoke fails). | **locked** |
| **6** | UI language | **English** on `/marstek`. | **locked** |

**Correction (Q3):** Earlier “prefer / wait for a Modbus remaining-kWh register” was wrong — community Gen3 maps never expose remaining energy as a register; HA/evcc-style stacks **calculate** it. Waiting was a bad proposal.

**Why app “charged from net vs PV” won’t match 1:1:** App Opgeladen split is EMS-internal. Modbus has daily **totals** only. Homepower (a) Modbus daily totals and/or (b) P1+solar+battery zero-sum — different ledger → drift vs app OK.

### Re-assess — B1c scope (locked for first patch)

**In scope:** observe-only richer `/marstek` (English). No house diagram. No €. No Modbus writes.

**Depends / risk:** Register map provisional until on-unit smoke (**Q6.4**). Wrong/missing register → show **—** / omit that row; do not invent values.

**Still open before code:** none on field set — **Ship list** is the DoD surface. Layout grouping on the page is implement detail (keep readable; no cartoon).

### Ship list — first B1c patch (all provideable)

**Link / health (keep + extend)**  
SOC % · Battery W (L6) · Charge / Discharge / Hold · deadband **±50 W** (shown) · Modbus link · poller heartbeat · last restart · sample age · fault label/code when known.

**Pack (Modbus + derive)**  
Pack capacity (32105 or fallback 5.12; label source) · remaining kWh · usable kWh / usable % above **12%** floor · headroom kWh to 100% · pack V · pack current if readable · cycles · cell min V · cell max V · cell ΔV (imbalance) · lifetime charge kWh · lifetime discharge kWh · lifetime RTE % (`dis/chg` when chg &gt; 0).

**Mode (best-effort)**  
`work_mode` / `inv_state` raw and decoded label when map known; else raw or —.

**Live power flows**  
Grid W (P1) · Solar W (active SMA/WebBox; — if none) · Battery W (L6) · House W (`solar + grid_net − battery_w`; partial if solar null) · zero-sum residual / imbalance when all terms present.

**Today (local calendar) — both**  
Marstek Modbus daily charge kWh · daily discharge kWh (`33004`/`33006`) · homepower-side today battery charge/discharge from warehouse and/or P1+solar+battery reconstruction where computable · **not** app net-vs-PV split.

**Also if already in poller chunks without extra protocol cost**  
DC/batt W alongside AC L6 when distinct.

**Out of first patch / later**  
App savings € → **B3+** · house cartoon · CT green lamp unless a proven signal · control / mode writes → **B2** · inventing net-vs-PV charge attribution.

---

## 6d. B1c2 — Index hero Battery + chart colors (Done)

**Status:** **Done** **2026-12-01**. Fold into **B1c** family (observe UI), not **B2**.  
**Product home:** [`docs/architecture.md`](../architecture.md) (index hero + chart palette).

### Verbatim (operator) — intake
> **2026-12-01** — add the battery charge/discharge power to that top dashboard status as well,  
> and 2/ make the colors so that each can be distuinguished: these are too close to each other  
> fold into B1c and kickoff  
> …  
> 1: 1 battery card · 2: yes · 3: yes · 4: analytics too  
> 5: Blue `#0066CC` · Red `#CC0000` · Green `#009933` · Purple `#9933CC` · Orange `#FF8800`

### Assess — verified

**Today (index with solar):** 3 hero cards — Solar, Home Consumption, Net Grid Flow. Live Battery W + SOC sit under the pulse chart when Marstek active — **not** in the top pillar row.

**Chart colors (too close):** Self-sufficient / Grid / Battery / SOC all blue–violet–sky.

**Data for Battery pillar:** `$liveBatteryW` / `$liveBatterySoc` when Marstek active; L6; Hold ±50 W (B1c).

### Kickoff Q&A

| # | Topic | Decision | Lock? |
|---|---|---|---|
| **1** | Hero card | **One** Battery card: signed L6 W + Charge/Discharge/Hold + SOC | **locked** |
| **2** | Visibility | Only when Marstek **active** | **locked** |
| **3** | Layout | Hero equation **Solar + Grid [− Battery] = Home** (gutter `+`/`−`/`=` on md+; stack hides ops) | **locked** |
| **4** | Color scope | Index pulse **and** analytics explorer (shared tokens) | **locked** |
| **5** | Progressive palette | N series → slots 1..N of Blue→Red→Green→Orange→Purple→Black (hex below) | **locked** |
| **5b** | Role → slot | Fixed semantic map; not recolored when series count changes | **locked** (implement) |

### Progressive palette (operator)

| Slot | Colour | Hex |
|---|---|---|
| 1 | Blue | `#0072B2` |
| 2 | Red | `#D62728` |
| 3 | Green | `#2CA02C` |
| 4 | Orange | `#FF7F0E` |
| 5 | Purple | `#9467BD` |
| 6 | Black | `#000000` |

### Role → slot (best proposal)

| Priority | Role | Slot / hex |
|---|---|---|
| 1 | Home / Self-sufficient | Blue `#0072B2` |
| 2 | Grid (import) | Red `#D62728` |
| 3 | Surplus (export) | Green `#2CA02C` |
| 4 | Battery (L6 + hero card) | Orange `#FF7F0E` |
| 5 | Solar | Purple `#9467BD` |
| 6 | SOC | Black `#000000` |

**Phases (4 lines):** Sum=Blue, L1=Red, L2=Green, L3=Orange.

**Hero cards when Marstek active:** Solar=Purple · Home=Blue · Grid=Red/Green by import/export · Battery=Orange.

**Why fixed role→slot (not “paint order = first N”):** if Classic Home+Solar used Blue+Red, Solar would jump to Purple whenever Battery appears. Fixed map keeps Battery always Orange, Grid always Red, etc.; unused slots are simply omitted. Still uses only this six-color set.

### Shipped summary
* `hp_chart_palette()` / `hp_battery_power_state()` in `site_settings.php`.
* Index: hero **Solar + Grid − Battery = Home** (signed Grid/Battery; gutter ops); Home/Solar **100% share bars**; Charge/Discharge/Hold ±50 W; SOC footer.
* `/marstek`: collapsed 1 s graph (2/5/10 min; Refresh + Live 5 s / auto-off 10 min) from `marstek_raw`.
* Index + analytics: Apex series, legends, tooltips use fixed role hexes (Home/Self Blue, Grid Red, Surplus Green, Battery Orange, Solar Purple, SOC Black; Phases Sum/L1/L2/L3 = Blue/Red/Green/Orange).

---

## 6e. B1d — Warehouse SOC into analytics

**Status:** **Implemented** **2026-12-01** (operator sync + smoke).  
**Size:** S–M  
**Depends on:** **B1b** / **B1c** Done.  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe / analytics Battery.  
**Out of scope:** Pointing analytics at `marstek_raw` 1 s; new 1 s→5 min aggregator; B2 control; changing L6.

### Verbatim (operator) — intake
> **2026-12-01** — close B1C and triage/kickoff B1d with this "getting 1 s SOC into analytics"

(Prior assess context in chat: `/marstek` 1 s graph shows SOC; analytics explorer still missing/blank SOC line; path is minute snap → logger → `readings`, not raw→explorer.)

### Verified facts
* `/marstek` graph reads **`marstek_samples_1s`** (`soc_pct`, `ac_power_w`, `p1_grid_w`, …).
* Analytics explorer reads **`readings` / `history_5min`** (`battery_soc_pct`, `battery_power_w`) via `explorer_chart.php` — **not** `marstek_raw`.
* Poller writes **`marstek_minute_snap`** each completed minute; **`logger.py`** copies snap into `readings` (~1/min) with `INSERT OR IGNORE` (risk: row exists without battery cols → forever null).
* `history_5min.battery_*` filled by **`rollup.py -daily` / `-buildall`** as **AVG** of 1-min `readings` in the bucket — no direct 1 s→5 min path.
* Explorer Apex Battery/SOC overlay + dual-axis paint fixes live in git (`chart_yaxis.js?v=a30e`, mixed `chart.type` line); NAS/cache may still serve older JS.

### Intended fix path (not 1 s into analytics)
1. Prove / harden **minute SOC+W → `readings`** (upsert battery cols if needed).  
2. Deploy/sync analytics + `chart_yaxis.js?v=a30e`; confirm black SOC + orange Battery on Exchange/Balance.  
3. 5-min history remains rollup of `readings` (unchanged contract).

### Kickoff Q&A

| # | Topic | Proposal | Lock? |
|---|---|---|---|
| **1** | SoT | Keep warehouse path only (`snap` → `readings` → explorer / rollup). **Do not** attach explorer to `marstek_raw`. | **locked** (kickoff) |
| **2** | Logger | If `readings` minute row exists without battery: **UPDATE** `battery_*` from snap (fix `INSERT OR IGNORE` hole). | **locked** (kickoff) |
| **3** | Scope | Analytics explorer **and** index 2 h pulse: Battery W + SOC% (dual-axis) when warehouse/live samples exist. | **locked** |
| **4** | DoD smoke | NAS: recent `readings` with non-null `battery_soc_pct`; analytics 15 m / Today + index pulse show SOC line + right axis; Network `chart_yaxis.js?v=a30e` (or newer). | **locked** (kickoff) |
| **5** | Backfill | No backfill from 1 s raw into historical `readings` unless operator asks (optional later). | **locked** default **no** |

### Open before `implement`
*None.* Index pulse SOC locked; NAS smoke done (below).

### NAS smoke (operator) — 2026-12-01 ~15:40 CET
* Last 15 `readings`: SOC/W present on almost all rows (e.g. `15:39:02` → `-356` / `42.7`). One hole: `15:27:02` both null.
* Last hour: **59** rows, **57** with SOC, **57** with W.
* `marstek_minute_snap` filled (aligned with readings, ~1 min lag/offset normal).

**Verdict:** Warehouse path is **mostly working**. Analytics blank SOC is **primarily sync/paint** (`chart_yaxis.js?v=a30e` + mixed chart), not “no SOC in DB”. Still harden logger upsert for rare null minutes (e.g. 15:27) in B1d.

### Shipped
* `logger.py`: after `INSERT OR IGNORE`, **UPDATE** null `battery_*` on readings in the snap’s local minute (current + previous) from `marstek_minute_snap`.
* `index.php`: pulse **Battery + SOC** on all views (`appendLiveBatterySoc`; mixed line/area + `fillTo: origin`); legends + tooltips.
* `chart_yaxis.js?v=a30j`: dual-axis = one yaxis per series (index match). Battery/SOC = stroke-only `area` (fill 0) so Apex draws a continuous path; `group: hp_overlay` keeps Balance stacks clean. Apex pinned `@3.54.1`.

### DoD (operator smoke after sync)
* [ ] Analytics 15 m / Today: Grid/Surplus areas + orange Battery **line** + black SOC **line**.  
* [ ] Index 2 h pulse: same.  
* [ ] Network loads `chart_yaxis.js?v=a30j` + `apexcharts@3.54.1`.  
* [ ] Rare null minutes backfilled on next logger poll (optional re-check SQL).

---

## 7. B3+ — Future Roadmap (Queued)

* **Euro & ROI Reporting:** Actual € saved per stream (solar self-consumption, *capaciteitstarief* peak shaving) in `summary.php` / `/marstek`.
* **Dry-Run / Shadow Simulator:** Replay candidate B2 policies against historical 1 s `marstek_raw.db` traces before enabling live writes.