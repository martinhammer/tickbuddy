<?php

declare(strict_types=1);

namespace Service;

use OCA\Tickbuddy\Service\GoalEvaluator;
use OCA\Tickbuddy\Service\StatsService;
use PHPUnit\Framework\TestCase;

/**
 * The goal rules, one case each. Weeks start on Monday unless a test says
 * otherwise; 2026-11-30 is a Monday, 2026-12-05 a Saturday.
 */
final class GoalEvaluatorTest extends TestCase {
	private const MONDAY = 1;

	/**
	 * @param array<string, mixed> $overrides
	 * @return array{id: int, comparison: string, value: int, value2: ?int, aggregate: ?string, periodType: string, unit: string, count: int, options: ?list<int>, since: string, until: ?string}
	 */
	private static function version(array $overrides = []): array {
		/** @var array{id: int, comparison: string, value: int, value2: ?int, aggregate: ?string, periodType: string, unit: string, count: int, options: ?list<int>, since: string, until: ?string} */
		return $overrides + [
			'id' => 1,
			'comparison' => 'atLeast',
			'value' => 3,
			'value2' => null,
			'aggregate' => null,
			'periodType' => 'calendar',
			'unit' => 'week',
			'count' => 1,
			'options' => null,
			'since' => '2026-11-09',
			'until' => null,
		];
	}

	/**
	 * @param list<string> $dates
	 * @return array<string, int>
	 */
	private static function ticks(array $dates, int $value = 1): array {
		return array_fill_keys($dates, $value);
	}

	/**
	 * @return list<string>
	 */
	private static function range(string $from, string $to): array {
		$out = [];
		for ($d = new \DateTimeImmutable($from, new \DateTimeZone('UTC')); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
			$out[] = $d->format('Y-m-d');
		}
		return $out;
	}

	/**
	 * @param array<string, int> $values
	 * @param list<array<string, mixed>> $versions
	 */
	private static function evaluate(array $values, array $versions, string $end, string $type = 'boolean', int $weekStart = self::MONDAY, ?int $decimalPlaces = null, ?string $today = null, bool $allowNegative = false): array {
		return GoalEvaluator::evaluate($values, array_map(fn ($v) => self::version($v), $versions), $end, $weekStart, $type, $decimalPlaces, $allowNegative, $today);
	}

	private static function goalRun(bool $isStreak, int $length, string $from, string $to): array {
		return ['isStreak' => $isStreak, 'length' => $length, 'from' => $from, 'to' => $to];
	}

	// --- The spec's example ---

