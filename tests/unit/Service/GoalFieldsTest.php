<?php

declare(strict_types=1);

namespace Service;

use OCA\Tickbuddy\Service\GoalFields;
use OCA\Tickbuddy\Service\InvalidValueException;
use OCA\Tickbuddy\Service\NumberValue;
use PHPUnit\Framework\TestCase;

/**
 * Every message of a goal's fields, in the order they are checked.
 */
final class GoalFieldsTest extends TestCase {
	private const WEEK = ['unit' => 'week', 'count' => 1];

	/**
	 * @param array<string, mixed> $params
	 */
	private static function parse(array $params, string $type = 'boolean', bool $allowNegative = false): GoalFields {
		return GoalFields::parse($params + ['comparison' => 'atLeast', 'value' => 3, 'period' => self::WEEK], $type, 1, $allowNegative, 4);
	}

	/**
	 * @return list<array{array<string, mixed>, string, string}>
	 */
	public static function refusals(): array {
		return [
			[['comparison' => 'often'], 'boolean', 'Unknown value "often" for comparison'],
			[['comparison' => null], 'boolean', 'Unknown value "" for comparison'],
			[['period' => ['type' => 'rolling', 'unit' => 'week', 'count' => 1]], 'boolean', 'Unknown value "rolling" for period type'],
			[['period' => ['type' => 'Calendar', 'unit' => 'week', 'count' => 1]], 'boolean', 'Unknown value "Calendar" for period type'],
			[['period' => ['type' => ['calendar'], 'unit' => 'week', 'count' => 1]], 'boolean', 'Unknown value "["calendar"]" for period type'],
			[['period' => ['type' => 'rolling', 'unit' => 'year']], 'boolean', 'Unknown value "rolling" for period type'],
			// Calendar goes with weeks, months and 1 day, fixed with days
			[['value' => 2, 'period' => ['type' => 'calendar', 'unit' => 'day', 'count' => 3]], 'boolean', 'Unknown value "calendar" for period type'],
			[['period' => ['type' => 'fixed', 'unit' => 'week', 'count' => 1]], 'boolean', 'Unknown value "fixed" for period type'],
			[['period' => ['type' => 'fixed', 'unit' => 'month', 'count' => 2]], 'boolean', 'Unknown value "fixed" for period type'],
			[['period' => ['unit' => 'year']], 'boolean', 'Unknown value "year" for period unit'],
			[['period' => 'week'], 'boolean', 'Unknown value "" for period unit'],
			[['period' => ['unit' => 'week', 'count' => 100]], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['period' => ['unit' => 'month', 'count' => 0]], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['period' => ['unit' => 'week']], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['period' => ['unit' => 'day', 'count' => 100]], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['period' => ['unit' => 'day', 'count' => 0]], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['period' => ['unit' => 'day', 'count' => 'two']], 'boolean', 'Periods can be 1 to 99 days, weeks or months'],
			[['aggregate' => 'median'], 'number', 'Unknown value "median" for aggregate'],
			[[], 'number', 'Number goals need sum or average'],
			[['aggregate' => 'sum', 'period' => ['unit' => 'day', 'count' => 1]], 'number', 'A goal per day is always an average'],
			[['period' => ['unit' => 'day', 'count' => 2]], 'number', 'Number goals need sum or average'],
			[['aggregate' => 'sum'], 'counter', 'aggregate is only for number tracks'],
			[[], 'choice', 'Choice goals need at least one option'],
			[['options' => [5]], 'choice', 'Choice tracks take the number of an option, from 1 to 4'],
			[['options' => ['x']], 'choice', 'Choice tracks take the number of an option, from 1 to 4'],
			[['options' => [2, '2']], 'choice', 'An option can only be chosen once'],
			[['options' => [1]], 'boolean', 'options is only for choice tracks'],
			[['value' => 8], 'boolean', 'Yes/No and Choice goals take a whole number of days, 0 to 7 per week'],
			[['value' => 15, 'period' => ['unit' => 'week', 'count' => 2]], 'boolean', 'Yes/No and Choice goals take a whole number of days, 0 to 14 per 2 weeks'],
			[['value' => 2, 'period' => ['unit' => 'day']], 'boolean', 'Yes/No and Choice goals take a whole number of days, 0 to 1 per day'],
			[['value' => 4, 'period' => ['unit' => 'day', 'count' => 3]], 'boolean', 'Yes/No and Choice goals take a whole number of days, 0 to 3 per 3 days'],
			[['value' => 4, 'options' => [1], 'period' => ['unit' => 'day', 'count' => 3]], 'choice', 'Yes/No and Choice goals take a whole number of days, 0 to 3 per 3 days'],
			[['value' => 1.5], 'boolean', 'Yes/No and Choice goals take a whole number of days, 0 to 7 per week'],
			[['value' => -1], 'counter', 'Counter goals take a whole number, 0 or more'],
			[['value' => '2147483648'], 'counter', 'Counter goals can be at most 2147483647'],
			[['value' => 'ten', 'aggregate' => 'sum'], 'number', NumberValue::NOT_A_NUMBER],
			[['value' => null, 'aggregate' => 'sum'], 'number', NumberValue::NOT_A_NUMBER],
			[['value' => 3000000, 'aggregate' => 'sum'], 'number', NumberValue::OUT_OF_RANGE],
			[['value' => -1, 'aggregate' => 'sum'], 'number', 'This track doesn\'t allow negative values'],
			[['comparison' => 'atMost', 'value2' => 5], 'counter', 'value2 is only for between'],
			[['comparison' => 'between'], 'counter', 'Between needs two values'],
			[['value' => 0], 'boolean', 'At least starts at 1'],
			[['value' => 0], 'counter', 'At least starts at 1'],
			[['comparison' => 'between', 'value' => 4, 'value2' => 4], 'counter', 'The first value must be below the second'],
		];
	}

