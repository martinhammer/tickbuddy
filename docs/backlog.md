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
- 2026-12-03 · Goals in Tickdroid (editor, progress rings, the goal tile and chart line in per-track stats), Tickcli and TickLLMe, reading `goals` in stats; progress in 64-bit types (`Long`/`Double`, `int64`).
- 2026-12-03 · More than one goal per track in the UI ("at least 3 Great and at most 1 Bad"); the tables allow it, `POST /api/goals` refuses a second (`goalExists`) for now.
- 2026-12-06 · Combined goals ("at most 15 cups per week AND at most 3 per day"): several goals on one track, each with its own period, state and goal streak. A combined result and streak, or OR, would be a goal group on top. Clients already read an AND group correctly as its parts; an OR group must be hidden from older clients behind an opt-in parameter, as `includeAllTypes` does for track types.
- 2026-12-03 · A goal line in Analytics charts, once every type has its own chart (O12).
- 2026-12-03 · Goals counted "since the last entry" (tickdroid issue 71); further Number aggregates (latest reading, change per period); skipped days (O10).
- 2026-12-05 · Rolling windows, behind their own capability flag: only as a new per-version field, absent meaning calendar, so existing goals keep their results and streaks; never switch existing goals over. (N-day calendar blocks shipped with goals, spec rows 29 to 36.)
- 2026-12-06 · Goals on set days ("every Tuesday and Thursday", "the first Wednesday of the month"), only if wanted: reverses the 1–2 Dec decision that nothing is due. One new `period.type` holding an RFC 5545 recurrence rule anchored on `since` (as Nextcloud Calendar uses), not one type per pattern; each due day a one-day period, a new state for days that aren't due, the next due day in stats, §5.5's gap rule counting only due days.
- 2026-12-05 · The Loop import's goal mapping: nothing blocks it (writes goals in §6.8's shape, same checks). Lossy: Loop's "every k days" and "x in y days" map to N-day goals, but Loop's windows roll and ours are blocks from the start date, so past results can differ; rolling windows becoming calendar weeks/months, skips (O10), and a daily measurable habit becoming an `average` day goal (no entry = skipped, where Loop counts 0). Allowing `sum` on a day goal would fix the last one without breaking anything (refused today).
- 2026-12-05 · The web shows every goal as this release's `calendar` and `fixed` pairs. When another period type or pair (or unit, comparison, aggregate) lands, it must show a goal it doesn't know read-only, as `mobile_instructions.md` asks of the clients, and evaluate `StatsService::goalStats`' value read-back for the new type.
