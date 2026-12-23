# --- file: docs/power-notes.md ---
# Power notes (operator cheat sheet)

Dense warehouse map. Product detail: [`architecture.md`](architecture.md). Delivery backlog: [`todo/pipeline.md`](todo/pipeline.md).

**Last checked:** 2026-12-23 (B2j Hold; B2i: Marstek P1/CT drop detect; Homepower P1 Online is not proof the Marstek still has the meter)

---

## Hardware diagnostics (NAS CLI via `run_python.sh`)

```
/volume1/web/run_python.sh powertests.py
	probes configured P1, SMA, WebBox (ignores *_active flags)

/volume1/web/run_python.sh find_lan_devices.py -p1|-marstek|-webbox|-all [CIDR_OR_IP]
	one local /24 sweep; classify HWE-P1 only (:80), Marstek (:502 SOC / poller fallback), WebBox (RPC + password)
	bare invocation (no kind flag) prints usage and exits
	Settings UI Find / auto-IP rewrite use the same script (--stdin JSON)
```

---

## Scheduled DB backup (Ops5 / Ops9)

```
/volume1/web/backup/power_db_backup.sh
/volume1/web/backup/power_db_backup.sh -v
	DSM Task Scheduler daily 04:00 (separate from rollup -daily at 00:05)
	sqlite .backup -> plain zip
	D/M: meter_history.db only; W (Sunday): also marstek_raw.db when present (H3)
	writes /volume1/data/wlw_db_backup/power-db-D|W|M-YYYYMMDD-HHMMSS.zip
	prunes power-db-* only (D14 / W90 / M365); leaves wlw-db-* alone
	logs: begin/end/elapsed always; human sizes + zip % reduction; -v step timings (H4)
	file log: /volume1/web/backup/power_db_backup.log (tee; soft-rotate ~2 MiB)
	warehouse .backup max 30 min then fail (HP_BACKUP_WAREHOUSE_MAX_SEC)
	C2 via existing Hyper Backup of that folder (DS723); Sofie: offsite copy to S2
	restore: manual only (not A9 Settings encrypted download)
	DS723: Ops5 Done · Sofie: Ops9 Done (same job; offsite copy to S2)
```

---

## Historical import (once)

```
importer.py
importer.py -outerzip
	parses WebBox Mean archives from import_queue/
	writes staging only: sensorbox_history_5min, inverter_history_5min
	archives move to import_queue/processed/
	does not write history_5min

fluvius_import.py
	parses CSV from import_queue/fluvius/
	writes fluvius_interval (never-purged SoT)
	matching files move to import_queue/fluvius/processed/
	Settings EANs gate which rows are kept

sunnyportal_pull.py
	credentials from meter_history.db app_settings (Settings)
	writes sunnyportal_pv_5min on that same DB
	no switches -> usage
	-pullall / -lastdays -n N (1..366, includes today) / -probe
	does not write history_5min

rollup.py -consolidate
	reads sensorbox_history_5min, inverter_history_5min
	writes solar and weather columns into history_5min
	data_source: webbox_archive

sql_importer.py
	one-shot gap-fill into staging. Not in this repo any more. Do not reintroduce.

rollup.py -purge_webbox_plus4h
	A26: deletes +4h :00 Pac/rad clones from WebBox staging only
	then run -buildall (history_5min still holds old clones until rebuild)
```

---

## Nightly

```
rollup.py -daily
	1/ readings, last 2 local days -> history_5min (closed 5-minute buckets only)
	2/ sunnyportal_pv_5min empty-fill solar_power_w (same 2-day span)
	   -daily always prints step 2, including staging empty, with elapsed seconds
	2b/ Fluvius electricity quarter stitch for those calendar days (timed status line)
	3/ history_5min, last 3 local days -> daily_history
	   -daily also prints 3a Fluvius day overrides, 3b SQL upsert, 3c utility m3, 3d battery day volumes
	4/ full rewrite: monthly_history
	5/ full rewrite: top_periods
	6/ beat-update top_records when a day in that stitch span is a stricter extreme
	7/ A34/W4b standby_nightly: upsert closed 01:00-05:00 medians (lookback ~60 days; phase + generation skip)
	8/ W4/W4b standby circuits: G28 hi-res pull (per mapped meter, up to 9 closed nights) + residual recompute (~60 nights)
	-daily prints idx_hist5m_ts present/missing, always-on step seconds, and a total wall time
```

