# --- file: helpers/README.md ---
# Helpers (local only — not in git)

Sync tooling stays on the PC under `helpers/` (gitignored). It is **not** deployed to Synology.

## Local files

| File | Role |
|---|---|
| `p1-sync.ps1` | Robocopy `/E` (copy/update, **no purge**) — reads `p1-sync.config.json` |
| `p1-sync.bat` | Windows launcher |
| `p1-sync.config.json` | Source + per-target path / excludes / optional `source_subdir` |
| `README.md` | This file |

## Usage

```text
.\p1-sync.bat test be90 verbose
.\p1-sync.bat test onedrive verbose
.\p1-sync.bat run be90 sofie
```

## Per-target behaviour (config)

| Target | What gets mirrored |
|---|---|
| Synology (`be90` / `sofie`) | App runtime files; **`helpers/` excluded** |
| `onedrive` | **`helpers/` only** (`source_subdir`) — sync-tool backup, not the PHP/Python app |

Shared excludes: `.env*`, `*.db*` (all SQLite + sidecars), `poller.log` / `poller.lock` / `poller.heartbeat` (never push), `probe_discharge.heartbeat` / `probe_hold.heartbeat` (never push), `poller.*.log` / `power_db_backup.*.log` (per-target pulled copies, never push), `.gitignore`, `LICENSE`, `*.md`, `docs/`, etc.

## Safety

Uses robocopy **`/E`**, not `/MIR`. Destination-only files (runtime DBs, locks, logs, host artifacts) are **never deleted**. Preview with `test` before `run` if unsure what will copy.

## Runtime pull (Synology `run` only)

Before the PC → NAS push, `run` copies NAS → PC (gitignored locally). One copy per target, so `be90` and `sofie` never overwrite each other:

- `marstek/poller.log` → `marstek/poller.<target>.log` (e.g. `poller.sofie.log`)
- `backup/power_db_backup.log` → `backup/power_db_backup.<target>.log`

The old shared `marstek/poller.log` is no longer refreshed by `run`; it is left in place and not deleted.

(`poller.lock` / `poller.heartbeat` / `probe_discharge.heartbeat` / `probe_hold.heartbeat` stay NAS-only — excluded from push and `*EXTRA` noise, never pulled.)

Skipped for `onedrive` (`source_subdir`). `test` only prints `would pull`.
