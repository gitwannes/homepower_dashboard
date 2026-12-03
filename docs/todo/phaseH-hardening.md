<!-- --- file: docs/todo/phaseH-hardening.md --- -->
# Phase H — Operational & Settings Hardening

**Status:** **H1** / **H2** Done (2026-12-03) — move this file offline when convenient  
**Last updated:** 2026-12-03 (**H2** close-out / Last DoD)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · `settings.php` · `site_settings.php` · `integration_probes.py` · `sunnyportal_pull.py` · `logger.py` · `marstek/poller.py` · `marstek/watchdog.sh`

---

## Affinity

Operational reliability, configuration/probe boundary safety, error diagnostics, and host/gateway resilience across PHP + Python scripts. Keeps closed feature tracks (**A**, **P**) ready for offline archive.

---

## Sequence (this letter)

| Id | Status | Size | What |
|---|---|---|---|
| **H1** | Done 2026-12-01 | S–M | bugfix: Settings Save 60s probe timeout + PHP/JS error boundary |
| **H2** | Done 2026-12-03 | M | Two DSM minute Tasks: logger `-poll` + `watchdog.sh ensure` (no boot poller; exit 3 / `-v`) |

---

## Verbatim inbox

### 2026-12-03 — close H2

> close H2

**H2** closed. Last DoD docs audit completed. Product SoT: [`docs/deploy.md`](../deploy.md) · [`docs/architecture.md`](../architecture.md). **Operator:** you can move `docs/todo/phaseH-hardening.md` out of the repo into offline archive when convenient (H letter fully Done).

### 2026-12-03 — patch: ensure exit 3 on recovery

> patch