	public function testTheSpecExampleNeededTodayWithAThreeWeekGoalStreak(): void {
		$values = self::ticks([
			'2026-11-09', '2026-11-11', '2026-11-13',
			'2026-11-16', '2026-11-17', '2026-11-20',
			'2026-11-23', '2026-11-25', '2026-11-29',
			'2026-11-30',
		]);

		$g = self::evaluate($values, [[]], '2026-12-05');

		$this->assertSame(1, $g['versionId']);
		$this->assertSame(['from' => '2026-11-30', 'to' => '2026-12-06'], $g['period']);
		$this->assertSame(1, $g['progress']);
		$this->assertSame('neededToday', $g['state']);
		$this->assertSame(2, $g['remaining']);
		$this->assertSame(2, $g['daysLeft']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-09', '2026-11-29'), $g['current']);
		$this->assertSame($g['current'], $g['longestStreak']);
		$this->assertSame(3, $g['periodsMet']);
		$this->assertSame(3, $g['periodsEvaluated']);
		$this->assertSame([['id' => 1, 'periodsMet' => 3, 'periodsEvaluated' => 3]], $g['versions']);
	}

	// --- Measures ---

	public function testCounterAddsUpValuesAndAnEmptyWeekIsZero(): void {
		$values = ['2026-11-23' => 10, '2026-11-24' => 6]; // 16 > 15; the week of 16 Nov is empty: 0
		$g = self::evaluate($values, [['comparison' => 'atMost', 'value' => 15, 'since' => '2026-11-16']], '2026-12-03', 'counter');

		$this->assertSame(self::goalRun(false, 1, '2026-11-23', '2026-11-29'), $g['current']);
		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(2, $g['periodsEvaluated']);
	}

	public function testChoiceCountsDaysHoldingOneOfTheOptions(): void {
		// Week of 23 Nov: places 3, 4 and 5 count, 1 and 2 don't
		$values = ['2026-11-23' => 3, '2026-11-24' => 4, '2026-11-25' => 1, '2026-11-26' => 5, '2026-11-27' => 2];
		$met = self::evaluate($values, [['value' => 3, 'options' => [3, 4, 5], 'since' => '2026-11-23']], '2026-11-30', 'choice');
		$missed = self::evaluate($values, [['value' => 4, 'options' => [3, 4, 5], 'since' => '2026-11-23']], '2026-11-30', 'choice');

		$this->assertSame(1, $met['periodsMet']);
		$this->assertSame(0, $missed['periodsMet']);
		$this->assertSame(1, $missed['periodsEvaluated']);
	}

	public function testANumberSumWithoutEntriesIsZero(): void {
		$g = self::evaluate([], [['comparison' => 'atMost', 'value' => 0, 'aggregate' => 'sum', 'since' => '2026-11-23']], '2026-11-30', 'number');

		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(1, $g['periodsEvaluated']);
	}

	public function testANumberAverageWithoutEntriesHasNoResultAndIsSkipped(): void {
		$v = ['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'since' => '2026-11-09'];
		// Week of 9 Nov met, 16 Nov no entries, 23 Nov met: one goal streak of 2
		$values = ['2026-11-10' => 71000, '2026-11-24' => 70500];

		$g = self::evaluate($values, [$v], '2026-11-30', 'number', self::MONDAY, 1);

		$this->assertSame(2, $g['periodsEvaluated']);
		$this->assertSame(self::goalRun(true, 2, '2026-11-09', '2026-11-29'), $g['current']);
		$this->assertSame('noEntries', $g['state']);
		$this->assertNull($g['progress']);
	}

	public function testAnAverageIsComparedWithoutDividingBothEndsIncluded(): void {
		$v = ['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'since' => '2026-11-23'];
		$ends = self::evaluate(['2026-11-23' => 70000, '2026-11-24' => 72000], [$v], '2026-11-30', 'number', self::MONDAY, 1);
		// 69.999 and 70.000 average 69.9995: below 70, though it rounds to 70.0
		$below = self::evaluate(['2026-11-23' => 69999, '2026-11-24' => 70000], [$v], '2026-11-30', 'number', self::MONDAY, 3);

		$this->assertSame(1, $ends['periodsMet']);
		$this->assertSame(0, $below['periodsMet']);
	}

	public function testAnOpenAverageIsInProgressRoundedToTheTracksDecimals(): void {
		$v = ['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'since' => '2026-11-30'];
		// 71.4 + 71.45 = 142.85 / 2 = 71.425, rounded half away from zero to 71.4 at one decimal
		$g = self::evaluate(['2026-11-30' => 71400, '2026-12-01' => 71450], [$v], '2026-12-03', 'number', self::MONDAY, 1);

		$this->assertSame('inProgress', $g['state']);
		$this->assertSame(71.4, $g['progress']);
		$this->assertNull($g['remaining']);
		$this->assertSame(4, $g['daysLeft']);
	}

	public function testANegativeAverageRoundsHalfAwayFromZero(): void {
		$v = ['comparison' => 'atMost', 'value' => 0, 'aggregate' => 'average', 'since' => '2026-11-30'];
		$g = self::evaluate(['2026-11-30' => -1000, '2026-12-01' => -2000], [$v], '2026-12-03', 'number', self::MONDAY, 0);

		$this->assertSame(-2, $g['progress']); // -1.5 → -2
	}

	public function testANumberSumAnswersDecimals(): void {
		$v = ['value' => 100000, 'aggregate' => 'sum', 'unit' => 'month', 'since' => '2026-12-01'];
		$g = self::evaluate(['2026-12-01' => 10500, '2026-12-03' => 7500], [$v], '2026-12-03', 'number', self::MONDAY, 1);

		$this->assertSame(18, $g['progress']);
		$this->assertSame(82, $g['remaining']);
		$this->assertSame(28, $g['daysLeft']); // today has a value, so it isn't open
		$this->assertSame(29, self::evaluate(['2026-12-01' => 10500], [$v], '2026-12-03', 'number', self::MONDAY, 1)['daysLeft']);
		$this->assertSame('onTrack', $g['state']);
	}

	// --- Comparisons ---

	public function testEachComparisonOnAFinishedWeek(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25']); // 3 days
		$cases = [
			[['comparison' => 'atLeast', 'value' => 3], 1],
			[['comparison' => 'atLeast', 'value' => 4], 0],
			[['comparison' => 'atMost', 'value' => 3], 1],
			[['comparison' => 'atMost', 'value' => 2], 0],
			[['comparison' => 'exactly', 'value' => 3], 1],
			[['comparison' => 'exactly', 'value' => 2], 0],
			[['comparison' => 'between', 'value' => 3, 'value2' => 5], 1],
			[['comparison' => 'between', 'value' => 1, 'value2' => 3], 1],
			[['comparison' => 'between', 'value' => 4, 'value2' => 5], 0],
		];
		foreach ($cases as [$v, $met]) {
			$g = self::evaluate($values, [$v + ['since' => '2026-11-23']], '2026-11-30');
			$this->assertSame($met, $g['periodsMet'], json_encode($v, JSON_THROW_ON_ERROR));
		}
	}

	// --- Periods ---

	public function testWeeksFollowTheFirstDayOfTheWeek(): void {
		// Sunday 29 Nov and Monday 30 Nov: one week from Sunday, two from Monday
		$values = self::ticks(['2026-11-29', '2026-11-30']);
		$v = [['value' => 2, 'since' => '2026-11-29']];

		$sunday = self::evaluate($values, $v, '2026-12-06', 'boolean', 0);
		$monday = self::evaluate($values, $v, '2026-12-07', 'boolean', 1);
		$saturday = self::evaluate($values, $v, '2026-12-05', 'boolean', 6);

		$this->assertSame(['from' => '2026-12-06', 'to' => '2026-12-12'], $sunday['period']);
		$this->assertSame(1, $sunday['periodsMet']);
		$this->assertSame(0, $monday['periodsMet']);
		$this->assertSame(2, $monday['periodsEvaluated']);
		$this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-11'], $saturday['period']);
		$this->assertSame(1, $saturday['periodsMet']); // 28 Nov to 4 Dec
	}

	public function testWeekStartOfAcrossTheNewYear(): void {
		$friday = StatsService::dayNumber('2027-01-01');
		$this->assertNotNull($friday);
		$this->assertSame(StatsService::dayNumber('2026-12-28'), GoalEvaluator::weekStartOf($friday, 1));
		$this->assertSame(StatsService::dayNumber('2026-12-27'), GoalEvaluator::weekStartOf($friday, 0));
		$this->assertSame(StatsService::dayNumber('2026-12-26'), GoalEvaluator::weekStartOf($friday, 6));
		$this->assertSame($friday, GoalEvaluator::weekStartOf($friday, 5));
	}

	public function testAWeekAcrossTheNewYearIsOnePeriod(): void {
		$values = self::ticks(['2026-12-30', '2027-01-02']);
		$g = self::evaluate($values, [['value' => 2, 'since' => '2026-12-28']], '2027-01-04');

		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(['from' => '2027-01-04', 'to' => '2027-01-10'], $g['period']);
	}

	public function testNWeeksCountInBlocksFromTheWeekOfSince(): void {
		// Since Wednesday 4 Nov: blocks from Monday 2 Nov, 2 weeks each
		$values = self::ticks(['2026-11-02', '2026-11-15', '2026-11-16']);
		$g = self::evaluate($values, [['value' => 2, 'count' => 2, 'since' => '2026-11-04']], '2026-12-03');

		$this->assertSame(['from' => '2026-11-30', 'to' => '2026-12-13'], $g['period']);
		$this->assertSame(1, $g['periodsMet']); // 2 to 15 Nov: 2 days; 16 to 29 Nov: 1 day
		$this->assertSame(2, $g['periodsEvaluated']);
		$this->assertSame(self::goalRun(false, 1, '2026-11-16', '2026-11-29'), $g['current']);
	}

	public function testNMonthsCountInBlocksFromTheMonthOfSince(): void {
		$values = self::ticks(['2026-08-31', '2026-09-01', '2026-10-15', '2026-11-02']);
		$g = self::evaluate($values, [['value' => 2, 'unit' => 'month', 'count' => 3, 'since' => '2026-07-20']], '2026-12-03');

		// July to September (2 days met), October to December (open)
		$this->assertSame(['from' => '2026-10-01', 'to' => '2026-12-31'], $g['period']);
		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame('met', $g['state']);
		$this->assertSame(self::goalRun(true, 2, '2026-07-01', '2026-12-31'), $g['current']);
	}

	public function testMonthsOf28To31Days(): void {
		$cases = ['2026-02' => 28, '2028-02' => 29, '2026-04' => 30, '2026-05' => 31];
		foreach ($cases as $month => $days) {
			$values = self::ticks(self::range($month . '-01', $month . '-' . $days));
			$next = (new \DateTimeImmutable($month . '-01', new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m-d');
			$all = self::evaluate($values, [['value' => $days, 'unit' => 'month', 'since' => $month . '-01']], $next);
			$more = self::evaluate($values, [['value' => $days + 1, 'unit' => 'month', 'since' => $month . '-01']], $next);
			$this->assertSame(1, $all['periodsMet'], $month);
			$this->assertSame(0, $more['periodsMet'], $month);
		}
	}

	public function testBackDatingCountsTheDaysBeforeSinceInTheFirstPeriod(): void {
		// Since Thursday 26 Nov: Monday and Tuesday of that week count
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-27']);
		$g = self::evaluate($values, [['since' => '2026-11-26']], '2026-11-30');

		$this->assertSame(1, $g['periodsMet']);
	}

	public function testADailyGoal(): void {
		$values = self::ticks(['2026-11-29', '2026-11-30', '2026-12-01', '2026-12-03']);
		$g = self::evaluate($values, [['value' => 1, 'unit' => 'day', 'since' => '2026-11-28']], '2026-12-03');

		$this->assertSame(['from' => '2026-12-03', 'to' => '2026-12-03'], $g['period']);
		$this->assertSame('met', $g['state']);
		$this->assertSame(0, $g['daysLeft']);
		// 28 missed, 29 to 1 Dec met, 2 missed, today met: a new goal streak of 1
		$this->assertSame(self::goalRun(true, 1, '2026-12-03', '2026-12-03'), $g['current']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-29', '2026-12-01'), $g['longestStreak']);
		$this->assertSame(3, $g['periodsMet']);
		$this->assertSame(5, $g['periodsEvaluated']);
	}

	public function testADailyGoalIsNeededTodayUntilMet(): void {
		$g = self::evaluate([], [['value' => 1, 'unit' => 'day', 'since' => '2026-12-03']], '2026-12-03');

		$this->assertSame('neededToday', $g['state']);
		$this->assertSame(1, $g['remaining']);
		$this->assertSame(1, $g['daysLeft']);
		$this->assertNull($g['current']);
	}

	// --- N days ---

	public function testNDaysCountInBlocksFromSince(): void {
		// Since Wednesday 2 Dec, 3 days each: 2 to 4 Dec (2 ticks, met), 5 to 7 Dec (open)
		$values = self::ticks(['2026-12-02', '2026-12-04', '2026-12-05']);
		$g = self::evaluate($values, [['value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02']], '2026-12-06');

		$this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-07'], $g['period']);
		$this->assertSame('onTrack', $g['state']);
		$this->assertSame(1, $g['progress']);
		$this->assertSame(1, $g['remaining']);
		$this->assertSame(2, $g['daysLeft']);
		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(1, $g['periodsEvaluated']);
		$this->assertSame(self::goalRun(true, 1, '2026-12-02', '2026-12-04'), $g['current']);
	}

	public function testNDaysDontFollowTheFirstDayOfTheWeek(): void {
		$v = [['value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02']];

		$this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-07'], self::evaluate([], $v, '2026-12-06', 'boolean', 0)['period']);
		$this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-07'], self::evaluate([], $v, '2026-12-06', 'boolean', 6)['period']);
	}

	public function testNDaysAreNeededTodayAndCantBeMetByTheDaysLeft(): void {
		$v = [['value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02']];

		// Block 5 to 7 Dec, nothing ticked: 2 needed in 2 days on the 6th, 1 day left on the 7th
		$sixth = self::evaluate([], $v, '2026-12-06', 'boolean', self::MONDAY, null, '2026-12-06');
		$seventh = self::evaluate([], $v, '2026-12-07');

		$this->assertSame('neededToday', $sixth['state']);
		$this->assertTrue($sixth['neededAtDayStart']);
		$this->assertSame('cantBeMet', $seventh['state']);
	}

	public function testAGoalStreakOfNDaysCountsBlocks(): void {
		// 1 time per 2 days since Monday 23 Nov: 23-24, 25-26, 27-28 met, 29-30 missed, 1-2 Dec met, 3-4 open
		$values = self::ticks(['2026-11-24', '2026-11-25', '2026-11-28', '2026-12-01']);
		$g = self::evaluate($values, [['value' => 1, 'unit' => 'day', 'count' => 2, 'since' => '2026-11-23']], '2026-12-03');

		$this->assertSame(['from' => '2026-12-03', 'to' => '2026-12-04'], $g['period']);
		$this->assertSame(self::goalRun(true, 1, '2026-12-01', '2026-12-02'), $g['current']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-23', '2026-11-28'), $g['longestStreak']);
		$this->assertSame(4, $g['periodsMet']);
		$this->assertSame(5, $g['periodsEvaluated']);
	}

	public function testSevenDaysCountFromSinceNotTheWeek(): void {
		// Since Wednesday 25 Nov: 25 Nov to 1 Dec, then 2 to 8 Dec, whatever the first day of the week
		$values = self::ticks(['2026-11-30', '2026-12-01', '2026-12-02']);
		$g = self::evaluate($values, [['value' => 2, 'unit' => 'day', 'count' => 7, 'since' => '2026-11-25']], '2026-12-03');

		$this->assertSame(['from' => '2026-12-02', 'to' => '2026-12-08'], $g['period']);
		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(1, $g['progress']);
	}

	public function testAnNDayVersionEndedMidBlockCutsItShort(): void {
		$values = self::ticks(['2026-12-02', '2026-12-03', '2026-12-05', '2026-12-06']);
		$g = self::evaluate($values, [['value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02', 'until' => '2026-12-06']], '2026-12-07');

		$this->assertNull($g['period']);
		$this->assertSame([['id' => 1, 'periodsMet' => 1, 'periodsEvaluated' => 1]], $g['versions']);
	}

	public function testANumberAverageOnNDays(): void {
		// 2 to 4 Dec: 70.0 and 73.0 average 71.5 (met); 5 to 7 Dec: no entries (no result); 8 to 10 Dec open
		$values = ['2026-12-02' => 70000, '2026-12-04' => 73000, '2026-12-08' => 74250];
		$v = [['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02']];
		$g = self::evaluate($values, $v, '2026-12-08', 'number', self::MONDAY, 1);

		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(1, $g['periodsEvaluated']);
		$this->assertSame('inProgress', $g['state']);
		$this->assertSame(74.3, $g['progress']);
		$this->assertSame(self::goalRun(true, 1, '2026-12-02', '2026-12-04'), $g['current']);
	}

	public function testANumberSumOnNDays(): void {
		$values = ['2026-12-02' => 8000, '2026-12-03' => 13500, '2026-12-05' => 4250];
		$g = self::evaluate($values, [['value' => 20000, 'aggregate' => 'sum', 'unit' => 'day', 'count' => 3, 'since' => '2026-12-02']], '2026-12-07', 'number');

		$this->assertSame(1, $g['periodsMet']); // 2 to 4 Dec: 21.5
		$this->assertSame(4.25, $g['progress']);
		$this->assertSame(15.75, $g['remaining']);
		$this->assertSame('neededToday', $g['state']); // the block's last day
	}

	public function testANewNDayGoalFromTodayCutsTheOldBlockAndCarriesTheGoalStreak(): void {
		// 2 per 3 days since 29 Nov: 29 Nov to 1 Dec met, 2 to 4 Dec met; changed on 6 Dec,
		// so 5 to 7 Dec is cut short, and the new blocks start on 6 Dec
		$values = self::ticks(['2026-11-29', '2026-11-30', '2026-12-02', '2026-12-03', '2026-12-05', '2026-12-06']);
		$versions = [
			['id' => 30, 'value' => 2, 'unit' => 'day', 'count' => 3, 'periodType' => 'fixed', 'since' => '2026-11-29', 'until' => '2026-12-06'],
			['id' => 41, 'value' => 1, 'unit' => 'day', 'count' => 3, 'periodType' => 'fixed', 'since' => '2026-12-06'],
		];
		$g = self::evaluate($values, $versions, '2026-12-07');

		$this->assertSame(['from' => '2026-12-06', 'to' => '2026-12-08'], $g['period']);
		$this->assertSame('met', $g['state']);
		$this->assertSame([['id' => 30, 'periodsMet' => 2, 'periodsEvaluated' => 2], ['id' => 41, 'periodsMet' => 0, 'periodsEvaluated' => 0]], $g['versions']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-29', '2026-12-08'), $g['current']);
	}

	public function testANewNDayGoalFromTodayCutsNothingWhenTheOldBlockStartsToday(): void {
		// Blocks 1 to 3 Dec, 4 to 6 Dec, 7 to 9 Dec: changed on 7 Dec, the old version ends on 6 Dec's block
		$values = self::ticks(['2026-12-01', '2026-12-02', '2026-12-04', '2026-12-05']);
		$versions = [
			['id' => 30, 'value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-01', 'until' => '2026-12-07'],
			['id' => 41, 'value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-07'],
		];
		$g = self::evaluate($values, $versions, '2026-12-07');

		$this->assertSame(['from' => '2026-12-07', 'to' => '2026-12-09'], $g['period']);
		$this->assertSame([['id' => 30, 'periodsMet' => 2, 'periodsEvaluated' => 2], ['id' => 41, 'periodsMet' => 0, 'periodsEvaluated' => 0]], $g['versions']);
		$this->assertSame(self::goalRun(true, 2, '2026-12-01', '2026-12-06'), $g['current']);
	}

	public function testAnNDayGoalSetAgainAfterADayWithoutOneStartsAfresh(): void {
		// Ended on 3 Dec (block 2 to 4 Dec cut short), set again on 6 Dec: 5 Dec had no goal
		$values = self::ticks(['2026-11-29', '2026-11-30']);
		$versions = [
			['id' => 30, 'value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-11-29', 'until' => '2026-12-03'],
			['id' => 41, 'value' => 2, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-06'],
		];
		$g = self::evaluate($values, $versions, '2026-12-06');

		$this->assertNull($g['current']);
		$this->assertSame(self::goalRun(true, 1, '2026-11-29', '2026-12-01'), $g['longestStreak']);
	}

	public function testOneDayCalendarAndFixedAreEvaluatedAlikeAndCarryTheGoalStreak(): void {
		$values = self::ticks(['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03']);
		$calendar = self::evaluate($values, [['value' => 1, 'unit' => 'day', 'since' => '2026-11-30']], '2026-12-03');
		$fixed = self::evaluate($values, [['value' => 1, 'unit' => 'day', 'periodType' => 'fixed', 'since' => '2026-11-30']], '2026-12-03');
		$both = self::evaluate($values, [
			['id' => 30, 'value' => 1, 'unit' => 'day', 'since' => '2026-11-30', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 1, 'unit' => 'day', 'periodType' => 'fixed', 'since' => '2026-12-02'],
		], '2026-12-03');

		$this->assertSame($calendar, $fixed);
		$this->assertSame(self::goalRun(true, 4, '2026-11-30', '2026-12-03'), $both['current']);
		$this->assertSame(3, $both['periodsMet']);
	}

	public function testAOneDayCalendarGoalFollowedByAOneDayFixedOneCarriesItsGoalStreak(): void {
		// Met 30 Nov and 1 Dec as calendar, 2 Dec as fixed: one goal streak of 3, longest and counts over both
		$values = self::ticks(['2026-11-30', '2026-12-01', '2026-12-02']);
		$g = self::evaluate($values, [
			['id' => 30, 'value' => 1, 'unit' => 'day', 'periodType' => 'calendar', 'since' => '2026-11-30', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 1, 'unit' => 'day', 'periodType' => 'fixed', 'since' => '2026-12-02'],
		], '2026-12-03');

		$this->assertSame(self::goalRun(true, 3, '2026-11-30', '2026-12-02'), $g['current']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-30', '2026-12-02'), $g['longestStreak']);
		$this->assertSame([3, 3], [$g['periodsMet'], $g['periodsEvaluated']]);
	}

	public function testOneDayAndThreeDaysAreDifferentPeriods(): void {
		$values = self::ticks(['2026-12-01', '2026-12-02', '2026-12-03']);
		$versions = [
			['id' => 30, 'value' => 1, 'unit' => 'day', 'since' => '2026-12-01', 'until' => '2026-12-04'],
			['id' => 41, 'value' => 1, 'unit' => 'day', 'count' => 3, 'since' => '2026-12-04'],
		];
		$g = self::evaluate($values, $versions, '2026-12-04');

		$this->assertNull($g['current']);
		$this->assertSame(0, $g['periodsEvaluated']);
	}

	// --- Needed as the day began (the goal filter) ---

	public function testADailyGoalTickedTodayWasStillNeededAtDayStart(): void {
		// Floss, at least 1 time per day, ticked this morning: met, and needed as the day began
		$floss = [['value' => 1, 'unit' => 'day', 'since' => '2026-12-01']];
		$g = self::evaluate(self::ticks(['2026-12-05']), $floss, '2026-12-05', today: '2026-12-05');
		$this->assertSame('met', $g['state']);
		$this->assertTrue($g['neededAtDayStart']);

		$open = self::evaluate([], $floss, '2026-12-05', today: '2026-12-05');
		$this->assertSame('neededToday', $open['state']);
		$this->assertTrue($open['neededAtDayStart']);
	}

	public function testAWeeklyCountIsNeededAtDayStartWhenWhatIsLeftFillsTheDays(): void {
		// At least 3 a week, 1 by Friday: 2 needed, Saturday and Sunday left; today's tick doesn't change it
		$ticked = self::evaluate(self::ticks(['2026-11-30', '2026-12-05']), [['since' => '2026-11-30']], '2026-12-05', today: '2026-12-05');
		$this->assertSame('onTrack', $ticked['state']);
		$this->assertTrue($ticked['neededAtDayStart']);

		// 2 by Friday: 1 needed, 2 days left, so not needed at day start
		$ahead = self::evaluate(self::ticks(['2026-11-30', '2026-12-01']), [['since' => '2026-11-30']], '2026-12-05', today: '2026-12-05');
		$this->assertFalse($ahead['neededAtDayStart']);

		// Already met before today
		$met = self::evaluate(self::ticks(['2026-11-30', '2026-12-01', '2026-12-02']), [['since' => '2026-11-30']], '2026-12-05', today: '2026-12-05');
		$this->assertFalse($met['neededAtDayStart']);

		// More needed than days left: can't be met, not needed
		$cant = self::evaluate([], [['since' => '2026-11-30']], '2026-12-05', today: '2026-12-05');
		$this->assertFalse($cant['neededAtDayStart']);
	}

	public function testAChoiceTickOfAnotherOptionDoesntCount(): void {
		$v = [['value' => 1, 'unit' => 'day', 'options' => [3], 'since' => '2026-12-01']];
		$other = self::evaluate(['2026-12-05' => 1], $v, '2026-12-05', 'choice', today: '2026-12-05');
		$this->assertSame('cantBeMet', $other['state']); // any option settles the day
		$this->assertSame(0, $other['daysLeft']);
		$this->assertTrue($other['neededAtDayStart']);
		$chosen = self::evaluate(['2026-12-05' => 3], $v, '2026-12-05', 'choice', today: '2026-12-05');
		$this->assertSame('met', $chosen['state']);
		$this->assertTrue($chosen['neededAtDayStart']);
	}

	public function testASumIsNeededAtDayStartOnItsLastDayOnly(): void {
		$v = [['value' => 10, 'since' => '2026-11-30']];
		// Sunday, the week's last day, 4 so far and 8 today: met now, needed as the day began
		$last = self::evaluate(['2026-11-30' => 4, '2026-12-06' => 8], $v, '2026-12-06', 'counter', today: '2026-12-06');
		$this->assertSame('met', $last['state']);
		$this->assertTrue($last['neededAtDayStart']);
		$saturday = self::evaluate(['2026-11-30' => 4], $v, '2026-12-05', 'counter', today: '2026-12-05');
		$this->assertFalse($saturday['neededAtDayStart']);
		// Met before the last day began
		$done = self::evaluate(['2026-11-30' => 10], $v, '2026-12-06', 'counter', today: '2026-12-06');
		$this->assertFalse($done['neededAtDayStart']);
	}

	public function testNeverForAnAverageOrAtMost(): void {
		$avg = [['value' => 70000, 'aggregate' => 'average', 'unit' => 'day', 'since' => '2026-12-01']];
		$this->assertFalse(self::evaluate([], $avg, '2026-12-05', 'number', today: '2026-12-05')['neededAtDayStart']);
		$atMost = [['comparison' => 'atMost', 'value' => 1, 'unit' => 'day', 'since' => '2026-12-01']];
		$this->assertFalse(self::evaluate([], $atMost, '2026-12-05', today: '2026-12-05')['neededAtDayStart']);
	}

	public function testFalseWhenTheEndDayIsntToday(): void {
		$floss = [['value' => 1, 'unit' => 'day', 'since' => '2026-12-01']];
		// `to` before today, or an archived track (StatsService passes no today)
		$this->assertFalse(self::evaluate([], $floss, '2026-12-04', today: '2026-12-05')['neededAtDayStart']);
		$this->assertFalse(self::evaluate([], $floss, '2026-12-05')['neededAtDayStart']);
		// No current version
		$ended = [['value' => 1, 'unit' => 'day', 'since' => '2026-12-01', 'until' => '2026-12-03']];
		$this->assertFalse(self::evaluate([], $ended, '2026-12-05', today: '2026-12-05')['neededAtDayStart']);
	}

	// --- Open period states ---

	public function testOnTrackCountsMoreByTheEnd(): void {
		$g = self::evaluate(self::ticks(['2026-11-30']), [['since' => '2026-11-30']], '2026-12-02');

		$this->assertSame('onTrack', $g['state']);
		$this->assertSame(2, $g['remaining']);
		$this->assertSame(5, $g['daysLeft']);
	}

	public function testTodayTickedIsNotCountedAsADayLeft(): void {
		// Ticked Monday and today (Saturday); one more needed, Sunday left: on track, not needed today
		$g = self::evaluate(self::ticks(['2026-11-30', '2026-12-05']), [['since' => '2026-11-30']], '2026-12-05');

		$this->assertSame('onTrack', $g['state']);
		$this->assertSame(1, $g['remaining']);
		$this->assertSame(1, $g['daysLeft']);
	}

	public function testCantBeMet(): void {
		$g = self::evaluate(self::ticks(['2026-11-30', '2026-12-01']), [['value' => 5, 'since' => '2026-11-30']], '2026-12-05');

		$this->assertSame('cantBeMet', $g['state']);
		$this->assertSame(3, $g['remaining']);
		$this->assertSame(2, $g['daysLeft']);
	}

	public function testAnOpenMetPeriodJoinsTheGoalStreak(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-30', '2026-12-01', '2026-12-02']);
		$g = self::evaluate($values, [['since' => '2026-11-23']], '2026-12-03');

		$this->assertSame('met', $g['state']);
		$this->assertNull($g['remaining']);
		$this->assertSame(self::goalRun(true, 2, '2026-11-23', '2026-12-06'), $g['current']);
		$this->assertSame($g['current'], $g['longestStreak']);
		$this->assertSame(1, $g['periodsMet']); // finished periods only
		$this->assertSame(1, $g['periodsEvaluated']);
	}

	public function testAnOpenPeriodNeverEndsAGoalStreak(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25']);
		$g = self::evaluate($values, [['since' => '2026-11-23']], '2026-12-06'); // Sunday, nothing ticked

		$this->assertSame('cantBeMet', $g['state']);
		$this->assertSame(self::goalRun(true, 1, '2026-11-23', '2026-11-29'), $g['current']);
	}

	public function testAnOpenMetPeriodStartsAGoalStreakAfterABreak(): void {
		$values = self::ticks(['2026-11-30', '2026-12-01', '2026-12-02']);
		$g = self::evaluate($values, [['since' => '2026-11-23']], '2026-12-03');

		$this->assertSame(self::goalRun(true, 1, '2026-11-30', '2026-12-06'), $g['current']);
	}

	public function testAtMostLeftAtTheLimitAndOver(): void {
		$v = [['comparison' => 'atMost', 'value' => 15, 'since' => '2026-11-30']];
		$left = self::evaluate(['2026-11-30' => 13], $v, '2026-12-05', 'counter');
		$limit = self::evaluate(['2026-11-30' => 15], $v, '2026-12-05', 'counter');
		$over = self::evaluate(['2026-11-30' => 16], $v, '2026-12-05', 'counter');

		$this->assertSame(['onTrack', 13, 2], [$left['state'], $left['progress'], $left['remaining']]);
		$this->assertSame(['atLimit', null], [$limit['state'], $limit['remaining']]);
		$this->assertSame(['overLimit', 16, null], [$over['state'], $over['progress'], $over['remaining']]);
	}

	public function testAtMostZero(): void {
		$v = [['comparison' => 'atMost', 'value' => 0, 'since' => '2026-11-30']];

		$this->assertSame('atLimit', self::evaluate([], $v, '2026-12-03')['state']);
		$this->assertSame('overLimit', self::evaluate(self::ticks(['2026-12-01']), $v, '2026-12-03')['state']);
	}

	public function testBetweenBelowThenWithinThenAtTheTop(): void {
		$v = [['comparison' => 'between', 'value' => 2, 'value2' => 4, 'since' => '2026-11-30']];

		$below = self::evaluate(self::ticks(['2026-11-30']), $v, '2026-12-02');
		$within = self::evaluate(self::ticks(['2026-11-30', '2026-12-01', '2026-12-02']), $v, '2026-12-02');
		$top = self::evaluate(self::ticks(['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03']), $v, '2026-12-03');

		$this->assertSame(['onTrack', 1], [$below['state'], $below['remaining']]);
		$this->assertSame(['onTrack', 1], [$within['state'], $within['remaining']]);
		$this->assertSame('atLimit', $top['state']);
	}

	public function testExactlyReachesItsLimit(): void {
		$v = [['comparison' => 'exactly', 'value' => 2, 'since' => '2026-11-30']];
		$g = self::evaluate(self::ticks(['2026-11-30', '2026-12-01']), $v, '2026-12-02');

		$this->assertSame('atLimit', $g['state']);
	}

	public function testASumIsNeededTodayOnlyOnTheLastDayAndNeverCantBeMet(): void {
		$v = [['value' => 100, 'since' => '2026-11-30']];

		$friday = self::evaluate(['2026-11-30' => 2], $v, '2026-12-04', 'counter');
		$sunday = self::evaluate(['2026-11-30' => 2], $v, '2026-12-06', 'counter');

		$this->assertSame(['onTrack', 98, 3], [$friday['state'], $friday['remaining'], $friday['daysLeft']]);
		$this->assertSame(['neededToday', 98, 1], [$sunday['state'], $sunday['remaining'], $sunday['daysLeft']]);
	}

	public function testADailyCounterIsNeededTodayUntilMet(): void {
		$v = [['value' => 8, 'unit' => 'day', 'since' => '2026-12-01']];

		$this->assertSame('neededToday', self::evaluate(['2026-12-03' => 5], $v, '2026-12-03', 'counter')['state']);
		$this->assertSame('met', self::evaluate(['2026-12-03' => 8], $v, '2026-12-03', 'counter')['state']);
	}

	// --- Changes ---

	public function testANewVersionWithTheSamePeriodTakesTheWeekAndCarriesTheGoalStreak(): void {
		// Changed on Wednesday 2 Dec: the old version's week is cut short, the
		// new one's first week counts Monday and Tuesday
		$values = self::ticks([
			'2026-11-16', '2026-11-17', '2026-11-18',
			'2026-11-23', '2026-11-24', '2026-11-25',
			'2026-11-30', '2026-12-01',
		]);
		$versions = [
			['id' => 30, 'since' => '2026-11-16', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 2, 'since' => '2026-12-02'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame(41, $g['versionId']);
		$this->assertSame('met', $g['state']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-16', '2026-12-06'), $g['current']);
		$this->assertSame([
			['id' => 30, 'periodsMet' => 2, 'periodsEvaluated' => 2],
			['id' => 41, 'periodsMet' => 0, 'periodsEvaluated' => 0],
		], $g['versions']);
	}

	public function testWeekToMonthCutsTheWeekAndResetsTheGoalStreak(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-30', '2026-12-01']);
		$versions = [
			['id' => 30, 'since' => '2026-11-23', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 10, 'unit' => 'month', 'since' => '2026-12-02'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31'], $g['period']);
		$this->assertSame(1, $g['progress']); // 1 Dec; 30 Nov is November's
		$this->assertNull($g['current']);
		$this->assertNull($g['longestStreak']);
		$this->assertSame(0, $g['periodsEvaluated']); // monthly versions only
		$this->assertSame(1, $g['versions'][0]['periodsMet']);
	}

	public function testMonthToWeekCountsThirtyNovemberInTheNewWeek(): void {
		$values = self::ticks(['2026-11-30', '2026-12-01']);
		$versions = [
			['id' => 30, 'value' => 10, 'unit' => 'month', 'since' => '2026-11-01', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 3, 'since' => '2026-12-02'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame(['from' => '2026-11-30', 'to' => '2026-12-06'], $g['period']);
		$this->assertSame(2, $g['progress']);
		// November was finished (missed, 1 day); December is cut short
		$this->assertSame([['id' => 30, 'periodsMet' => 0, 'periodsEvaluated' => 1], ['id' => 41, 'periodsMet' => 0, 'periodsEvaluated' => 0]], $g['versions']);
	}

	public function testDayToWeek(): void {
		$values = self::ticks(['2026-11-30', '2026-12-01']);
		$versions = [
			['id' => 30, 'value' => 1, 'unit' => 'day', 'since' => '2026-11-30', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 3, 'since' => '2026-12-02'],
		];
		$g = self::evaluate($values, $versions, '2026-12-02');

		$this->assertSame(2, $g['progress']);
		$this->assertSame([['id' => 30, 'periodsMet' => 2, 'periodsEvaluated' => 2], ['id' => 41, 'periodsMet' => 0, 'periodsEvaluated' => 0]], $g['versions']);
		$this->assertNull($g['current']);
	}

	public function testAnEndedGoalHasNoCurrentFieldsAndItsWeekIsCutShort(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-30', '2026-12-01', '2026-12-02']);
		$g = self::evaluate($values, [['since' => '2026-11-23', 'until' => '2026-12-02']], '2026-12-03');

		$this->assertNull($g['versionId']);
		$this->assertNull($g['period']);
		$this->assertNull($g['state']);
		$this->assertNull($g['current']);
		$this->assertSame(1, $g['periodsMet']);
		$this->assertSame(1, $g['periodsEvaluated']);
		$this->assertSame(self::goalRun(true, 1, '2026-11-23', '2026-11-29'), $g['longestStreak']);
	}

	public function testEndingOnWednesdayAndANewWeeklyGoalOnThursdayCarriesTheGoalStreak(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25']);
		$versions = [
			['id' => 30, 'since' => '2026-11-23', 'until' => '2026-12-02'],
			['id' => 41, 'since' => '2026-12-03'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame(self::goalRun(true, 1, '2026-11-23', '2026-11-29'), $g['current']);
	}

	public function testADailyGoalEndedOnWednesdayAndSetAgainOnThursdayStartsAfresh(): void {
		$values = self::ticks(['2026-11-30', '2026-12-01']);
		$versions = [
			['id' => 30, 'value' => 1, 'unit' => 'day', 'since' => '2026-11-30', 'until' => '2026-12-02'],
			['id' => 41, 'value' => 1, 'unit' => 'day', 'since' => '2026-12-03'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame('neededToday', $g['state']);
		$this->assertNull($g['current']);
		// The longest covers every daily version
		$this->assertSame(self::goalRun(true, 2, '2026-11-30', '2026-12-01'), $g['longestStreak']);
		$this->assertSame(2, $g['periodsMet']);
	}

	public function testADeletedMiddleVersionLeavesAGapThatRestartsTheGoalStreak(): void {
		$values = self::ticks([
			'2026-11-02', '2026-11-03', '2026-11-04',
			'2026-11-23', '2026-11-24', '2026-11-25',
		]);
		$versions = [
			['id' => 10, 'since' => '2026-11-02', 'until' => '2026-11-09'],
			// 9 to 22 Nov was a deleted version: two weeks without a goal
			['id' => 30, 'since' => '2026-11-23'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertSame(self::goalRun(true, 1, '2026-11-23', '2026-11-29'), $g['current']);
		$this->assertSame(self::goalRun(true, 1, '2026-11-02', '2026-11-08'), $g['longestStreak']); // first of equals
		$this->assertSame(2, $g['periodsMet']);
	}

	public function testAThreeMonthGoalSetAgainAfterAWholeMonthWithoutOneStartsAfresh(): void {
		// April to June and July to September met; October to December cut short
		// by the end on 3 Dec. Set again on 18 Feb: January had no goal
		$values = self::ticks(['2026-05-04', '2026-08-03']);
		$versions = [
			['id' => 30, 'value' => 1, 'unit' => 'month', 'count' => 3, 'since' => '2026-04-01', 'until' => '2026-12-03'],
			['id' => 41, 'value' => 1, 'unit' => 'month', 'count' => 3, 'since' => '2027-02-18'],
		];
		$g = self::evaluate($values, $versions, '2027-02-20');

		$this->assertSame(['from' => '2027-02-01', 'to' => '2027-04-30'], $g['period']);
		$this->assertNull($g['current']);
		$this->assertSame(self::goalRun(true, 2, '2026-04-01', '2026-09-30'), $g['longestStreak']);
	}

	public function testAThreeMonthGoalSetAgainInTheSameMonthCarriesTheGoalStreak(): void {
		$values = self::ticks(['2026-05-04', '2026-08-03']);
		$versions = [
			['id' => 30, 'value' => 1, 'unit' => 'month', 'count' => 3, 'since' => '2026-04-01', 'until' => '2026-12-03'],
			// Its blocks start on 1 Dec, inside the cut-short block: no gap
			['id' => 41, 'value' => 1, 'unit' => 'month', 'count' => 3, 'since' => '2026-12-10'],
		];
		$g = self::evaluate($values, $versions, '2026-12-20');

		$this->assertSame(['from' => '2026-12-01', 'to' => '2027-02-28'], $g['period']);
		$this->assertSame(self::goalRun(true, 2, '2026-04-01', '2026-09-30'), $g['current']);
	}

	public function testATwoWeekGoalWithOneWholeWeekWithoutAGoalStartsAfresh(): void {
		// Ended Wednesday 18 Nov: the block of 9 to 22 Nov is cut short. Set
		// again on 30 Nov: the week of 23 Nov had no goal
		$values = self::ticks(['2026-10-26', '2026-11-02']);
		$versions = [
			['id' => 30, 'value' => 1, 'count' => 2, 'since' => '2026-10-26', 'until' => '2026-11-18'],
			['id' => 41, 'value' => 1, 'count' => 2, 'since' => '2026-11-30'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertNull($g['current']);
	}

	public function testLongestCoversOnlyVersionsWithTheCurrentPeriod(): void {
		$values = self::ticks(self::range('2026-10-01', '2026-10-31'));
		$versions = [
			['id' => 10, 'value' => 1, 'unit' => 'day', 'since' => '2026-10-01', 'until' => '2026-11-02'],
			['id' => 30, 'value' => 1, 'since' => '2026-11-02'],
		];
		$g = self::evaluate($values, $versions, '2026-12-03');

		$this->assertNull($g['longestStreak']); // weekly: every week missed
		$this->assertSame(self::goalRun(false, 4, '2026-11-02', '2026-11-29'), $g['current']);
		$this->assertSame(['id' => 10, 'periodsMet' => 31, 'periodsEvaluated' => 32], $g['versions'][0]);
	}

	// --- Archived, end day, limits ---

	public function testAnArchivedTracksOpenPeriodStaysOpenOnTheArchiveDay(): void {
		$values = self::ticks(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-30']);
		// E is the archive day, Tuesday 1 Dec; later ticks don't count
		$g = self::evaluate($values + self::ticks(['2026-12-02', '2026-12-03']), [['since' => '2026-11-23']], '2026-12-01');

		$this->assertSame(['from' => '2026-11-30', 'to' => '2026-12-06'], $g['period']);
		$this->assertSame(1, $g['progress']);
		$this->assertSame('onTrack', $g['state']);
		$this->assertSame(self::goalRun(true, 1, '2026-11-23', '2026-11-29'), $g['current']);
	}

	public function testAVersionStartingAfterTheEndDayHasNoPeriods(): void {
		$g = self::evaluate([], [['since' => '2026-12-02']], '2026-11-20');

		$this->assertNull($g['versionId']);
		$this->assertSame([['id' => 1, 'periodsMet' => 0, 'periodsEvaluated' => 0]], $g['versions']);
	}

	public function testNinetyNineMonthsAtTheCounterLimitAddUpExactly(): void {
		$days = self::range('2026-01-01', '2026-12-03');
		$g = self::evaluate(self::ticks($days, 2147483647), [['value' => 2147483647, 'unit' => 'month', 'count' => 99, 'since' => '2026-01-01']], '2026-12-03', 'counter');

		$this->assertSame(2147483647 * count($days), $g['progress']);
		$this->assertSame('met', $g['state']);
	}

	// --- Met when certain (spec 13 Dec 2026): the week of Monday 7 Dec to Sunday 13 Dec ---

	/**
	 * @param list<string> $ticked
	 * @param array<string, mixed> $version
	 * @return array{0: string, 1: int|float|null, 2: ?int}
	 */
	private static function stateOf(array $ticked, array $version, string $end): array {
		$g = self::evaluate(self::ticks($ticked), [$version + ['since' => '2026-12-07']], $end);
		return [$g['state'], $g['remaining'], $g['daysLeft']];
	}

	public function testExactlyIsMetWithNoOpenDayLeft(): void {
		$week = self::range('2026-12-07', '2026-12-13');
		$v = ['comparison' => 'exactly', 'value' => 7];
		$this->assertSame(['met', null, 0], self::stateOf($week, $v, '2026-12-13'));
		$this->assertSame(['neededToday', 1, 1], self::stateOf(array_slice($week, 0, 6), $v, '2026-12-13'));
		// Wednesday at 3 of exactly 3: four days still open
		$this->assertSame(['atLimit', null, 4], self::stateOf(array_slice($week, 0, 3), ['comparison' => 'exactly', 'value' => 3], '2026-12-09'));
	}

	public function testAtMostIsMetOnceTheOpenDaysCantTakeItOver(): void {
		$v = ['comparison' => 'atMost', 'value' => 3];
		$this->assertSame(['met', null, 1], self::stateOf(['2026-12-07', '2026-12-08'], $v, '2026-12-13'));
		$this->assertSame(['onTrack', 1, 2], self::stateOf(['2026-12-07', '2026-12-08'], $v, '2026-12-12'));
		$this->assertSame(['met', null, 0], self::stateOf(['2026-12-07', '2026-12-08', '2026-12-13'], $v, '2026-12-13'));

		// At most 6, Tuesday with nothing ticked: met; an edit to Monday takes it back out
		$six = ['comparison' => 'atMost', 'value' => 6];
		$this->assertSame(['met', null, 6], self::stateOf([], $six, '2026-12-08'));
		$this->assertSame(['onTrack', 5, 6], self::stateOf(['2026-12-07'], $six, '2026-12-08'));

		// At most 0 with today open: today could still add
		$this->assertSame(['atLimit', null, 1], self::stateOf([], ['comparison' => 'atMost', 'value' => 0], '2026-12-13'));
	}

	public function testBetweenIsMetWithinBothEndsWhateverTheOpenDaysBring(): void {
		$ticked = ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-12'];
		$this->assertSame(['met', null, 1], self::stateOf($ticked, ['comparison' => 'between', 'value' => 3, 'value2' => 5], '2026-12-12'));
	}

	public function testAnyChoiceOptionSettlesTheDay(): void {
		// At most 2 "Bad" (place 1) per week; Sunday "Good" (place 2)
		$bad = ['comparison' => 'atMost', 'value' => 2, 'options' => [1], 'since' => '2026-12-07'];
		$g = self::evaluate(['2026-12-07' => 1, '2026-12-08' => 1, '2026-12-13' => 2], [$bad], '2026-12-13', 'choice');
		$this->assertSame(['met', 0], [$g['state'], $g['daysLeft']]);

		// At least 5 "Great" (place 3) per week; Friday "OK": Saturday and Sunday can bring it to 4 at most
		$great = ['value' => 5, 'options' => [3], 'since' => '2026-12-07'];
		$g = self::evaluate(['2026-12-07' => 3, '2026-12-08' => 3, '2026-12-11' => 2], [$great], '2026-12-11', 'choice');
		$this->assertSame(['cantBeMet', 3, 2], [$g['state'], $g['remaining'], $g['daysLeft']]);
	}

	public function testACounterDayIsAlwaysOpen(): void {
		$v = ['comparison' => 'atMost', 'value' => 15, 'since' => '2026-12-07'];
		$g = self::evaluate(['2026-12-07' => 10, '2026-12-13' => 3], [$v], '2026-12-13', 'counter');
		$this->assertSame(['onTrack', 2, 1], [$g['state'], $g['remaining'], $g['daysLeft']]);

		$exactly = ['comparison' => 'exactly', 'value' => 8, 'unit' => 'day', 'since' => '2026-12-07'];
		$this->assertSame('atLimit', self::evaluate(['2026-12-13' => 8], [$exactly], '2026-12-13', 'counter')['state']);
	}

	public function testANumberTotalIsSettledOnceItsLastDayHasAValue(): void {
		$month = ['aggregate' => 'sum', 'unit' => 'month', 'since' => '2026-12-01'];
		$atLeast = ['value' => 100000] + $month;

		// 20 Dec: open days left out today once it has a value
		$g = self::evaluate(['2026-12-01' => 40000, '2026-12-20' => 20000], [$atLeast], '2026-12-20', 'number', self::MONDAY, 0);
		$this->assertSame(['onTrack', 11], [$g['state'], $g['daysLeft']]);
		$g = self::evaluate(['2026-12-01' => 60000], [$atLeast], '2026-12-20', 'number', self::MONDAY, 0);
		$this->assertSame(12, $g['daysLeft']);
		$g = self::evaluate(['2026-12-01' => 104000], [$atLeast], '2026-12-20', 'number', self::MONDAY, 0);
		$this->assertSame('met', $g['state']);

		// 31 Dec at 96 of 100: can't be met once the value is in, needed until then
		$settled = self::evaluate(['2026-12-01' => 90000, '2026-12-31' => 6000], [$atLeast], '2026-12-31', 'number', self::MONDAY, 0, '2026-12-31');
		$this->assertSame(['cantBeMet', 96, 4, 0], [$settled['state'], $settled['progress'], $settled['remaining'], $settled['daysLeft']]);
		$this->assertTrue($settled['neededAtDayStart']);
		$open = self::evaluate(['2026-12-01' => 96000], [$atLeast], '2026-12-31', 'number', self::MONDAY, 0, '2026-12-31');
		$this->assertSame(['neededToday', 4, 1], [$open['state'], $open['remaining'], $open['daysLeft']]);
		$this->assertTrue($open['neededAtDayStart']);

		// At most 50 km per week: met on Sunday with a value, on track without
		$atMost = ['comparison' => 'atMost', 'value' => 50000, 'aggregate' => 'sum', 'since' => '2026-12-07'];
		$g = self::evaluate(['2026-12-07' => 30000, '2026-12-13' => 12000], [$atMost], '2026-12-13', 'number', self::MONDAY, 0);
		$this->assertSame('met', $g['state']);
		$g = self::evaluate(['2026-12-07' => 42000], [$atMost], '2026-12-13', 'number', self::MONDAY, 0);
		$this->assertSame(['onTrack', 8], [$g['state'], $g['remaining']]);

		// At most 0 on its last day with a 0: settled, so met
		$zero = ['comparison' => 'atMost', 'value' => 0, 'aggregate' => 'sum', 'since' => '2026-12-07'];
		$this->assertSame('met', self::evaluate(['2026-12-13' => 0], [$zero], '2026-12-13', 'number', self::MONDAY, 0)['state']);
		$this->assertSame('atLimit', self::evaluate([], [$zero], '2026-12-13', 'number', self::MONDAY, 0)['state']);
	}

	public function testAnAtLeastTotalAllowingNegativeValuesIsntMetWhileADayIsOpen(): void {
		$v = ['value' => 10000, 'aggregate' => 'sum', 'unit' => 'month', 'since' => '2026-12-01'];
		$values = ['2026-12-01' => 18000];

		$negative = self::evaluate($values, [$v], '2026-12-20', 'number', self::MONDAY, 1, null, true);
		$this->assertSame(['inProgress', 18, null], [$negative['state'], $negative['progress'], $negative['remaining']]);
		// The setting as the track has it now decides, whatever the stored values
		$this->assertSame('met', self::evaluate($values, [$v], '2026-12-20', 'number', self::MONDAY, 1)['state']);
		// Settled on the last day
		$last = self::evaluate($values + ['2026-12-31' => 0], [$v], '2026-12-31', 'number', self::MONDAY, 1, null, true);
		$this->assertSame('met', $last['state']);
	}

	public function testANumberAverageIsSettledOnceItsLastDayHasAValue(): void {
		$between = ['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'since' => '2026-12-07'];
		$at = fn (array $values, array $v = []): array => self::evaluate($values, [$v + $between], '2026-12-13', 'number', self::MONDAY, 1);

		$met = $at(['2026-12-07' => 71000, '2026-12-13' => 71400]);
		$this->assertSame(['met', 71.2, 0], [$met['state'], $met['progress'], $met['daysLeft']]);
		$this->assertSame('inProgress', $at(['2026-12-07' => 71200])['state']);
		$over = $at(['2026-12-07' => 72000, '2026-12-13' => 72800]);
		$this->assertSame(['overLimit', 72.4, null], [$over['state'], $over['progress'], $over['remaining']]);

		$atLeast = ['comparison' => 'atLeast', 'value' => 7000, 'value2' => null];
		$below = $at(['2026-12-07' => 6500, '2026-12-13' => 7100], $atLeast);
		$this->assertSame(['cantBeMet', 6.8, null], [$below['state'], $below['progress'], $below['remaining']]);
	}

	public function testADailyNumberGoalIsMetOnceTodaysValueIsIn(): void {
		$v = ['value' => 7000, 'aggregate' => 'average', 'unit' => 'day', 'since' => '2026-12-07'];
		$this->assertSame('met', self::evaluate(['2026-12-13' => 7500], [$v], '2026-12-13', 'number', self::MONDAY, 1)['state']);
		$this->assertSame('cantBeMet', self::evaluate(['2026-12-13' => 6500], [$v], '2026-12-13', 'number', self::MONDAY, 1)['state']);
		$this->assertSame('noEntries', self::evaluate([], [$v], '2026-12-13', 'number', self::MONDAY, 1)['state']);
	}

	public function testASettledAverageComparesExactlyNotAsShown(): void {
		// 72.000333… is shown as 72.000 at 3 decimals, and is still over 72
		$v = ['comparison' => 'between', 'value' => 70000, 'value2' => 72000, 'aggregate' => 'average', 'since' => '2026-12-07'];
		$g = self::evaluate(['2026-12-07' => 72000, '2026-12-12' => 72000, '2026-12-13' => 72001], [$v], '2026-12-13', 'number', self::MONDAY, 3);
		$this->assertSame('overLimit', $g['state']);
		$this->assertEquals(72, $g['progress']);
	}

	public function testAnUpperLimitMetEarlyJoinsTheGoalStreak(): void {
		// Two empty weeks met "at most 3", then 2 of 3 on Sunday
		$v = ['comparison' => 'atMost', 'value' => 3, 'since' => '2026-11-23'];
		$g = self::evaluate(self::ticks(['2026-12-07', '2026-12-08']), [$v], '2026-12-13');
		$this->assertSame('met', $g['state']);
		$this->assertSame(self::goalRun(true, 3, '2026-11-23', '2026-12-13'), $g['current']);
		$this->assertSame(2, $g['periodsMet']); // finished periods only

		// At least 3, met on Saturday: as before
		$atLeast = self::evaluate(self::ticks(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-07', '2026-12-08', '2026-12-12']), [['since' => '2026-11-23']], '2026-12-12');
		$this->assertSame('met', $atLeast['state']);
		$this->assertSame(3, $atLeast['current']['length'] ?? null);
	}

	public function testDaysAfterAnArchiveDayStayOpen(): void {
		// Archived on Saturday with Saturday ticked, 3 of at most 3: Sunday still counts as open
		$g = self::evaluate(self::ticks(['2026-12-07', '2026-12-08', '2026-12-12']), [['comparison' => 'atMost', 'value' => 3, 'since' => '2026-12-07']], '2026-12-12');
		$this->assertSame(['atLimit', 1], [$g['state'], $g['daysLeft']]);
	}

	// --- Periods that end when the goal is met (untilMet). 1 Dec 2026 is a Tuesday, 7 Dec a Monday ---

	/**
	 * Exactly 3 times within 10 days, from 1 Dec.
	 *
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function untilMet(array $overrides = []): array {
		return $overrides + ['periodType' => 'untilMet', 'comparison' => 'exactly', 'value' => 3, 'unit' => 'day', 'count' => 10, 'since' => '2026-12-01'];
	}

	/**
	 * Evaluated with the end day as the real today.
	 *
	 * @param array<string, int> $values
	 * @param array<string, mixed> $version
	 */
	private static function asOf(string $day, array $values, array $version, string $type = 'boolean', bool $allowNegative = false): array {
		return self::evaluate($values, [$version], $day, $type, self::MONDAY, $type === 'number' ? 1 : null, $day, $allowNegative);
	}

	/**
	 * @return array{string, string, string, int|float|null, int|float|null, int, bool} from, to, state, progress, remaining, daysLeft, neededAtDayStart
	 */
	private static function open(array $g): array {
		return [$g['period']['from'], $g['period']['to'], $g['state'], $g['progress'], $g['remaining'], $g['daysLeft'], $g['neededAtDayStart']];
	}

	/**
	 * @return array<string, array{string, array<string, int>, array<string, mixed>, string, array<int, mixed>, 5?: bool}>
	 */
	public static function untilMetStates(): array {
		$early = self::ticks(['2026-12-03', '2026-12-06', '2026-12-09']);
		$late = self::ticks(['2026-12-03', '2026-12-08', '2026-12-14']);
		$short = self::ticks(['2026-12-03', '2026-12-08']);
		$counter = self::untilMet(['value' => 8, 'count' => 3]);
		$km = self::untilMet(['comparison' => 'atLeast', 'value' => 20000, 'aggregate' => 'sum', 'unit' => 'week', 'count' => 2, 'since' => '2026-12-07']);
		$run = ['2026-12-07' => 12000, '2026-12-09' => 6500];
		$mood = self::untilMet(['comparison' => 'atLeast', 'value' => 2, 'options' => [5], 'unit' => 'week', 'count' => 1, 'since' => '2026-12-07']);
		$moods = ['2026-12-08' => 5, '2026-12-13' => 3];
		$daily = self::untilMet(['comparison' => 'atLeast', 'value' => 1, 'count' => 1]);
		$days = self::ticks(['2026-12-01', '2026-12-02', '2026-12-05']);
		return [
			'1 met early, closing today' => ['boolean', $early, self::untilMet(), '2026-12-09', ['2026-12-01', '2026-12-10', 'met', 3, null, 0, false]],
			'2 the next period starts the day after' => ['boolean', $early, self::untilMet(), '2026-12-12', ['2026-12-10', '2026-12-19', 'onTrack', 0, 3, 8, false]],
			'3 needed on the expected last day' => ['boolean', $short, self::untilMet(), '2026-12-10', ['2026-12-01', '2026-12-10', 'neededToday', 2, 1, 1, true]],
			'4 overdue' => ['boolean', $short, self::untilMet(), '2026-12-11', ['2026-12-01', '2026-12-10', 'overdue', 2, 1, 0, true]],
			'5 reached late' => ['boolean', $late, self::untilMet(), '2026-12-14', ['2026-12-01', '2026-12-10', 'reachedLate', 3, null, 0, true]],
			'6 after a late period' => ['boolean', $late, self::untilMet(), '2026-12-15', ['2026-12-15', '2026-12-24', 'onTrack', 0, 3, 10, false]],
			'can\'t be met on time' => ['boolean', self::ticks(['2026-12-03']), self::untilMet(), '2026-12-10', ['2026-12-01', '2026-12-10', 'cantBeMet', 1, 2, 1, false]],
			'8 a Counter at its exact value' => ['counter', ['2026-12-01' => 5, '2026-12-02' => 3], $counter, '2026-12-02', ['2026-12-01', '2026-12-03', 'atLimit', 8, null, 0, false]],
			'9 a Counter past its exact value' => ['counter', ['2026-12-01' => 5, '2026-12-02' => 4], $counter, '2026-12-02', ['2026-12-01', '2026-12-03', 'overLimit', 9, null, 0, false]],
			'late and past an exact value is late' => ['counter', ['2026-12-01' => 5, '2026-12-06' => 4], $counter, '2026-12-06', ['2026-12-01', '2026-12-03', 'reachedLate', 9, null, 0, true]],
			'10 the excess isn\'t carried' => ['counter', ['2026-12-01' => 10], ['comparison' => 'atLeast'] + $counter, '2026-12-02', ['2026-12-02', '2026-12-04', 'onTrack', 0, 8, 3, false]],
			'11 a total on its expected last day' => ['number', $run, $km, '2026-12-20', ['2026-12-07', '2026-12-20', 'neededToday', 18.5, 1.5, 1, true]],
			'12 settled short' => ['number', $run + ['2026-12-20' => 1000], $km, '2026-12-20', ['2026-12-07', '2026-12-20', 'cantBeMet', 19.5, 0.5, 0, true]],
			'13 then overdue' => ['number', $run + ['2026-12-20' => 1000], $km, '2026-12-21', ['2026-12-07', '2026-12-20', 'overdue', 19.5, 0.5, 0, true]],
			'14 then reached late' => ['number', $run + ['2026-12-20' => 1000, '2026-12-22' => 3000], $km, '2026-12-22', ['2026-12-07', '2026-12-20', 'reachedLate', 22.5, null, 0, true]],
			'a Number exactly at its value is settled' => ['number', ['2026-12-07' => 20000], ['comparison' => 'exactly'] + $km, '2026-12-07', ['2026-12-07', '2026-12-20', 'met', 20, null, 0, false]],
			'15 negative values' => ['number', ['2027-02-02' => 12000, '2027-02-03' => -5000], self::untilMet(['comparison' => 'atLeast', 'value' => 10000, 'aggregate' => 'sum', 'unit' => 'month', 'count' => 1, 'since' => '2027-01-31']), '2027-02-03', ['2027-02-03', '2027-03-02', 'onTrack', -5, 15, 27, false], true],
			'17 weeks are 7 days each from the start' => ['boolean', [], self::untilMet(['comparison' => 'atLeast', 'unit' => 'week', 'count' => 2, 'since' => '2026-12-03']), '2026-12-03', ['2026-12-03', '2026-12-16', 'onTrack', 0, 3, 14, false]],
			'18 another option settles the day' => ['choice', $moods, $mood, '2026-12-13', ['2026-12-07', '2026-12-13', 'cantBeMet', 1, 1, 0, true]],
			'18 and is overdue the day after' => ['choice', $moods, $mood, '2026-12-14', ['2026-12-07', '2026-12-13', 'overdue', 1, 1, 0, true]],
			'19 daily, needed' => ['boolean', $days, $daily, '2026-12-03', ['2026-12-03', '2026-12-03', 'neededToday', 0, 1, 1, true]],
			'19 daily, overdue' => ['boolean', $days, $daily, '2026-12-04', ['2026-12-03', '2026-12-03', 'overdue', 0, 1, 0, true]],
			'19 daily, late' => ['boolean', $days, $daily, '2026-12-05', ['2026-12-03', '2026-12-03', 'reachedLate', 1, null, 0, true]],
			'19 daily, the next' => ['boolean', $days, $daily, '2026-12-06', ['2026-12-06', '2026-12-06', 'neededToday', 0, 1, 1, true]],
		];
	}

	/**
	 * @dataProvider untilMetStates
	 * @param array<string, int> $values
	 * @param array<string, mixed> $version
	 * @param array<int, mixed> $expected
	 */
	public function testAnOpenUntilMetPeriod(string $type, array $values, array $version, string $day, array $expected, bool $allowNegative = false): void {
		// assertEquals: 20 and 20.0 are the same on the wire
		$this->assertEquals($expected, self::open(self::asOf($day, $values, $version, $type, $allowNegative)));
	}

	public function testUntilMetResults(): void {
		$early = self::asOf('2026-12-12', self::ticks(['2026-12-03', '2026-12-06', '2026-12-09']), self::untilMet());
		$this->assertSame([1, 1], [$early['periodsMet'], $early['periodsEvaluated']]);
		$this->assertSame(self::goalRun(true, 1, '2026-12-01', '2026-12-09'), $early['current']);

		$late = self::asOf('2026-12-15', self::ticks(['2026-12-03', '2026-12-08', '2026-12-14']), self::untilMet());
		$this->assertSame([0, 1], [$late['periodsMet'], $late['periodsEvaluated']]);
		$this->assertSame(self::goalRun(false, 1, '2026-12-01', '2026-12-14'), $late['current']);

		// Past an exact value: missed, though on time
		$over = self::asOf('2026-12-03', ['2026-12-01' => 5, '2026-12-02' => 4], self::untilMet(['value' => 8, 'count' => 3]), 'counter');
		$this->assertSame([0, 1, '2026-12-03'], [$over['periodsMet'], $over['periodsEvaluated'], $over['period']['from']]);

		// The first day a total reaches its value counts, though a later negative value takes it back under
		$negative = self::asOf('2027-02-03', ['2027-02-02' => 12000, '2027-02-03' => -5000], self::untilMet(['comparison' => 'atLeast', 'value' => 10000, 'aggregate' => 'sum', 'unit' => 'month', 'count' => 1, 'since' => '2027-01-31']), 'number', true);
		$this->assertSame(self::goalRun(true, 1, '2027-01-31', '2027-02-02'), $negative['current']);

		// Within a day, three days late
		$daily = self::asOf('2026-12-06', self::ticks(['2026-12-01', '2026-12-02', '2026-12-05']), self::untilMet(['comparison' => 'atLeast', 'value' => 1, 'count' => 1]));
		$this->assertSame([2, 3], [$daily['periodsMet'], $daily['periodsEvaluated']]);
		$this->assertSame(self::goalRun(true, 2, '2026-12-01', '2026-12-02'), $daily['longestStreak']);
	}

	public function testWithinTenDaysOfTheLastTime(): void {
		$g = self::asOf('2026-12-07', self::ticks(['2026-12-02', '2026-12-05']), self::untilMet(['comparison' => 'atLeast', 'value' => 1]));

		$this->assertSame(['from' => '2026-12-06', 'to' => '2026-12-15'], $g['period']);
		$this->assertSame(self::goalRun(true, 2, '2026-12-01', '2026-12-05'), $g['current']);
	}

	/**
	 * @return list<array{string, int, string}>
	 */
	public static function monthPeriods(): array {
		return [
			['2027-01-28', 1, '2027-02-27'],
			['2027-01-29', 1, '2027-02-28'],
			['2027-01-31', 1, '2027-02-28'],
			['2027-02-01', 1, '2027-02-28'],
			['2027-02-28', 1, '2027-03-31'],
			['2028-01-29', 1, '2028-02-28'],
			['2028-01-30', 1, '2028-02-29'],
			['2028-01-31', 1, '2028-02-29'],
			['2028-02-28', 1, '2028-03-27'],
			['2028-02-29', 1, '2028-03-31'],
			['2027-04-30', 1, '2027-05-31'],
			['2027-03-31', 2, '2027-05-31'],
			['2028-02-29', 12, '2029-02-28'],
			['2027-02-28', 12, '2028-02-29'],
			// Across the new year
			['2026-12-01', 1, '2026-12-31'],
			['2026-12-15', 1, '2027-01-14'],
			['2026-12-31', 2, '2027-02-28'],
		];
	}

	/**
	 * @dataProvider monthPeriods
	 */
	public function testMonthsEndTheDayBeforeTheSameDateOrOnTheMonthEnd(string $start, int $months, string $last): void {
		$day = (int)StatsService::dayNumber($start);
		$this->assertSame(StatsService::dayNumber($last), GoalEvaluator::monthPeriodLastDay($day, $months));
		$g = self::asOf($start, [], self::untilMet(['comparison' => 'atLeast', 'value' => 1, 'unit' => 'month', 'count' => $months, 'since' => $start]));
		$this->assertSame(['from' => $start, 'to' => $last], $g['period']);
	}

	public function testAnEditToAnEarlierDayMovesEveryLaterUntilMetPeriod(): void {
		$dates = [];
		for ($d = new \DateTimeImmutable('2026-10-03', new \DateTimeZone('UTC')); $d->format('Y-m-d') <= '2026-12-16'; $d = $d->modify('+3 days')) {
			$dates[] = $d->format('Y-m-d');
		}
		$goal = self::untilMet(['since' => '2026-10-01']);
		// 3, 6, 9 Oct; then 12, 15, 18 Oct; …: the 8th closes on 11 Dec, after 9 days each
		$before = self::asOf('2026-12-16', self::ticks($dates), $goal);
		$after = self::asOf('2026-12-16', self::ticks(['2026-10-02', ...$dates]), $goal);

		$this->assertSame(['from' => '2026-12-12', 'to' => '2026-12-21'], $before['period']);
		$this->assertSame([8, 8, 1], [$before['periodsMet'], $before['periodsEvaluated'], $before['progress']]);
		// One tick earlier fills the first period by 6 Oct, so each later one closes a tick earlier
		$this->assertSame(['from' => '2026-12-09', 'to' => '2026-12-18'], $after['period']);
		$this->assertSame([8, 8, 2], [$after['periodsMet'], $after['periodsEvaluated'], $after['progress']]);
	}

	public function testANewGoalFromTodayCutsAnOverduePeriodShort(): void {
		$g = self::evaluate(self::ticks(['2026-12-03', '2026-12-08']), [
			self::untilMet(['until' => '2026-12-12']),
			self::untilMet(['id' => 2, 'since' => '2026-12-12']),
		], '2026-12-12');

		$this->assertSame(['from' => '2026-12-12', 'to' => '2026-12-21'], $g['period']);
		$this->assertNull($g['current']);
		$this->assertSame(0, $g['periodsEvaluated']);
	}

	public function testEndingAnOverdueGoalCutsItsPeriodShort(): void {
		// 1 to 3 Nov met, then overdue since 14 Nov
		$g = self::evaluate(self::ticks(['2026-11-01', '2026-11-02', '2026-11-03']), [self::untilMet(['since' => '2026-11-01', 'until' => '2026-12-12'])], '2026-12-12');

		$this->assertSame([null, null, null], [$g['versionId'], $g['state'], $g['current']]);
		$this->assertSame([1, 1], [$g['periodsMet'], $g['periodsEvaluated']]);
	}

	public function testAnEndedUntilMetGoalKeepsThePeriodsItReached(): void {
		$g = self::evaluate(self::ticks(['2026-12-03', '2026-12-06', '2026-12-09', '2026-12-10', '2026-12-11']), [self::untilMet(['until' => '2026-12-10'])], '2026-12-12');

		$this->assertNull($g['period']);
		$this->assertSame([1, 1], [$g['periodsMet'], $g['periodsEvaluated']]);
	}

	public function testTheDayBeforeAnUntilMetVersionEndsItsPeriodWasStillOpen(): void {
		// As calendar periods: `to` the day before `until` answers as that day did
		$g = self::evaluate(self::ticks(['2026-12-03', '2026-12-08']), [self::untilMet(['until' => '2026-12-12'])], '2026-12-11');

		$this->assertSame('overdue', $g['state']);
	}

	public function testUntilMetIsAPeriodOfItsOwn(): void {
		$ticks = self::ticks(self::range('2026-11-01', '2026-12-04'));
		$counts = function (array $first, array $second) use ($ticks): array {
			$g = self::evaluate($ticks, [['since' => '2026-11-11', 'until' => '2026-12-01'] + $first, ['id' => 2, 'since' => '2026-12-01'] + $second], '2026-12-04');
			return [$g['periodsEvaluated'], $g['current']['from']];
		};
		$tenDays = self::untilMet(['comparison' => 'atLeast', 'value' => 3]);

		// Fixed, then untilMet, on the same days: a new stretch
		$this->assertSame([1, '2026-12-01'], $counts(['periodType' => 'fixed'] + $tenDays, $tenDays));
		// The same period carries on: 11 to 13 Nov, …, 26 to 28 Nov, 29 and 30 Nov cut short, 1 to 3 Dec
		$this->assertSame([7, '2026-11-11'], $counts($tenDays, $tenDays));
		// 1 day too, unlike calendar and fixed
		$oneDay = ['value' => 1, 'count' => 1] + $tenDays;
		$this->assertSame([3, '2026-12-01'], $counts(['periodType' => 'calendar'] + $oneDay, $oneDay));
		$this->assertSame([3, '2026-12-01'], $counts(['periodType' => 'fixed'] + $oneDay, $oneDay));
	}

	/**
	 * @return list<array{string, int, string, string, bool}>
	 */
	public static function untilMetGaps(): array {
		return [
			['day', 10, '2026-12-01', '2026-12-01', true],
			['day', 10, '2026-12-01', '2026-12-02', false],
			['week', 2, '2026-12-01', '2026-12-07', true],
			['week', 2, '2026-12-01', '2026-12-08', false],
			['month', 3, '2026-12-01', '2026-12-31', true],
			['month', 3, '2026-12-01', '2027-01-01', false],
		];
	}

	/**
	 * A whole day, 7 days or a month without a goal, whatever the count, starts the goal streak afresh.
	 *
	 * @dataProvider untilMetGaps
	 */
	public function testAGapBetweenUntilMetVersions(string $unit, int $count, string $until, string $since, bool $carries): void {
		$goal = self::untilMet(['comparison' => 'atLeast', 'value' => 1, 'unit' => $unit, 'count' => $count]);
		$g = self::evaluate(['2026-11-30' => 1, $since => 1], [
			['since' => '2026-11-30', 'until' => $until] + $goal,
			['id' => 2, 'since' => $since] + $goal,
		], $since);

		$this->assertSame($carries ? 2 : 1, $g['current']['length']);
		$this->assertSame($carries ? '2026-11-30' : $since, $g['current']['from']);
	}

	public function testAnOpenUntilMetPeriodSureToBeMissedIsAGoalBreakAtOnce(): void {
		// 1 to 3 Dec met; the next from 4 Dec, expected by 13 Dec
		$met = ['2026-12-01', '2026-12-02', '2026-12-03'];
		$on = fn (string $day, array $more = []): array => self::asOf($day, self::ticks([...$met, ...$more]), self::untilMet());
		$streak = self::goalRun(true, 1, '2026-12-01', '2026-12-03');

		$this->assertSame(self::goalRun(true, 2, '2026-12-01', '2026-12-06'), $on('2026-12-06', ['2026-12-04', '2026-12-05', '2026-12-06'])['current']);
		$this->assertSame(['neededToday', $streak], [$on('2026-12-11')['state'], $on('2026-12-11')['current']]);

		$cant = $on('2026-12-12');
		$this->assertSame(['cantBeMet', self::goalRun(false, 1, '2026-12-04', '2026-12-12')], [$cant['state'], $cant['current']]);
		// Periods met and the longest goal streak only know finished periods
		$this->assertSame([1, 1, $streak], [$cant['periodsMet'], $cant['periodsEvaluated'], $cant['longestStreak']]);

		$overdue = $on('2026-12-20');
		$this->assertSame(['overdue', self::goalRun(false, 1, '2026-12-04', '2026-12-20')], [$overdue['state'], $overdue['current']]);
	}

	public function testAnOverduePeriodAddsToAGoalBreakAndAtLimitChangesNothing(): void {
		// 1 to 14 Dec late, the next from 15 Dec expected by 24 Dec
		$g = self::asOf('2026-12-27', self::ticks(['2026-12-03', '2026-12-08', '2026-12-14']), self::untilMet());
		$this->assertSame(self::goalRun(false, 2, '2026-12-01', '2026-12-27'), $g['current']);

		$counter = self::untilMet(['value' => 8, 'count' => 3]);
		$atLimit = self::asOf('2026-12-02', ['2026-12-01' => 8, '2026-12-02' => 8], $counter, 'counter');
		$this->assertSame(['atLimit', self::goalRun(true, 1, '2026-12-01', '2026-12-01')], [$atLimit['state'], $atLimit['current']]);
		$over = self::asOf('2026-12-02', ['2026-12-01' => 8, '2026-12-02' => 9], $counter, 'counter');
		$this->assertSame(['overLimit', self::goalRun(false, 1, '2026-12-02', '2026-12-02')], [$over['state'], $over['current']]);
	}

	public function testACalendarGoalStillEndsItsGoalStreakOnlyWhenThePeriodEnds(): void {
		// The rule above is untilMet's alone
		$g = self::evaluate(self::ticks(['2026-11-23', '2026-11-24', '2026-11-25']), [['since' => '2026-11-23']], '2026-12-06');

		$this->assertSame(['cantBeMet', self::goalRun(true, 1, '2026-11-23', '2026-11-29')], [$g['state'], $g['current']]);
	}

	public function testAnArchivedTracksOverduePeriodStaysAsOfTheArchiveDay(): void {
		// The end day is the archive day, with no real today
		$g = self::evaluate(self::ticks(['2026-12-03', '2026-12-08']), [self::untilMet()], '2026-12-12');

		$this->assertSame(['overdue', false], [$g['state'], $g['neededAtDayStart']]);
		$this->assertSame('2026-12-12', $g['current']['to']);
	}

	public function testThreeYearsOfDailyEntriesAreWalkedOnce(): void {
		// 1112 days: about 1 ms, the same as a fixed goal of 3 days (PHP 8.3, 16 Dec 2026)
		$values = self::ticks(self::range('2023-12-01', '2026-12-16'), 2);
		$g = self::asOf('2026-12-16', $values, self::untilMet(['comparison' => 'atLeast', 'value' => 6, 'since' => '2023-12-01']), 'counter');

		// 370 periods of 3 days, then 15 and 16 Dec
		$this->assertSame([370, 370, 4], [$g['periodsMet'], $g['periodsEvaluated'], $g['progress']]);
		$this->assertSame(['from' => '2026-12-15', 'to' => '2026-12-24'], $g['period']);
	}

	// --- A 1-day Number goal in total ---

	public function testADailyTotalMissesAnEmptyDayWhereAnAverageSkipsIt(): void {
		$values = ['2026-12-01' => 12000, '2026-12-03' => 10000];
		$daily = ['value' => 10000, 'unit' => 'day', 'since' => '2026-12-01'];
		$total = self::evaluate($values, [['aggregate' => 'sum'] + $daily], '2026-12-04', 'number', self::MONDAY, 0);
		$average = self::evaluate($values, [['aggregate' => 'average'] + $daily], '2026-12-04', 'number', self::MONDAY, 0);

		$this->assertSame([2, 3], [$total['periodsMet'], $total['periodsEvaluated']]);
		$this->assertSame([2, 2], [$average['periodsMet'], $average['periodsEvaluated']]);
		$this->assertSame(['neededToday', 'noEntries'], [$total['state'], $average['state']]);
		// Settled once today has its value
		$this->assertSame('cantBeMet', self::evaluate($values + ['2026-12-04' => 9000], [['aggregate' => 'sum'] + $daily], '2026-12-04', 'number', self::MONDAY, 0)['state']);
	}
}
