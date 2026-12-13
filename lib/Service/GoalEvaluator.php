<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use OCA\Tickbuddy\ResponseDefinitions;

/**
 * How a goal reads a track's log: its periods, each finished period's result,
 * the open period's state, goal streaks and periods met. Pure, with no
 * mappers, so tests feed it arrays. This is the reference for every client
 * (the web, Tickdroid, Tickcli, TickLLMe), as {@see StatsService::summariseStreaks}
 * is for day streaks: clients read its answer and never work it out again.
 *
 * The rules:
 * - A version's periods are laid out by its period type, in {@see periodAt}
 *   alone. Calendar: N weeks or N months, anchored on the week (from the
 *   user's first day of the week) or month holding its `since`, counting in
 *   blocks of N from there; days before `since` inside the first period count.
 *   Fixed: blocks of N days from `since` itself. A 1-day goal may be either,
 *   and both lay it out the same: one day from `since`.
 * - A period belongs to a version when it starts before `until` (not counted)
 *   and on or before the end day E. It is finished when it ends before E and
 *   before `until` (it gets a result), open when it holds E while the version
 *   runs past E (it gets a state), and cut short otherwise (never evaluated).
 * - Yes/No counts ticked days; Choice days holding one of the chosen options;
 *   Counter and a Number `sum` add up values (no entry is 0); a Number
 *   `average` compares the sum with the value times the entries, never
 *   dividing, and a period without entries has no result.
 * - A stretch is a run of versions with the same period ({@see samePeriod}) and no whole
 *   calendar unit of the period (a day, a week from the first day of the
 *   week, a calendar month), whatever the count, between them that no version
 *   covers. Goal streaks and breaks are
 *   runs of met or missed results within a stretch, skipping periods without
 *   a result. The open period adds to the current goal streak (or starts one)
 *   once it is met; otherwise it changes nothing.
 * - The open period is `met` once its result holds whatever its open days
 *   bring, for any comparison ({@see openState}).
 * - Longest goal streak and periods met cover every version with the period
 *   of the version of the open period (else the last one), as {@see samePeriod} compares them.
 *
 * Dates are day numbers (days since 1970-01-01), as in StatsService.
 *
 * @psalm-import-type TickbuddyRun from ResponseDefinitions
 * @psalm-type GoalVersionData = array{
 *     id: int,
 *     comparison: string,
 *     value: int,
 *     value2: ?int,
 *     aggregate: ?string,
 *     periodType: string,
 *     unit: string,
 *     count: int,
 *     options: ?list<int>,
 *     since: string,
 *     until: ?string,
 * }
 * @psalm-type GoalEvaluation = array{
 *     versionId: ?int,
 *     period: ?array{from: string, to: string},
 *     progress: int|float|null,
 *     state: ?string,
 *     remaining: int|float|null,
 *     daysLeft: ?int,
 *     neededAtDayStart: bool,
 *     current: ?TickbuddyRun,
 *     longestStreak: ?TickbuddyRun,
 *     periodsMet: int,
 *     periodsEvaluated: int,
 *     versions: list<array{id: int, periodsMet: int, periodsEvaluated: int}>,
 * }
 */
final class GoalEvaluator {
	public const COMPARISONS = ['atLeast', 'atMost', 'exactly', 'between'];
	public const AGGREGATES = ['sum', 'average'];
	public const UNITS = ['day', 'week', 'month'];
	/** Weeks and months on the calendar, and 1 day */
	public const PERIOD_CALENDAR = 'calendar';
	/** Blocks of N days from `since`, aligned to nothing in the calendar; 1 day too */
	public const PERIOD_FIXED = 'fixed';
	public const PERIOD_TYPES = [self::PERIOD_CALENDAR, self::PERIOD_FIXED];

	public const STATE_ON_TRACK = 'onTrack';
	public const STATE_NEEDED_TODAY = 'neededToday';
	public const STATE_MET = 'met';
	public const STATE_CANT_BE_MET = 'cantBeMet';
	public const STATE_AT_LIMIT = 'atLimit';
	public const STATE_OVER_LIMIT = 'overLimit';
	public const STATE_NO_ENTRIES = 'noEntries';
	public const STATE_IN_PROGRESS = 'inProgress';