Today's closed 5-minute buckets land here. There is no `rollup.py -today`, no `importer.py -aggregate5min`, and no analytics "Generate today table".

Standby page `standby.php` reads `standby_nightly` plus W4 `standby_circuit_nightly` / `standby_residual_nightly` (no page-load recompute, no WanOS pull). Newest closed night and circuit residual appear after this `-daily` (~00:05). Residual sums only qualified standby meters; a thin meter marks the night incomplete and does not drop the 21-night count. A 01:00-05:00 sample with solar_power > 0 skips that house night and residual. On 3-phase P1, per-phase house and residual use the same 21-night rule; meter phase comes from Settings. Unknown meter phase counts in the total residual only. Settings power-meter Add / Save / Remove and battery/meter phase writes stay in config only; residual refresh waits for `-daily`. Optional CLI: `standby_nightly.py --ensure`. `-daily` date filters on `readings` / `history_5min` (Fluvius fall-out, gas/water, battery day volumes, peak-surge beat) bound the span with timestamp ranges so the timestamp indexes apply.

---

## Other parsers

```
rollup.py -purge_derived
	deletes: history_5min, daily_history, monthly_history,
	         clear_sky_envelopes, top_records, top_periods,
	         standby_nightly, standby_circuit_nightly, standby_residual_nightly
	runs VACUUM
	keeps: readings, sensorbox_history_5min, inverter_history_5min,
	       fluvius_interval, sunnyportal_pv_5min,
	       app_settings, expected_monthly, wanos_power_mappings

rollup.py -buildall
	1/ deletes history_5min, daily_history, monthly_history (no VACUUM)
	2/ readings, all rows -> history_5min
	   skip the open 5-minute slice
	3/ WebBox staging -> solar and weather on history_5min (-consolidate path)
	4/ sunnyportal_pv_5min -> empty solar_power_w only
	5/ fluvius_interval electricity quarters -> grid columns on history_5min
	   (1-in-3 quarter pattern; gas stays in fluvius_interval)
	6/ history_5min, all -> daily_history
	7/ daily_history, all -> monthly_history
	8/ history_5min, all -> clear_sky_envelopes
	9/ history_5min + daily_history -> top_records
	10/ daily_history + monthly_history -> top_periods
	then A34 standby_nightly + W4 circuit/residual
	rare; day chart empty until finished
	does not rescan import_queue/processed/ or fluvius/processed/
	does not write sunnyportal_pv_5min (pull script owns that table)

rollup.py -buildallsunnyportal
	empty-fill solar_power_w from sunnyportal_pv_5min only
	no wipe of history_5min; prints written / first / last

rollup.py -buildalltoprecords
	full rewrite of top_records only
```

---

## Tables

```
readings
	1-min from logger.py (live SoT). Never purged.
	P1 phase W on 3-phase payloads. SMA/WebBox PV phase W only when all three present.

sensorbox_history_5min
	WebBox Mean staging (every WebBox year). Never purged.

inverter_history_5min
	WebBox Mean staging (every WebBox year). Never purged.

fluvius_interval
	Fluvius CSV SoT. Never purged.
	Electricity 15-min, gas hour/day, monthly peak.

sunnyportal_pv_5min
	Sunny Portal / ennexOS PV staging. Never purged.
	Filled only by sunnyportal_pull.py.
	-buildall must not write this table.
	Empty-fill into history_5min.solar_power_w on -buildall / -daily.

history_5min
	Derived master (5-min).
	Sources: readings, WebBox staging, sunnyportal_pv_5min (empty solar),
	         Fluvius electricity quarters.
	grid_import_kwh / grid_export_kwh = published quarter kWh on :00/:15/:30/:45 only.

daily_history
	From history_5min.

monthly_history
	From daily_history.
	(no year table: years = substr(year_month, 1, 4) summed from monthly_history)

clear_sky_envelopes
	From history_5min.

top_periods
	Top-n graphs (days / months / years).
	From daily_history and monthly_history.
	Rebuilt by -buildall and -daily.

top_records
	All-time singles (topn.php solar/peak; weather.php wind/module/rad).
	Full rewrite: -buildall, -buildalltoprecords.
	Beat-update: -daily (stricter extreme in stitch span only).
	best_day_kwh
	peak_surge_w
	max_sun_hours
	best_self_consumption_kwh
	best_year_kwh
	max_wind_ms              (wind speed; weather.php Records)
	max_temp_c / min_temp_c  (ambient; warehouse; not on weather Records card)
	max_module_temp_c
	min_module_temp_c
	max_solar_radiation_wm2
	max_capacity_peak_kw / best_year_avg_capacity_peak_kw
	(conditional rows hide in UI when absent)

standby_nightly
	A34 derived house nights. Purged by -purge_derived.
	Rebuildable from readings.

wanos_power_mappings
	W4 config: G28 entity_id, show_dashboard, use_standby, phase. Not purged.

standby_circuit_nightly / standby_residual_nightly
	W4 derived circuit medians + residual. Purged by -purge_derived.
	Rebuild only nights still in WanOS 7-day hi-res.

app_settings
expected_monthly
	Config / PVGIS seed. Not timeseries sources. Stay across -purge_derived.
```

