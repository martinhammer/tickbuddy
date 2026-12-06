# Backlog

Open work for this project, including where it deviates from the shared skills
(the `nextcloud` plugin and `~/Code/claude-config/skills`). Not loaded at session
start. One line per item: date, the skill it concerns, what to do.

## Deviations from shared skills
- 2026-11-27 · vue-frontend · `PrivateToggle.vue` sets `aria-pressed` on a button whose name changes ("Show / Hide private tracks"), so a screen reader announces "Hide private tracks, pressed". Drop `aria-pressed` and keep the changing name (the eye icon shows the state).
- 2026-11-24 · eslint-v9-migration · Still on `@nextcloud/eslint-config` 8 with `.eslintrc.cjs`, base `@nextcloud` config with a custom parser. Migrate to v9 (flat config).

## Known gaps / future work

Surfaced while writing the mobile companion app integration guide (`mobile_instructions.md`):

Counter increments merging across devices, once a gap here, are done: `POST /api/ticks/increment` (signed delta, flag `counterIncrement`). Note that a timestamp alone would never have fixed it: two devices pushing the same absolute value are both wrong, so last-write-wins just picks one.

- **No sync delta endpoint.** The API has no `modifiedAt`, ETag, or `since=` parameter. Clients (especially the Android app) must poll full ranges and reconcile locally. If mobile sync UX proves clunky, consider adding a lightweight "changed since X" endpoint. Note this needs **more than a `modified_at` column**: because storage is sparse (untoggling/zeroing deletes the row), a `since=` query over live rows would never surface deletions. A real fix needs tombstones (soft-delete + `deleted_at`) or a separate change log, plus the timestamp/version column. Notes have the same gap (no `modified_at`, deletions are deleted rows), so a delta endpoint must cover them too. Exposed via the `syncDelta` capability flag when it lands.

Goals, later (spec `tickbuddy-goals` §13):
- 2026-12-03 · Goals in Tickdroid (editor, progress rings), Tickcli and TickLLMe, reading `goals` in stats; progress in 64-bit types (`Long`/`Double`, `int64`).
- 2026-12-03 · More than one goal per track in the UI ("at least 3 Great and at most 1 Bad"); the API and tables already allow it, `POST /api/goals` refuses a second for now.
- 2026-12-03 · A goal line in Analytics charts, once every type has its own chart (O12).
- 2026-12-03 · Goals counted "since the last entry" (tickdroid issue 71); N-day periods (O1); further Number aggregates (latest reading, change per period); skipped days (O10).
- 2026-12-03 · The Loop import's goal mapping.
- 2026-12-05 · The web shows every goal as calendar. When a second period type (or unit, comparison, aggregate) lands, it must show a goal it doesn't know read-only, as `mobile_instructions.md` asks of the clients, and evaluate `StatsService::goalStats`' value read-back for the new type.