	/**
	 * @dataProvider refusals
	 * @param array<string, mixed> $params
	 */
	public function testRefusals(array $params, string $type, string $message): void {
		$this->expectException(InvalidValueException::class);
		$this->expectExceptionMessage($message);
		self::parse($params, $type);
	}

	public function testADayPeriodNeedsNoCountAndANumberDayGoalIsAnAverage(): void {
		$fields = self::parse(['value' => '7', 'period' => ['unit' => 'day']], 'number');

		$this->assertSame(['day', 1, 'average', 7000], [$fields->unit, $fields->count, $fields->aggregate, $fields->value]);
	}

	public function testNDays(): void {
		$yesNo = self::parse(['value' => 3, 'period' => ['unit' => 'day', 'count' => '3']]);
		$choice = self::parse(['value' => 99, 'options' => [2], 'period' => ['unit' => 'day', 'count' => 99]], 'choice');

		$this->assertSame(['day', 3, 3], [$yesNo->unit, $yesNo->count, $yesNo->value]);
		$this->assertSame([99, 99], [$choice->count, $choice->value]);
	}

	public function testANumberOnNDaysTakesSumOrAverageAndOneDayStaysAnAverage(): void {
		$sum = self::parse(['value' => 20, 'aggregate' => 'sum', 'period' => ['unit' => 'day', 'count' => 3]], 'number');
		$average = self::parse(['value' => 70, 'aggregate' => 'average', 'period' => ['unit' => 'day', 'count' => 2]], 'number');
		$oneDay = self::parse(['value' => 70, 'period' => ['unit' => 'day', 'count' => 1]], 'number');

		$this->assertSame(['sum', 'average', 'average'], [$sum->aggregate, $average->aggregate, $oneDay->aggregate]);
	}