`ensure` exits **3** after successful start/restart (DSM abnormal mail); **0** healthy/no-op; **1**/**2** hard fail / bad args. Docs updated.

### 2026-12-03 — patch: -v to stderr

> patch

`vlog` → stderr so `$(find_*_pids)` no longer swallows verbose lines (false `watchdog_orphan_sweep` / `survived SIGKILL`).

### 2026-12-03 — watchdog -v timing

> implement now
> (prior: for troubleshooting, add a -v flag (verbose) that gives info on timing on each part of the script)

Implemented `-v` / `--verbose` on `marstek/watchdog.sh` (any arg order): per-step ms + `/proc` scan counts + `total`. Docs: `deploy.md` / `architecture.md`.

### 2026-12-03 — two scheduled tasks only

> we'll have just the 2 scheduled tasks: 1 every minute for logger; and 1 every minute for the watchdog - change docs

Locked **Q2=B** (watchdog-only cold start; no boot `poller.py` Task) and **Q3** both hosts. Updated [`docs/deploy.md`](../deploy.md), [`docs/architecture.md`](../architecture.md), and DSM headers in `marstek/watchdog.sh` / `marstek/poller.py`.

### 2026-12-03 — why boot if ensure exists?

> if rule 3 is there (every 1 min — marstek/watchdog.sh ensure) why is running poller.py at boot needed?

Answer recorded under Q2 fact: boot not required for stay-running; only faster cold start. Prefer **Q2=B** if dropping a Task.

### 2026-12-03 — H2 kickoff answers (partial)

> so the synology should have an additional scheduled task for "watchdog.sh ensure"?
> don't integrate unless this is way more efficient

Locked **Q1=C** (no integrate). Confirmed SoT: yes, `watchdog.sh ensure` is a separate every-1-min Task alongside logger `-poll` and boot `poller.py`. **Q2** / **Q3** still open.

### 2026-12-03 — kickoff H2

> kickoff H2

Kickoff started. Verified facts + Q1–Q4 recorded under **H2**. No locks until operator answers.

### 2026-12-01 — close H1

> close H1

**H1** closed. Last DoD docs audit completed across `docs/architecture.md`, `docs/power-notes.md`, `docs/roadmap.md`, `README.md`, `docs/todo/pipeline.md`, and this file. (`phaseH-hardening.md` stays in repo while **H2** is open.)

### 2026-12-01 — H2 triage

> triage
> poller runs every minute via scheduled task
> logger runs every second via watchdog
> can we integrate the two
> how do we make sure this runs at boot
> and stays running ('watchdog')?

**Placement confirmed 2026-12-01:** As-shipped names in [`docs/deploy.md`](../deploy.md) (operator wording was reversed): `logger.py -poll` = every **1 minute** Task Scheduler; `marstek/poller.py` = long-running **1 s** daemon (Triggered at **boot**); `marstek/watchdog.sh ensure` = every **1 minute** keep-alive. Track **H2**, Sequence **#1**.

### 2026-12-01 — H1 implement

> implement

Implemented **L1–L5** across `site_settings.php`, `settings.php`, `integration_probes.py`, `sunnyportal_pull.py`, and updated `docs/architecture.md`. Ready for NAS sync + `Sofie` smoke.

### 2026-12-01 — H1 kickoff Q1 & Q2 answers

> Q1 & Q2: both A

Locked **L5** (`Save settings` visible on Unlock whenever any filled integration is currently `Inactive`, even with zero field edits) and **L1** (untouched active integrations, including grandfathered missing `*_active` keys, skip probing and write/keep `*_active = '1'`).

### 2026-12-01 — Save non-JSON report (Sofie)

> ip of P1 is changed - I tried to change it in settings, but this:
> Save returned a non-JSON response.

### 2026-12-01 — triage + kickoff H1 (HAR + directory check)

> drwxrwxrwx+ 9 root root 4.0K Dec  1 16:59 /volume1/web/
>
> triage & kickoff a new phase for hardening

### 2026-12-01 — triage + kickoff selection

- Track / ID: **H1** in `docs/todo/phaseH-hardening.md`
- Sequence placement: **#1** with `bugfix: ` prefix
- Save probe strategy: only probe changed (or currently inactive) integrations on Save + cap Sunny Portal probe timeout (~8 s/step) + parallel probes
- Scope: **Settings Save hardening** (`save_hardening`)

---

## H1 — Settings Save probe timeout & PHP/JS error boundary (Done)

**Status:** **Done** 2026-12-01  
**Canonical product reference:** [`docs/architecture.md`](../architecture.md) (§ Settings — `Save` and `Save probes (A15 / H1)`)

### Shipped summary & delivery locks

- **Root cause:** Saving an edited LAN `p1_ip` re-probed every filled integration sequentially, including `sunnyportal_pull.login_and_token()` (`timeout=60` per HTTP step), stalling `60.0 s` until the upstream Nginx/gateway returned HTML `HTTP 500` (`Save returned a non-JSON response.`).
- **L1–L5 (shipped):**
  - **L1:** Unchanged active integrations (including grandfathered missing `*_active` rows) skip probing on Save and keep `*_active = '1'`; only changed or currently `Inactive` integrations are probed (`site_settings.php`).
  - **L2:** `probe_selected()` runs probes concurrently (`ThreadPoolExecutor`); `probe_sunnyportal()` bounds `login_and_token()` to `8.0 s` per step / `15.0 s` wall-clock while CLI bulk pulls keep `60.0 s` (`integration_probes.py`, `sunnyportal_pull.py`).
  - **L3:** `hp_run_integration_probes()` guards `proc_open()` and enforces a `25 s` parent deadline (`SIGKILL`); `settings.php` buffers `ajax=1` output and wraps boot + Save + `$pdo->beginTransaction()` in `try / catch (Throwable)` JSON handlers.
  - **L4:** Client `submitSave()` parses `response.text()` and includes `HTTP <status>` + sanitized text snippet on non-JSON replies (`settings.php`).
  - **L5:** Unlocking Settings shows **Save settings** immediately whenever `isDirty()` is true **or** any filled integration is `Inactive` (`settings.php`).
- **Companion tool:** `find_p1.py` documented in [`README.md`](../../README.md), [`docs/architecture.md`](../architecture.md), and [`docs/power-notes.md`](../power-notes.md).

### Out of scope (not included in H1)

- `logger.py` `/tmp/p1_logger.lock` relocation and P1 `HTTPError` status message differentiation.
- Host-level DSM IPv4-first DNS toggle on `Sofie` (operator DSM setting per **Ops8** in [`docs/deploy.md`](../deploy.md)).

### Definition of Done (H1)

- [x] Kickoff Q1–Q2 locked in this file.
- [x] `site_settings.php`: selective Save probes (`probe` vs `keep_active`) + `@proc_open` 25 s deadline.
- [x] `sunnyportal_pull.py` + `integration_probes.py`: bounded Sunny Portal probe timeouts (`8.0 s` step / `15.0 s` total) + parallel `ThreadPoolExecutor` probes.
- [x] `settings.php`: buffered `Throwable` / transaction JSON safety, HTTP status in JS Save error, and Unlock **Save settings** when any filled integration is `Inactive` (**L5**).
- [x] Operator sync + smoke confirmed (`close H1`).
- [x] Last DoD docs audit: `README.md`, `docs/architecture.md`, `docs/power-notes.md`, `docs/roadmap.md`, `docs/todo/pipeline.md`, and `docs/todo/phaseH-hardening.md`.

---

## H2 — Logger + Marstek poller process model (Done)

**Status:** Done 2026-12-03  
**Size:** M  
**Product home:** [`docs/deploy.md`](../deploy.md) (Task Scheduler) · [`docs/architecture.md`](../architecture.md) § Marstek observe / Watchdog

### Shipped summary

- **No** process integrate (Q1=C): keep `logger.py -poll` one-shot + `marstek/poller.py` daemon.
- **No** boot `poller.py` Task (Q2=B): `watchdog.sh ensure` cold-starts and keep-alives.
- **Hosts:** be90 + sofie; same two minute commands; prefer **same non-root** Task user (e.g. `wannes`).
- **Watchdog:** `-v` / `--verbose` (stderr timings); `ensure` exit **0** healthy/no-op, **3** recovered OK (DSM abnormal mail), **1**/**2** hard fail / bad args.
- Healthy ensure smoke on Sofie (~3.3 s) and DS723 (~1.3 s): `matched=2`, `heartbeat fresh … ok`.

### Definition of Done (H2)

- [x] Kickoff locks Q1–Q3 in this file.
- [x] Product docs: two-Task model, no boot poller, exit codes, `-v`, preferred Task user.
- [x] `marstek/watchdog.sh`: stderr verbose; exit 3 on successful recovery.
- [x] Operator smoke (`ensure -v` healthy path both hosts; recovery path exercised earlier).
- [x] Last DoD docs audit: `docs/architecture.md`, `docs/deploy.md`, `docs/roadmap.md`, `docs/todo/pipeline.md`, this file. (`README.md` / `power-notes.md` had no H2 drift.)
