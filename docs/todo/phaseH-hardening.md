<!-- --- file: docs/todo/phaseH-hardening.md --- -->
# Phase H — Operational & Settings Hardening

**Status:** **H1** Done (2026-12-01); **H2** open (triaged 2026-12-01)  
**Last updated:** 2026-12-01 (**H1** close-out / Last DoD; **H2** triaged)  
**Product pointers:** [`docs/architecture.md`](../architecture.md) · [`docs/deploy.md`](../deploy.md) · `settings.php` · `site_settings.php` · `integration_probes.py` · `sunnyportal_pull.py` · `logger.py` · `marstek/poller.py` · `marstek/watchdog.sh`

---

## Affinity

Operational reliability, configuration/probe boundary safety, error diagnostics, and host/gateway resilience across PHP + Python scripts. Keeps closed feature tracks (**A**, **P**) ready for offline archive.

---

## Sequence (this letter)

| Id | Status | Size | What |
|---|---|---|---|
| **H1** | Done 2026-12-01 | S–M | bugfix: Settings Save 60s probe timeout + PHP/JS error boundary |
| **H2** | open | M | Logger + Marstek poller process model: integrate; ensure boot + stay-running (watchdog) |

---

## Verbatim inbox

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

## H2 — Logger + Marstek poller process model (boot + watchdog)

**Status:** open (triaged)  
**Size:** M  
**Prereqs:** None for kickoff (as-shipped: `logger.py -poll` 1-min Task; `marstek/poller.py` boot daemon; `marstek/watchdog.sh ensure` 1-min — see [`docs/deploy.md`](../deploy.md))

### Scope (placement only — lock at kickoff)

- Whether / how to **integrate** the 1-min logger Task with the Marstek 1 s poller + watchdog model
- Confirm **boot** start and **stay-running** (watchdog) for the chosen process layout
- Not a duplicate of **B1** (observe already shipped poller/watchdog); this is process-supervision / possible unify with logger

### Placement (locked 2026-12-01 — operator “all ok”)

1. Name mapping: as-shipped (`logger` 1-min; Marstek `poller` 1 s + `watchdog` 1-min).
2. Track: **H2** (not Ops / not B).
3. Sequence: **#1** ahead of **B1d**.

### Open questions (for `kickoff H2`)

- Integrate how: fold minute logger into poller daemon vs shared supervisor vs leave two processes and only harden docs/tasks?
- Boot: DSM “Triggered at boot” only, or also watchdog-only cold start?
- Hosts in scope: both `be90` and `sofie`?
