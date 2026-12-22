<!-- --- file: docs/todo/phaseH-hardening.md --- -->
# Phase H — Operational & Settings Hardening

**Status:** **H1**–**H5** / **H8** Done; **H6** / **H7** Parallel open  
**Last updated:** 2026-12-22 (**H8** Done; smoke BE90 + Sofie OK)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · [`docs/power-notes.md`](../power-notes.md) · `marstek/poller.py` · `marstek/watchdog.sh` · `backup/power_db_backup.sh` · `settings.php` · `find_lan_devices.py`

---

## Affinity

Operational reliability, configuration/probe boundary safety, error diagnostics, and host/gateway resilience across PHP + Python scripts.

---

## Closed sequence (this letter)

| Id | Status | Size | What |
|---|---|---|---|
| **H1** | Done 2026-12-01 | S–M | bugfix: Settings Save 60s probe timeout + PHP/JS error boundary |
| **H2** | Done 2026-12-03 | M | Two DSM minute Tasks: logger `-poll` + `watchdog.sh ensure` (no boot poller; exit 3 / `-v`) |
| **H3** | Done 2026-12-04 | M | bugfix: poller survive SQLite lock + file heartbeat; Ops5 weekly `marstek_raw` |
| **H4** | Done 2026-12-04 | M | bugfix: throttle live_json 20s + Ops5 30min ceiling + timings/`-v`/log |
| **H5** | Done 2026-12-15 | M | Settings LAN Find P1 / Marstek / WebBox; auto IP rewrite when unreachable |
| **H8** | Done 2026-12-22 | S–M | bugfix: poller heartbeat daemon thread; watchdog start-grace; leftover heartbeat cleared; no second poller on SIGKILL survivor |

## Parallel

| Id | Status | Size | What |
|---|---|---|---|
| **H6** | open | TBD | Logging approach for future features (how we log across the system; not Marstek-only). Triage only; size TBD at kickoff |
| **H7** | open | TBD | bugfix: index hero formula consistency (Solar + Grid - Battery = Home). Size TBD at kickoff |

---

## Verbatim inbox

### 2026-12-22 — close H8

> close H8

**H8** closed. Smoke: BE90 + Sofie `watchdog.sh status` `health=ok`; heartbeat age 0–2 s; last restart = H8 deploy `manual_start` 2026-12-21 ~08:54. Product SoT: [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md).

### 2026-12-21 — H8 triage + kickoff (BE90 poller stale-heartbeat storm)

> @C:\data\git\homepower_dashboard\marstek\poller.be90.log check logs for tonight, what is wrong?

> triage this as bugfix phase, then kickoff

**Placement (operator 2026-12-21):** **H8**. Letter **H** (Operational hardening; same family as Done **H2** / **H3** / **H4**). Sequence **#1**, ahead of **A36**. New phase, not a reopen of **H3**, not folded into **B2f**. Size TBD until locks.

Related, not this phase unless kickoff folds them in: **B2f** already owns watchdog failsafe revert on poller death; overnight log also has one `shutdown: revert failed (Unexpected PDU FC=0x3)` at 06:14:29.

### 2026-12-09 — H7 triage (hero formula consistency)

> I want this formula in the UI to always be consistent - triage this check & fix in another phase

**Placement:** **H7** (bugfix, Operational hardening). Letter set by operator: next free H id after **H6**. Sequence row after **B2h** (operator answer; ahead of **Ops7**). Scope: one item (operator answer). Not **B2f** (operator asked for another phase).

**Verified context (triage only, not root cause):**
- Hero formula lives in `index.php` (`home = max(0, solar + grid - battery)`, battery signed charge + / discharge -). Same formula in `logger.py` and `marstek/poller.py`. Shipped as **B1c2** (Done) in [`phaseB-battery.md`](phaseB-battery.md).
- Screenshot 2026-12-07 14:02:03 poll: solar 646 W, grid -2034 W, battery +258 W; formula residual -1646 W; Home clamped to 0 W. Not consistent with the balance.
- Screenshot 2026-12-07 13:57:02 poll: solar 746, grid -622, battery -1541, Home 1665 W (balances). Home-feed share bar shows Solar 45% + Battery 93% = 138%.

**Open for kickoff (not decided here):** what "always consistent" means for a negative residual (clamp, flag, or show the residual), whether the cause is sample timing vs stale grid/solar vs sign/scale, and the share-bar fix (`hp_home_feed_shares_w` not yet read). No product code until `kickoff H7` + `implement`.


### 2026-12-09 — H6 triage (future logging approach)