	private const SECONDS_PER_DAY = 86400;
	private const FINISHED = 'finished';
	private const OPEN = 'open';
	private const CUT = 'cut';

	/**
	 * One goal's entry in the stats answer, without its `goalId`.
	 *
	 * @param array<string, int> $values The track's values by date (any dates)
	 * @param list<GoalVersionData> $versions The goal's versions, oldest first
	 * @param string $end E, YYYY-MM-DD: the earliest of `to`, today and the archive day
	 * @param int $weekStart The user's first day of the week, 0 (Sunday) to 6
	 * @param string $trackType boolean, counter, number or choice
	 * @param ?int $decimalPlaces A Number's decimal places, to round an average
	 * @param bool $allowNegative Whether a Number track allows negative values now (its setting, not its stored values)
	 * @param ?string $today The real today, YYYY-MM-DD, when E is it and the track isn't archived; null otherwise, so `neededAtDayStart` is false
	 * @return GoalEvaluation
	 */
	public static function evaluate(array $values, array $versions, string $end, int $weekStart, string $trackType, ?int $decimalPlaces, bool $allowNegative, ?string $today = null): array {
		$endDay = self::day($end);
		/** @var array<int, int> $byDay */
		$byDay = [];
		foreach ($values as $date => $value) {
			$day = StatsService::dayNumber($date);
			if ($day !== null && $day <= $endDay) {
				$byDay[$day] = $value;
			}
		}
		$isNumber = $trackType === 'number';

		// Every version's periods, with a result for the finished ones
		/** @var list<list<array{start: int, last: int, status: string, met: ?bool}>> $periodsByVersion */
		$periodsByVersion = [];
		/** @var array<int, array{int, int}> $spans Version index => first day of its first period, last day of its last */
		$spans = [];
		$open = null;
		$openIndex = null;
		foreach ($versions as $i => $version) {
			$periods = [];
			foreach (self::periods($version, $endDay, $weekStart) as [$start, $last, $status]) {
				$met = null;
				if ($status === self::FINISHED) {
					[$p, $c] = self::measure($version, $trackType, $byDay, $start, $last);
					$met = self::result($version, $trackType, $p, $c);
				} elseif ($status === self::OPEN) {
					$open = ['start' => $start, 'last' => $last];
					$openIndex = $i;
				}
				$periods[] = ['start' => $start, 'last' => $last, 'status' => $status, 'met' => $met];
				$spans[$i] = [$spans[$i][0] ?? $start, $last];
			}
			$periodsByVersion[] = $periods;
		}

		// The reference version: the open period's, else the last one with a period, else the last
		$refIndex = $openIndex;
		if ($refIndex === null) {
			for ($i = count($versions) - 1; $i >= 0; $i--) {
				if ($periodsByVersion[$i] !== []) {
					$refIndex = $i;
					break;
				}
			}
		}
		$refIndex ??= count($versions) - 1;

		// The open period's state
		$entry = [
			'versionId' => null,
			'period' => null,
			'progress' => null,
			'state' => null,
			'remaining' => null,
			'daysLeft' => null,
			'neededAtDayStart' => false,
		];
		$openMet = false;
		if ($open !== null && $openIndex !== null) {
			$version = $versions[$openIndex];
			$state = self::openState($version, $trackType, $byDay, $open['start'], $open['last'], $endDay, $decimalPlaces, $allowNegative);
			$openMet = $state['state'] === self::STATE_MET;
			$entry = [
				'versionId' => $version['id'],
				'period' => ['from' => self::dateOf($open['start']), 'to' => self::dateOf($open['last'])],
				'progress' => $isNumber && $state['progress'] !== null ? NumberValue::toWire($state['progress']) : $state['progress'],
				'state' => $state['state'],
				'remaining' => $isNumber && $state['remaining'] !== null ? NumberValue::toWire($state['remaining']) : $state['remaining'],
				'daysLeft' => $state['daysLeft'],
				'neededAtDayStart' => $today !== null && $end === $today
					&& self::neededAtDayStart($version, $trackType, $byDay, $open['start'], $open['last'], $endDay),
			];
		}

		// Stretches: runs of versions with the same period and no whole day, week or month without a goal between them
		/** @var list<list<int>> $stretches Version indexes */
		$stretches = [];
		$previous = null;
		$previousLast = 0;
		foreach ($versions as $i => $version) {
			if (!isset($spans[$i])) {
				continue;
			}
			[$firstStart, $lastDay] = $spans[$i];
			if ($previous !== null && self::continues($versions[$previous], $previousLast, $version, $firstStart)) {
				$stretches[count($stretches) - 1][] = $i;
			} else {
				$stretches[] = [$i];
			}
			$previous = $i;
			$previousLast = $lastDay;
		}

		$ref = $versions[$refIndex] ?? null;
		$current = null;
		$longest = null;
		$periodsMet = 0;
		$periodsEvaluated = 0;
		foreach ($stretches as $stretch) {
			$first = $versions[$stretch[0]];
			$isRef = $ref !== null && self::samePeriod($first, $ref);
			$isCurrent = $openIndex !== null && in_array($openIndex, $stretch, true);
			if (!$isRef && !$isCurrent) {
				continue;
			}

			/** @var list<array{isStreak: bool, length: int, from: int, to: int}> $runs */
			$runs = [];
			foreach ($stretch as $i) {
				foreach ($periodsByVersion[$i] as $period) {
					if ($period['status'] !== self::FINISHED || $period['met'] === null) {
						continue;
					}
					if ($isRef) {
						$periodsEvaluated++;
						$periodsMet += $period['met'] ? 1 : 0;
					}
					$last = count($runs) - 1;
					if ($last >= 0 && $runs[$last]['isStreak'] === $period['met']) {
						$runs[$last]['length']++;
						$runs[$last]['to'] = $period['last'];
					} else {
						$runs[] = ['isStreak' => $period['met'], 'length' => 1, 'from' => $period['start'], 'to' => $period['last']];
					}
				}
			}

			if ($isCurrent) {
				// A met open period joins the goal streak; otherwise it changes nothing
				if ($openMet && $open !== null) {
					$last = count($runs) - 1;
					if ($last >= 0 && $runs[$last]['isStreak']) {
						$runs[$last]['length']++;
						$runs[$last]['to'] = $open['last'];
					} else {
						$runs[] = ['isStreak' => true, 'length' => 1, 'from' => $open['start'], 'to' => $open['last']];
					}
				}
				$current = $runs === [] ? null : self::run($runs[count($runs) - 1]);
			}
			if ($isRef) {
				// Strict > keeps the first of equally long goal streaks
				foreach ($runs as $run) {
					if ($run['isStreak'] && ($longest === null || $run['length'] > $longest['length'])) {
						$longest = $run;
					}
				}
			}
		}

		$perVersion = [];
		foreach ($versions as $i => $version) {
			$met = 0;
			$evaluated = 0;
			foreach ($periodsByVersion[$i] as $period) {
				if ($period['status'] === self::FINISHED && $period['met'] !== null) {
					$evaluated++;
					$met += $period['met'] ? 1 : 0;
				}
			}
			$perVersion[] = ['id' => $version['id'], 'periodsMet' => $met, 'periodsEvaluated' => $evaluated];
		}

		return $entry + [
			'current' => $current,
			'longestStreak' => $longest === null ? null : self::run($longest),
			'periodsMet' => $periodsMet,
			'periodsEvaluated' => $periodsEvaluated,
			'versions' => $perVersion,
		];
	}

