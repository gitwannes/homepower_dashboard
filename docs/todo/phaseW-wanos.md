# --- file: docs/todo/phaseW-wanos.md ---
# Phase W — WanOS bridge

**Status:** **W2 Done** 2026-11-06; **W4 Done** 2026-12-18 (↔ WanOS **G28**); **W1** open; **W3** open  
**Last updated:** 2026-12-18 (**W4** closed; Sequence **B2f**; **W1** / **W3** remain)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · WanOS repo `docs/integration_power_bridge.md`

---

## Affinity

WanOS integration: **W1** Power → WanOS; **W2** WanOS → Power display bridge; **W4** standby circuit catalog (↔ WanOS **G28**). Do not move WanOS HomeWizard energy ingest into this repo. Water-Link SoT remains WanOS G24.

---

## Sequence (this letter)

| Id | Status | What |
|---|---|---|
| **W1** | open (Sequence #5) | Power → WanOS: `-daily` / raw opened / historical + display Power readings in WanOS (shared API key design from W2) |
| **W2** | **Done** 2026-11-06 | WanOS → Power display bridge + Sensor readings / WebBox→Settings |
| **W3** | open (Parallel) | Bridge extension (WanOS → Power sauna telemetry) + W-budget cap write (Power → WanOS) + WanOS-repo entry. Section below. |
| **W4** | **Done** 2026-12-18 (↔ WanOS **G28**) | Standby phase 2: WanOS power-meter catalog + accounted circuits + unknown residual. Section below. |

---

## Verbatim inbox

(See git history for full verbatim — 2026-10-28 through 2026-11-06 kickoff locks.)

---

## W1 — Power → WanOS (push + display in WanOS)

**Status:** open (not kicked off). Shared machine API key design landed with **W2**.

---

## W2 — WanOS → Power (link + selectable sensors)

**Status:** **Done** 2026-11-06  
**Size:** L  
**Cross-repo:** Power (`homepower_dashboard`) + WanOS (`wanos`)

### Shipped (product SoT)

| Area | Pointer |
|---|---|
| Behaviour / UI | [`docs/architecture.md`](../architecture.md) (WanOS row, Settings, index Utility / Sensor readings / Raw) |
| WanOS API | WanOS `docs/integration_power_bridge.md` (`/api/bridge/*`, allowlist, `updated_unix`) |

### Shipped summary

| Area | What |
|---|---|
| WanOS | Machine bridge key (64 hex); `/api/bridge/probe` + `/api/bridge/sensors` (allowlist + live value + `updated_unix`); Admin Generate; role `bridge` |
| Power | `wanos_bridge.php`; Settings address + key (**Save & check connection**); mappings Add / dirty **Save sensor changes** / Remove; probe → `wanos_active`; index Sensor readings + Utility/Raw waters; WebBox devices table on Settings only |
| Host | Prefer TLS hostname matching cert (e.g. `app.wanos.be`); do not use raw IP for HTTPS |

### Ops follow-up (not product code)

| Id | Status | What |
|---|---|---|
| **Ops8** | **Done** 2026-11-08 | DS723: mapped WanOS sensors missing + slow index. Cause: `/etc/resolv.conf` IPv6-only ISP DNS; `app.wanos.be` resolve timed out (5s curl). Fix: DSM **Network → General → Advanced → First use IPv4 address to resolve domain names**. Diagnose: `index.php?action=wanos_live`. Product notes: [`deploy.md`](../deploy.md) · [`architecture.md`](../architecture.md). |

**Verbatim (2026-11-08):** check why water doesn't show up on BE90 dashboard any more - it is available through wanos · wanos HAS mapping, BE90 does NOT have water via P1 and it worked initially · `{"ok":false,"rows":[],"error":"WanOS unreachable: Resolving timed out after 5000 milliseconds"}` · close bugfix

### Allowlist entity_ids

- `sensor.fluid.waterlink.digital_meter` (blocked when P1 active + water_meter)
- `sensor.fluid.koud_water`
- `sensor.fluid.warm_water`
- `sensor.temp_hum.outside_temp_hum` (ambient → Sensor readings)

### Out of scope (confirmed)

- Warehouse writes / weather.php backfill
- Water-Link client in Power
- W1 push/display product code

### DoD

- [x] Code both repos
- [x] Product docs (architecture + WanOS integration_power_bridge)
- [x] Operator close-out (**close W2** 2026-11-06)
- [x] Mark Done in pipeline

---

## W3 — Bridge extension + W-budget cap write (+ WanOS entry) (open, triaged)

**Status:** open (Parallel — operator reorder 2026-12-16). Triaged 2026-12-09. No kickoff yet.  
**Size:** L  
**Cross-repo:** Power (`homepower_dashboard`) + WanOS (`wanos`). The WanOS-repo pipeline entry is not written from this repo.

**Verbatim (2026-12-09, operator):**

> W3 = bridge extension+W-budget cap write (+wanos entry)

> cap to be built inside wanos: triage a subphase with 2 roads: 1 in homepower, 1 in wanos - we'll dig into this when we are kicking off that - for now: have the cap ready to transmit to wanos in that later phase

### Contract (proposal for kickoff; not locked)

**WanOS → Power (read, extend `/api/bridge/sensors`):**

* `sauna_state`: active / inactive. Define **active** as the sauna element, not the 11001 circuit. The IR heater (750 W) shares the circuit and must not count against the sauna budget.
* Real W (leak-subtracted).
* 11001 energy counter, absolute Wh. Pull into the Power DB as its own series.
* Learned element sum (`w_u + w_v + w_w`, 8424 W). Today it is admin-only at `/api/admin/analytics/element-power`; W3 must expose it to the bridge.

**Not in the contract:** `mod_total`. It is not needed for the control loop; WanOS converts W to modulation internally. Optional later for diagnostics only.

**Power → WanOS (write, new POST):**

* Power budget in W, with a deadman TTL (refreshed each tick by Power).
* WanOS converts W to modulation and clamps the PID `_max_output`, not a downstream clamp.
* Cap clears automatically when `sauna_state` is inactive or the TTL expires.
* Response acknowledges the applied cap and the resulting Real W. Do not add a separate `mod_total` pull.

### Two roads (triage; detail at kickoff)

* **Power road:** pull sauna telemetry into the DB; compute S_budget (see **B2g**); send the W budget.
* **WanOS road:** new allowlist entries, POST endpoint with write scope for role `bridge` (currently GET-only), PID clamp with TTL, auto-clear on inactive. Plus the WanOS-repo pipeline entry.

### Open for kickoff

* TTL value and refresh cadence.
* Write auth scope on role `bridge` (today GET-only).
* Whether the 11001 Wh series is read live or from WanOS history.
* How `sauna_state` distinguishes sauna from IR at the WanOS level.

No product code until `kickoff W3` + `implement`.

---

## W4 — Standby phase 2: WanOS power meters + unknown residual (Done)

**Status:** Done 2026-12-18. **A34** Done 2026-12-17. Cross-repo WanOS **G28** Done same day.  
**Size:** L  
**Product:** [`docs/architecture.md`](../architecture.md) (`standby.php`, `wanos_power_mappings`, `standby_circuit_nightly` / `standby_residual_nightly`, `-daily` step 8) · [`docs/power-notes.md`](../power-notes.md) · WanOS [`docs/integration_power_bridge.md`](../../../wanos/docs/integration_power_bridge.md)  
**Cross-repo:** Homepower **W4** ↔ WanOS **G28**. WanOS detail: sibling clone `wanos/docs/todo/phaseG-integrations.md` § **G28**.

### Verbatim (2026-12-16, operator)

> goal being: analyse standby consumption - in wanos there are several power-meters (P1 and shelly devices) which monitor different devices in the house - I want a page where the standby consumption is calculated/measured (probably during the night, give insight) - where the power form those devices is then subtracted, leaving a consumption of yet-unknown devices

> split into 2 phases: first is gather data for standby consumption - reliably info is only available after at least 7 nights + build a phase for this, - then 2nd phase: import more sensors from wanos, extent the new page with this to get a list of all the standby's and the resulting unknown

> Qualifying night rule: ok  
> Outlier-night drop: include in v1  
> new page: standby coonsumption  
> triage

(Full thread context and phase-1 locks: **A34** in [`phaseA-analytics.md`](phaseA-analytics.md).)

### Triage locks (operator 2026-12-16; refine at kickoff)

| # | Lock |
|---|---|
| T1 | Extends the **Standby consumption** page from **A34** — per-circuit standby list + unknown residual. |
| T2 | Same idle window / median / qualifying / outlier rules as **A34** for residual \(R = H - \sum C_i\). |
| T3 | WanOS remains SoT for circuit power meters. Prefer bridge catalog + join (live and/or history API); **do not** warehouse-clone all WanOS devices into Homepower as the default design. |
| T4 | Replace/extend the fixed W2 allowlist with a **typed power-meter catalog** (not an open firehose of every WanOS entity). Operator maps which meters are **accounted** for residual math; separate from dashboard show flags if both exist. |
| T5 | Surface over-accounted cases (\(\sum C_i > H\)) — do not silent-clamp. |
| T6 | WanOS-repo work required (catalog / history as needed) — entry owned in WanOS pipeline at kickoff. |

### Depends on

- **A34** Done (page + trusted total \(S\) from house load)
- WanOS **G28** in the same implement run (catalog + window samples)
- **W3** Parallel: may share bridge files; sauna/cap stay **W3**. **W4** does not wait for **W3**

### Kickoff locks (operator 2026-12-18)

| # | Lock |
|---|---|
| K1 | **Source A:** WanOS **G28** typed power-meter catalog + bridge GET of `(ts, W)` in `[from, to]`. Homepower computes median. Do **not** reuse admin `/api/history/{idx}`. |
| K2 | Same A34 window `[01:00, 05:00)` local. Circuit expected slots **240**; qualify at **≥80%** samples. Median of WanOS samples in-window; no resample onto Homepower 1-min `readings`. |
| K3 | Residual night only when house night is A34-**kept** and **every** standby-used meter qualifies. Else skip residual that night; house row stays. |
| K4 | Catalog: instantaneous W — Shelly `sensor.power.shelly.*`, HomeWizard `sensor.power.homewizard.*` (incl. P1/PV/socket if mapped), Z-Wave `sensor.power.*`. Exclude water, host gauges, energy counters, pulse `11001`. Nesting is operator-owned (**3A**). |
| K5 | Two Homepower flags, both default **off**, independent: (1) show on **Raw readings and index**; (2) **use for standby consumption**. W2 water/ambient mappings unchanged. |
| K6 | Homepower derived store: **per mapped meter per night** (`C_i`, samples, coverage) plus residual. Not a full WanOS timeseries clone. `-daily` / `--ensure` pulls G28; page reads derived store (A34 pattern). |
| K7 | Freshness: house A34 always renders. WanOS down → circuit/residual from last derived store + stale banner. Never computed → circuit block error; residual unknown, not 0. |
| K8 | Residual headline \(S_R\) = mean of last **21** residual-computed nights; warming until 21. House \(S\) unchanged. |
| K9 | Over-account \(\sum C_i > H\): show raw negative \(R\); flag on night row and residual headline. No silent clamp. Do not drop the house night for over-account. |
| K10 | Outlier: A34 house 1.5× on \(H\) only. No second outlier drop on \(R\) or \(C_i\) in v1. |
| K11 | Negative circuit W: keep raw value in the median; no clamp. |
| K12 | `-purge_derived` wipes the circuit-night derived table. Rebuild only nights still in WanOS **7-day** hi-res; older circuit nights re-accumulate. House `standby_nightly` still rebuilds from `readings`. |
| K13 | One implement run: Homepower **W4** + WanOS **G28**. Product docs in both repos on that run. No code until `implement`. |

### Shipped summary

Settings maps G28 catalog meters with `show_dashboard` and `use_standby` (both default off). `rollup.py -daily` step 8 pulls hi-res samples, writes per-meter night medians, and residual \(R = H - \sum C_i\). `standby.php` reads the derived store only. Mapping Add / Save / Remove returns after the mapping row write; residual refresh waits for `-daily`.

**DS723 smoke 2026-12-18:** `-daily` finished; `standby_circuit_meta.last_pull_ok=1` at 20:32:51; residual night 2026-12-18 qualified, \(R = 346\) W. Page showed warming **1/21**.

### DoD

- [x] Code both repos (Homepower **W4** + WanOS **G28**)
- [x] Product docs (architecture, power-notes, WanOS `integration_power_bridge.md`)
- [x] Operator smoke DS723 2026-12-18
- [x] Last DoD: product docs + this phase + pipeline — **2026-12-18**

---

**Do not offline-archive this file yet** — **W1** and **W3** still open.
