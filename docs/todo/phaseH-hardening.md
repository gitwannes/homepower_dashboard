<!-- --- file: docs/todo/phaseH-hardening.md --- -->
# Phase H — Operational & Settings Hardening

**Status:** **H1** / **H2** / **H3** Done (2026-12-04) — move this file offline when convenient  
**Last updated:** 2026-12-04 (**H3** close-out / Last DoD)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · `settings.php` · `site_settings.php` · `integration_probes.py` · `sunnyportal_pull.py` · `logger.py` · `marstek/poller.py` · `marstek/watchdog.sh` · `backup/power_db_backup.sh`

---

## Affinity

Operational reliability, configuration/probe boundary safety, error diagnostics, and host/gateway resilience across PHP + Python scripts. Keeps closed feature tracks (**A**, **P**) ready for offline archive.

---

## Sequence (this letter)

| Id | Status | Size | What |
|---|---|---|---|
| **H1** | Done 2026-12-01 | S–M | bugfix: Settings Save 60s probe timeout + PHP/JS error boundary |
| **H2** | Done 2026-12-03 | M | Two DSM minute Tasks: logger `-poll` + `watchdog.sh ensure` (no boot poller; exit 3 / `-v`) |
| **H3** | Done 2026-12-04 | M | bugfix: poller survive SQLite lock + file heartbeat; Ops5 weekly `marstek_raw` |

---

## Verbatim inbox

### 2026-12-04 — close H3

> close phase

**H3** closed. Last DoD docs audit completed. Product SoT: [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · [`docs/power-notes.md`](../power-notes.md) · [`README.md`](../../README.md). **Operator:** you can move `docs/todo/phaseH-hardening.md` out of the repo into offline archive when convenient (H letter fully Done).

### 2026-12-04 — H3 kickoff locks

> 1A
> 2D: weekly
> 3 both (i'll sync)
> 4 now

Locked **Q1=A**, **Q2=D** (raw weekly on **W**), **Q3** both hosts, **Q4** Sequence #1.

### 2026-12-04 — triage & kickoff H3 (poller lock + backup)

> triage & kickoff
> options 1+2
> for power_db_backup.sh: to keep the daily backup: can we backup on a copy of the file so that the real DB is not impacted - if not: raise timeouts (to how long?) - other options?

**Placement:** **H3**, letter **H**, Sequence **#1** (`bugfix:`).

### 2026-12-03 — close H2

> close H2

**H2** closed. Product SoT: [`docs/deploy.md`](../deploy.md) · [`docs/architecture.md`](../architecture.md).

### 2026-12-03 — patch: ensure exit 3 on recovery

> patch

`ensure` exits **3** after successful start/restart (DSM abnormal mail); **0** healthy/no-op; **1**/**2** hard fail / bad args.

### 2026-12-03 — patch: -v to stderr

> patch

`vlog` → stderr so `$(find_*_pids)` no longer swallows verbose lines.

### 2026-12-03 — watchdog -v timing

> implement now

Implemented `-v` / `--verbose` on `marstek/watchdog.sh`.

### 2026-12-03 — two scheduled tasks only

> we'll have just the 2 scheduled tasks: 1 every minute for logger; and 1 every minute for the watchdog - change docs

Locked **Q2=B** (watchdog-only cold start; no boot `poller.py` Task) and **Q3** both hosts.

### 2026-12-01 — close H1

> close H1

**H1** closed.

### 2026-12-01 — H2 triage

**Placement confirmed 2026-12-01:** `logger.py -poll` every **1 minute**; `marstek/poller.py` daemon via watchdog; `marstek/watchdog.sh ensure` every **1 minute**.

---

## H1 — Settings Save probe timeout & PHP/JS error boundary (Done)

**Status:** Done 2026-12-01  
**Canonical product reference:** [`docs/architecture.md`](../architecture.md) (§ Settings — `Save` and `Save probes (A15 / H1)`)

### Shipped summary

Selective parallel Save probes, bounded Sunny Portal / parent deadlines, Throwable JSON safety, inactive unlock Save.

### Definition of Done (H1)

- [x] Last DoD docs audit completed on close.

---

## H2 — Logger + Marstek poller process model (Done)

**Status:** Done 2026-12-03  
**Product home:** [`docs/deploy.md`](../deploy.md) · [`docs/architecture.md`](../architecture.md) § Marstek observe / Watchdog

### Shipped summary

- **No** process integrate; **no** boot `poller.py` Task; watchdog `ensure` cold-starts.
- Exit **3** on recover; `-v` timings; both hosts.

### Definition of Done (H2)

- [x] Last DoD docs audit completed on close.

---

## H3 — Marstek poller survive SQLite lock + heartbeat decoupling (Done)

**Status:** Done 2026-12-04  
**Size:** M  
**Product home:** [`docs/architecture.md`](../architecture.md) § Marstek observe / Ops5 · [`docs/deploy.md`](../deploy.md)

### Incident (one-line)

2026-12-04 ~04:16: Ops5 `.backup` → poller `database is locked` fatal → watchdog `watchdog_start_clear_lock` exit 3.

### Locked decisions (delivery record)

| Id | Lock |
|---|---|
| **Q1=A** | Health SoT = `marstek/poller.heartbeat` (not `app_settings`) |
| **Q2=D** | Ops5 **D**/**M** warehouse only; **`marstek_raw` on Sunday W** (revises B L10/Q1.1) |
| **Q3** | be90 + sofie (operator sync) |
| **Q4** | Sequence #1 at kickoff |

### Shipped summary

- Poller soft-fails SQLite locked/busy; Modbus loop continues.
- Watchdog / `/marstek` / Settings Marstek probe use heartbeat **file**.
- Ops5: **D**/**M** = `meter_history.db`; **W** + `marstek_raw.db` when present.

### Definition of Done (H3)

- [x] Kickoff Q1–Q4 locked  
- [x] Poller soft-fail + file heartbeat + Ops5 weekly raw  
- [x] Product docs: `architecture.md`, `deploy.md`, `power-notes.md`, `roadmap.md`, `README.md`  
- [x] Operator close (`close phase` 2026-12-04)  
- [x] Last DoD docs audit: `architecture.md`, `deploy.md`, `power-notes.md`, `roadmap.md`, `README.md`, `pipeline.md`, this file  