	/**
	 * The first day of the week holding a day.
	 *
	 * @param int $weekStart 0 (Sunday) to 6 (Saturday)
	 */
	public static function weekStartOf(int $day, int $weekStart): int {
		return $day - ((self::weekday($day) - $weekStart + 7) % 7);
	}

	/**
	 * A version's periods up to the end day: [first day, last day, status].
	 *
	 * @param GoalVersionData $version
	 * @return \Generator<int, array{0: int, 1: int, 2: string}>
	 */
	private static function periods(array $version, int $endDay, int $weekStart): \Generator {
		$until = $version['until'] === null ? null : self::day($version['until']);
		for ($k = 0; ; $k++) {
			[$start, $last] = self::periodAt($version, $k, $weekStart);
			if ($start > $endDay || ($until !== null && $start >= $until)) {
				return;
			}
			if ($start <= $endDay && $endDay <= $last && ($until === null || $until > $endDay)) {
				$status = self::OPEN;
			} elseif ($last < $endDay && ($until === null || $last < $until)) {
				$status = self::FINISHED;
			} else {
				$status = self::CUT;
			}
			yield [$start, $last, $status];
		}
	}

	/**
	 * A version's k-th period (0 is the one holding `since`): [first day, last
	 * day]. The one place periods are laid out: another period type is
	 * another arm of the outer match.
	 *
	 * Calendar: the week (from $weekStart) or month holding `since`, then
	 * blocks of `count` units from there. Fixed, and calendar's 1 day: blocks
	 * of `count` days from `since` itself (GoalFields keeps fixed to days and
	 * calendar's days to 1).
	 *
	 * @param GoalVersionData $version
	 * @param int $weekStart 0 (Sunday) to 6 (Saturday)
	 * @return array{0: int, 1: int}
	 */
	private static function periodAt(array $version, int $k, int $weekStart): array {
		$since = self::day($version['since']);
		$count = $version['count'];
		return match ($version['periodType']) {
			self::PERIOD_CALENDAR, self::PERIOD_FIXED => match ($version['unit']) {
				'week' => [
					self::weekStartOf($since, $weekStart) + 7 * $count * $k,
					self::weekStartOf($since, $weekStart) + 7 * $count * ($k + 1) - 1,
				],
				'month' => [
					self::monthStart($since, $count * $k),
					self::monthStart($since, $count * ($k + 1)) - 1,
				],
				// Blocks of N days from `since` itself
				default => [$since + $count * $k, $since + $count * ($k + 1) - 1],
			},
		};
	}