**Day-graph rule (5-min axis):** up to 2 missing slots between known points = draw (Fluvius 1-in-3), via linear bridge of grid W on the explorer/day chart only (`history_5min` stays sparse). More than 2 consecutive missing = gap, not zero.

**Analytics explorer (A29):** windows ≤24 h keep mixed 1-min/5-min (rule V); windows longer than 24 h (incl. 7d) chart from `history_5min` only. `ajax=range` is pan-bounds only and must not block the explorer fetch.

**Analytics power window (A33, code written, not closed):** 15 min, 1 h, 2 h, 6 h, and 24 h floor both ends to the local quarter or hour. 7 d is local midnight through local midnight, exclusive. The chip word is `1 day` (preset id `today`). Gas/water and weather use that word. Their other chips stay end-at-now. Drag-zoom and pan keep the real minutes.

---

## Full (re)build

```
0/ historical import (WebBox + Fluvius CSV + sunnyportal_pull -pullall) - once / when new archives arrive
1/ rollup.py -purge_derived          (optional hard reset + VACUUM)
2/ rollup.py -buildall
```

Run `fluvius_import.py` before `-buildall` when new CSVs sit in `import_queue/fluvius/`.
Run `sunnyportal_pull.py -pullall` (or `-lastdays`) before `-buildall` when staging needs a refresh.

---

## Fluvius

```
Shipped (P3):
	manual CSV -> fluvius_interval
	electricity quarters stitched into history_5min on -daily / -buildall
	gas stays in fluvius_interval (not on history_5min)
	UI Capacity peak: A12 Done (summary + top-n)
	UI historical gas / wind / weather: A11 Done; weather daily/monthly rollup cutover: A23 Done; weather All years: A25 Done; period avgs + Records: A27 Done

Still open:
	portal script for last-x-days pull
		assess: useful, or only to fill gaps when P1 could not read?
```

## Marstek P1 / CT (B2i)

Homepower P1 Online does not prove the Marstek still has the meter. Self Consumption needs the paired HomeWizard P1 (CT LED). After a drop: Marstek app shows P1 disconnected; Homepower can still import while the pack sits on Hold.

Ops checklist (prevention; not a proven trigger for 2026-12-22/23):

```
HomeWizard Local API on
P1 and Marstek on the same LAN
DHCP reservation / static IP for the P1
Marstek app: CT / HomeWizard P1 paired; CT LED on
After a Marstek power cycle: confirm CT LED and a short native discharge
If P1 readings vanish in the Marstek app: re-search HomeWizard P1 (FAQ: switch CT type, then search again)
Homepower banners: index + /marstek; times of earlier faults in system_logs (B2i WARN / SUCCESS)
```

## Marstek Hold (B2j)

`/marstek` mode Hold keeps AC power idle until a future Europe/Brussels time, or until De-hold. A timed Hold status line appends remaining time as `dd HH:MM left`. Proven write: RS485 enable, setpoints 0, force mode 0. Intent survives restart; poller death reverts Native for about one watchdog minute, then re-applies if still open. B2i detect is suppressed while Hold is active. An active B2i fault cancels Hold and disables the mode bar.

Detail: [`architecture.md`](architecture.md) § Marstek P1 / CT drop detect.

## SMA / Sunny Portal (ennexOS)

```
One portal: portal.sma.energy -> ennexos.sunnyportal.com
P2 closed as duplicate of P1.

sunnyportal_pull.py
	credentials: app_settings (Settings page)
	-pullall / -lastdays -n N / -probe
	staging: sunnyportal_pv_5min
	rollup empty-fills solar_power_w (new rows data_source sunnyportal)
	P1 Done 2026-10-28 (PV only). Non-PV channel map: re-triage after -probe
```