> triage a phase item for checking how we will log in the future

**Placement:** **H6** (Operational hardening, operator choice). Sequence row placed directly after **B2g** (operator answer "after B2g"; this puts it ahead of **B2h**; confirm if you meant after **B2h**). Size TBD. Scope is how logging works across the system, not only the Marstek poller and watchdog. Kickoff locks the approach. No product code until `kickoff H6` + `implement`.

Related context (not H6 scope): the B2f.7 logging decisions for `poller.log` are in [`phaseB-battery.md`](phaseB-battery.md) §6k. Unbounded growth is accepted for now; H6 owns the long-term answer.

### 2026-12-07 — H5 triage (device LAN detect)

> when P1 meter is offline, in settings: run P1 detection and when found: allow P1 IP to be changed to this
> 	also detection like P1 for marstek & webbox?

This is the output for the 'Sofie' plant - we need P1 meter with ID 314C475A30353734333137323430 -- we also need to select the correct one if both get a new IP address
[ OK ] #1 Found P1 Meter (HWE-P1) at 192.168.0.252 [matches Settings p1_ip]
       * Endpoint      : http://192.168.0.252/api/v1/data
       * Dongle S/N    : 5c2faf1b784a (FW 6.0503)
       * Smart Meter   : Fluvius 253967035_D | DSMR v50 | ID 3153414733323030323733303533
       * Wi-Fi         : klepkens (100%)
       * Active Power  : 125 W
[ OK ] #2 Found P1 Meter (HWE-P1) at 192.168.0.254 [NEW IP - Settings still has 192.168.0.252]
       * Endpoint      : http://192.168.0.254/api/v1/data
       * Dongle S/N    : 5c2faf0065bc (FW 6.0503)
       * Smart Meter   : LGF5E360 | DSMR v50 | ID 314C475A30353734333137323430
       * Wi-Fi         : klepkens (100%)
       * Active Power  : 3270 W

**Placement:** **H5** (Settings / probe affinity). Parallel. Shipped 2026-12-15 — product SoT: [`architecture.md`](../architecture.md) Settings · [`power-notes.md`](../power-notes.md).

### 2026-12-04 — close H4

> close phase

**H4** closed. Smoke: Sofie ~39 s (139 MiB); BE90/DS723 ~654 s (866 MiB). Product SoT: [`architecture.md`](../architecture.md) · [`deploy.md`](../deploy.md) · [`power-notes.md`](../power-notes.md) · [`README.md`](../../README.md).

### 2026-12-04 — H4 locks / implement / log file

> sorry, don't want C - do implement E / Q2 20s / Q6 yes  
> implement  
> is there a log for backups? if not: add it power_db_backup.log

See **H4** shipped summary.

### 2026-12-04 — close H3

> close phase

**H3** closed (file heartbeat + weekly raw).

### 2026-12-03 — close H2 / 2026-12-01 — close H1

**H2** / **H1** closed earlier; product SoT in architecture / deploy.

---

## H1 — Settings Save probe timeout & PHP/JS error boundary (Done)

**Status:** Done 2026-12-01  
**Product:** [`docs/architecture.md`](../architecture.md) § Settings Save probes  

### Shipped summary

Selective parallel Save probes, bounded portal/parent deadlines, Throwable JSON safety, inactive unlock Save.

---

## H2 — Logger + Marstek poller process model (Done)

**Status:** Done 2026-12-03  
**Product:** [`docs/deploy.md`](../deploy.md) · [`docs/architecture.md`](../architecture.md) § Marstek observe / Watchdog  

### Shipped summary

Two minute Tasks only; no boot poller; `ensure` exit 3 on recover; `-v` timings.

---

## H3 — Marstek poller survive SQLite lock + heartbeat decoupling (Done)

**Status:** Done 2026-12-04  
**Product:** [`docs/architecture.md`](../architecture.md) § Marstek observe / Ops5 · [`docs/deploy.md`](../deploy.md)

### Shipped summary