	/**
	 * Whether two versions have the same period: type, unit and count, a
	 * 1-day fixed goal read as calendar first, as both lay out the same day.
	 *
	 * @param GoalVersionData $a
	 * @param GoalVersionData $b
	 */
	private static function samePeriod(array $a, array $b): bool {
		return self::periodKind($a) === self::periodKind($b) && $a['unit'] === $b['unit'] && $a['count'] === $b['count'];
	}

	/**
	 * A version's period type for comparing periods: a 1-day goal is calendar whichever it was saved as.
	 *
	 * @param GoalVersionData $version
	 */
	private static function periodKind(array $version): string {
		return $version['unit'] === 'day' && $version['count'] === 1 ? self::PERIOD_CALENDAR : $version['periodType'];
	}

	/**
	 * Whether the next version carries on the stretch of the previous one:
	 * the same period ({@see samePeriod}), and no whole calendar unit (day, week, month,
	 * whatever the count) between the last day of the previous one's periods
	 * and the first day of the next one's. Periods start on a unit's first
	 * day, so any day uncovered before the next one's first period is a
	 * whole unit or more.
	 *
	 * @param GoalVersionData $previous
	 * @param int $previousLast The last day of the previous version's last period
	 * @param GoalVersionData $next
	 * @param int $nextStart The first day of the next version's first period
	 */
	private static function continues(array $previous, int $previousLast, array $next, int $nextStart): bool {
		if (!self::samePeriod($previous, $next)) {
			return false;
		}
		return $nextStart <= $previousLast + 1;
	}

	/**
	 * A period's measure so far (days up to $last, which callers keep on or
	 * before E) and its number of entries: days counted, a sum, or a sum in
	 * thousandths for a Number.
	 *
	 * @param GoalVersionData $version
	 * @param array<int, int> $byDay
	 * @return array{0: int, 1: int}
	 */
	private static function measure(array $version, string $type, array $byDay, int $start, int $last): array {
		$measure = 0;
		$entries = 0;
		$options = $version['options'] ?? [];
		for ($day = $start; $day <= $last; $day++) {
			if (!isset($byDay[$day])) {
				continue;
			}
			$value = $byDay[$day];
			$entries++;
			if ($type === 'boolean') {
				$measure++;
			} elseif ($type === 'choice') {
				$measure += in_array($value, $options, true) ? 1 : 0;
			} else {
				$measure += $value;
			}
		}
		return [$measure, $entries];
	}

