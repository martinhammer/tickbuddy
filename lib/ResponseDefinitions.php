<?php

declare(strict_types=1);

namespace OCA\Tickbuddy;

/**
 * Every error answer of the app's controllers. `reason` is one of the values in
 * OCA\Tickbuddy\Service\ErrorReason; a plain string, so a new value stays additive.
 *
 * @psalm-type TickbuddyError = array{
 *     message: string,
 *     reason: string,
 * }
 *
 * One option of a Choice track: `value` is its place, what a day stores.
 *
 * @psalm-type TickbuddyTrackOption = array{
 *     value: int,
 *     label: string,
 * }
 *
 * A goal's period: `type` "calendar" (weeks, months and 1 day), "fixed"
 * (days; a 1-day goal may be either, evaluated alike) or "untilMet" (any unit:
 * each period ends the day the goal is met, expected within `count` units, and
 * the next one starts the day after); clients show any other type and unit
 * pair read-only. `unit` "day", "week" or "month", `count` 1
 * to 99 (a day's may be left out on writes, meaning 1).
 *
 * @psalm-type TickbuddyGoalPeriod = array{
 *     type: string,
 *     unit: string,
 *     count: int,
 * }
 *
 * One version of a goal. `comparison` is "atLeast", "atMost", "exactly" or
 * "between"; `value` a count, a Counter value or a Number's decimal (the
 * lower end for between), `value2` between's upper end. `aggregate` ("sum",
 * "average") only on a Number, `options` (places, ascending) only on a
 * Choice, null elsewhere. `until` is the first day it no longer applies,
 * null while current.
 *
 * @psalm-type TickbuddyGoalVersion = array{
 *     id: int,
 *     goalId: int,
 *     comparison: string,
 *     value: int|float,
 *     value2: int|float|null,
 *     aggregate: ?string,
 *     period: TickbuddyGoalPeriod,
 *     options: ?list<int>,
 *     since: string,
 *     until: ?string,
 * }
 *
 * A goal with every version, oldest first.
 *
 * @psalm-type TickbuddyGoal = array{
 *     id: int,
 *     trackId: int,
 *     versions: list<TickbuddyGoalVersion>,
 * }
 *
 * A track. `type` is "boolean", "counter", "number" or "choice" (and maybe
 * more later). A Number's `unit` ("" when none), `decimalPlaces` and
 * `allowNegative`, and a Choice's `options` and `orderedScale`, are null on
 * every other type.
 *
 * @psalm-type TickbuddyTrack = array{
 *     id: int,
 *     name: string,
 *     type: string,
 *     sortOrder: int,
 *     private: bool,
 *     archivedAt: ?string,
 *     publicLinkCount: int,
 *     unit: ?string,
 *     decimalPlaces: ?int,
 *     allowNegative: ?bool,
 *     options: ?list<TickbuddyTrackOption>,
 *     orderedScale: ?bool,
 *     goal: ?TickbuddyGoalVersion,
 * }
 *
 * A public link. `permission` is "tick" or "view"; `allowedDays` one of
 * Editable days' values; `lastUsedAt` Unix seconds, null until first called.
 * The token appears only inside `url`.
 *
 * @psalm-type TickbuddyPublicLink = array{
 *     id: int,
 *     trackId: int,
 *     name: string,
 *     permission: string,
 *     allowedDays: string,
 *     url: string,
 *     lastUsedAt: ?int,
 * }
 *
 * A day's value: a Counter's count, 1 for Yes/No, a Number's value (a
 * decimal, or a whole number written without a point), a Choice's place.
 *
 * @psalm-type TickbuddyTick = array{
 *     id: int,
 *     trackId: int,
 *     date: string,
 *     value: int|float,
 * }
 *
 * @psalm-type TickbuddyTickBounds = array{
 *     trackId: int,
 *     oldest: string,
 *     newest: string,
 * }
 *
 * @psalm-type TickbuddyNoteBounds = array{
 *     trackId: int,
 *     oldest: string,
 *     newest: string,
 * }
 *
 * @psalm-type TickbuddyNote = array{
 *     trackId: int,
 *     date: string,
 *     text: string,
 * }
 *
 * What a View only public link answers
 *
 * @psalm-type TickbuddyPingView = array{
 *     ticks: list<TickbuddyTick>,
 *     notes?: list<TickbuddyNote>,
 * }
 *
 * @psalm-type TickbuddyRun = array{
 *     isStreak: bool,
 *     length: int,
 *     from: string,
 *     to: string,
 * }
 *
 * @psalm-type TickbuddyGoalVersionStats = array{
 *     id: int,
 *     periodsMet: int,
 *     periodsEvaluated: int,
 * }
 *
 * @psalm-type TickbuddyGoalPeriodDates = array{
 *     from: string,
 *     to: string,
 * }
 *
 * How a goal stands. `versionId` is the version of the open period, the one
 * holding the end day; with none (the goal ended), it and `period`,
 * `progress`, `state`, `remaining`, `daysLeft` and `current` are null.
 * `neededAtDayStart` is whether the goal needed a tick today as the day
 * began, whatever today's tick: false with no current version, an end day
 * other than today, or an archived track.
 * `state` is "onTrack", "neededToday", "met", "cantBeMet", "atLimit",
 * "overLimit", "noEntries" or "inProgress", and on an "untilMet" goal also
 * "overdue" or "reachedLate"; there `period.to` is the expected last day,
 * which can be before the end day. Goal streaks and breaks count periods.
 * Progress can exceed 32 bits.
 *
 * @psalm-type TickbuddyGoalStats = array{
 *     goalId: int,
 *     versionId: ?int,
 *     period: ?TickbuddyGoalPeriodDates,
 *     progress: int|float|null,
 *     state: ?string,
 *     remaining: int|float|null,
 *     daysLeft: ?int,
 *     neededAtDayStart: bool,
 *     current: ?TickbuddyRun,
 *     longestStreak: ?TickbuddyRun,
 *     periodsMet: int,
 *     periodsEvaluated: int,
 *     versions: list<TickbuddyGoalVersionStats>,
 * }
 *
 * One track's stats. On a Number or Choice track every day with an entry
 * counts 1, and `maxValue`/`minValue` are the highest and lowest entry (null
 * without one, and always null on a Choice that isn't an ordered scale).
 *
 * @psalm-type TickbuddyStats = array{
 *     trackId: int,
 *     total: int,
 *     weeklyMean: float,
 *     last7: int,
 *     previous7: int,
 *     peak7: int,
 *     current: ?TickbuddyRun,
 *     upToYesterday: bool,
 *     longestStreak: ?TickbuddyRun,
 *     longestBreak: ?TickbuddyRun,
 *     firstTick: ?string,
 *     lastTick: ?string,
 *     maxValue: int|float|null,
 *     minValue: int|float|null,
 *     runs?: list<TickbuddyRun>,
 *     goals: list<TickbuddyGoalStats>,
 * }
 *
 * @psalm-type TickbuddyImportResult = array{
 *     tracks: int,
 *     ticks: int,
 *     notes: int,
 *     goals?: int,
 * }
 *
 * @psalm-type TickbuddyExport = array{
 *     version: int,
 *     exportedAt: string,
 *     tracks: list<array<string, mixed>>,
 *     ticks: list<array<string, mixed>>,
 *     notes?: list<array<string, mixed>>,
 *     goals?: list<array<string, mixed>>,
 * }
 *
 * @psalm-type TickbuddyPreferences = array{
 *     journalLayoutDesktop: string,
 *     journalLayoutMobile: string,
 *     showPrivateDesktop: bool,
 *     showPrivateMobile: bool,
 *     editableDaysDesktop: string,
 *     editableDaysMobile: string,
 *     goalFilterDesktop: string,
 *     goalFilterMobile: string,
 *     firstDayOfWeek: int,
 * }
 *
 * @psalm-suppress UnusedClass
 */
class ResponseDefinitions {
}