- Poller soft-fails locked/busy; health SoT = `marstek/poller.heartbeat`.
- Ops5: **D**/**M** warehouse only; **W** + `marstek_raw`.

---

## H4 — Ops5 `.backup` thrash vs poller warehouse writes (Done)

**Status:** Done 2026-12-04  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) § Marstek observe / Ops5 · [`docs/deploy.md`](../deploy.md) · [`docs/power-notes.md`](../power-notes.md)

### Shipped summary

- Poller: `LIVE_WAREHOUSE_SEC=20` + on-change for `marstek_live_json` / `marstek_link_ok`.
- Ops5: begin/end/elapsed; 30 min warehouse `.backup` ceiling; `-v`; `power_db_backup.log`.
- Smoke: Sofie **39 s** (~139 MiB); DS723 **654 s** (~866 MiB).

### Definition of Done (H4)

- [x] Kickoff locks + implement  
- [x] Product docs + README  
- [x] Operator smoke both hosts  
- [x] Last DoD docs audit (`close phase` 2026-12-04)  

---

## H5 — Settings LAN Find (P1 / Marstek / WebBox) (Done)

**Status:** Done 2026-12-15  
**Size:** M  
**Product:** [`docs/architecture.md`](../architecture.md) Settings · [`docs/power-notes.md`](../power-notes.md) · README (`find_lan_devices.py`)

### Shipped summary

- `find_lan_devices.py`: one local `/24` sweep; CLI `-p1` / `-marstek` / `-webbox` / `-all` (bare = usage); HWE-P1 only; Marstek configured-IP via poller when Modbus held; WebBox uses Settings password from DB.
- Settings: **Find** (Unlock) fills IP; **Save settings** (Devices header or page bottom) probes. `p1_unique_id` stamped on Find/pick (read-only field); IP Save only when changed.
- Auto on Settings load: unreachable configured IP → rewrite when definitive + warn modal + re-probe / `*_active`.
- `find_p1.py` removed (unused).

### Smoke (operator)

- DS723 CLI: P1 / Marstek (`via poller`) / WebBox OK after filter + poller fallback.
- Settings Find: ID stored on Find; same-IP path needs no Save.

### Definition of Done (H5)

- [x] Kickoff locks + `implement`  
- [x] `find_lan_devices.py` + Settings Find UI + auto-on-load  
- [x] Product docs + README  
- [x] Operator smoke (DS723; `close phase` 2026-12-15)  
- [x] Last DoD docs audit (`close phase` 2026-12-15)  

**Note:** Letter H is **not** fully Done (**H6** / **H7** still open) — keep this file in-repo until those close; do not archive the whole phase file yet.

---

## H8 — bugfix: BE90 poller stale-heartbeat kill loop (Done)

**Status:** Done 2026-12-22  
**Product:** [`docs/architecture.md`](../architecture.md) § Marstek observe / Watchdog · [`docs/deploy.md`](../deploy.md)

### Shipped summary

- Poller writes `poller.heartbeat` at lock acquire and from a daemon thread every **5 s**, so a warehouse wait cannot age the file past the **30 s** watchdog gate.
- Watchdog: **30 s** start-grace on a young lock pid; leftover heartbeat cleared after a successful kill; no second poller while a SIGKILL survivor lives.
- H3 sqlite soft-fail and B2f failsafe unchanged. Heartbeat **5 s** / stale **30 s** / sqlite timeout **30 s** unchanged.

### Smoke (operator 2026-12-22)

- BE90 + Sofie `watchdog.sh status`: `health=ok`, heartbeat age **0–2 s**, last restart = H8 `manual_start` 2026-12-21 ~08:54.
- Overnight 2026-12-21/22 logs: no `stale_hb` storm. BE90 sqlite locked/busy soft-fails only.

### Locks (operator confirmed 2026-12-21)

| Id | Lock |
|---|---|
| **K1** | Success: poller stays up through 04:00 Ops5, including day-1 **D+M**. Watchdog kills only a poller that is actually not looping. |
| **K2** | Fix and smoke **both** BE90 and Sofie. |
| **K3** | In scope: stale_hb storm; SIGKILL survivors; leftover `poller.heartbeat` after `ensure` kill; 06:14 PDU revert fail; sqlite locked/busy soft-fail lines. |
| **K4** | Keep `HEARTBEAT_SEC=5`, `STALE_SEC=30`, sqlite connect `timeout=30`. |
| **K5** | **H8** edited `poller.py` / `watchdog.sh`. **B2f** stayed Sequence after **H8**. |
| **K6** | Locked without Sofie overnight log and without `power_db_backup.log`. |
| **K7** | sqlite locked/busy soft-fail stays **H3**: log and continue. |
| **K8** | PDU revert fail: keep **B2f** failsafe. No new Modbus fix. |
| **K9** | Do **not** start a second poller while a SIGKILL survivor PID is still alive. |

### Definition of Done (H8)

- [x] Triage + kickoff locks K1–K9
- [x] `implement`
- [x] Product docs + README pointer via architecture/deploy
- [x] Operator smoke BE90 and Sofie (K2) 2026-12-22
- [x] Last DoD docs audit (`close phase` 2026-12-22)
