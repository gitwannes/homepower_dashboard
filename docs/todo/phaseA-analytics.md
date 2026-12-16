# --- file: docs/todo/phaseA-analytics.md ---
# Phase A (continued) â Analytics UI + plant config

**Status:** **A4**-**A33b** Done; **A34** Sequence open (#2 after **B2f**); **A35** Parallel open. (A0-A3 Done - [`_archive/phaseA-aggregation.md`](_archive/phaseA-aggregation.md))  
**Last updated:** 2026-12-16 (re-triage former Ops7 `notifier.py` → **A35**; not Ops / not WanOS Ops7)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) - `chart_yaxis.js` - `chart_phases_series.js` - `topn.php` - `rollup.py` - `settings.php` - `explorer_chart.php` - `balance_chart.php` - `logger.py` - `weather.php` - `analytics.php` - `index.php`

---

## Sequence (this file)

| Id | Status | What |
|---|---|---|
| **A35** | open (Parallel) | Notifications: `notifier.py` (roadmap Phase 3). See section A35. Not Ops; not WanOS Ops7 |
| **A34** | open (Sequence #2 after **B2f**) | Standby consumption page phase 1: total house standby \(S\) from warehouse only. See section A34. Phase 2 → **W4** |
| **A33b** | Done (2026-12-14) | bugfix: Phases SOC energy line — same-sign run totals + same polyline as chart (amends A33 L11). See section A33b |
| **A33** | Done (2026-12-14) | Phases viewframe energy lines + shared window snap (Today renamed to 1 day). See section A33 |
| **A32** | Done (2026-12-09; autumn DST test waived by operator) | Settings 1-min readings CSV: column 1 `Timestamp` as `YYYY-MM-DD HH:MM:SS` local; Plant ID in filename. Chart day CSV folded in (L8-L10). See section A32 |
| **A31** | Done | Phases series checkboxes + Grid total + keep drag-zoom + Reset view defaults. Product: [`docs/architecture.md`](../architecture.md) |
| **A30** | Done | Chart window pill + Y-axis snap and arrows. Product: [`docs/architecture.md`](../architecture.md) |
| **A29** | Done | bugfix: analytics.php graph load (P0/1/2/3/6). Product: [`docs/architecture.md`](../architecture.md) |
| **A28** | Done | Raw Meter Registers: header timestamp badge. Product: [`docs/architecture.md`](../architecture.md) |
| **A4** | Done | Top-N tables (days / months / years) + graphs |
| **A5** | Done | Balance/Classic multi-series power (both pages). Product: [`docs/architecture.md`](../architecture.md) |
| **A5b** | Done | Explorer + index pulse + Exchange default. Product: [`docs/architecture.md`](../architecture.md) |
| **A6** | Done | Settings page (`settings.php`). Product: [`docs/architecture.md`](../architecture.md) |
| **A7** | Done | `top_records` on `topn.php`. Product: [`docs/architecture.md`](../architecture.md) |
| **A8** | Done | Live chart clock window. Product: [`docs/architecture.md`](../architecture.md) |
| **A9** | Done | Settings encrypted backup download + restore. Product: [`docs/architecture.md`](../architecture.md) |
| **A10** | Done | Warehouse rebuild. Product: [`docs/architecture.md`](../architecture.md) (Rollup CLI) |
| **A11** | Done | Historical gas, water, weather page. Product: [`docs/architecture.md`](../architecture.md) |
| **A12** | Done | Capacity peak on summary + top-n. Product: [`docs/architecture.md`](../architecture.md) |
| **A13** | Done | Grid import/export on summary and top-n. Product: [`docs/architecture.md`](../architecture.md) |
| **A14** | Done | Virtual kWh meters: Settings + calc + debug. Product: [`docs/architecture.md`](../architecture.md) |
| **A15** | Done | Settings save: probe + `*_active`; homepage errors; unlock stay on fail. Product: [`docs/architecture.md`](../architecture.md) |
| **A16** | Done | Per-phase W on `readings` + logger. Product: [`docs/architecture.md`](../architecture.md) |
| **A17** | Done | Rollup: per-phase W into `history_5min`. Product: [`docs/architecture.md`](../architecture.md) |
| **A18** | Done | UI: Phases view + Sum mountain; CSV phase cols. Product: [`docs/architecture.md`](../architecture.md) |
| **A19** | Done | Analytics explorer: calendar-day preset (default). Visible chip is **1 day** since A33 (id stays `today`). Product: [`docs/architecture.md`](../architecture.md) |
| **A20** | Done | Settings locked-by-default / Unlock timed window. Product: [`docs/architecture.md`](../architecture.md) |
| **A21** | Done | Raw Meter Registers: virtual meters + optional rows. Product: [`docs/architecture.md`](../architecture.md) |
| **A22** | Done | bugfix: analytics load; Virtual 'best-day' -> Top-N; PVGIS week/month |
| **A23** | Done | Weather extremes on daily/monthly; weather.php periods read rollups |
| **A24** | Done | bugfix: clear_sky envelopes rad>floor (WebBox kept) |
| **A25** | Done | weather.php All years card (period cards now avgs via A27) |
| **A26** | Done | bugfix: purge WebBox +4h :00 clones; Virtual best-day yield + integer Y |
| **A27** | Done | weather period avgs + Records (wind/module/rad) |

**Parallel:** **A35** open. **A14**-**A33b** + **A11** + **A23** + **A32** Done. **A34** is Sequence (global #2).

**Related:** A3 removed Hall of Fame UI. A4 is yield Top-N. A7 shipped all-time `top_records` on `topn.php`. **A22** hardened blank charts; **A29** residual load-time performance; **A30** unit-snap Y + arrows (Done 2026-12-07). **A31** Done: Phases series checkboxes + keep-zoom + Reset view defaults.

---

## Verbatim inbox

### 2026-12-14 - triage/kickoff A33b (SOC run totals align with chart)

Operator (screenshots of Phases 7 d Battery+SOC; start SOC 12%, end 9,9%):

> 7day graph - 2 screenshots: 1 SOC in the beginning (12%), 1 at the end (9,9%) - so the "charged 105,9% - discharged 38,9% = charged 67%" is not correct - should be 2,1% - also charged seems not correct: seems te be more & fore sure discharge is not correct
> check

Follow-up (day-3 peak ~80% -> ~10% vs discharged 38,9% for the whole week):

> I think only the SOC is the issue - but even woth the 1% rule, you clearly see that the discharge is a lot more than 38,9% - the 2nd peak (3rd day in the graph) shows a decline from around 80% to around 10M, this is a lot more than 1%

Agreed direction (operator):

> "accumulate same-sign runs" must be the rule - will that fix the numbers and align it with visual? if not or not completely: give proposal which does

> ok, kickoff this solution (fold into A33b)

Placed **A33b** (letter A, analytics track, Parallel bugfix under A33). Amends A33 L11 only. Watt kWh lines out of scope.

### 2026-12-14 - triage A33 (phases viewframe totals + window snap)

> in the analytics page, top graph, "phases" selection - for every checkbox/line that is active, can you add the total kWh in that viewframe - if both positive & negative, add both + the total - also add graph & view - so eg "Solar - 14/12/2026 - 1 day - Total 2,5kWh generated" - the "1 day" is the selection at top: 15 min, 1 h, 2 h, 6 h, 24 h, Today, 7 d
> (rename "Today" to "1 day")
> (and if "1 day" is selected: change "14/12/2026 00:00 -> 14/12/2026 23:59" to "14/12/2026")
> (if 7d: start at 00:00 and end at 00:00 - so change "07/12/2026 07:54 -> 14/12/2026 07:54" to "07/12/2026 -> 14/12/2026")
> (for 1h, 2h and 6h: only inter-day and only full hours: so not "14/12/2026 06:56 -> 14/12/2026 07:56" but "14/12/2026 06:00 -> 07:00"
> (for 15min: same but only full quarters)
>
> For Grid Total, L1, L2 and L3: both injection and withdrawal are possible
> For Battery: "charge and discharge"
> For SOC: state total charge and discharge%
> For Home: only total "usage"
> For Solar: only total "Generation"
> gor Surplus: "only total "Injection"
>
> so eg
> "Grid Total, 14/12/2026 01:51 -> 14/12/2026 07:51, 6h, withdrawn 5kWh - injected 2,5 kWh = withdrawn 2,5kWh"
> "Battery, 07/12/2026 -> 14/12/2026, 7d, charged 4kWh - discharged 5kWh = discharged 1kWh"
> "Surplus, 14/12/2026 06:00 -> 07:00, 1h, injected 1kWh"

Operator answers the same day (form selections, not a kickoff):

> snap: Snap the chart window too. Data, label, and kWh all use 06:00-07:00. Minutes after the last full boundary are left out.
> 7d: 07/12 00:00 through 14/12 00:00. Today after midnight is not in the chart.
> SOC: charged 20% - discharged 50% = discharged 30% (count every charge and every discharge run - not counting the initial %)
> zoom: The visible zoomed range. If the preset pill is off, omit the preset word (1 h, 6 h, 1 day, ...).
> scope: Rename Today to 1 day and apply the range rules on the shared toolbar (all four views). Energy lines only on Phases. Gas/water card and the index chart stay as they are.
> band: Parallel, beside the current sequence (same pattern as A32)

Placed **A33** (letter A, analytics track, Parallel). Next free A id. The `A33` comments in `analytics.php` are the gas/water card, which shipped inside Done **A32**; this id is the new item. Not a reopen of **A19** / **A30** / **A31**.

### 2026-12-14 - kickoff A33 answers

> 24 h: Floor both ends to the hour: 13/12 07:00 through 14/12 07:00. Label 13/12/2026 07:00 -> 14/12/2026 07:00
> kWh: Time-weighted integral between consecutive real samples (trapezoid). A gap adds nothing. Split by sign. One decimal, comma, space: 2,5 kWh
> zoom and forward pan: The real minutes. Same day: 14/12/2026 06:17 -> 06:49. kWh uses that exact span. A forward pan may end at now
> SOC: Ignore a step smaller than 1 percentage point
> Home and Solar negatives: Adds nothing. Only positive watts count as usage or generation
> lines: Use that pattern and that placement

Locks L1-L13 written in section A33. Waiting `implement`.

### 2026-12-09 - A32 chart CSV export

> ok, there is also an export csv in the charts: check that format as well - have the same timestamp, the fields with the graphs which are currently visible, for a complete day 00:00-23:59 for the day that is in the current view window

Answer: chart CSV = ApexCharts built-in toolbar download (`analytics.php`). Operator: fold into A32; resolution mixed 1/5-min. L8-L10 added. Waiting for a sample file and `implement`.

### 2026-12-09 - A32 Excel timestamp

> if this csv is imported into xls: that timestamp must be read by excel as valid - which is the best format? keep only 1 timestamp field

Answer: `YYYY-MM-DD HH:MM:SS`, local time (operator choice). L2/L3/L6 amended in section A32. Waiting `implement`.

### 2026-12-09 - A32 Plant ID placement

> fields 1 and 20 are the same?
> plant ID: can you add it to the top or something, no need to repeat this on every row

Answer: fields 1 and 20 are the same instant; field 20 adds the offset. Top = metadata line (breaks parsers). Choice: filename prefix, no column. L3 amended in section A32. Waiting `implement`.

### 2026-12-09 - kickoff A32 answers

> pack: new plant ID: add in settings (will be BE90, Sofie)
> ts: iso_offset
> placement: parallel
> columns: both_append
> dst: order
> plant ID empty: fallback to "Site title"
> plant ID format: strict

Locks L1-L7 written in section A32. Waiting `implement`.

### 2026-12-09 - triage A32 (CSV timestamps + pack identifier)

> add to triage: add timestamps & pack-unit to CSV export

Placed **A32** (letter A, analytics track; the CSV is the Phases chart export). Operator answers: placement = new A-track item; "pack-unit" = pack identifier (site / pack name, e.g. be90). Sequence vs Parallel not confirmed. Open for kickoff: exact column names and whether unit labels are also wanted. No product code until kickoff + `implement`.

### 2026-12-09 - close A31

> close phase

A31 closed. Last DoD docs audit: `architecture.md`, `README.md`, `roadmap.md`, `pipeline.md`, this file. Track A (A4–A31) fully Done — **manually move** `phaseA-analytics.md` to offline archive when ready (agent will not move it).

### 2026-12-09 - A31 keep-zoom kickoff answers

> 1: all apex graphs
> 2: confirm

Locks 9–10 written. Waiting `implement`.

### 2026-12-09 - fold + kickoff A31 (keep drag-zoom)

> when I drag my mouse over a graph to zoom-in and I adjust either the checkboxes (in "phases") or adjust the Y-axis (up/down arrows), the graph jumps back to the original zoom - can we keep that zoom?
> fold into this phase, kickoff this

Folded into **A31** (no new id). Kickoff open Qs below in A31 section. No product code until locks + `implement`.

### 2026-12-09 - implement A31

> Implement the plan as specified...

Kickoff locks written into A31 section; product code follows. Note: plan-card chrome alone is not `implement` per Collaboration veto — operator later clarified; code was kept (no revert).

### 2026-12-09 - kickoff A31 answers

> 1: correct
> 2: home & solar: same graphs as in the classic graph
> Production / Consumption / Surplus: take only surplus (injected in net) for now
> 3: 2B
> 4: remember localstorage
> 5 refit

Locks: surfaces index+analytics Phases; Home/Solar = Classic; Surplus = max(0,-grid_net); localStorage; Y refit on toggle; Consumption/Production out.

### 2026-12-08 - triage A31 (Phases series checkboxes)

> triage:
> checkboxes for all lines in phases (Sum/L1/L2/L3/Battery/SOC): turn the lines on/off (default: all on)
> add these lines (checkboxes default off):
> 	Home/Solar
> 	Surplus/Consumption/Production

Placed **A31** Parallel (letter A, after A30). Not a `bugfix`. No duplicate open item. Kickoff before code.

### 2026-12-07 - close A30

> close

A30 closed. Last DoD docs audit: `architecture.md`, `README.md`, `roadmap.md`, `pipeline.md`, this file, `phaseB-battery.md` pointer. Track A (A4–A30) fully Done — **manually move** `phaseA-analytics.md` to offline archive when ready (agent will not move it).

### 2026-12-07 - A30 smoke fixes (labels + arrows)

> right Y-axis: in this case I want per-percent labels: two is too less
> left Y-axis: only 1 label: -2300
> gas rate: only 2 labels
> when I select part of a graph, the up/down arrows disappear
> check

Root cause: formatter blanked Apex ticks that missed the snap grid; buttons lived inside the Apex host (wiped on zoom). Fix: `tickAmount` on the label grid + always-print formatter; SOC label base 1% (coarsen ≤10); buttons on outer wrap (`?v=a30l`).

### 2026-12-07 - implement A30

> implement

Shipped L1–L8: unit-snap Y domains + up/down arrows across locked surfaces; mode-switch freeze; window-pill keep; SOC % snap; peak 0.1 kW; weather radiation left autoscaled. Cache-bust `chart_yaxis.js?v=a30k` (then `a30l` after smoke fixes). Awaiting operator smoke / `close phase`.

### 2026-12-03 - kickoff A30 answers

Selections: all listed chart surfaces (weather radiation stays autoscaled). Refit on first load and on a user window change; not on Exchange/Balance/Classic/Phases; not on a live refresh. Down arrow may clip. One arrow pair steps every axis on the chart. W fit always includes 0, then snaps, no extra pad. Percent: floor min, ceil max (15%..48% → 10%..50%). Peak: 0.1 kW. kWh at exactly 1000 uses step 1000. Horizontal zoom left as-is. Label step coarsens so each axis has at most 10 labels. Implement may run in parallel with B1d. Locks in the A30 section.

### 2026-12-03 - triage reopen A30 (window pill + Y-axis snap)

Reopen **A30** (no new id). Sequence #1, ahead of H2. No `bugfix:` prefix. The 2026-12-01 Y-axis lock is superseded. Product code is unchanged until kickoff + `implement`. Held on 2026-12-02 in be90webserver `docs/power-triage.md` because this repo was not checked out on that Pi; nothing was written into the WanOS or WLW pipelines.

> when switching the window in graphs, eg the "15 min     1 h     2 h     6 h     24 h     Today" in the Grid exchange in analytics, the chosen window is not indicated (becomes black) - sometimes it is, so strange
> check the max & min Y-axis: when initializing the graph, check the max & min values, for W, take the next 100 and format the Y-axis that way. If the max power is 474 and the min is -160, the Y-axis should be from -200 to +500.
> don't re-size the Y-graph when switching modes (eg Exchange Balance Classic Phases) (this is different from what I stated before) - the scale should stay the same. DO add up/down vertical arrows to scale the Y-axis per 100W. pressing the up arrow once should scale the Y-axis to -300/+600.
> %: same, between the nearest 10% - so if I see a line (SOC for example) between 15% and 48%, The (right) Y-axis should be from 10% to 50%
> for gas: per 1m3/h and per 0.05 m3
> for kWh: per 10kWh if max < 100kWh, per 100 if max < 1000 and per 1000 if max > 1000
> for wind: per m/s
> for temp: per °C
> never more than 10 ticks/text per vertical axis (to avoid overcrowding/overlapping text)
> The + and - scale horizontally, but don't allow scaling out more than the original window: here is no data there to show, confirm

### 2026-12-01 - close A30

> close phase

A30 closed. Last DoD docs audit: `architecture.md`, `README.md`, `roadmap.md`, `pipeline.md`, this file. Track A (A4–A30) fully Done — **manually move** `phaseA-analytics.md` to offline archive when ready (agent will not move it).

**Note:** A30 reopened 2026-12-03 and closed again 2026-12-07 — archive is OK now (track A fully Done).

### 2026-12-01 - A30 revised implement

> implement

Shipped `chart_yaxis.js`: nice min/max only (no tickAmount). Dual-axis = `yaxisIndex` 0=W / 1=SOC (per-power `seriesName` clones blank Battery/SOC lines — do not use). Battery/SOC overlays require mixed `chart.type` **line** + `plotOptions.area.fillTo: origin`. Smoke Exchange 15m with Battery+SOC **lines**.

### 2026-12-01 - A30 revert + revisit

> same: revert to before this graph change and re-visit the axis isssue!

Product graph changes reverted (`chart_yaxis.js` deleted; `analytics.php` / `index.php` / `architecture.md` back). A30 stays open. Revisit notes in A30 section.

### 2026-12-01 - A30 patch (shift + clip still broken)

> wrong: graphs are shifted now + axis bug is not fixed

Failed approach (shared `chart_yaxis.js` + tickAmount / forced domain). Superseded by revert.

### 2026-12-01 - A30 implement (L7=B)

> B is ok
> implement

First ship of `chart_yaxis.js` — **reverted** same day (shift + clip not fixed).

### 2026-12-01 - A30 kickoff answers (Q1/Q2; Q3 proposal)

> 1: all where these kind of picks can be made
> 2: yes
> 3: give proposal

L1 locked: every Exchange/Balance/Classic/Phases picker (`analytics.php` + `index.php` — only those two). L3 locked: include **Sum** in Phases domain. Q3 proposal in A30 section (nice 1-2-5 domain); waiting confirm → then `implement`.

### 2026-12-01 - triage + kickoff A30 (Y-axis on view switch)

> when I select exchange, the move to phases, I see this
> when moving between the views: re-calculate the Y-axis so the graphs fit
> triage & kickoff, be ready to implement as bugfix before anything else

Screenshot: analytics explorer, Phases selected after Exchange; left W axis stuck ~-1000..2000 W; L1/L3 clipped at top. Placed **A30** Sequence #1 (ahead of W1 / B1c). Kickoff section below.

### 2026-11-24 - close A29

> close A29

A29 closed. Last DoD docs audit: `architecture.md`, `README.md`, `roadmap.md`, `pipeline.md`, this file. Track A (A4–A29) fully Done — **manually move** `phaseA-analytics.md` to offline archive when ready (agent will not move it).

### 2026-11-24 - A29 ship P0/1/2/3/6

> ship P0/1/2/3/6

Locks L7–L9. Implemented: cheap `ajax=range` (LIMIT 1 + `explorer_day_min` cache); explorer not blocked on range; compare deferred via idle/timeout; view-slimmed explorer JSON; >24 h / 7d = 5-min spine (+ utility skips 1-min). Skip P4/P5. Operator: sync → smoke Sofie → `close A29`.

### 2026-11-24 - A29 HAR re-assess (Sofie)

> C:\data\downloads\192.168.0.250.har check this -then re-assess
> C:\data\downloads\192.168.0.250.har

Sofie HTTPS HAR: `ajax=range` wait **3893 ms** blocks explorer; CDNs fine (~330 ms). Assess results Pass 2 + P0 added. Temp analyzer `helpers/_har_a29_assess.py` removed after use.

### 2026-11-24 - A29 kickoff answers (locks)

> 1 DS723
> 2 way better
> 3 page loads instantly, graphs do not - after a few seconds up to a minute: the grid exchange graph loads, immediately after that: the gas/water graph and then later the 2-day comparison
> 4 yes
> 5 assess, then implemnt (but wait for my command)
> 6 yes

Locks L1–L6 written into **A29**. Symptom timeline matches serial waterfall (explorer paint → utility from same payload → compare last).

### 2026-11-24 - triage + kickoff A29 (analytics perf)

> graphs on analytics.php load very slow - why?
> yes, triage as performance bugfix - kickoff with troubleshooting/assess/analysis

Placed: **A29** (affinity **A**, Sequence #1 ahead of W1). Kickoff = assess/measure only; no product code until locks + `implement`. Related to Done **A22** (blank-chart / serial load) — not a reopen; residual slowness.

### 2026-11-19 - close A28

> close A28

A28 closed. Last DoD docs audit complete across `docs/architecture.md`, `docs/todo/pipeline.md`, and `docs/todo/phaseA-analytics.md`. Track A (A4–A28) is fully completed and ready for manual offline archive.

### 2026-11-19 - implement A28

> implement

Shipped Raw Meter Registers header timestamp badge (`Last poll: d/m/Y H:i:s`). Product docs and Last DoD updated.

### 2026-11-18 - triage + kickoff A28 (Raw Meter Registers timestamp)

> Raw Meter Registers: add timestamp on top of page
> triage & kickoff

### 2026-11-03 - close A27

> close A27

Last DoD: product docs + pipeline; A27 Done. Phase A (A4-A27) file ready for offline archive.

### 2026-11-03 - implement A27

> implement

Shipped period avgs + Records expand. Operator: sync, `/volume1/web/run_python.sh rollup.py -buildall`, smoke, `close A27`.

### 2026-11-03 - A27 Records locks (screenshot channels)

> Maximum wind gust: remove -- add only extremes for these (screenshot) values
> low rad: don't include, only max (same for wind): min is 0 (keep low module temp)

Q8/Q9 closed. Records = wind speed max, module hi/lo, radiation max only. No gust, no rad/wind min, no ambient on Records card.

### 2026-11-03 - A27 amend Records card

> panel = module
> amend A27, any open Qs left ?

L6 amended: Records card expands (module low, radiation hi/lo, wind speed hi). Panel = module. Two open Qs remain (gust keep; radiation min filter).

### 2026-11-03 - A27 kickoff answers

> 1: A
> 2: there are no max/min - only week/month/... graphs, so no avg or mins or whatever
> 3: all - but only in week/month/year/all year graphs
> 4: open day: there are real readings, there is no avraging, or minimum, correct?
> 5: yes
> 6: what does this mean - where are the extremes used today?
> 7: ok

Locked into **A27** (see section). Q4/Q6 clarified in locks + agent reply. No code this turn.

### 2026-11-03 - triage + kickoff A27 (weather averages)

> weather page: week, month, year, all years: don't graph MAX but average - triage & kickoff

Placed: **A27**. Kickoff open Qs in section (warehouse avg vs AVG-of-extremes; ambient min; records/explorer).

### 2026-11-03 - close A26 (UI + Last DoD)

> implement now, same phase, then close phase
> fixed (evening mountains after purge)

Virtual best-day: integer PAC Y-axis; Virtual day yield kWh. A26 Last DoD closed.

### 2026-11-03 - A26 implement (re-scope to +4h purge)

> triage and proceed
> A26 - implement

Merge into **A26** (not A27): root cause is staging +4h `:00` clones, not envelope harden. Shipped `rollup.py -purge_webbox_plus4h`. Operator runs purge then `-buildall` on NAS, then `close A26`.

### 2026-11-03 - close A25

> close A25

Last DoD. Product docs match shipped All years card. Phase file stays in-repo (**A26** open).

### 2026-11-03 - implement A25

> implement A25

`weather.php` All years card + `weather_all_years_rows` + `ajax=period&mode=allyears`. Architecture updated. Operator smoke then `close A25`.

### 2026-11-03 - close A24

> close A24

Last DoD. Operator smoke accepted. A25 implement unblocked. Phase file stays in-repo (**A25**/**A26** open).

### 2026-11-03 - A25 kickoff answers

> 1: ok
> 2: confirmed
> 3: rollup only
> 4: yes
> 5: keep consistency
> 6: keep null for empty years
> 7: after A24

Locked into **A25** section. No code this turn.

### 2026-11-03 - triage A26 (envelope harden)

> give options for envelope harden
> triage into new phase

Placed: **A26** (affinity **A**). Follow-on to A24; June spike = `2016-06-24` webbox discontinuity. Option choice at kickoff.

### 2026-11-03 - implement A24 (rad gate amend)

> ok, implement

Blanket webbox exclude emptied Jan-Sep. Amended: keep WebBox; envelope-only require rad > PAC_RAD_FLOOR. Operator `-buildall` + smoke again before `close A24`.

### 2026-11-03 - implement A24

> implement A24

First ship excluded `webbox_archive` (insufficient live history). Superseded by rad-gate amend same day.

### 2026-11-03 - triage A25; close A22/A24 request

> triage in A25, then close A22 (if needed) & A24

Placed: **A25**. **A22** already Done. **A24** left open then implemented same day.

### 2026-11-03 - close A22 + A24 locks

> close A22
> 1: yes
> 2: buildall , no need to create seperate buildallenvelopes
> no code yet

A22 closed (Last DoD). A24 Q1/Q2 locked; still awaiting `implement` (no code this turn).

### 2026-11-03 - A24 triage + kickoff (envelope webbox filter)

> 1: give stataments to check
> 2: A
> triage into A23 & kickoff

A23 already taken (weather). Placed as **A24**. Operator ran diagnostic SQL on NAS (2026-11-03); results confirm option A. See A24 section.

### 2026-11-03 - close A23

> close A23

### 2026-11-03 - A23 kickoff answers + A11 close

> 1: one ship
> 2: both daily & buildall code should be changed - -buildall is needed for db change after file sync
> 3: align
> 4: close A11 now
> 5: W2 is out

### 2026-11-03 - A23 triage + kickoff

> triage this into new then kickoff

Prior ask (verbatim body of the work):

> put that table in architecture MD:
> SoT (keep forever) ... virtual_kwh_meters (config) ... top_records / top_periods
> what is to do for db / ui changes?

(Architecture warehouse map already updated 2026-11-03. Remaining work placed as **A23**.)

### 2026-11-03 - A22 implement (Q2 locked)

> fix in this scope

Q2 load/blank-chart scope accepted. Coding authorized.

### 2026-11-03 - A22 kickoff answers (partial; Q2 advice)

> 1: blank charts
> 2: ??
> 3: ok
> 4: ok

Q1/Q3/Q4 locked. Q2 advice accepted on implement command.

### 2026-11-03 - A22 kickoff (rename lock + drop powertests)

> not "Best-day envelope" but "Virtual 'best-day'"
> drop move powertests
> kickoff

Powertests item dropped from **A22**. UI rename locked: **Virtual 'best-day'**. Open Qs in A22 section.

### 2026-11-03 - triage A22 (UI bugfix bundle)

> triage into 1 bugix phase:
> move powertests icon to settings page
> analytics page: often doenst load or loads slow
> clear-sky envelopes: rename (give proposal) & move to top-n: give advice
> PVGIS shows on all years & year but not week & month

Placed: **A22** (affinity **A**). Powertests later dropped at kickoff. No code until kickoff locks + `implement`.

### 2026-11-03 - close A14 + A21

> close A14
> and Q21
> A21

A14-A26 + A11/A23 closed (Last DoD). Product: [`docs/architecture.md`](../architecture.md). `phaseA-analytics.md` has no open A rows - you may **manually move** it to offline archive when ready (agent will not move it).

### 2026-11-03 - A21 ship (raw registers virtual + optional)

> text "Show in Raw Meter Registers (flag; UI in A21)" rename to "Show in Raw Meter Registers"
> enabling this checkbox doens't show meter in "raw readings": fix
> additionally, add section: "show optional meters in raw readings", where these 5 are shown, each with a checkbox, default on - if disabled: don't show in raw readings:
> Peak Import T1 (1.8.1)
> Off-peak Import T2 (1.8.2)
> Peak Export T1 (2.8.1)
> Off-peak Export T2 (2.8.2)
> Solar Generated Today
> Solar Lifetime Yield

Shipped as **A21** (6 optional rows listed; operator wrote "5").

### 2026-10-29 - A14 kickoff locked (round 3)

> 1: yes
> 2: first save only - add button to re-bias on current reading (+ confirmation modal)
> 3: UI in Q21
> 4: all what you think is usefull to troubleshoot these virtual meters - no config, that is on the config page
> 5: yes
> 6: last readings

A14 kickoff locked. Waiting `implement`. Raw Meter Registers display = **A21**.

### 2026-10-29 - A14 kickoff round 2

> 1: correct
> 2: factor in % in settings, so 99.9996
> 3: possible S0 = P1 lifetime import/export/net (3) + SMA total + webbox total = 5 possible sources (if available)
> 4: add to settings: button "add virtual kWh meter" - then some field appear: name, source, bias, factor + info on source & virtual reading (to check if correct) + checkbox if this virtual reading should appear in "Raw Meter Registers"
> 5: add PHP debug page

Round 2 answers folded into A14 locks.

### 2026-10-29 - A14 kickoff answers + triage virtual-meter UI (A21)

> 1: it will track the same kWh reading from the source - meter but with a bias - I have several kWh meters which track yield - so it is just source + bias = reading for that virtual meter
> 2: selectable in settings: all kWh meters (so those 3) ("add one" button)
> 3: a constant offset + a percentage (with up to 4 decimems) of the new readings eg virtual meter 1 = yield minus 25000 kWh + 99,9996% of the additional yield kWh from now on
> 4: for now: only in code, we will worry about UI later (triage this) - give code lines to display these readings and calculation (for troubleshooting)
> 5: no need for rollup / history_5min / daily totals I think - confirm
> 6: leave asis

Placed UI follow-on: **A21**. See A14 / A21 sections.

### 2026-10-29 - close A17 + kickoff A18

> clode A17 & kickoff A18

A17 closed. A18 kickoff locked 2026-10-29 (operator: all ok). Waiting `implement`.

### 2026-10-29 - triage A20 (Settings unlock UX, assess)

> settings page: all fields are disabled (including DB backup but NOT CSV download)- button "save settings" is not there, it reads "unlock settings" - which will ask for pw in modal - if correct: all fields ware enabled, then the button becomes save IF something is changed
> assess

Placed: **A20** (new; not reopen **A6**). Affinity **A**. Kicked off 2026-10-29; open Qs in the A20 section.

### 2026-10-29 - triage + kickoff A19 (Today explorer preset)

> analytics page: grid exchange: add view: "today" which is default, which will show 00:00-23:59 today - assess

> 1: fixed midnight, so "today" always shows 24hrs - arrows left-right then move day forward/back (if possible)
> 2: all 3
> 3: yes
> 4: yes, cfr 1

> 1: if today: then right-arrow will be disabled (same for very first day in DB for left arrow)
> 2: DST days: spring ~23 h / autumn ~25 h

> triage (give it a phase) & kickoff (check for open items)

> 1: also readins, whatever is first in dB
> 2: next to 24h but default
> 3: ok
> 4: yes, same

Placed: **A19**. Locks complete in the A19 section. No open Qs.

### 2026-10-29 - A16 kickoff answers + triage A17/A18

> Q1: why not split them between the 3? give advice
> Q2: could happen: if eg net im/export = 0 and P1 = 100W and P2 = -100W --- is this the edge case? give advice
> Q3: make sure you only do this is effectively there ARE 3 phases (not all P1 meters have that) - if not: just skip this for that plant
> Q4: #1
> & triage the rollup and UI changes

Placed follow-ons: **A17** rollup, **A18** UI. Operator confirmed Q1/Q2 2026-10-29 - A16 kickoff locked.

### 2026-10-29 - triage + kickoff (A16 per-phase W)

> change database to, from now on, calculate power per phase, keep per minute, make sure the sum of the 3 phases matches the readout from im/export - don't change the UI yet, first i want to get some readings

> 1 triage into new phase and kickoff
> 2A
> 3 yes: add columns and change poller to calculate these and store them - nothing rollup or UI for now

Placed: **A16**. Kickoff locks below. Open Qs in the A16 section.

### 2026-10-28 - triage (A14 / A15 + Ops / pending letters)

> triage:
> [open]  WanOS: sensors + MQTT listener; this app pushes on
>           rollup.py -daily
>           and when raw readings are opened
>           (Generate today removed - nightly -daily owns downsample)
>
> [open]  notifier.py (roadmap Phase 3)
>
> [open]  virtual kWh meters from Settings (bias to import / export / PV)
>
> [open]  meter_history.db -> Synology Hyper Backup (roadmap Phase 4)
>
> [open]  Settings save: probe every filled integration; fail -> modal, stay on page
>
> Task Scheduler: daily 00:05 rollup.py -daily = done: update docs

Placed: **A14** virtual kWh meters; **A15** Settings save probe. **Ops5** Hyper Backup; **Ops6** Done; **Ops7** `notifier.py`. **W1** WanOS push ? [`phaseW-wanos.md`](phaseW-wanos.md). Operator confirmed 2026-10-28 (W1 / Ops / rest ok).

### 2026-10-29 ? triage (Ops5 daily backup; fold)

> triage: daily backup, keep only last 14: rotate - in settings: (synology) path for backup save - filename: powerbackup-timestamp.sql.zip timestamp = YYMMDD-HHMMSS

Operator: fold into **Ops5** (replaces Hyper Backup scope). Detail: [`roadmap.md`](../roadmap.md) Phase 4. Encryption vs plain zip left for kickoff.

**Revised 2026-11-10:** Settings path + `powerbackup-…` + keep-14 superseded. Ops5 now = fixed `/volume1/data/wlw_db_backup`, `power-db-D|W|M-…`, D14/W90/M365 (be90 Ops8 shape). Canonical: [`roadmap.md`](../roadmap.md) Phase 4 · [`pipeline.md`](pipeline.md).

**Kickoff 2026-11-12 / shipped:** plain zip of `meter_history.db` only; separate 04:00 DSM task + [`backup/power_db_backup.sh`](../../backup/power_db_backup.sh); in-script prune `power-db-*`; stage on volume (not `/tmp`); C2 already covers drop folder; manual restore. **Ops5 Done** (DS723 smoke + human size / zip % logs 2026-11-12). Sofie → **Ops9 Done** (same job; offsite to S2). `helpers/` not gitignored (only `p1-sync.config.json`). See [`roadmap.md`](../roadmap.md) · [`deploy.md`](../deploy.md).

### 2026-10-23 - triage (three items)

> also triage:
> - create table for top n days, months years & create graphs for it
> - add , next to PV power generation, power pull from net and net power usage (more or less the graph like HomeWizard-graph.jpg - image is saved in \docs\todo in repo)
> - add to .env (or maybe split env and config, to assess at kickoff): max converter power (and remove spikes based on this), expected power generation for the plant (now hardcoded)

### 2026-10-23 â A4 kickoff answers + top_records triage

> 1: top 20 day, top 10 mointh & year
> 2: ??
> 3: also worst days/months/years - that what you mean?
> 4: new page
> 5: generated now with -buildall, and also with -daily
> 6: good idea: clicking on a bar will show that day/month/year in the other page
> 7: what does top_records do?

> 2A
> 7B + add to triage to either drop or change

### 2026-10-25 â fold into A6

> A6: fold into this: configuration page to configure all this, including everything that is in .env / give options, suggestions, base on industry standard

### 2026-10-25 â A6 answers (configure all)

> when this is deplyed on a new machine, the user does not have access to .env - how does a new user configure passwords?
> I want the user to be able to confug ALL
> 3: for now, store per month expected generation
> 4: spike = max inverter AC 105M
> 5 also on the pase

### 2026-10-25 â A6 admin password

> 1: admin password - if no admin yet (current .env): ask at first page open
> 2: don't show passwords, show * (stars), but allow the pws to be changed, then entering the admin pw is needed

### 2026-10-25 â A6 password edit + save gate

> password fields: are NOT editable unless right-click on them and choose "edit", then a modal appears where the admin pw is asked - then the field becomes editable and can be saved
> 1: Admin password on every settings save: yes
> 2: admin pw first, then config page

### 2026-10-25 â A6 password fields (unset + Edit control)

> 1: if unset: direct edit will be possible (save still requires admin pw)
> 2: yes, no right-click

### 2026-10-25 â A6 empty password + change admin password

> 1: if left empty: do not change pw
> 2: yes: change admin pw opens a modal: current pw, enter new pw twice, then enter

### 2026-10-25 â triage (live chart axis)

> triage: live dashboard: Solar & Consumption Profile (Last 2 Hours)
> 	make sure the X-asis is to scale: display only last 2 hours and if there is no reading, don't display a line there
> 	change the viewport: not just 2 hours, but allow to zoom in/out to max 1 week of 1-minute data
> 	so remove the " (Last 2 Hours)" from the title

### 2026-10-25 â triage (DB backup)

> also triage: download backup of entire DB, same functionality/way of working as the budget download
> ask questions

### 2026-10-25 â A9 answers

> DB_BACKUP_ENCRYPTION_KEY will stay in .env - after A6 this is the only variable that stays in .env (it is not user configurable)
> 1: new letter: A9
> 2: download & restore, no wipe
> 3: everyone?
> 4: yes
> 5: option sits in the admin page: A6 is prerequisite
> 6: in .env, not comitted to GIT
> 7: plain sql in the DB only - synctool already copies fo local PC: confirm

### 2026-10-25 â A9 gate + sync pull

> 1: when download and restore: ask for admin pw
> 2: yes, p1-sync should also pull the db

### 2026-10-27 â A8 / A9 kickoff answers

Questions were: (1) zoom (2) X-axis when the window is not full (3) gap rule (4) titles (5) browser file (6) restore swap (7) when the synctool pulls.

> use sqlite backup, which will have a timestamp in the name, sync that to the PC with the synctool, delete the bak from synology

> 1B
> 2A
> 3B
> 4A
> 5A
> 6A + ask very specifically whether the user is sure to restore and that eveyrthing currently iin the DB will be destroyed
> 7A

### 2026-10-27 â A9 filename + who creates it

> 1: timestamped copy - all copies remain (pull only)
> 2: backup is created by PHP, then sync copies all .bak (filename meter_history.db.<timestamp>.bak eg meter_history.db.261027-083600.bak

### 2026-10-27 â A9 download is the encrypted zip

> well, as with budget, that bak must be zipped and encrypted with the DB_BACKUP_ENCRYPTION_KEY in .env - that zipped and encrypted file must be downloaded, not the actual backup - the bacup is deleted, ony the zipped/encrypted file is downloaded

### 2026-10-27 â A9 no synctool pull

> well, actually, the synctool will never pull that backup
> since: button click -> sql backup -> zip -> encrypt -> download -> bak & encrypted files on source are deleted -> nothing to sync by tool
> confirm

---

## A4 â Top-N days / months / years + graphs

**Status:** **Done** 2026-10-25  
**Product:** [`docs/architecture.md`](../architecture.md) (`topn.php`, `top_periods`).

### Done summary

Best/worst yield rankings (20 days, 10 months, 10 years) in `top_periods` via `-buildall` and `-daily`; UI `topn.php` with click-through. Worst days exclude yield â¤ 0 and today. `top_records` unchanged â **A7**. `rollup.py -today` was removed in **A10**.

### DoD

- [x] Storage + rollup + page + deep links + nav + product docs
- [x] Operator close (smoke)

### Out of scope (A4)

- Peak-W Top-N; drop/change `top_records` (**A7**); old live Top-10 AJAX

---

## A5 â Multi-series power (PV / grid pull / home usage)

**Status:** **Done** 2026-10-27  
**Product:** [`docs/architecture.md`](../architecture.md) (live + analytics Balance/Classic)  
**Branch:** `feature/a5-balance-chart` (merge/commit still operator-owned)

### Done summary

Balance vs Classic on `index.php` and `analytics.php` (default Balance). Three painted W bands: Self-sufficient, Grid, Surplus. Production and Consumption are stack-outline composites (legend split dots + tooltip). Fluvius quarter kWh â average W on analytics when P1 grid is missing; â¤2 missing 5-min slots bridged. Overlay and envelope stay solar-only. No vendor product name in UI. Windowed explorer / index pulse / mixed 1-min+5-min â **A5b**.

### DoD

- [x] Balance formulas, paint rule, mode switch, Fluvius derive on analytics day
- [x] Product docs (`architecture.md`)
- [x] Operator close â A5b

### Locks (operator 2026-10-27) â shipped

| # | Lock |
|---|---|
| 1 | Both pages (superseded for layout by **A5b**; formulas stay). |
| 2â10 | Chart model, W, Fluvius derive, decomposition, overlay/envelope solar-only, mode switch, default Balance, five series with three painted, no vendor name. |

**Formulas** (unchanged; A5b reuses):

- `grid_net_w` = P1 signed net (`active_power` / `grid_power_w`; import positive, export negative). From Fluvius-only slots: `import_w - export_w` (`kWh * 4000`).
- **Production** = `max(0, solar_w)`
- **Consumption** = `max(0, solar_w + grid_net_w)`
- **Self-sufficient** = `min(production, consumption)`
- **Grid** = `max(0, consumption - production)`
- **Surplus** = `max(0, production - consumption)`

### Verbatim â 2026-10-27 (kickoff)

> 1: both
> 2: HW-style
> 3: all W
> 4: yes, derive
> 5: like HW
> 6: elaborate
> 7: give options

> 6: compare (that is the "Two-Day Overlay"?) stays as it is now, the graph we are creating is new - so 6A
> 7D

> 1 mode switch
> 2 default = HW
> 3 keep all
> no "HomeWizard" title should be anywhere, we are using the graphs as reference, not the name

---

## A5b â Balance explorer (window, pan, mixed resolution)

**Status:** **Done** 2026-10-27  
**Product:** [`docs/architecture.md`](../architecture.md) (UI map: index / analytics / Settings CSV) - `explorer_chart.php` - `balance_chart.php` - `live_chart.php`  
**Depends on:** **A5** Done

### Done summary

Analytics owns the power explorer: rolling presets 15 m-7 d, **Reset view**, pan, deep links (`range`, `from`/`to`, `view`). Index is a fixed **2 h** live pulse with Analytics link. Modes on both pages: **Exchange** (default), **Balance**, **Classic**. Mixed resolution rule **V**. Telemetry table removed from index; **Download 1-min CSV** on Settings. **A19** later made the calendar-day preset the explorer default. The visible chip is **1 day** since A33 (see architecture).

### DoD

- [x] Index 2 h pulse + Analytics link; no telemetry table
- [x] Analytics window presets, pan, Reset view, deep links
- [x] Mixed 1-min / 5-min rule V on explorer
- [x] Exchange / Balance / Classic on both pages; Exchange default
- [x] Settings 1-min CSV download
- [x] Product docs (`architecture.md`, README, roadmap)
- [x] Operator close

### Locks (operator 2026-10-27) â shipped

| # | Lock |
|---|---|
| 1 | **Index:** 2 h live pulse (**Exchange** default; Balance / Classic via switch). Analytics link matches top-nav pattern. |
| 2 | **Analytics:** presets 15 mâ7 d; default **6 h** ending now; **Reset view**; Balance split-dot legend. |
| 3 | **Pan:** one full window step. |
| 4 / 4a | Mixed resolution per bucket; **V â visible only**. |
| 5 | Classic and Exchange share windows / pan / deep links. |
| 6 | Deep link `range`, `from`/`to`; `view=balance|classic` (Exchange default omits `view`). |
| 7 | Telemetry table off index; 1-min CSV on Settings beside backup (A20 later moved CSV to Readings export, no password). |
| 8 | Not in scope: dropping `history_5min` / `readings`; overlay/envelope changes. |

### Verbatim â 2026-10-27

> why wouldn't we move the 1min energy balance table to the analytics page and remove that 5min table? and add filters and date selectors and defaults : 15 min, 1 h, 2 h, 6 h, 24 h, 7 d - and add arrows left/right to pan the view
> assess and propose

> prefer auto: use 1 min if there are any and otherwise 5min
> B: short (2hrs) live pulse on index with button to go to analytics (same button as on top of page)
> pan: take current window and move back/forward 1 "step"

> use 1min if at least 2 minute-readings in the 5minute are visible, otherwise use the 5min reading
> so can be mixed -- is this a good idea?
> placement: A5b - close A5, A5b starts now

> 1: elaborate on those 2 choices
> 2: same windows / left-right etc
> 3: yes
> also in A5b:
> "download CSV" move to config page, next to backup db, and add info: "download all 1min samples in csv"
> remove detailed telemetry log data table

> V

---

## A6 â Settings page

**Status:** **Done** 2026-10-26
**Product:** [`docs/architecture.md`](../architecture.md) (Settings, config split) Â· [`docs/deploy.md`](../deploy.md) (runtime `.env`)

### Done summary

- The page configures the current `.env` keys, including `SMA_PASSWORD`, `SUNNYWEBBOX_PASSWORD`, and the Sunny Portal user, password, plant id, and timezone, plus plant settings. **Exception (2026-10-25, A9):** `DB_BACKUP_ENCRYPTION_KEY` stays in `.env`. It is the only variable that remains there after A6. It is not on the settings page, not imported into SQLite, and not committed. `.env.example` may name the key; the real value stays on the host. Sunny Portal fields are optional on save. `SUNNYPORTAL_*` is copied when that settings key is still absent (a leftover `ENNEXOS_*` name for the same value still counts). A saved empty Sunny Portal row is not overwritten.
- Expected generation: **12 monthly kWh values** only. No kWp, azimuth, or tilt field in this phase. Storage stays `expected_monthly` (existing `inclination = 30` key so current readers keep working).
- Spike cap = **max inverter AC Ã 1.05**. Reading of â105Mâ as 105%. Operator enters max inverter AC watts; the page shows the computed cap. Replaces hardcoded `MAX_PLAUSIBLE_PAC_W` (12 kW) in `rollup.py` and `analytics.php`.
- Night / shoulder gates are on the same page. Defaults match the code today (`rollup.py` `sql_pac_plausible`, `analytics.php` `sanitize_pac_w`):
  - Deep night: hour `>= 22` or `< 5` (PAC dropped).
  - Shoulder: hour `>= 20` or `< 6`, and only when `solar_radiation <= 5` W/mÂ² (PAC dropped).
  - Radiation floor default `5` W/mÂ² (`PAC_RAD_FLOOR`).
- **Admin password (A6):** first open creates it (enter + confirm). Graph pages have no standing login session. **Unlock / Save / device-password Edit UX was replaced by A20** - current rules: [`docs/architecture.md`](../architecture.md) (Settings).
- **New install / current host:** admin first; new install without P1 stays on Settings until saved. `.env` holds `DB_BACKUP_ENCRYPTION_KEY` only.

`settings.php` configures devices, titles, 12 monthly expected kWh, max inverter AC (spike cap x 1.05), and the night/shoulder gates. Values live in `app_settings`. Device passwords stay masked. `DB_BACKUP_ENCRYPTION_KEY` stays in `.env`. Plant changes apply on `rollup.py -buildall`. Page lock/unlock: **A20**.


### DoD

SQLite in `meter_history.db` (web user and poller can both open it). PHP does not rewrite `.env`. After A6, `.env` on the machine holds `DB_BACKUP_ENCRYPTION_KEY` only. An existing host imports the other `.env` keys once when the settings rows are empty, and leaves that key in `.env`. Sunny Portal user, password, plant id, and timezone are the same store. They are copied when that key is still absent, including from a leftover `ENNEXOS_*` name. Admin password is stored as a **one-way hash**. Device passwords and the Sunny Portal password are stored **reversibly** so `logger.py` and `sunnyportal_pull.py` can log in. `helpers/p1-sync.config.json` stays PC-only.
- [x] Store, page, poller, rollup, charts, one-time `.env` import
- [x] Product docs
- [x] Operator close


### Out of scope (A6)

- Database download and restore (**A9**)
- kWp, azimuth, tilt, and editing `expected_irr`
- A rebuild button

---

## A7 â `top_records` on Top-N

**Status:** **Done** 2026-10-27  
**Product:** [`docs/architecture.md`](../architecture.md) (`topn.php`, Rollup CLI)

### Done summary

All-time singles live in `top_records` and on `topn.php` (above the rankings). Eight ids: best day kWh, peak surge W, sun-hours, self-consumption, wind, ambient min/max, module max. Wind / ambient / module / self-consumption rows hide when absent. Every dated row opens analytics for that day. `-buildall` and `-buildalltoprecords` full rewrite; `-daily` replaces a row only on a stricter extreme in the Fluvius stitch calendar span.

### DoD

- [x] Schema + `build_top_records` covers the eight ids; conditional insert when source null
- [x] `-daily` beat path; `-buildalltoprecords`; `-buildall` still builds tops
- [x] `topn.php` table + analytics day links; hide empty sensorbox/grid rows
- [x] Product docs (`architecture.md` / roadmap)
- [x] Operator close

### Verbatim â 2026-10-27 (close)

> close A7

### Verbatim â 2026-10-23 (triage origin)

> 7B + add to triage to either drop or change

### Verbatim â 2026-10-27 (kickoff)

> -daily should refresh: check if last 2 days readings are higher than what is in the table already and if it is: replace
> add switch -buildalltoprecords so that we don't have to rebuild all, only this
> keep top, create table with these records + if it is power: link to analytics that day

> 1: fold into topn
> of course, only show top wind/temp if sensorbox/tables have them
> 2: also best_day_kwh
> 3: yes, stricter extreme
> 4: ok
> 5: both: buildall  does all, buildalltoprecords  only toprecords
> 6: list all best x - and propose others if any

> Current five + max_sun_hours + max_module_temp_c + (if available) + best_self_consumption_kwh
> link all to analytics that day

---

## A8 â Live chart time axis + zoom

**Status:** **Done** 2026-10-27  
**Product:** [`docs/architecture.md`](../architecture.md) (live chart on `index.php`).

### Done summary

The live power chart uses a clock window of 1-minute `readings`. Presets are 15 min, 1 h, 2 h, 6 h, 24 h, and 7 d, ending at now. Default is the last 2 hours. Drag zoom keeps that range across the 60-second reload, from 15 minutes through 7 days. A 3-minute step stays drawn. A longer step is a gap. Titles are `Solar & Consumption Profile` and `Power History`. Series are unchanged. This is not A5.

### DoD

- [x] Chart window, presets, drag zoom, gaps, titles
- [x] Product docs
- [x] Operator close

---

## A9 â Full DB download + restore

**Status:** **Done** 2026-10-27  
**Product:** [`docs/architecture.md`](../architecture.md) (Settings backup) Â· [`docs/deploy.md`](../deploy.md)

### Done summary

Settings downloads and restores an encrypted copy of the whole database. `db_backup.py` does the SQLite online backup, the zip, and AES-256-GCM. Browser file `meter_history.db.<yymmdd-HHMMSS>.backup`. Plain and encrypted files are deleted on the server. `p1-sync` does not pull them. PHP `zip` is not used. **Auth UX after A20:** backup download needs Unlock (no second password); restore always asks admin password + destroy confirm. Product: [`docs/architecture.md`](../architecture.md).

### DoD

- [x] Download and restore
- [x] Product docs
- [x] Operator close

---

## A10 â Warehouse rebuild

**Status:** **Done** 2026-10-26 (NAS smoke)  
**Product:** [`docs/architecture.md`](../architecture.md) (Rollup CLI) Â· [`docs/roadmap.md`](../roadmap.md) Â· [`docs/deploy.md`](../deploy.md)

### Done summary

`-buildall` deletes `history_5min`, `daily_history`, and `monthly_history` (no `VACUUM`), refills `history_5min` from all `readings` except the open 5-minute slice, then from WebBox staging, then rebuilds daily, monthly, envelopes, `top_records`, and `top_periods`. Rare. The day chart is empty until it finishes. `-daily` uses local time: last 2 days of `readings`, last 3 days of `daily_history`, then a full `monthly_history` and `top_periods`. `-purge_derived` is unchanged. `importer.py -aggregate5min`, `rollup.py -today`, and analytics Generate today table are removed. Todayâs closed buckets go through nightly `-daily`. Import writes staging only. `processed/` is not scanned again. Both staging tables hold every WebBox year. P3 later stitches Fluvius electricity quarters in that same `-buildall`, after WebBox consolidate. See [`docs/architecture.md`](../architecture.md).

### Out of scope

- Fluvius (**P3**) and SMA / ennexOS (**P1**, **P2**).
- Restoring `sql_importer.py`.
- (A7 Done: `top_records` beat on `-daily` + `-buildalltoprecords`.)

### Verbatim â 2026-10-26 (close)

> A10 smoke done: close

### Verbatim â 2026-10-26 (lock + implement)

> 1: yes, all webbox data is in those 2 staging tables, the history_5min table does not contain data that is not in those 2 tables
> 2: very good - rebuild will not be done regularly - ideally, never
> if all ok: implement and push to seperate branch

### Verbatim â 2026-10-26 (placement)

> 1/ importer: gets data from Mean archives from import_queue and writes sensorbox_history_5min, inverter_history_5min
> importer.py -aggregate5min: gets data from those same Mean archives from import_queue and puts them into solar and weather columns in history_5min
> rollup.py -consolidate: gets data from sensorbox_history_5min, inverter_history_5min and puts that info solar and weather columns in history_5min
> so that seems a step in-between, so dumping importer.py -aggregate5min seems ok
> is this reasoning sound? if yes: put this in the todo list

### Verbatim â 2026-10-26 (fold + kickoff)

> fold all in A10, then kickoff

---

## A11 - Historical gas, wind, and similar

**Status:** **Done** 2026-11-03 (Last DoD / operator close)  
**Size:** **L**  
**Product:** [`docs/architecture.md`](../architecture.md) (gas/water + `weather.php`) � `gas_water.php` � `utility_volume.py` � `weather.php` � `summary.php` � `topn.php` � `index.php` � `rollup.py`

### Done summary

Shipped gas/water on summary/topn/index (m3; Fluvius gas not on `history_5min`) and standalone `weather.php` (explorer + Week/Month/Year/All years + records). Weather period rollups completed in **A23**; All years card in **A25**; period avgs + Records set in **A27**. WanOS ambient source: **W2**.

### DoD

- [x] Rollup `gas_m3` / `water_m3` on daily + monthly; Fluvius gas not on `history_5min`
- [x] Summary + Top-N Gas / Water metrics
- [x] Index 2 h gas/water rate charts
- [x] `weather.php` explorer + period + records; nav pill
- [x] Product docs (`architecture.md`)
- [x] Operator close / Last DoD (2026-11-03)

### Locked decisions (record)

| # | Lock |
|---|---|
| 1-13 | As locked 2026-11-03 (gas/water metrics, weather page, no Fluvius gas on `history_5min`). Full Q&A verbatim below. |

### Verbatim ? 2026-11-03 (lock + implement)

> lock & implement

### Verbatim â 2026-11-03 (kickoff round 4)

> 1: instant - cfr homewizard (att)
> 2: if available: 1min from P1 - else: 5min
> 3: mirror
> 4: water-link = future

Reference screenshot (HomeWizard Gas Day): chat assets `Screenshot_2026-11-03-09-35-30-50_*.jpg` (filled area, m3 per interval; cost line not in A11).

### Verbatim â 2026-11-03 (kickoff round 3)

> gas & water: does rollup need to create daily/monthly totals? amend tables?
> 1: also on Energy Dashboard, below Grid exchange and webbox info (same 2hr span)
> 2: no day view: reading per day on week chart
> 3: also P1 = more precise
> 4: B
> 5: toggles
> 6: ok
> 7: all
> 8: water lowest: exclude 0-days & today

### Verbatim â 2026-11-03 (kickoff round 2)

> 1: all available
> 2: gas: also day card
> not shared, show both
> wind/radiation/temp etc: create seprate page, don't fold into existing ones
> 3: m³
> 4: yes (P1 or a future water-link integration)
> 5: gas: only highest // water: both
> re-assess

### Verbatim â 2026-11-03 (kickoff)

> kickoff A11: give sugestions on how (type of graph) & where (which page and where on the page, seperate or integrated in other graphs) gas, water, wind & others can be displayed

### Verbatim â 2026-10-26

> Q3: hitorical gas, wind speed, etc is not for this phase - tirage that into another phase

---

## A12 â Historical monthly Fluvius peak (Capacity peak)

**Status:** **Done** 2026-10-29  
**Product:** [`docs/architecture.md`](../architecture.md) (UI map: `summary.php`, `topn.php`) Â· `capacity_peak.php` Â· `rollup.py` (`top_records`)

### Done summary

Third metric **Capacity peak** on `summary.php` and `topn.php` (`?metric=peak`). Fluvius `piekvermogen` months (kW); open month replaced by live P1 WâkW. Summary peak mode: year + All years only; All years last in every metric; Max/Average on the All years card with a shared Max Y-axis. Top-N: highest 10 peak months. All-time records filtered by metric (yield / peak; wind hidden until A11; grid hides the card). New singles: `best_year_kwh`, `max_capacity_peak_kw`, `best_year_avg_capacity_peak_kw`. Deep link `?month=YYYY-MM` sets week (ISO week of day 1) + month + year; `?year=YYYY` sets year. Live Capacity Peak gauge on `index.php` unchanged.

### DoD

- [x] Summary + Top-N Capacity peak
- [x] Product docs
- [x] Operator close

### Verbatim â 2026-10-29 (close)

> close A12

### Verbatim â 2026-10-28 (kickoff + implement)

> Q1: both pages / Q2: third top-level metric / Q3: year + all-years only; all-years last in all modes / Q4: kW / Q5: overlay live P1 / Q6: A12 only
> not worst, only highest month, not years; 1 bar per year avg&max; replace with P1 kW; Capacity peak; 10 is ok; implement

### Verbatim â 2026-10-26

> Q4: also another phase: triage

---

## A13 â Grid import / export mode

**Status:** **Done** 2026-10-27
**Product:** [`docs/architecture.md`](../architecture.md) (UI map: `summary.php`, `topn.php`)

### Done summary

Solar yield stays the default on `summary.php` and `topn.php`. Grid mode is grouped bars: import, export, and net. A second switch shows all three, import/export only, or net only. Top-N grid ranks are the two ends of import minus export. The open local day stays out of both day ranks. `analytics.php` is unchanged (**A5**). No shared series with **A12**.

### DoD

- [x] Switches, bars, rankings, links
- [x] Product docs
- [x] Operator close

### Verbatim â 2026-10-27

> ok, extend the analytics, summary and top-n tables with net export & import -- create a selection at the top, default = solar yield, other option = net import/export - the graphs should switch to those (2 lines in 1 graph) -- this is partly overlapping A5: check & give feedback - give proposals on how to structure this, based on industry standard

> triage
> Q1: top-n graphs for grid:
> - highest net import days (how much is pulled/pushed to the grid)
> - highest net export days (how much is pushed to the grid)
> - same for months & years
> is it an idea to create a new PHP file ? compare pros & cons
> Q2: net analytics should only show day graph (selectable), not Two-Day Overlay and clear sky
> re-assess

> net

> 1: same file, use selector
> 2: move this question to A5, so leave analytics out of A13
>
> what is the overlap with A12?

> local day stays out

> create clearly visible disctiontion: these are  just text labels - make switch, eg
> also: net should be transformed to bars - also: add net bar (yellow)

> add checkboxes: show/hide import&export and show/hide net - mutually exclusive - so actually 3 options: show all, show only import/export or show only net -- how should the  UI best be styled?

> close phase

---


## A16 - Per-phase power on readings (logger only)

**Status:** Done (2026-10-29)
**Size:** **S**
**Depends on:** none (P1 logger path exists)
**Sequence:** was #1

### Placement

Affinity **A** (warehouse/`readings` + `logger.py`). Not portals. Not UI. Rollup -> **A17**. UI -> **A18**.

### Verbatim - 2026-10-29

> change database to, from now on, calculate power per phase, keep per minute, make sure the sum of the 3 phases matches the readout from im/export - don't change the UI yet, first i want to get some readings

> 1 triage into new phase and kickoff
> 2A
> 3 yes: add columns and change poller to calculate these and store them - nothing rollup or UI for now

> Q1: why not split them between the 3? give advice
> Q2: could happen: if eg net im/export = 0 and P1 = 100W and P2 = -100W --- is this the edge case? give advice
> Q3: make sure you only do this is effectively there ARE 3 phases (not all P1 meters have that) - if not: just skip this for that plant
> Q4: #1
> & triage the rollup and UI changes

### Kickoff locks

| Lock | Decision |
|---|---|
| Match rule | **2A:** take P1 `active_power_l1_w` / `_l2_` / `_l3_`; if `L1+L2+L3 != active_power_w`, scale/adjust so the stored three sum to `active_power_w` (signed net W; not kWh counters) |
| Persist | `readings` only (1-minute). Columns `power_l1_w`, `power_l2_w`, `power_l3_w` INTEGER |
| 3-phase gate (**Q3**) | Only fill phase columns when the payload **has all three** `active_power_l{1,2,3}_w` keys (present, not null). Otherwise leave all three NULL (skip). Do **not** treat a missing key as 0 |
| Sequence (**Q4**) | #1 |
| Residual (**Q1**) | **Largest-remainder (Hamilton):** proportional scale to floats, floor each phase, hand out leftover +/-1 W to largest leftover fractions (tie-break: largest \|raw\|) |
| Hard edge (**Q2**) | Phase sum == 0 and `active_power_w != 0`: store raw phases, accept mismatch, WARN once. Do not invent a distribution. (100/-100/0 with net 0 is normal - store raw, no scale) |
| Out of scope this ship | `history_5min` / rollup (**A17**); UI (**A18**); backfill of old rows |
| Old rows | New columns NULL for rows written before this ship |

### Open questions

None.

### DoD

- [x] `readings` schema + migrate existing DB (`ALTER` add `power_l1_w`, `power_l2_w`, `power_l3_w`)
- [x] `logger.py`: 3-phase gate; largest-remainder scale; when filled, sum == `active_power` (except Q2 hard-edge samples)
- [x] Q2 WARN via poller `alerts` -> `log_event("WARN", ...)` into `system_logs` (fixed message streaks)
- [x] No rollup / UI changes (A17 / A18)
- [x] Product docs: [`docs/architecture.md`](../architecture.md) readings row

### Shipped summary

`logger.py` fills `power_l1_w` / `power_l2_w` / `power_l3_w` on each 1-min insert when all three P1 phase keys are present. Scale uses largest-remainder to match `active_power`. Hard edge (phase sum 0, net != 0): store raw + WARN in `system_logs`. Settings 1-min CSV and UI unchanged.

---

## A17 - Rollup per-phase W into history_5min

**Status:** Done (2026-10-29)
**Size:** **S**
**Depends on:** **A16** (Done)

### Placement

Affinity **A**. Carry per-phase W from `readings` onto `history_5min` in the downsample path used by `-daily` / `-buildall`. No UI (**A18**).

### Verbatim - 2026-10-29

> & triage the rollup and UI changes

> kickoff A17

> ok & implement

### Kickoff locks (operator confirmed 2026-10-29)

| # | Lock |
|---|---|
| 1 | AVG + ROUND per phase (same as `grid_power_w`) |
| 2 | Re-scale trio to `grid_power_w` (A16 largest-remainder via `phase_power.py`) |
| 3 | Fill only if every 1-min sample in the bucket has non-NULL phases; else NULL trio |
| 4 | WebBox / Fluvius-only -> NULL |
| 5 | Columns `power_l1_w` / `power_l2_w` / `power_l3_w` INTEGER |
| 6 | Same path for `-daily` and `-buildall` (purge + buildall rebuilds phases). No mandatory `-buildall` at ship |

### DoD

- [x] `history_5min` schema + migrate three phase columns
- [x] `-daily` / `-buildall` downsample writes them per locked rules
- [x] Shared `phase_power.py` (logger + rollup)
- [x] No UI (A18); product docs: [`docs/architecture.md`](../architecture.md)

### Shipped summary

`downsample_live_readings` writes phase averages when the bucket is complete, then re-scales to `grid_power_w`. Incomplete / non-P1 rows stay NULL. Deploy `phase_power.py`, `rollup.py`, `logger.py`, `importer.py`; run `rollup.py -daily` (or `-buildall` after purge) to fill recent 5-min rows. `rollup.py` exits cleanly if Python &lt; 3.9 (use `run_python.sh` on Synology).

### Close-out (2026-10-29)

- Product reference: [`docs/architecture.md`](../architecture.md) (`readings` + `history_5min` phase columns).
- No separate phase file to archive (section lives in this file).
- Operator confirmed smoke on 1-min rows earlier; 5-min after `-daily`.

---


## A18 - UI per-phase power

**Status:** Done (closed 2026-10-29)
**Size:** **M**
**Depends on:** **A16** + **A17** (Done)
**Product:** [`docs/architecture.md`](../architecture.md) (Phases view + CSV)

### Verbatim - 2026-10-29

> & triage the rollup and UI changes

> clode A17 & kickoff A18

> all ok

> implement

> can you add a very light filled mountain line on the phases graph that shows the total of L1+2+3

> close A18

### Kickoff locks (operator confirmed)

| # | Lock |
|---|---|
| 1 | Both index + analytics |
| 2 | Fourth switch **Phases** (`?view=phases`) |
| 3 | L1/L2/L3 lines; Sum as light filled mountain (post-ship add) |
| 4 | Signed W bipolar lines |
| 5 | NULL omitted (gap, no zero-fill) |
| 6 | Hide Phases when window has no phase samples |
| 7 | Settings 1-min CSV includes phase columns |

### DoD

- [x] Index + analytics Phases view
- [x] Stored `power_l*_w`; Sum mountain; hide when empty
- [x] Settings CSV phase columns
- [x] Live blank-chart fix (omit null markers for Apex)
- [x] Product docs match shipped UI

### Close-out (2026-10-29)

Shipped: **Phases** on index (2 h) and analytics (mixed 1/5-min); light **Sum** area behind L1/L2/L3; CSV columns. No separate phase file to archive (section stays in this file).

---


## A19 - Analytics explorer: Today calendar-day preset

**Status:** Done (closed 2026-10-29)
**Size:** **S**
**Depends on:** none (**A5b** Done)
**Product:** [`docs/architecture.md`](../architecture.md) (analytics explorer calendar-day default; chip word is **1 day** since A33, id stays `today`)

### Shipped summary

Calendar-day preset (chip after 24 h, before 7 d) is the explorer default for Exchange / Balance / Classic. Axis = local midnight to next midnight (DST length as-is). Day pan with -> disabled on today and <- disabled on earliest day in `history_5min` U `readings`. `?date=` matches that behaviour. Reset view loads that day. Rolling presets kept. A33 renamed the visible chip from Today to **1 day**. The preset id is still `today`.

### DoD

- [x] Preset **Today**; default; Reset view -> Today
- [x] Axis / DST / day pan / arrow caps / `?date=`
- [x] Product doc + roadmap
- [x] Operator close

### Delivery locks (record)

| Lock | Decision |
|---|---|
| Default | **Today** (all three modes); chip after `24h`, before `7d` |
| Axis | Midnight-midnight; no cap at now |
| Pan | +/- 1 calendar day; caps as above |
| Floor | Earliest day in `history_5min` or `readings` |
| Out of scope | Index pulse; overlay/envelope; warehouse |

### Verbatim - 2026-10-29

> analytics page: grid exchange: add view: "today" which is default, which will show 00:00-23:59 today - assess

> 1: fixed midnight... 2: all 3 3: yes 4: yes, cfr 1

> 1: if today: then right-arrow will be disabled... 2: DST days: spring ~23 h / autumn ~25 h

> triage (give it a phase) & kickoff (check for open items)

> 1: also readins, whatever is first in dB 2: next to 24h but default 3: ok 4: yes, same

---

## A14 - Virtual kWh meters from Settings

**Status:** Done (closed 2026-11-03; shipped 2026-10-29)
**Size:** **M**
**Product:** [`docs/architecture.md`](../architecture.md) - Virtual kWh meters / `virtual_kwh_meters` / `virtual_meters.php` / `virtual_meters_debug.php`

### Shipped summary

Settings CRUD for virtual lifetime meters: `V = (S0 + C) + p*(S - S0)` with percent factor; P1 import/export/net + SMA/WebBox sources; Re-bias + confirm; Unlock-gated debug page. No warehouse writes. Raw Meter Registers display of flagged meters = **A21**.

### DoD

- [x] Table + shared calc; Settings add/edit/delete/Re-bias; debug page; no rollup writes
- [x] Product docs match; phase closed

### Verbatim (kickoff) - see inbox 2026-10-28 / 2026-10-29

---

## A21 - UI: virtual kWh meter readings

**Status:** Done (closed 2026-11-03)
**Size:** **S**
**Depends on:** **A14** (Done)
**Product:** [`docs/architecture.md`](../architecture.md) - Raw Meter Registers / optional raw rows

### Shipped summary

Index Raw Meter Registers shows virtual meters with **Show in Raw Meter Registers**. Settings **Show optional meters in raw readings** toggles Import T1/T2, Export T1/T2, Solar Today, Solar Lifetime (default on).

### DoD

- [x] Virtual meters in Raw Meter Registers modal
- [x] Optional built-in row toggles (default on)
- [x] Product docs match; phase closed

### Verbatim - 2026-11-03

> text "Show in Raw Meter Registers (flag; UI in A21)" rename to "Show in Raw Meter Registers"
> enabling this checkbox doens't show meter in "raw readings": fix
> additionally, add section: "show optional meters in raw readings"...

---

## A15 - Settings save probe integrations

**Status:** Done (closed 2026-10-29)
**Size:** **M**
**Depends on:** Settings (**A6** Done); **A20** Done.
**Product:** [`docs/architecture.md`](../architecture.md) (Settings Save probes + `*_active`)

### DoD

- [x] Partial fill blocks save (atomic: no write); clear fields -> inactive
- [x] Save re-probes filled P1/SMA/WebBox/Sunny Portal; success -> active; fail/offline -> inactive + warn/modal
- [x] Fluvius unchanged (no active/probe)
- [x] Status chips green / red / not configured
- [x] Logger skips inactive SMA/WebBox; skips P1 poll when P1 inactive; portal pull refuses when inactive
- [x] Homepage errors for each filled-but-inactive integration; empty graph when P1 inactive; hide yield when none
- [x] Grandfather missing flags as active until next Save
- [x] Failed Save keeps unlock + countdown; successful Save reloads locked; **Clear** for device/portal passwords
- [x] Product docs on close-out

### Shipped summary

`integration_probes.py`; Settings Save AJAX + `*_active` chips; logger / portal / homepage consumers. Follow-up: unlock countdown, stay unlocked on failed Save, password **Clear**. Canonical behaviour: [`docs/architecture.md`](../architecture.md) (Settings table).

### Verbatim - 2026-10-29 (consumer lock)

> if P1 is active and SMA and/or sunny is not: don't poll them - P1 is enough for energy readings, not for sunny info - simply don't display yield info if there is none - and indeed: for all integrations which are filled in but not active: display error on homepage

### Verbatim - 2026-10-29 (chips + SMA/WebBox clarify)

> what is "SMA / WebBox -- Logger skips that device." ?
> yes: add status chips (green/red/<not configured>)

### Verbatim - 2026-10-29 (kickoff round 2)

> 1: fluvius: is not active integration, this is a one-time csv upload
> 2: yes
> 3: give proposal and info
> 4: give clear error on dashboard, show as normal but with empty graph for that period
> 5: re-probe on save
> 6: yes
> 7: active, if config page & save: then probe first, then active/inactive
> 8: give proposal
> 9: ok

### Verbatim - 2026-10-29 (kickoff answers)

> 1: if filled in, they must be tested, so all
> 2: if partial fill (eg only username but no pw: give warning, don't allow to save)
> 3: if fail: save but disable integration: so additional lock in DB: integration active - only active after successfull test
> 4: warn, then save, but don't enable
> 5: first A20
> 6: ??

### Verbatim - 2026-10-28

> [open]  Settings save: probe every filled integration; fail -> modal, stay on page

---

## A20 - Settings locked-by-default / Unlock then Save-if-dirty

**Status:** Done (2026-10-29)
**Size:** **S**
**Depends on:** Settings (**A6** Done). Related: **A9** backup; **A15** probes on Save after this ship.
**Product:** [`docs/architecture.md`](../architecture.md) (Settings unlock UX)

### Placement

Affinity **A**. Page starts locked; Unlock asks admin password; timed edit window; Save only when dirty. CSV outside admin pane.

### Kickoff locks (operator 2026-10-29) - shipped

| # | Lock |
|---|---|
| 1 | Unlock window: `HP_SETTINGS_UNLOCK_SECONDS` (default 300). Expiry: clean re-lock; dirty Save/Cancel (Save asks pw). Reload/leave ends unlock. |
| 2 | Within window: Save no second modal; JS still posts unlock password. |
| 3 | Change admin disabled until unlock; no extra gate in window. |
| 4 | 1-min CSV: no password; Readings export pane. |
| 5 | Device password **Edit** kept; no admin ask in window. |
| 6 | Backup download: no pw when unlocked. Restore: always pw + confirm. |
| 7 | After successful Save: page reload locked. |

### DoD

- [x] Settings loads locked; CSV outside admin pane, no password
- [x] Unlock timed window; Save when dirty; within window Save without modal; after Save re-lock
- [x] Timer expiry: clean re-lock or dirty Save/Cancel (Save asks pw)
- [x] Device-password Edit; no admin ask inside unlock window
- [x] Backup download no pw when unlocked; restore always pw + confirm
- [x] Wrong unlock pw stays locked
- [x] A6 first-run / need-config unchanged; product docs updated
- [x] No A15 probe work in this ship

### Shipped summary

`settings.php` locks config + backup + change-admin until Unlock. Window length `HP_SETTINGS_UNLOCK_SECONDS` (default 300). Within the window: Save without a second modal (password still posted from JS); device **Edit** without admin re-ask. Timer expiry: clean re-lock or dirty Save/Cancel. After Save the page reloads locked. CSV is a separate Readings export with no password. Backup download: unlock only; restore: always pw + confirm. Product: [`docs/architecture.md`](../architecture.md).

### Verbatim - 2026-10-29 (close)

> close A20

### Verbatim - 2026-10-29 (device pw + confirm)

> device password fields after unlock: keep edit, no admin when in 5-min
> make that 5-min a variable so I can change if needed
> backup download & csv download: correct: no pw needed - restore: always pw

### Verbatim - 2026-10-29 (kickoff answers)

> 1: max 5 mins, then if no edits done: lock again - if edits are done: open modal to ask to save or cancel - to save: ask pw
> 2: if within time 5 mins: no pw
> 3: admin pw change: don't ask if in 5min-timeframe
> 4: download csv = no pw - put in in UI so that it not in the "admin" pane
> 5: disabled until unlock
> 6: restore: always pw
> 7: save = re-lock

### Verbatim - 2026-10-29 (triage)

> settings page: all fields are disabled (including DB backup but NOT CSV download)- button "save settings" is not there, it reads "unlock settings" - which will ask for pw in modal - if correct: all fields ware enabled, then the button becomes save IF something is changed
> assess

---




## A22 - UI bugfix bundle (analytics load / Virtual best-day / PVGIS)

**Status:** Done 2026-11-03.  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) � `analytics.php` � `topn.php` � `summary.php` � `pac_quality.php`

### Shipped summary

- Analytics: Clear-sky panel removed; serial explorer then compare (rAF yield); soft-fail panel errors.
- Top-N (solar): **Virtual 'best-day'** from `clear_sky_envelopes` (`ajax=bestday`), below records.
- Summary solar week/month: PVGIS daily-share line + vs-PVGIS stats.
- Powertests icon move dropped from scope. Envelope WebBox junk filter = **A24** (not A22).

### DoD

- [x] Analytics: no envelope; serial explorer/compare per L7
- [x] Top-N (solar): Virtual 'best-day' panel
- [x] Summary solar week/month PVGIS line
- [x] Docs: architecture / README / roadmap
- [x] Last DoD docs audit (close 2026-11-03)

### Verbatim

See Verbatim inbox **2026-11-03 - triage/kickoff/implement A22** and **close A22 + A24 locks**.

---

## A23 - Weather extremes on daily/monthly rollups

**Status:** **Done** 2026-11-03 (Last DoD / operator close)  
**Size:** **M**  
**Product:** [`docs/architecture.md`](../architecture.md) � `rollup.py` � `weather.php`

### Done summary

Daily gained `wind_speed_max_ms`; monthly weather columns use the same names as daily and are filled from daily in `-daily` / `-buildall`. `weather.php` Week/Month read `daily_history`; Year reads `monthly_history` (open day/month may merge live `readings`). Legacy monthly `max_temp_module` / `max_wind_gust` unused on older DBs. Operator `-buildall` after sync is the one-time rewrite step (L6).

### Locked decisions (record)

| # | Lock |
|---|---|
| L1-L8 | As locked 2026-11-03 (no weather_* tables; aligned daily/monthly weather cols; one ship UI cutover; `-buildall` after sync; W2 out). |

### DoD

- [x] Daily schema + fill includes `wind_speed_max_ms`; gust not coalesced with wind
- [x] Monthly schema + fill uses aligned weather column names from daily
- [x] `-daily` and `-buildall` both write the new weather extremes
- [x] `weather.php` Week/Month/Year read daily/monthly
- [x] Architecture / phase docs match shipped behaviour
- [x] Operator close / Last DoD (2026-11-03); `-buildall` after sync is operator rebuild step

### Verbatim

See Verbatim inbox **2026-11-03 - A23 triage + kickoff**, **A23 kickoff answers + A11 close**, and **close A23**.

---

## A24 - bugfix: clear_sky_envelopes sun gate (WebBox kept)

**Status:** **Done** 2026-11-03 (amended rad gate; operator close).  
**Size:** S  
**Product:** [`docs/architecture.md`](../architecture.md) � `rollup.py` `build_clear_sky_envelopes`

### Shipped summary

Envelope rebuild keeps all `data_source` values (including `webbox_archive`). Adds envelope-only  
`COALESCE(solar_radiation_max, solar_radiation, 0) > PAC_RAD_FLOOR` on top of existing PAC night/shoulder gates. Status line: `rad>?`. Refresh via `-buildall` only. June evening jump left to **A26**.

### Locked (amended)

| # | Lock |
|---|---|
| L1' | Do **not** ban `webbox_archive` from envelopes (historical coverage). |
| L2 | No WebBox timestamp rewrite in this phase. |
| L3 | Operator **`rollup.py -buildall`** after sync. No `-buildallenvelopes`. |
| L7 | Envelope-only require radiation above `PAC_RAD_FLOOR`. |

### DoD

- [x] Envelope SQL requires rad > floor; WebBox included
- [x] Docs match amended behaviour
- [x] Operator `-buildall` + smoke (accepted on `close A24`)
- [x] Last DoD docs audit (`architecture.md` / `roadmap.md` / pipeline)

### Verbatim

See Verbatim inbox **A24 triage/kickoff**, first implement, **rad gate amend**, and **close A24**.

---

## A25 - weather.php All years card

**Status:** **Done** 2026-11-03 (Last DoD / operator close)  
**Size:** S  
**Product:** [`docs/architecture.md`](../architecture.md) � `weather.php`

### Done summary

Static **All years** card after Year on `weather.php`. Shipped as yearly extremes; **A27** switched all period cards (incl. All years) to monthly/daily averages. Axis = first..last year with any monthly row; empty weather years stay null. SSR + `ajax=period&mode=allyears`.

### Locked decisions (record)

| # | Lock |
|---|---|
| L1-L7 | As locked 2026-11-03 (static card; monthly aggregate; rollup only; same series; AJAX allyears; null empty years; after A24). |

### DoD

- [x] `weather.php` All years card after Year; no nav arrows
- [x] Year bars from `monthly_history` extremes (L2/L3/L6); same series gates (L4)
- [x] SSR + `ajax=period&mode=allyears` (L5)
- [x] Architecture / README / power-notes / roadmap match shipped behaviour
- [x] Operator close / Last DoD (2026-11-03)

### Verbatim

See Verbatim inbox **2026-11-03 - triage A25**, **A25 kickoff answers**, **implement A25**, and **close A25**.

---

## A26 - bugfix: purge WebBox +4h :00 staging clones

**Status:** **Done** 2026-11-03.  
**Size:** S  
**Product:** [`docs/architecture.md`](../architecture.md) � `rollup.py -purge_webbox_plus4h` � `topn.php` Virtual 'best-day'  
**Depends on:** **A24** Done (rad floor stays).

### Root cause (Mean XML + staging audit 2026-11-03)

- Priority Mean exports have **no** evening bump: e.g. 2016-06-24 Pac ends ~62 W at 21:05.
- Staging/DB evening hills were **+4:00:00 clones** of the same day's afternoon Pac/rad, timestamps ending in **`:00`**.
- Envelope harden options cancelled - staging purge is the fix.

### Locked

| # | Lock |
|---|---|
| L1 | Merge into **A26** (not a separate A27). |
| L2 | Delete matching clones from `inverter_history_5min` and `sensorbox_history_5min` only. |
| L3 | Match rule: seconds `== 00`, value within 0.05 of a row at the same HH:MM **minus 4 hours**, and Pac `>= 100` W (inverter) or rad `>= 5` (sensor). |
| L4 | Do **not** auto-`-buildall` inside the purge flag. Operator runs `-buildall` after. |
| L5 | No new envelope despike in this phase. |
| L6 | Virtual 'best-day': integer PAC Y-axis; show composite-day yield kWh (slot W x 5/60 / 1000). |

### Shipped summary

- `rollup.py -purge_webbox_plus4h` -> `purge_webbox_plus4h_clones()`
- Operator purge + `-buildall` smoked (evening mountains gone)
- `topn.php`: integer Y ticks; **Virtual day yield** from `ajax=bestday` `total_kwh`
- Docs: architecture, power-notes, roadmap, history-5min rule

### DoD

- [x] Purge CLI + docs
- [x] Operator purge + `-buildall` + evening-hill smoke
- [x] Virtual best-day integer Y + virtual day yield kWh
- [x] Last DoD docs audit

### Verbatim

See Verbatim inbox **triage A26**, Mean XML, **A26 implement**, **close A26 (UI + Last DoD)**.

---

## A27 - weather.php period cards: averages (not MAX)

**Status:** **Done** 2026-11-03 (Last DoD / operator close).  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) � `weather.php` � `rollup.py`

### Shipped summary

Period Week/Month/Year/All years use daily/monthly `*_avg*` (true means); open day/month bar = live AVG; single Ambient avg series. Records card: wind speed max, module hi/lo, radiation max (no gust/ambient on card). Explorer unchanged. Rollup adds avg columns + `temp_module_min`; `top_records` catalog updated.

### Locked (record)

| # | Lock |
|---|---|
| L1-L8 | As locked 2026-11-03 (warehouse avgs; period avgs only; open AVG; Records screenshot set). |

### DoD

- [x] Weather avg columns on daily/monthly; period cards use them; labels "... avg"
- [x] Open day/month period merge uses AVG
- [x] `temp_module_min` + `top_records` + Records UI; gust dropped from card
- [x] Explorer unchanged
- [x] Architecture / README / roadmap / power-notes match shipped
- [x] Operator `-buildall` + smoke (accepted on `close A27`)
- [x] Last DoD docs audit

### Verbatim

See Verbatim inbox **triage + kickoff A27**, **kickoff answers**, **amend Records**, **Records locks**, **implement A27**, **close A27**.

---

## A28 — Raw Meter Registers: timestamp on top of page

**Status:** Done (2026-11-19)  
**Depends on:** A21 (Done)  
**Product:** [`docs/architecture.md`](../architecture.md) — Raw Meter Registers modal (`index.php`)

### Shipped summary

Added timestamp badge on top right of the Raw Meter Registers modal (`#rawReadingsModal`) in `index.php`. The badge displays `Last poll: d/m/Y H:i:s` with a Lucide clock icon opposite the modal title (`flex flex-col sm:flex-row sm:items-center justify-between`).

### Locked decisions (2026-11-18)

- **L1 (Source):** Page render time (`date('d/m/Y H:i:s')`).
- **L2 (Placement):** Right side of modal header bar opposite the title (`flex items-center justify-between`).
- **L3 (Format & Label):** Badge showing `Last poll: d/m/Y H:i:s`.

### DoD

- [x] Header badge with `Last poll: d/m/Y H:i:s` displayed on top right of Raw Meter Registers modal in `index.php`
- [x] Product docs (`docs/architecture.md`) updated on ship
- [x] Operator smoke test
- [x] Last DoD docs audit

### Verbatim

See Verbatim inbox **2026-11-18 - triage + kickoff A28**, **2026-11-19 - implement A28**, and **2026-11-19 - close A28**.

---

## A30 — Chart window pill + Y-axis snap and arrows

**Status:** Done 2026-12-07 (reopened 2026-12-03 after 2026-12-01 ship).  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) — `chart_yaxis.js` · `analytics.php` · `index.php` · `summary.php` · `topn.php` · `weather.php` · `marstek/index.php`

### Shipped summary

Replaced the 2026-12-01 view-switch 1-2-5 refit. Unit-snap Y domains + up/down arrows across analytics explorer/utility/compare, index pulse + gas/water, Summary/Top-N, weather wind/temp (radiation autoscaled), `/marstek` W. Refit on window change only (not Exchange/Balance/Classic/Phases). Preset pills stay lit after `from`/`to` fetch. SOC domain snaps by 10%; labels from 1% coarsened to ≤10. Smoke fix: label grid via `tickAmount` + always-print formatter; arrows on outer wrap (`?v=a30l`).

### Locked (record)

| # | Lock |
|---|---|
| L1–L8 | Surfaces / refit / arrows / W force-0 snap / unit steps / ≤10 labels / horizontal zoom as-is / window pill — as kickoff 2026-12-03. Smoke amendment: label placement uses `tickAmount` on the coarsened grid (blanking Apex ticks failed); SOC label base 1%. |

### DoD

- [x] Kickoff locks + implement + smoke fixes
- [x] Product docs (`architecture.md` / `README.md` / `roadmap.md`)
- [x] Operator close / Last DoD docs audit 2026-12-07

### Verbatim

See Verbatim inbox **2026-12-07 close / smoke fixes / implement A30**, **2026-12-03 kickoff/triage**, and **2026-12-01** history.

---

## A29 — bugfix: analytics.php graph load performance

**Status:** Done 2026-11-24.  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) — `analytics.php` · `explorer_chart.php` · `gas_water.php`

### Shipped summary

Sofie HAR showed `ajax=range` ~3.9 s TTFB blocking explorer. Shipped **P0/1/2/3/6** (not P4/P5): cheap range (`ORDER BY … LIMIT 1` + `explorer_day_min` cache); explorer not awaited on range; compare deferred (idle/timeout, serial Apex kept); view-slimmed explorer JSON; windows **>24 h** (incl. 7d) use 5-min spine only.

### Locked (record)

| # | Lock |
|---|---|
| L1–L9 | As locked 2026-11-24 (Sofie smoke; P0+P1+P2+P3+P6; >24h = 5-min; new A29). |

### DoD

- [x] P0/1/2/3/6 in tree
- [x] Product docs (`architecture.md` / `README.md` / `roadmap.md`)
- [x] Operator smoke accepted (`close A29`)
- [x] Last DoD docs audit 2026-11-24

### Verbatim

See Verbatim inbox **2026-11-24 triage/kickoff/HAR/ship/close A29**.

---

## A31 — Phases chart: series checkboxes + optional derived lines

**Status:** Done  
**Product:** [`docs/architecture.md`](../architecture.md) (Phases checkboxes, Grid total, zoom stash, Reset view)

### Done summary

Phases legends are per-series checkboxes on index + analytics. Defaults: Grid total/L1/L2/L3/Battery/SOC on; Home/Solar/Surplus off. Surplus = net injection. `localStorage` prefs; Y refit on toggle; drag-zoom X kept across rebuilds (`chart_yaxis.js?v=a31b`); Analytics Reset view restores checkbox defaults. Label Grid total (= L1+L2+L3 net grid).

### DoD

- [x] Phases checkboxes on index + analytics with locked defaults
- [x] Home/Solar/Surplus optional (default off); Surplus = net injection
- [x] localStorage remember; Y refit on toggle
- [x] Battery/SOC gated on data
- [x] Docs: product pointer in `architecture.md`
- [x] Label Sum → **Grid total**
- [x] Keep drag-zoom across checkbox / Y-arrow (and Apex rebuilds) per locks 9–10
- [x] Reset view restores Phases checkbox defaults (lock 11)
- [x] Last DoD docs audit 2026-12-09

### Locks (record)

| # | Lock |
|---|---|
| 1–8 | Phases-only surfaces; defaults; Classic Home/Solar; Surplus=net injection; localStorage; Y refit; Battery/SOC gated; Grid total label |
| 9–10 | Keep X zoom across Apex rebuilds; clear on window/mode/reload |
| 11 | Reset view restores checkbox defaults |

### Out of scope (A31)

- Consumption / Production lines; checkboxes on non-Phases views; server-side prefs; Balance formula changes; zoom in `localStorage`

### Verbatim

See Verbatim inbox **2026-12-08 triage** + **2026-12-09 kickoff/implement/close**.

---

## A32 - Settings readings CSV: ISO timestamp + Plant ID

**Status:** Done 2026-12-09 (operator `close phase`; autumn DST test waived by operator; BE90/Sofie smoke OK)  
**Placement:** Parallel (see [`pipeline.md`](pipeline.md))  
**Product (at ship):** [`docs/architecture.md`](../architecture.md) (Settings 1-min CSV)

### Locks (kickoff 2026-12-09)

| # | Lock |
|---|---|
| L1 | Export = Settings **Download 1-min CSV** (`settings.php`, `readings_csv`). Not an analytics or Phases CSV. Existing 19 columns and their positions unchanged. |
| L2 | Column 1 `Timestamp` is the only timestamp field, format `YYYY-MM-DD HH:MM:SS`, local time (amended 2026-12-09). Excel parses it in any locale. No offset column; `Timestamp ISO 8601` dropped. |
| L3 | Plant ID goes in the filename prefix, not a column: `energy_history_<PLANT>_YYYYMMDD_HHMMSS.csv` (amended 2026-12-09). No Plant ID column. CSV = 19 columns (existing set; column 1 reformatted per L2, no new columns). |
| L4 | `Plant ID` = new Settings field stored in `app_settings`, edited under the A20 Unlock flow. Format: uppercase letters and digits only, max 16 chars (expected values `BE90`, `Sofie`). |
| L5 | Empty `Plant ID` at export: the filename uses the `site_title` setting as fallback. Sanitising: non-alphanumeric runs become `-` (operator 2026-12-09). |
| L6 | DST: `readings.timestamp` is naive local time (`logger.py`, `datetime.now()`). Export writes it unchanged, no offset (amended 2026-12-09). The autumn repeated hour (02:00-03:00) gives two rows with the same timestamp; file order (`readings.id`) is the only tie-breaker. No schema change. |
| L7 | Out of scope: storing UTC in `readings`; logger, rollup, `history_5min`. |
| L8 | Scope added 2026-12-09: second export = analytics chart CSV (ApexCharts toolbar Download CSV on `analytics.php`), folded into A32. Sits beside the built-in ApexCharts Download CSV, which stays (operator 2026-12-09; supersedes the earlier "replace" answer). |
| L9 | Chart export resolution: mixed 1-min / 5-min, same as the chart. |
| L10 | Chart export covers the calendar day of the current Analytics view window, 00:00-23:59 local. Series = currently visible series (mode and checkboxes). Format same as the readings CSV (operator 2026-12-09): column 1 `Timestamp` as `YYYY-MM-DD HH:MM:SS` local, `;` separator, comma decimals, BOM. Missing samples: blank cells, not zero (gap rule). |
| L11 | Icon: new CSV download icon per time-series chart card (Lucide `file-spreadsheet`, `w-3.5 h-3.5`, top-right, `aria-label` + tooltip "Download CSV"; icon chosen by operator 2026-12-09). |
| L12 | Scope: time-series charts only (`analytics.php`, `index.php`, `weather.php`, `marstek/index.php`, `summary.php` period charts). `topn.php` ranking bars: no CSV (operator 2026-12-09). |
| L13 | Built-in ApexCharts CSV entry: ApexCharts 3.54.1 has no option to remove one menu entry (verified in `Toolbar.js`: `exportSVG` / `exportPNG` / `exportCSV` are hard-coded). Only `tools.download: false` removes the whole menu. Operator rule: keep all three unless only CSV can be removed. Option `.apexcharts-menu-item.exportCSV { display:none }` hides the entry only; the code stays. Operator 2026-12-09 (final): do not remove the Apex CSV export. Decision: keep all three built-in entries; no CSS hide; no CDN pinning needed for this item. |

### Open after kickoff

- Chart export sample verified 2026-12-09 (`7mmoix6f.csv`, day Tue 08 Dec 2026): 1440 rows (one per minute, no blanks). Header `category,Grid,Surplus,Battery,SOC`. Column 1 holds only the date (`Tue Dec 08 2026`), no time of day. Comma separator, dot decimals (`12.3`). Surplus and Battery all 0; Grid 117-4294 W; SOC 10-12.3. Format conflicts with L2 and the readings CSV (`;`, comma decimals, BOM).
- Decided 2026-12-09 (implement): chart columns = legend name + unit (`Grid (W)`, `Surplus (W)`, `Battery (W)`, `SOC (%)`, ...); DST days = real rows for the local day; `index.php` gets no icon.
- Chart export data source: operator answered "new server endpoint". Implemented differently: the existing `analytics.php?ajax=explorer` (full local day window) feeds the CSV, built in the browser from the same series builders as the chart (`exchangeNetPoints`, `splitSignedNet`, `hpNetInjectionXy`). **Operator confirmed 2026-12-09: keep `ajax=explorer`** (no dedicated endpoint).
- **Close held 2026-12-09** (`close phase`): operator chose hold. A32 stays `coding` until the autumn DST test and the BE90/Sofie smoke are confirmed. Last DoD docs audit runs at real close, not now.
- **Implemented 2026-12-09 (operator `implement`), not run:** seconds dropped from on-screen labels. `DD/MM/YYYY HH:MM`: `index.php` peak/gas/water/WanOS timestamps and footer `Last poll`; `marstek/index.php` cycle table and pack restart (was ISO). Time-only `HH:MM`: `index.php` header `Last poll` badge and "Page loaded at" tooltip; `marstek/index.php` chart axis and tooltip (was `HH:mm:ss`). Unchanged by decision: system-log CSV (`index.php`) and readings CSV (`settings.php`).
- **Scope additions 2026-12-09, code written, not run:**
  - Gas/water card (`analytics.php`): own window via `ajax=utility`, same toolbar as the Grid (chips, arrows, Reset view = calendar day, window label; source in tooltip). Does not touch the Grid chart. Chip word is **1 day** since A33.
  - Gas rate: `gw_counter_to_rate_spread_points` spreads each counter step over the time since the previous step; flat counter holds no rate; gap over 15 min or counter decrease = null. Live 2 h pulse (`gw_live_rate_series`) still uses the instantaneous rate, so its spikes remain. Decision open.
  - Date-time display: `DD/MM/YYYY HH:MM` 24h via `chart_datetime.js` (`hpFmtDateTime`) on `index.php`, `analytics.php`, `weather.php` (window labels, tooltips, weather range label). Storage and CSV timestamps unchanged.
- Chart export filename: PROVISIONAL `energy_day_<PLANT>_YYYYMMDD.csv` (not confirmed by operator).
- Chart CSV icons shipped on Analytics explorer, gas/water card, Weather explorer and Virtual best-day. Not added (operator scope): `marstek/index.php`, `summary.php` period charts, Analytics compare charts, `index.php`.
- DST 25 h day: windows over 24 h use 5-min only (`hp_explorer_five_min_only`), so that day exports at 5-min resolution.

- L5 fallback (`site_title`, default `Energy Dashboard`): decided 2026-12-09 - non-alphanumeric runs become `-` (`Energy-Dashboard`).

### DoD (for implement)

- [x] `app_settings` key + Settings field with L4 validation (A20 Unlock flow) - code written 2026-12-09, not run (no PHP on the PC)
- [x] `readings_csv` column 1 = `YYYY-MM-DD HH:MM:SS` (19 columns); Plant ID in filename; BOM, `;` delimiter, comma decimals unchanged - code written, not run
- [x] Analytics explorer chart day CSV icon + export (see Open after kickoff for deviations) - code written, not run
- [x] Chart CSV icon on Weather explorer (`weather.php`) and Virtual best-day (`topn.php`, `#bestdayCsvBtn`) - code written 2026-12-09, not run; shared helper `chart_csv.js`
- [x] Scope decided 2026-12-09: no CSV icon on `marstek/index.php`, `summary.php` period charts, or Analytics compare charts (operator)
- [x] Gas/water rate card (`analytics.php`, `#utility-explorer-card`): own range chips + arrows + Reset view + window label (same toolbar as the Grid) + own window (`ajax=utility`, does not touch the Grid chart); P1 gas rate spread over counter steps (`gw_counter_to_rate_spread_points`) to stop hourly-update spikes; CSV icon (`#utilityCsvBtn`, full local day of window end, shown meter only; `gas_day_<PLANT>_YYYYMMDD.csv` / `water_day_...`, names provisional) - code written 2026-12-09, not run
- [~] Autumn repeated-hour rows keep file order; tested on an autumn-DST sample - **WAIVED by operator 2026-12-09** (test not run). Untested risk: two rows share one local timestamp in the autumn fall-back hour (L6). Recorded in `architecture.md`.
- [x] Product docs (`architecture.md`) match shipped behaviour - audited 2026-12-09 (A32 CSV, DST risk note, seconds-drop labels, chart CSV icons)
- [x] Operator smoke on BE90 and Sofie - **OK, operator 2026-12-09**
- [x] `close phase` - executed 2026-12-09 (operator waived the DST item)

---

## A33 - Phases viewframe energy lines + window snap

**Status:** Done (closed 2026-12-14). Kickoff locked 2026-12-14. Code written 2026-12-14.  
**Placement:** Parallel (operator 2026-12-14). Letter A. See [`pipeline.md`](pipeline.md).  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) (analytics explorer window + Phases lines).  

**Shipped summary:** Power-chart preset snap (15 min–24 h floor; 7 d midnight-to-midnight); chip word `1 day`; Phases energy sentences (trapezoid kWh + SOC body). SOC per-sample 1 pp rule was **superseded by A33b** before A33 close. Gas/water and weather keep end-at-now except the shared `1 day` chip.

Triage / kickoff answers stay in the verbatim inbox (2026-12-14).

### Locks (kickoff 2026-12-14)

| # | Lock |
|---|---|
| L1 | Analytics top chart gets the snapped preset windows and the range text. Energy lines exist only while Phases is selected. Preset id stays `today` (bookmarks unchanged). `hpFmtDateTime` stays `DD/MM/YYYY HH:MM`; A33 range text is a separate formatter. Amended 2026-12-14: the chip word `1 day` is shared (see L2). |
| L2 | Chip label `Today` becomes `1 day` everywhere `hp_explorer_chart_presets()` is shown: power chart, gas/water card, and `weather.php`. Reset view on the power chart and the gas/water card still loads the calendar day; both tooltips read `1 day 00:00-23:59`. Weather Reset has no tooltip. Index `Today's Yield` / `Solar Generated Today` stay. Amended 2026-12-14 (operator: same word on weather and gas/water). |
| L3 | A click on 15 min, 1 h, 2 h, 6 h, or 24 h snaps the loaded window. Raw end is now, raw start is end minus the preset length. Floor both ends to the local quarter (15 min) or the local hour (the others). Length is unchanged because each preset is a whole number of those steps. Example: 07:56 and 1 h becomes 06:00-07:00. 24 h at 14/12 07:56 becomes 13/12 07:00 through 14/12 07:00. Minutes after the last full boundary are not in the chart. |
| L4 | A click on 7 d: raw end is now, raw start is 7 days earlier. Start becomes local midnight of the raw start's date. End becomes local midnight of the raw end's date, exclusive. Now 14/12 07:54 loads 07/12 00:00 through 14/12 00:00. Samples at or after that end midnight are out, so today after midnight is not in the chart. |
| L5 | `1 day` keeps today's calendar-day window (local 00:00 through 23:59:59, existing day bounds). Any full calendar-day window, including a panned day, prints as `DD/MM/YYYY` with no clock. |
| L6 | Toolbar range text, all four views. Same text is reused inside each Phases line. Same calendar day that is not a full day: `DD/MM/YYYY HH:MM -> HH:MM`. Crosses midnight: `DD/MM/YYYY HH:MM -> DD/MM/YYYY HH:MM`. A midnight-to-midnight 7-day window: `DD/MM/YYYY -> DD/MM/YYYY`. Full calendar day: L5. |
| L7 | Drag-zoom and pan use the real minutes. kWh uses that exact visible span. Same-day text still drops the end date (`14/12/2026 06:17 -> 06:49`). A forward pan may end at now. Pan still shifts by the current span; it does not re-floor. The preset word is omitted when that pill is off. A preset click still replaces the window (existing refetch clears the drag-zoom). |
| L8 | One line per checked series, under the Phases checkbox row, checkbox order. Skip unchecked series and skip Battery or SOC when that control is hidden. Lines refresh on preset, pan, zoom, and checkbox toggle. Pattern: `{Name}, {range}, {chip}, {body}`. Chip text matches the button (`15 min`, `1 h`, `2 h`, `6 h`, `24 h`, `1 day`, `7 d`) and is omitted when the pill is off. Names match the checkboxes (`Grid total`, `L1`, `L2`, `L3`, `Battery`, `SOC`, `Home`, `Solar`, `Surplus`). |
| L9 | kWh is a trapezoid of the visible watt polyline, clipped to the visible range. A missing sample breaks the line; that gap adds nothing. No segment is drawn across a null. One decimal, comma, space before the unit (`5,0 kWh`, `2,5 kWh`). Both sides zero: `0 kWh`. |
| L10 | Grid total, L1, L2, L3: above 0 is withdrawn, below 0 is injected. Battery: above 0 is charged, below 0 is discharged. Surplus is already injection only: `injected`. Home and Solar count only positive watts; a negative sample adds nothing. Home body word is `used`. Solar body word is `generated`. Both sides non-zero: `{a} X - {b} Y = {winner} Z`, winner is the larger raw total. Equal and non-zero: `= net 0 kWh`. One side only: no equation and no word Total. |
| L11 | SOC is percent, not kWh. Sum sample-to-sample rises and falls. Do not count the starting percent. Ignore a step whose absolute change is smaller than 1 percentage point. A slow ramp of 0.4 point steps that totals several points therefore counts as nothing. Both sides: `charged 20% - discharged 50% = discharged 30%`. Equal and non-zero: `= net 0%`. Both zero: `0%`. One decimal comma, drop a trailing `,0`, no space before `%`. **Superseded by A33b** (same-sign runs + same polyline as chart). |
| L12 | Compare the raw totals, then format. A net that rounds to `0,0` still uses the winning side's word when the raw totals differ. |
| L13 | Out of scope: snapping or range-text rules on the gas/water card and `weather.php` (those windows stay rolling; only the chip word changed), index live chart, meter-register kWh, changing `hpFmtDateTime`. Amended 2026-12-14. |

### DoD (close-out 2026-12-14)

- [x] L1–L13 (except L11 → **A33b**) shipped; snap helpers checked 2026-12-14; `php -l` clean on this machine's PHP 8.2.36 for touched PHP
- [x] Product docs updated 2026-12-14 (`architecture.md`, `roadmap.md`)
- [x] `close phase` for **A33** 2026-12-14 (operator: A33 closed; SOC follow-up is **A33b**)

---

## A33b - bugfix: Phases SOC energy line (same-sign runs)

**Status:** Done (closed 2026-12-14). Kickoff locked 2026-12-14. `implement` 2026-12-14.  
**Placement:** Parallel under letter A. See [`pipeline.md`](pipeline.md).  
**Size:** S  
**Product:** [`docs/architecture.md`](../architecture.md) (analytics Phases SOC line).

**Shipped summary:** Phases SOC sentence uses same-sign run totals on the finite chart polyline (`hpSocRunTotals` in `chart_phases_series.js?v=a33b`); no 1 pp floor. Supersedes A33 L11. Watt kWh lines unchanged. Delivery locks L1–L7 and kickoff Q1 stay below for archive.

### Locks (kickoff 2026-12-14)

| # | Lock |
|---|---|
| L1 | SOC only. Grid / L1–L3 / Battery / Home / Solar / Surplus kWh math and sentence shape stay as A33 L9–L10 / L12. |
| L2 | Replace A33 L11 per-sample 1 pp gate. SOC totals = **same-sign run** sums: consecutive sample-to-sample deltas of the same sign accumulate into one run; a sign flip or end of the clipped polyline ends the run. Do not add the starting percent as a charge. |
| L3 | Walk the **same finite `{x,y}` polyline** the Phases SOC series uses for Apex (null / non-finite y omitted, time order preserved), clipped to the visible `[startMs, endMs]` the energy lines already use. Chart and SOC sentence share that path. |
| L4 | Sentence body and formatting stay A33: `charged X - discharged Y = {winner} Z` / one side only / `net 0%` / `0%`; one decimal comma, drop trailing `,0`, no space before `%`. Compare raw totals then format (A33 L12). |
| L5 | After L2–L3, on a contiguous visible path, `charged - discharged` equals last SOC minus first SOC on that polyline (modulo float). Day-3-scale descents count in full as discharge runs. |
| L6 | Out of scope: Battery W ↔ SOC % cross-check via pack kWh, index live chart, changing Apex gap rendering beyond sharing the finite series for totals, gas/water / weather. |
| L7 | **No 1 pp floor** on samples or on finished runs (operator 2026-12-14). Count every same-sign run. |

### Kickoff Q&A

| # | Answer |
|---|---|
| Q1 | No 1% floor is needed — locked as L7. |

### DoD (close-out 2026-12-14)

- [x] Q1 answered and locked (L7) before code
- [x] `hpSocRunTotals` rewritten: finite polyline + same-sign runs; no 1 pp floor; script cache `?v=a33b`
- [x] Architecture / roadmap Phases SOC wording match shipped behaviour
- [x] Operator closed phase 2026-12-14 (`close A33b`)
- [x] `close phase` executed 2026-12-14

---

## A34 — Standby consumption page (phase 1: total house standby)

**Status:** open (triaged 2026-12-16). Sequence #2 after **B2f** (operator reorder 2026-12-16). No kickoff yet.  
**Size:** M  
**Placement:** [`pipeline.md`](pipeline.md) Sequence #2. Phase 2 (WanOS accounted + unknown) → **W4** in [`phaseW-wanos.md`](phaseW-wanos.md) (Depends on **A34**).  
**Related (not merge):** **B2g** soak baseline uses the same statistic shape for sauna budget planning — definition SoT for the durable page is **A34**.

### Verbatim (2026-12-16, operator)

> lets revisit the wanos-import: is it a good idea to drop the allowlist and just allow all devices from wanos be imported into homepower - with that distinction that there is a checkbox which sais which sensors to show on the dashboard  
> goal being: analyse standby consumption - in wanos there are several power-meters (P1 and shelly devices) which monitor different devices in the house - I want a page where the standby consumption is calculated/measured (probably during the night, give insight) - where the power form those devices is then subtracted, leaving a consumption of yet-unknown devices  
> does this fit for homepower or does this better fit into wanos?

> that list (below) is ok - but when someone wakes and brews a coffie, a load of 1,5kW will be visible for a short time: that must be not counted - how to do this? is median enough for this?  
> - Window: 01:00–05:00 local  
> - Per night: median of 1‑min H in that window  
> - Across nights: mean of those nightly medians (e.g. last 20 nights)  
> - Result: one number S in watts ≈ continuous standby power  
> 1: ok  
> 2: answer Q above, then propose  
> 3: W  
> 4: yes, house consumption  
> split into 2 phases: first is gather data for standby consumption - reliably info is only available after at least 7 nights + build a phase for this, - then 2nd phase: import more sensors from wanos, extent the new page with this to get a list of all the standby's and the resulting unknown

> Qualifying night rule: ok  
> Outlier-night drop: include in v1  
> new page: standby coonsumption  
> triage

### Triage locks (operator 2026-12-16; refine at kickoff)

| # | Lock |
|---|---|
| T1 | New page: **Standby consumption** (Homepower). Not a WanOS page. |
| T2 | Phase 1 only: total house standby from Homepower warehouse. No WanOS circuit import / allowlist change in **A34**. |
| T3 | House load \(H(t)\) = solar + P1 grid − battery (charge positive); without battery: solar + P1. Never night grid alone. |
| T4 | Idle window: **01:00–05:00** local. |
| T5 | Per qualifying night: **median** of 1-min \(H\) in the window (rejects short spikes e.g. coffee). |
| T6 | Across nights: **mean of nightly medians** (propose last **20** qualifying nights; exact N at kickoff). Headline unit: **W** (\(S\)). |
| T7 | Qualifying night: ≥ **80%** of expected 1-min slots present in the window (~192/240). |
| T8 | Trusted baseline: publish \(S\) as reliable only after ≥ **7** qualifying nights (after outlier drop). Before that: warming-up / need N more nights. |
| T9 | **Outlier-night drop in v1:** exclude a night from the multi-night mean when its median is an outlier vs the other qualifying nights. Exact rule at kickoff (proposal: drop if nightly median > **1.5×** the median of the other nights' medians in the rolling set; show dropped nights on the page). |
| T10 | Short coffee / brief loads: median is enough; no per-sample spike filter required in v1. |
| T11 | Phase 2 → **W4** (WanOS power catalog + accounted list + unknown residual on this page). Not warehouse-clone of all WanOS devices. |

### Out of scope (A34)

- WanOS bridge catalog / Shelly timeseries warehouse import
- Unknown residual / per-circuit standby list (**W4**)
- Reusing PAC night/shoulder gates for the idle window
- Changing **B2g** product code (pointer only)

### Open for kickoff

- Route / filename (`standby.php` vs other) and nav placement
- Rolling window length (20 vs other) and outlier multiplier / MAD alternative
- Whether to persist nightly medians in SQLite or compute on read from `readings`
- Chart / table chrome on the new page (beyond headline \(S\))

No product code until `kickoff A34` + `implement`.

---

## A35 — Notifications (`notifier.py`)

**Status:** open (Parallel). Re-triaged 2026-12-16 from mislabeled Homepower **Ops7**.  
**Size:** M  
**Placement:** [`pipeline.md`](pipeline.md) Parallel. Affinity **A** (yield / plant monitoring).  
**Product pointer:** [`docs/roadmap.md`](../roadmap.md) Phase 3.

### Verbatim (2026-12-16, operator)

> ok, re-triage: this is not an ops phase (confirm) and has nothing to do with the wanos ops 7

(Prior misplaced Parallel row labeled **Ops7** + “new Pi” while pointing at `notifier.py`.)

### Confirm (locked)

| # | Lock |
|---|---|
| T1 | **Not** an Ops phase. No Homepower **Ops7** id for this work. |
| T2 | **Unrelated** to WanOS/WLW **Ops7** (fresh main Pi). Do not couple cutover, Pi host, or co-tenancy to this item. |
| T3 | Scope remains roadmap Phase 3: `notifier.py` + Synology DSM Notification Center (and/or local SMTP) — MWh milestone tracker, inverter fault alerter (offline in peak daylight), monthly summary vs PVGIS on the 1st. |

### Open for kickoff

- Channel details (DSM only vs SMTP vs both)
- Schedule / Task Scheduler cadence
- Which plant counters define “lifetime yield” for MWh boundaries

No product code until `kickoff A35` + `implement`.

---

## Out of scope (until re-triaged)

- Portal ingest (**P1-P3**)
- Restoring the old slow Top 10 AJAX query as-is
- Finding which historic importer wrote the `:00` clones (purge is enough if Means re-import clean)
- Extra envelope despike after staging purge (re-triage if bumps remain)
- A29 **P4** (self-host CDN scripts) / **P5** (straight curves / display downsample) — re-triage if still heavy after P0–P3/P6