	/**
	 * A finished period's result: met, missed, or null (an average without entries).
	 *
	 * @param GoalVersionData $version
	 */
	private static function result(array $version, string $type, int $measure, int $entries): ?bool {
		$times = 1;
		if ($type === 'number' && $version['aggregate'] === 'average') {
			if ($entries === 0) {
				return null;
			}
			// Compared without dividing: sum against value times entries, in 64-bit integers
			$times = $entries;
		}
		$value = $version['value'] * $times;
		return match ($version['comparison']) {
			'atLeast' => $measure >= $value,
			'atMost' => $measure <= $value,
			'exactly' => $measure === $value,
			'between' => $value <= $measure && $measure <= ($version['value2'] ?? 0) * $times,
			default => false,
		};
	}

	/**
	 * The open period's state as of E. **Met when certain:** the state is
	 * `met` exactly when the result holds whatever the open days bring, for
	 * any comparison (spec tickbuddy-goals-met-when-certain §5.4). Clients rely
	 * on it: they show `met` as the period's result (Tickdroid's ring among
	 * them), so keep it agreeing with {@see result}.
	 *
	 * Days before E are closed. E is open until it has an entry (a Yes/No
	 * tick, any Choice option, any Number value), except on a Counter, where
	 * any amount can still be added; every day after E is open. `daysLeft`
	 * counts the open days. An open Yes/No or Choice day adds 0 or 1, a
	 * Counter day 0 or more, a Number day any value (below 0 only while the
	 * track allows negative values), and a Number day's value replaces the
	 * last. With no open day left, a Number period is settled.
	 *
	 * @param GoalVersionData $version
	 * @param array<int, int> $byDay Days on or before E only
	 * @param bool $allowNegative Whether the Number track allows negative values now
	 * @return array{state: string, progress: ?int, remaining: ?int, daysLeft: int}
	 */
	private static function openState(array $version, string $type, array $byDay, int $start, int $last, int $endDay, ?int $decimalPlaces, bool $allowNegative): array {
		[$p, $entries] = self::measure($version, $type, $byDay, $start, $endDay);
		$endOpen = $type === 'counter' || !isset($byDay[$endDay]);
		$daysLeft = $last - $endDay + ($endOpen ? 1 : 0);
		$settled = $daysLeft === 0;

		$comparison = $version['comparison'];
		$lo = $comparison === 'atMost' ? null : $version['value'];
		$hi = match ($comparison) {
			'atMost', 'exactly' => $version['value'],
			'between' => $version['value2'],
			default => null,
		};

		if ($type === 'number' && $version['aggregate'] === 'average') {
			if ($entries === 0) {
				return ['state' => self::STATE_NO_ENTRIES, 'progress' => null, 'remaining' => null, 'daysLeft' => $daysLeft];
			}
			$average = self::roundedAverage($p, $entries, $decimalPlaces ?? TrackService::DEFAULT_DECIMAL_PLACES);
			$state = self::STATE_IN_PROGRESS;
			if ($settled) {
				// Compared exactly, as the finished period's result is: never on the rounded average
				$state = match (true) {
					self::result($version, $type, $p, $entries) === true => self::STATE_MET,
					$lo !== null && $p < $lo * $entries => self::STATE_CANT_BE_MET,
					default => self::STATE_OVER_LIMIT,
				};
			}
			return ['state' => $state, 'progress' => $average, 'remaining' => null, 'daysLeft' => $daysLeft];
		}

		// The lowest and highest the measure can still end at; null is unbounded
		$isCount = $type === 'boolean' || $type === 'choice';
		if ($isCount) {
			[$min, $max] = [$p, $p + $daysLeft];
		} elseif ($settled) {
			[$min, $max] = [$p, $p];
		} else {
			[$min, $max] = [$type === 'number' && $allowNegative ? null : $p, null];
		}

		$state = static fn (string $state, ?int $remaining): array => ['state' => $state, 'progress' => $p, 'remaining' => $remaining, 'daysLeft' => $daysLeft];

		$lowerHolds = $lo === null || ($min !== null && $min >= $lo);
		$upperHolds = $hi === null || ($max !== null && $max <= $hi);
		if ($lowerHolds && $upperHolds) {
			return $state(self::STATE_MET, null);
		}

		if ($lo !== null && $p < $lo) {
			$needed = $lo - $p;
			if ($isCount) {
				if ($needed > $daysLeft) {
					return $state(self::STATE_CANT_BE_MET, $needed);
				}
				if ($needed === $daysLeft && $endOpen) {
					return $state(self::STATE_NEEDED_TODAY, $needed);
				}
				return $state(self::STATE_ON_TRACK, $needed);
			}
			if ($settled) {
				return $state(self::STATE_CANT_BE_MET, $needed);
			}
			// A total can take any amount in a day: needed on the last day only, never can't be met while it is open
			return $state($endDay === $last ? self::STATE_NEEDED_TODAY : self::STATE_ON_TRACK, $needed);
		}
		if ($hi === null) {
			// At or above "at least" on a Number total that a later negative value can still take under
			return $state(self::STATE_IN_PROGRESS, null);
		}
		if ($p < $hi) {
			return $state(self::STATE_ON_TRACK, $hi - $p);
		}
		return $state($p === $hi ? self::STATE_AT_LIMIT : self::STATE_OVER_LIMIT, null);
	}

