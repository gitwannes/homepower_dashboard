# --- file: docs/todo/phaseW-wanos.md ---
# Phase W — WanOS bridge

**Status:** **W2 Done** 2026-11-06; **W4 Done** 2026-12-18 (↔ WanOS **G28**); **W4b Done** 2026-12-20; **W4c Done** 2026-12-20; **W1** open; **W3** open  
**Last updated:** 2026-12-20 (**W4c** Done; Fluvius `-daily` speed parked Future roadmap, only if required)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · WanOS repo `docs/integration_power_bridge.md`

---

## Affinity

WanOS integration: **W1** Power → WanOS; **W2** WanOS → Power display bridge; **W4** / **W4b** standby circuit catalog (↔ WanOS **G28**); **W4c** Standby explainers + efficiency Done. Do not move WanOS HomeWizard energy ingest into this repo. Water-Link SoT remains WanOS G24.

---

## Sequence (this letter)

| Id | Status | What |
|---|---|---|
| **W1** | open (Sequence #6) | Power → WanOS: `-daily` / raw opened / historical + display Power readings in WanOS (shared API key design from W2) |
| **W2** | **Done** 2026-11-06 | WanOS → Power display bridge + Sensor readings / WebBox→Settings |
| **W3** | open (Parallel) | Bridge extension (WanOS → Power sauna telemetry) + W-budget cap write (Power → WanOS) + WanOS-repo entry. Section below. |
| **W4** | **Done** 2026-12-18 (↔ WanOS **G28**) | Standby phase 2: WanOS power-meter catalog + accounted circuits + unknown residual. Section below. |
| **W4b** | **Done** 2026-12-20 | bugfix: residual nights must not reset when a standby meter is added / thin; fold Nightly medians + Circuits; per-phase standby/residual; store 3-phase PV W. Section below. |
| **W4c** | **Done** 2026-12-20 | Standby copy; residual/incomplete explainer; `-daily` timestamp-range filters; readings probe indexes; Database backup file size. Section below. |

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

## W4b — Residual nights stay counted; fold Standby tables (Done)

**Status:** **Done** 2026-12-20 (operator: close **W4b** if not closed). Live Standby screenshot 2026-12-20 shows W4b UI (phase headlines, generation skip text, residual incomplete, folded tables).  
**Size:** S for residual/fold; per-phase add-on in the same **W4b**  
**Depends on:** **W4** / **G28** Done. Homepower only.  
**Product:** [`docs/architecture.md`](../architecture.md) (`standby.php`, `standby_nightly`, residual, Settings SMA/WebBox exclusive, battery/meter phase, `solar_l*_w`) · [`docs/power-notes.md`](../power-notes.md)

### Shipped summary

Residual night stays counted when a standby meter is thin; thin meters stay out of \(\sum C_i\) and mark **incomplete**. Nightly medians and Circuits fold by default. On 3-phase P1 the page shows L1/L2/L3 house and residual. Settings: meter phase, battery phase, SMA/WebBox exclusive. Logger stores SMA/WebBox PV phase W only when all three values are present. Graphs stay total solar (**A36**). A 01:00–05:00 sample with `solar_power > 0` skips that house night and residual.

**Ops leftover (not a W4b reopen):** **R7** live WebBox phase probe on the host that has WebBox filled, before trusting WebBox phase store. Sofie SMA keys already verified.

### Verbatim (2026-12-19, operator)

> see 2 screenshots - yesterdag 1/21 - today 0/21 - why? every time I add a sensor this is not reset, is it? that is not the goal
> also, fold the two tables (standby and sensors) and add dropdown arrow, we don't need to see the whole table always

> 1: yes
> 2: yes - triage as W4b and kickoff

Kickoff questions those answers referred to (2026-12-19):

1. New residual rule when a standby meter is thin: keep **K3** (skip the night), or count residual from meters that **did** qualify and leave thin meters out of \(\sum C_i\)?
2. Fold both tables collapsed by default?

### Observed (DS723 Standby, 2026-12-18 vs 2026-12-19)

- 2026-12-18 evening: residual **346 W**, warming **1/21**. Circuits: TV / airco / diepvries / cinema / ijskast **ok**; **PC** and **PC monitors** **thin**. Settings Add had not recomputed residual yet.
- 2026-12-19: residual headline **—**, warming **0/21**. Circuits on 2026-12-18: PC **108 W** / 97% **ok**; **PC monitors 0 W / 2% thin**. Shipped **K3** skipped the residual night because not every `use_standby` meter qualified.

### Kickoff locks (operator 2026-12-19)

| # | Lock |
|---|---|
| K1 | Residual night requires house night A34-**kept**. Replaces **W4 K3** all-meters-must-qualify. |
| K2 | \(\sum C_i\) uses only `use_standby` meters that **qualified** that night (≥80% / 240). Thin meters stay out of the sum. The night still counts toward the 21 residual nights. |
| K3 | Adding or enabling a thin standby meter must **not** drop residual nights that can still be computed from qualified meters. |
| K4 | If any standby meter is thin that night, flag the night row and the residual block **incomplete**. |
| K5 | If the house night is kept but **no** standby meter qualifies, residual is unknown (skip). Not 0 W. |
| K6 | Circuit coverage rule unchanged: 240 slots, ≥80%. House **S** unchanged. |
| K7 | Fold **Nightly medians** and **Circuits** collapsed by default, with a dropdown arrow. |
| K8 | Residual refresh still on `rollup.py -daily` / `--ensure`. Settings mapping CRUD does not recompute residual. |
| K9 | Homepower only. No WanOS **G28** change. |

Residual/fold shipped with **W4b** Done 2026-12-20.

### Verbatim (2026-12-19, operator) — per-phase add-on

> another change: I want the standby to be calculated per phase (if there are 3 phases) so that we can check which phase has which load - for the power meters: we should indicate in settings on which phase that load is so that there can be a calculation: standby - power meters = unknown: that for the total of the 3 phases (as is now) but also PER phase - kickoff (fold into W4b

### Per-phase kickoff — verified vs open

**Verified:** `readings.power_l1_w` / `_l2_w` / `_l3_w` exist on 3-phase P1 only (signed grid W; sum to `active_power`). Single-phase or incomplete payloads leave them NULL. House standby \(H\) today is **total** only: \(\max(0, solar + P1 - battery)\). Solar and battery are stored as totals, not per phase. WanOS power meters report one W value; Settings has no phase field.

### Per-phase kickoff answers (2026-12-19; not locked)

| # | Answer |
|---|---|
| P1 | House load per phase. Solar phase in Settings, unless the inverter is 3-phase — then SMA or WebBox should give generation per phase. Same for battery. |
| P2 | Power-meter phase: L1, L2, L3, 3-phase meter, or unknown. |
| P3 | Per-phase unknown uses the same 21-night warming baseline as the total. |
| P4 | No 3-phase P1 columns: skip per-phase; keep total only. |
| P5 | BE90: 1-phase PV and 1-phase battery. Sofie: 1-phase battery, 3-phase PV. Check whether Sofie PV publishes per-phase generation; if yes store it; if no, re-assess. |
| P6 | 3-phase power meter: split its one W value equally across L1/L2/L3. |
| P7 | Meter phase **unknown**: counts in the total residual only. |
| P8 | Sofie PV probe path: **SMA WebConnect**. |
| P9 | \(H_{Lx} = \max(0, solar_{Lx} + P1_{Lx} - battery_{Lx})\). 1-phase solar/battery assigned in Settings; other phases get 0 for that source. |

**Verified against that answer:** warehouse stores one solar W and one battery W. Logger SMA WebConnect requests only total Pac (`6100_40263F00`). Public SMA docs list Tripower phase power `GridMs.W.phsA/B/C` (community keys `6100_40463600` / `40463700` / `40463800`; pysma lists `6100_40464000`–`40464200`). Live Sofie SMA has **not** been probed. Inverter IP and password live in Sofie Settings DB, not in git.

### Sofie SMA probe (operator 2026-12-19)

> Wannes@Sofie:/volume1/web$ python3.9 sma_phase_probe.py
> SMA phase probe
> db: /volume1/web/meter_history.db
> sma_ip: 192.168.0.135
> login_right: usr
> device_id: 017A-xxxxxE6E
> total_w 6100_40263F00: 156
> l1_a 6100_40463600: missing
> l2_a 6100_40463700: missing
> l3_a 6100_40463800: missing
> l1_b 6100_40464000: 51
> l2_b 6100_40464100: 53
> l3_b 6100_40464200: 52
> phase_w: yes
> keys_with_value: 4 / 7

**Verified:** Sofie SMA returns phase W on `6100_40464000` / `40464100` / `40464200`. Sample sum 51+53+52 = 156 = total Pac. Key set `40463600`–`40463800` is missing on this inverter. Warehouse does not store these yet.

**Operator 2026-12-19:** hold SMA phase-W store. Standby is night-only (01:00-05:00), when PV generation is ~0, so inverter phase is not needed for standby.

**Operator 2026-12-19 (solar/phase store):** "still store P1 per phase from now on, but don't use it for standby - assess"

**Verified:** P1 phase W is already stored on `readings.power_l1_w` / `_l2_w` / `_l3_w` (A16). Source: P1 JSON `active_power_l1_w` / `_l2_` / `_l3_` (net grid W per phase). P1 does not report PV generation. SMA phase W is inverter AC output and is not stored. The two are not the same channel: daytime PV on a phase changes P1 net on that phase.

**Operator 2026-12-19:** Settings battery phase L1 / L2 / L3 per plant.

**Operator 2026-12-19 Sofie compare:**
`2026-12-19 12:14:03` P1 active 2152, solar 194, L1 558, L2 224, L3 1370, battery 0.
SMA probe just after: total 177, L1 57, L2 62, L3 58.
P1 phases sum to 2152. SMA phases sum to 177. Not the same channel.

**Operator 2026-12-19:** "ok, so poll all phases from SMA from now on -"

**Operator 2026-12-19 (answers):**

> 1: store, no UI Changes for now (use only total) - triage a phase for adding those PV-per-phase graphs to UI, not in this phase
> 2: yes
> 3: later, see above
> 4: check for both SMA and webbox: if there is 3-phase data: store it, if not (1p): then do not
> 5: night: add a check: if generation is present, that night cannot be used for standby energy  - is that a good idea?

**Operator 2026-12-19 (confirm):**

> A36 after W4b
> reuse
> all confirmed

### Per-phase store / night-skip locks (operator 2026-12-19)

| # | Lock |
|---|---|
| S1 | Poll SMA and WebBox for 3-phase generation W. If 3-phase data is present, **store** it. If not (1-phase / keys missing), do **not** store phase columns. |
| S2 | Store on `readings` from now on. No historical backfill. |
| S3 | Roll the same phase W into `history_5min` (same path as P1 phases). |
| S4 | No PV-per-phase UI in **W4b**. Graphs keep using total `solar_power` / `solar_power_w`. |
| S5 | PV-per-phase graphs are **A36**, Sequence after **W4b**. Not this phase. |
| S6 | Night skip: if generation is present in the standby window, that night cannot be used for standby. Floor = reuse the PAC deep-night gate (Settings `pac_night_start` / `pac_night_end`; defaults 22 and 5). That gate drops every PAC `> 0` in those hours. Default standby window 01:00–05:00 sits inside it. Skip the house night (and residual, which needs a kept house night) when any sample in the window has `solar_power` `> 0`. |

**Verified:** live logger WebBox parse reads inverter **total** Pac only. WebBox Mean import stores total `Pac`, not `GridMs.W.phsA/B/C`. Live WebBox 3-phase channels are **not** probed. Sofie SMA 3-phase keys `6100_40464000` / `40464100` / `40464200` are verified. PAC night gate has **no watt floor**.

**Operator 2026-12-19:**

> SMA and webbox both active: will not happen - make mutually exclusive in settings
> rest confirmed

### Per-phase residual / Settings locks (operator 2026-12-19)

| # | Lock |
|---|---|
| R1 | Settings power-meter phase: `L1` / `L2` / `L3` / `3-phase` / `unknown`. Default **unknown** on existing rows. `3-phase` splits that meter's night median equally across L1/L2/L3. `unknown` counts in **total** residual only. If any `use_standby` meter is `unknown`, per-phase residual nights are **incomplete**. |
| R2 | Per-phase house \(H_{Lx}\) and residual only when that night has 3-phase P1 columns. Same 240 slots / ≥80% / 21-night mean as total. No 3-phase P1: total only. Standby page shows total plus L1/L2/L3. PV-phase graphs stay **A36**. |
| R3 | Settings battery phase `L1` / `L2` / `L3` when Marstek is active. Whole battery W on that phase; other phases 0. Unset: skip per-phase, keep total. BE90 and Sofie: 1-phase battery. |
| R4 | Kept standby nights already have `solar_power` = 0 under **S6**. On those nights set \(solar_{Lx} = 0\). Do not require Settings solar phase for night standby. \(H_{Lx} = \max(0, 0 + P1_{Lx} - battery_{Lx})\). |
| R5 | Store PV phase columns on a sample only when **all three** phase W values are present. One or two keys: leave all three NULL that sample. Do not invent or scale partial phases to total Pac. |
| R6 | SMA and WebBox must not both be active. Settings makes them **mutually exclusive**. Replaces the earlier sum-both proposal. |
| R6b | When **any** SMA field is not empty, block **all** WebBox fields. When **any** WebBox field is not empty, block **all** SMA fields. Clearing every field of one side unblocks the other. Save must reject a payload that still has both sides filled. |
| R7 | Before implement on a WebBox host: operator runs a live WebBox phase probe. No phase channels: **S1** stores nothing there. Sofie SMA path is already verified. |
| R8 | Keep **S6** as locked (`solar_power > 0` skips the night). |

**Operator 2026-12-19:**

> when & field of one is not empty: block all fields for the other, this way, the exclusion is guaranteed - confirm

**Verified:** Settings today can activate SMA and WebBox independently. Logger sums both totals when both are active. SMA form fields: address + password (`sma_user` is not on the form). WebBox form fields: address + password + Find.

**Operator 2026-12-19:** "on be90 and sofie: only 1 is filled now"

**Verified (operator):** live BE90 and Sofie each have only one of SMA / WebBox filled. No live both-filled conflict.

If a later DB ever has both sides filled, **R6b** still applies: Save rejects until one side is fully cleared. No auto-delete.

**Operator 2026-12-19:** "all confirmed, anything other open?"

### Remaining-gap locks (operator 2026-12-19)

| # | Lock |
|---|---|
| G1 | **S6 lookback:** yes. `-daily` / `--ensure` rechecks closed nights in the existing lookback. A night with any 01:00–05:00 `solar_power > 0` is not kept. The current 21-night mean may shrink. Residual follows the house night. |
| G2 | **Per-phase coverage:** same ≥80% / 240 rule, counted per phase on samples where \(H_{Lx}\) can be computed. One thin phase does not drop the other phases or the total. |
| G3 | **Outlier / over-account:** A34 1.5× outlier independently on each \(H_{Lx}\). A phase outlier drops that phase from that phase’s 21-mean only. \(R_{Lx} < 0\): show raw, flag, no clamp. |
| G4 | **3-phase meter split:** largest remainder so L1+L2+L3 equals the meter night median in integer watts. |
| G5 | **Meter-phase Save:** same as **K8**. No residual recompute on Settings Save. Next `-daily` applies the new phase. |
| G6 | **CSV:** total solar only in **W4b**. PV-phase CSV, if wanted, belongs with **A36**. |

**Operator 2026-12-19:** "confirm all  - anything else?"

### Last-gap locks (operator 2026-12-19)

| # | Lock |
|---|---|
| G7 | **Per-phase warming:** independent. Each of \(H_{L1}/H_{L2}/H_{L3}\) and \(R_{L1}/R_{L2}/R_{L3}\) has its own kept-night count and 21-night mean. Total house / total residual warming stays as today. A thin or outlier phase does not hold the other phases or the total. |
| G8 | **Battery-phase Save:** same as **G5** / **K8**. No residual recompute on Settings Save. Next `-daily` uses the new battery phase. |
| G9 | **NULL battery W:** same as total \(H\). Missing `battery_power_w` counts as 0 on the assigned battery phase and on the other phases. |

**Operator 2026-12-19:** "confirm all"

### Final-gap locks (operator 2026-12-19)

| # | Lock |
|---|---|
| G10 | **Per-phase residual qualify:** \(R_{Lx}\) requires that phase’s \(H_{Lx}\) night **kept** (coverage, not S6-skipped, not that phase’s outlier). Same as total **K1**. Other phases and the total stay independent (**G7**). |
| G11 | **Derived lifecycle:** new per-phase house / residual derived rows are purged by `-purge_derived`. `-daily` / `-buildall` rebuild house phase nights from `readings`. Circuit meter medians stay one total \(C_i\); phase assignment is Settings, not a second WanOS pull. |
| G12 | **Standby layout:** keep the total house and total residual headlines. When the plant has 3-phase P1, add L1/L2/L3 headlines under them. Nightly medians adds L1/L2/L3 median and residual columns. Keep **K7** fold. No three separate tables. No 3-phase P1: hide the phase headlines and columns. |

**Operator 2026-12-19:** "ok - implement"

### Circuits-phase lock (operator 2026-12-19)

| # | Lock |
|---|---|
| G13 | **Circuits table:** add a **Phase** column showing the meter’s Settings value (`L1` / `L2` / `L3` / `3-phase` / `unknown`). Keep one total median \(C_i\) per meter. Do not split the circuit row into three phase medians. Keep **K7** fold. |

Per-phase kickoff locks are complete. Operator `implement` 2026-12-19. Clone code written the same day. Operator close **2026-12-20**.

### DoD

- [x] Clone code: residual qualify, fold, per-phase standby/residual, Settings phase, SMA/WebBox exclusive, PV phase store
- [x] Product docs (architecture, power-notes, README, roadmap)
- [x] Operator live Standby page 2026-12-20 (W4b UI visible)
- [x] Last DoD: product docs + this phase + pipeline — **2026-12-20**
- [ ] **R7** WebBox phase probe (ops leftover; does not reopen **W4b**)

---

## W4c — Standby explainers; `-daily` efficiency; page load (Done)

**Status:** **Done** 2026-12-20. Operator smoke: Standby page load, Settings DB size, unknown-phase warning OK. DS723 `-daily` **8.6s**.  
**Size:** S–M  
**Depends on:** **W4b** Done.  
**Product:** [`docs/architecture.md`](../architecture.md) (`standby.php`, `settings.php`, `readings` probe indexes, Rollup CLI `-daily`) · [`docs/power-notes.md`](../power-notes.md) · [`docs/deploy.md`](../deploy.md)

### Shipped summary

Standby 1-liners on house / phase / residual numbers. Incomplete lines say a thin meter was left out of the sum and the night still counts. Unknown standby meter phase: Standby line + Settings warning; Save is not blocked. Settings Database backup shows `meter_history.db` file size only. `-daily` date filters on `readings` / `history_5min` use timestamp range bounds. Partial indexes on `readings` existence probes. Tailwind/Lucide CDN and `busy_timeout` 10 s unchanged. DS723 `-daily` **575.7s → 8.6s**. Sofie `-daily` **60.7s → 51.9s**; leftover Sofie time is Fluvius **2b**/**3a**, parked Future roadmap (only if required).

### Verbatim (2026-12-20, operator)

> Q3b: it doens't seem right that the bold headline numbers are different and L1/L2/L3 standby are the same as L1/2/3 standby

> Q4b: add a little more info to that line in the techical pane

> Q7b: can this speed be increased? the DB on BE90 is approaching 1Gb, is this still ok? what is "the limit"?

> Q8 standby page takes seconds to load: how come? can this be more quickly?

> Q3b: add more info so the user knows what all this means - it is still unclear to me even...
> Q4b
> Q7b: how can this (the daily run) be made more efficient?
> Q8: adding indexing and checking other efficiency increases

> triage all these new checks into phase W4c (if W4b is not closed: do so) - then kickoff W4c

### Triage placement

| # | Placement |
|---|---|
| T1 | Letter **W**. Id **W4c**. Sequence **#1** after **W4b** Done. |
| T2 | Scope: Standby page meaning/copy (Q3b), the residual/incomplete line the operator called Q4b, `-daily` efficiency (Q7b), Standby load + indexing (Q8). |
| T3 | Not **A36** (PV-phase graphs). Not a **W4b** reopen. |

### Kickoff — verified vs open

**Verified (clone + 2026-12-20 Standby screenshot):**

- Total house headline **365 W** is the 21-night mean of kept house nights. Total residual **255 W** is the residual mean over **8/21** residual nights. Those two headlines use different night sets. The page does not say that.
- House explainer under the 365 W headline: idle window, `H = solar + P1 − battery`, 21-night mean, generation skip. Residual explainer: `R = H − Σ Cᵢ` and “Negative residual is shown, not clamped.” Phase headlines have labels (`L1 standby` / `L1 residual`) and `n/21` counts, and no sentence that phase residual equals phase house when \(\sum C_{Lx} = 0\).
- L1/L2/L3 residual matching L1/L2/L3 standby means \(\sum C_{Lx} = 0\). Meter phase default is `unknown`. `unknown` counts in the **total** residual only. A phase with no assigned meter uses \(R_{Lx} = H_{Lx}\). If any standby meter is `unknown`, per-phase residual nights are stored `incomplete_l*`. The residual headline badge reads only the **total** `incomplete` flag (thin meter left out of \(\sum C_i\)). Phase headlines show no incomplete badge.
- Technical pane has **no** `incomplete` line. Incomplete appears as the residual badge, the focus-night sum line, and the Nightly Circuit column.
- `-daily` eight status steps: last 2 local days downsample; Sunny Portal empty-fill; Fluvius stitch (no status line); last 3 local days `daily_history`; full `monthly_history` rewrite; full `top_periods` rewrite; `top_records` beat; `standby_nightly` lookback ~60 days; G28 hi-res pull per mapped meter for up to 9 closed nights (`HIRES_DAYS = 8`), then residual rewrite ~60 nights. Schedule 00:05. `rollup.py` has no `-v` flag. Status lines 1–6 append elapsed seconds only when a step exceeds 10 s. Steps 7–8 print counts / pull result with **no** elapsed seconds. Step times on BE90 for this run are **not** in this clone.
- `readings` is never deleted. No product DB size cap at 1 GB. `readings.timestamp` is UNIQUE + `idx_readings_timestamp`. Phase columns have no index. Ops5 warehouse `.backup` ceiling is 30 min. DSM Sunday `PRAGMA optimize` exists.
- `standby.php` does not recompute nights and does not pull WanOS. Each load: `hp_standby_ensure_schema` / `hp_standby_ensure_circuit_schema` (CREATE IF NOT EXISTS + PRAGMA table_info + ALTER if a W4b column is missing); fetch 40 house nights and 40 residual nights; `SELECT COUNT(*) FROM standby_circuit_nightly`; mapping list; `SELECT 1 FROM readings WHERE power_l1_w/l2/l3 IS NOT NULL LIMIT 1`. PDO `busy_timeout` is 10 s. Page loads Tailwind and Lucide from CDN. Operator-stated load of seconds is **not** timed in this clone. `weather.php` uses the same unindexed `SELECT 1 FROM readings WHERE <col> IS NOT NULL LIMIT 1` pattern for weather gates.

### Kickoff answers (operator 2026-12-20; not locked)

> 1: all - 1-liner - goal is that the user knows what is going
> 2: all
> 3: wannes@DS723:/volume1/web$ ./run_python.sh rollup.py -daily
> -> 1: history_5min: downsampling last 2 days; 576 rows
> -> 3: daily_history: upserted last 3 days; table total 6,303 days (523.6s)
> -> 4: monthly_history: full rebuild; table total 209 months
> -> 5: top_periods: 80 rows
> -> 6: top_records: beat check 2026-12-17..2026-12-19; replaced 0/13
> [7] Standby nightly: upserted/refreshed 61 closed night(s).
> [8] Standby circuits: pulled; residual recomputed.
> 4 no size cap - is it cheap to put DB size in settings somewhere?
> 5 every unindexed readings existence probe
> 6 elaborate

| # | Answer (not locked) |
|---|---|
| 1 | Q3b: all surfaces. One line each. Goal: the user knows what is going on. |
| 2 | Q4b: all listed incomplete/residual lines (badge, focus-night sum, Circuit column, residual `R = …` line, plus a Technical line). |
| 3 | DS723 `-daily` paste above. Only step 3 printed a duration: **523.6s**. Steps 1/4/5/6 printed no seconds, so each was ≤10 s. Steps 7–8 print no elapsed time. Step 2 silent (empty Sunny Portal staging). |
| 4 | No product DB size cap. Operator asks whether showing DB size in Settings is cheap. |
| 5 | Q8: every unindexed `readings` existence probe. |
| 6 | Elaborate before choosing. |

**Verified from that paste + clone:**

- The measured `-daily` stall on this run is step 3 `daily_history` last 3 days (**523.6s**), not monthly / `top_periods`. Standby steps 7–8 finished (`pulled; residual recomputed`) with unknown duration.
- Step 3 builds last-3-day `daily_history` from `history_5min` (`WHERE timestamp >= datetime('now', 'localtime', '-3 days')`), then Fluvius day overrides, utility m³, and battery day volumes. `importer.py` creates `idx_hist5m_ts`; `rollup.py` CREATE TABLE for `history_5min` does not. Whether DS723 has that index is **not** verified here. 523.6s for ~3 days of 5-min rows is not explained by row count alone. Cause (missing index, lock wait, disk, query plan) is **not** verified.
- `filesize()` of `meter_history.db` is cheap. WAL mode is on, so a displayed size should add `meter_history.db-wal` when present. `import_dashboard.php` already shows `filesize` MB. Index `DB:` shows the path only. Settings backup pane has no size line.
- Unindexed `readings` existence probes with `LIMIT 1` and no `ORDER BY`: `standby.php` (phase W), `weather.php` (`wind_speed`, `temp_module`, `solar_radiation`). `gas_water.php` probes `readings.gas IS NOT NULL ORDER BY timestamp DESC LIMIT 1` (can walk `idx_readings_timestamp`).

**Q6 elaborate:** phase residual equals phase standby when \(\sum C_{Lx} = 0\). Settings meter phase defaults to `unknown`. `unknown` is subtracted from the **total** residual only. A phase with no `L1`/`L2`/`L3`/`3-phase` assignment uses \(R_{Lx} = H_{Lx}\). Copy can say that. Changing the default cannot invent a phase the operator has not set. Assigning phases in Settings is the only way the per-phase subtraction becomes real; next `-daily` applies it.

### Kickoff answers 2 (operator 2026-12-20; not locked)

> 1-2 add the needed additional measurements to the -daily run, I'll re-run and paste results
> 3 yes, add total DB size to "Database backup" pane
> 4 calculations and page UI needs to be the same - do all that can have a speed increase
> 5 harder to fgo unnoticed is good

| # | Answer (not locked) |
|---|---|
| 1–2 | Add missing `-daily` elapsed prints first. Operator re-runs and pastes. Efficiency code for step 3 waits on that paste. |
| 3 | Add total DB size on Settings **Database backup** pane. |
| 4 | Page math and UI stay the same. Do every speed change that keeps both the same. |
| 5 | Make unset/`unknown` meter phase harder to leave unnoticed. Default stays `unknown` unless a later lock changes it. |

**Proposed `-daily` measurements (need confirm before `implement`):**

- Always print elapsed seconds on steps 1–6 (today seconds appear only above 10 s).
- Print step 2 even when Sunny Portal staging is empty.
- Print a timed Fluvius stitch line (today silent).
- Print elapsed seconds on steps 7 and 8.
- Split step 3 into timed parts: daily SQL upsert; Fluvius day overrides; utility m³; battery day volumes.
- Print total `-daily` wall time.
- Print whether `idx_hist5m_ts` exists (one line; explains nothing by itself).

**Q8 “do all, UI/math same” — clone candidates:**

- Index the `readings` columns used by existence probes (`power_l1_w`/`l2`/`l3`, `wind_speed`, `temp_module`, `solar_radiation`, `gas`).
- Skip `ALTER` work when W4b columns already exist (schema ensure today is PRAGMA + conditional ALTER).
- Local Lucide file instead of `unpkg.com/lucide@latest`.
- Tailwind: pages load `cdn.tailwindcss.com`, which compiles CSS in the browser. A local copy of that script is not the same as shipped built CSS. Built CSS can change layout if the build misses a class. This is the one speed item that can break “UI the same” unless locked carefully.
- Lock-wait: PDO `busy_timeout` is 10 s. Raising/lowering it changes fail behaviour. Not a silent win.

### Kickoff answers 3 (operator 2026-12-20)

> 1 implement toe measurements for the daily now
> 2 only the db
> 3 leave as-is
> 4 block save is not needed

| # | Answer |
|---|---|
| 1 | Operator `implement` for the `-daily` measurement prints. Clone code written 2026-12-20. |
| 2 | Settings Database backup size = `meter_history.db` file only. No WAL/SHM add. Not coded yet. |
| 3 | Tailwind CDN stays as-is. |
| 4 | Do not block Save for `unknown` phase. Standby 1-liner + Settings warning still the remaining UX unless later changed. |

**Measurement prints shipped in clone:** always-on `-daily` step seconds; step 2 even when staging empty; timed `2b` Fluvius stitch; 3a–3d split; steps 7–8 elapsed; `idx_hist5m_ts` present/missing; `-daily total`.

### Timed `-daily` pastes (operator 2026-12-20)

Sofie:

> Wannes@Sofie:/volume1/web$ ./run_python.sh rollup.py -daily
> idx_hist5m_ts: present
> -> 1: history_5min: downsampling last 2 days; 576 rows (0.4s)
> -> 2: sunnyportal -> history_5min (2026-12-18..2026-12-20); staging empty (0.9s)
> -> 2b: fluvius electricity stitch 2026-12-18..2026-12-20; 0 quarter point(s) (24.5s)
>     3a: fluvius day overrides (24.9s)
>     3b: daily_history SQL upsert (0.1s)
>     3c: utility m3 (5.6s)
>     3d: battery day volumes (0.1s)
> -> 3: daily_history: upserted last 3 days; table total 1,450 days (30.8s)
> -> 4: monthly_history: full rebuild; table total 48 months (0.1s)
> -> 5: top_periods: 66 rows (0.0s)
> -> 6: top_records: beat check 2026-12-18..2026-12-20; replaced 0/13 (2.8s)
> [7] Standby nightly: upserted/refreshed 61 closed night(s). (1.1s)
> [8] Standby circuits: WanOS not configured; residual recomputed. (0.1s)
> -daily total: 60.7s

BE90:

> wannes@DS723:/volume1/web$ ./run_python.sh rollup.py -daily
> idx_hist5m_ts: present
> -> 1: history_5min: downsampling last 2 days; 576 rows (0.3s)
> -> 2: sunnyportal -> history_5min (2026-12-18..2026-12-20); staging empty (0.0s)
> -> 2b: fluvius electricity stitch 2026-12-18..2026-12-20; 0 quarter point(s) (3.1s)
>     3a: fluvius day overrides (3.2s)
>     3b: daily_history SQL upsert (0.1s)
>     3c: utility m3 (564.5s)
>     3d: battery day volumes (0.0s)
> -> 3: daily_history: upserted last 3 days; table total 6,304 days (567.8s)
> -> 4: monthly_history: full rebuild; table total 209 months (0.4s)
> -> 5: top_periods: 80 rows (0.0s)
> -> 6: top_records: beat check 2026-12-18..2026-12-20; replaced 0/13 (2.3s)
> [7] Standby nightly: upserted/refreshed 61 closed night(s). (0.1s)
> [8] Standby circuits: pulled; residual recomputed. (1.7s)
> -daily total: 575.7s

**Verified from those pastes:**

- BE90 `-daily` is **575.7s**. **564.5s** of that is **3c utility m3**. Step 3b SQL upsert is **0.1s**. Standby 7–8 together are **1.8s**. Monthly / top_periods are not the stall.
- Sofie `-daily` is **60.7s**. Largest pieces: Fluvius stitch **24.5s**, Fluvius day overrides **24.9s**, utility m3 **5.6s**.
- `idx_hist5m_ts` is present on both hosts. The earlier BE90 523.6s step-3 print was this same utility path, not the daily SQL.

**Verified in clone (`utility_volume.py`):**

- `-daily` calls `apply_utility_day_volumes(..., days_back=3)`.
- Date filters use `substr(timestamp, 1, 10) >= day_lo` (and `<= day_hi`) on `history_5min` and `readings`. That predicate cannot use `idx_hist5m_ts` or `idx_readings_timestamp`.
- 3c runs gas+water counter deltas on `history_5min`, then gas and water fall-out on `readings` (bracket query, LAG window, DISTINCT days). Same-math rewrite: keep `substr` in SELECT/GROUP BY; bound the span with `timestamp >= day_lo 00:00:00` and `timestamp < day_after_hi 00:00:00`.
- Fluvius daily helpers (`stitch` / `prepare_day_overrides` / `fallout_days`) use the same `substr(timestamp, 1, 10)` span filter. That matches Sofie’s 24s Fluvius steps. Live EXPLAIN on either NAS is **not** in this clone.

### Kickoff locks (operator 2026-12-20: lock & implement all)

| # | Lock |
|---|---|
| L1 | Q3b: 1-liner on every Standby number surface (house, L1/L2/L3 house, residual, L1/L2/L3 residual). Goal: the user knows what is going on. |
| L2 | Q4b: extra 1-liner on every incomplete/residual line (residual `R = …`, incomplete badge, focus-night sum, Circuit column, Technical). |
| L3 | Settings **Database backup** pane shows `meter_history.db` file size only. No WAL/SHM. No size cap. |
| L4 | `-daily` date filters on `readings` / `history_5min` use timestamp range bounds so timestamp indexes apply. Gas/water/grid math unchanged. |
| L5 | Index every unindexed `readings` existence probe. Page math and UI stay the same. Tailwind CDN stays. Lucide CDN stays. `busy_timeout` stays 10 s. |
| L6 | `unknown` meter phase is harder to miss: Standby 1-liner + Settings warning on those rows. Save is not blocked. Default stays `unknown`. |

Operator `implement` 2026-12-20. Clone code written the same day. Live pages and `-daily` change after operator sync. First index create on a large `readings` table can take a while and can wait on the logger lock.

### Live smoke (operator 2026-12-20)

- DS723 `-daily` **8.6s** (was **575.7s**). **3c** **0.0s**.
- Sofie `-daily` **51.9s** (was **60.7s**). **3c** **0.4s**. Fluvius **2b**/**3a** stayed ~23s / ~25s.
- Standby page load, Settings DB size, unknown-phase warning: **OK**.

### DoD

- [x] Clone code: L1–L6
- [x] Product docs (architecture, power-notes, README, roadmap, deploy)
- [x] Operator smoke 2026-12-20
- [x] Last DoD: product docs + this phase + pipeline — **2026-12-20**

### Out of scope (parked)

Fluvius `-daily` load speed is **not** W4c. Future roadmap, unlettered. Do only if later required. See [`pipeline.md`](pipeline.md).

---

**Do not offline-archive this file yet** — **W1** and **W3** still open.