	/**
	 * @return list<array{array<string, mixed>, string}>
	 */
	public static function periodTypes(): array {
		return [
			// Missing or empty: fixed for 2 or more days, calendar otherwise
			[self::WEEK, 'calendar'],
			[self::WEEK + ['type' => ''], 'calendar'],
			[['unit' => 'month', 'count' => 3], 'calendar'],
			[['unit' => 'day'], 'calendar'],
			[['unit' => 'day', 'count' => 1], 'calendar'],
			[['unit' => 'day', 'count' => 3], 'fixed'],
			[['unit' => 'day', 'count' => 7, 'type' => ''], 'fixed'],
			// Sent, where it fits; 1 day takes either
			[self::WEEK + ['type' => 'calendar'], 'calendar'],
			[['unit' => 'day', 'count' => 1, 'type' => 'calendar'], 'calendar'],
			[['unit' => 'day', 'count' => 1, 'type' => 'fixed'], 'fixed'],
			[['unit' => 'day', 'count' => 3, 'type' => 'fixed'], 'fixed'],
		];
	}

	/**
	 * @dataProvider periodTypes
	 * @param array<string, mixed> $period
	 */
	public function testThePeriodType(array $period, string $expected): void {
		$this->assertSame($expected, self::parse(['value' => 1, 'period' => $period])->periodType);
	}

	public function testAFixWithoutATypeKeepsItsOwnWhenItStillFits(): void {
		$parse = fn (array $period, string $keep): string => GoalFields::parse(['comparison' => 'atLeast', 'value' => 1, 'period' => $period], 'boolean', 1, false, 0, $keep)->periodType;

		$this->assertSame('fixed', $parse(['unit' => 'day', 'count' => 1], 'fixed'));
		$this->assertSame('calendar', $parse(['unit' => 'day', 'count' => 1], 'calendar'));
		// It no longer fits: the default for the new period
		$this->assertSame('calendar', $parse(self::WEEK, 'fixed'));
		$this->assertSame('fixed', $parse(['unit' => 'day', 'count' => 3], 'calendar'));
		// A type sent wins
		$this->assertSame('calendar', $parse(['unit' => 'day', 'count' => 1, 'type' => 'calendar'], 'fixed'));
	}

	public function testNumberValuesAreRoundedToTheTracksDecimals(): void {
		$fields = self::parse(['comparison' => 'between', 'value' => '70.04', 'value2' => 72.05, 'aggregate' => 'average'], 'number');

		$this->assertSame([70000, 72100], [$fields->value, $fields->value2]);
	}

	public function testANumberMayAimAtOrBelowZeroWhenTheTrackAllowsIt(): void {
		$fields = self::parse(['value' => '-5', 'aggregate' => 'average'], 'number', true);

		$this->assertSame(-5000, $fields->value);
	}

	public function testZeroTimesIsAtMostOrExactly(): void {
		$this->assertSame(0, self::parse(['comparison' => 'atMost', 'value' => '0'])->value);
		$this->assertSame(0, self::parse(['comparison' => 'exactly', 'value' => 0, 'options' => [1]], 'choice')->value);
	}

	public function testFingerprintReadsWholeNumbers(): void {
		$this->assertSame(
			GoalFields::fingerprint(['comparison' => 'atLeast', 'value' => 3, 'period' => ['unit' => 'week', 'count' => 1], 'options' => [1, 2]]),
			GoalFields::fingerprint(['comparison' => 'atLeast', 'value' => '3', 'period' => ['unit' => 'week', 'count' => '1'], 'options' => ['1', '2']]),
		);
	}

	public function testFingerprintHoldsThePeriodType(): void {
		$this->assertNotSame(
			GoalFields::fingerprint(['comparison' => 'atLeast', 'value' => 3, 'period' => ['type' => 'rolling', 'unit' => 'week', 'count' => 1]]),
			GoalFields::fingerprint(['comparison' => 'atLeast', 'value' => 3, 'period' => ['type' => 'calendar', 'unit' => 'week', 'count' => 1]]),
		);
	}
}