	/**
	 * Whether the open period needed a tick on E as the day began: openState's
	 * `neededToday` rule with E's own entry left out, so a tick on E never
	 * changes it (the goal filter's "Needed today"). Never for an average.
	 *
	 * @param GoalVersionData $version
	 * @param array<int, int> $byDay Days on or before E only
	 */
	private static function neededAtDayStart(array $version, string $type, array $byDay, int $start, int $last, int $endDay): bool {
		if (($type === 'number' && $version['aggregate'] === 'average') || $version['comparison'] === 'atMost') {
			return false;
		}
		$lo = $version['value'];
		[$p] = $endDay > $start ? self::measure($version, $type, $byDay, $start, $endDay - 1) : [0, 0];
		if ($type === 'boolean' || $type === 'choice') {
			// E doesn't count yet: the days from E to the period's last, E included
			return $lo - $p === $last - $endDay + 1;
		}
		// A sum: needed on the period's last day only
		return $endDay === $last && $p < $lo;
	}

	/**
	 * A sum of thousandths over entries, as thousandths rounded to the decimal
	 * places half away from zero, as NumberValue rounds.
	 */
	private static function roundedAverage(int $sum, int $entries, int $decimalPlaces): int {
		$step = 10 ** (3 - $decimalPlaces);
		$divisor = $entries * $step;
		$steps = intdiv(2 * abs($sum) + $divisor, 2 * $divisor);
		return ($sum < 0 ? -$steps : $steps) * $step;
	}

	/**
	 * @param array{isStreak: bool, length: int, from: int, to: int} $run
	 * @return TickbuddyRun
	 */
	private static function run(array $run): array {
		return [
			'isStreak' => $run['isStreak'],
			'length' => $run['length'],
			'from' => self::dateOf($run['from']),
			'to' => self::dateOf($run['to']),
		];
	}

	/** 0 (Sunday) to 6 (Saturday); 1970-01-01 was a Thursday */
	private static function weekday(int $day): int {
		return (($day + 4) % 7 + 7) % 7;
	}

	/** Months since January 1970 of the month holding a day */
	private static function monthIndex(int $day): int {
		[$year, $month] = explode('-', self::dateOf($day));
		return ((int)$year - 1970) * 12 + (int)$month - 1;
	}

	/** The first day of the month $months after the one holding $day */
	private static function monthStart(int $day, int $months): int {
		$index = self::monthIndex($day) + $months;
		$year = 1970 + intdiv($index, 12);
		$month = $index % 12 + 1;
		return self::day(sprintf('%04d-%02d-01', $year, $month));
	}

	private static function day(string $date): int {
		return StatsService::dayNumber($date) ?? throw new \InvalidArgumentException('Not a date: ' . $date);
	}

	private static function dateOf(int $day): string {
		return gmdate('Y-m-d', $day * self::SECONDS_PER_DAY);
	}
}
