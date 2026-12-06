<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

/**
 * A goal version's fields, read and checked against its track: what the API
 * (create, add a version, fix) and the JSON import accept. Values are as
 * stored: a count or a Counter value as is, a Number in thousandths.
 *
 * Checks run in the order comparison, period (type, unit, count), aggregate, options, value,
 * value2, then the values against the comparison, so the first wrong field
 * is the one named.
 */
final class GoalFields {
	public const MAX_PERIOD_COUNT = 99;

	/**
	 * @param ?list<int> $options Choice: the chosen places, ascending
	 */
	public function __construct(
		public readonly string $comparison,
		public readonly int $value,
		public readonly ?int $value2,
		public readonly ?string $aggregate,
		public readonly string $periodType,
		public readonly string $unit,
		public readonly int $count,
		public readonly ?array $options,
	) {
	}

	/**
	 * @param array<array-key, mixed> $params `comparison`, `value`, `value2`,
	 *                                        `aggregate`, `period` (`type`, `unit`, `count`) and `options`, as sent
	 * @param string $type The track's type
	 * @param int $decimalPlaces A Number's decimal places (3 for an import, which takes values as stored)
	 * @param bool $allowNegative A Number's setting
	 * @param int $optionCount A Choice's number of options
	 * @throws InvalidValueException
	 */
	public static function parse(array $params, string $type, int $decimalPlaces, bool $allowNegative, int $optionCount): self {
		$comparison = $params['comparison'] ?? null;
		if (!is_string($comparison) || !in_array($comparison, GoalEvaluator::COMPARISONS, true)) {
			throw new InvalidValueException('Unknown value "' . self::shown($comparison) . '" for comparison');
		}

		[$periodType, $unit, $count] = self::period($params['period'] ?? null);
		$aggregate = self::aggregate($params['aggregate'] ?? null, $type, $unit);
		$options = self::options($params['options'] ?? null, $type, $optionCount);

		$isCount = $type === 'boolean' || $type === 'choice';
		$maxDays = match ($unit) {
			'week' => 7 * $count,
			'month' => 31 * $count,
			default => 1,
		};
		$readValue = function (mixed $raw) use ($type, $isCount, $maxDays, $unit, $count, $decimalPlaces, $allowNegative): int {
			if ($isCount) {
				$days = TickService::parseWholeNumber($raw, false);
				if ($days === null || $days > $maxDays) {
					throw new InvalidValueException('Yes/No and Choice goals take a whole number of days, 0 to ' . $maxDays . ' per ' . self::periodText($unit, $count));
				}
				return $days;
			}
			if ($type === 'number') {
				if ($raw === null || $raw === '' || is_bool($raw)) {
					throw new InvalidValueException(NumberValue::NOT_A_NUMBER);
				}
				$milli = NumberValue::parse($raw, $decimalPlaces);
				if ($milli < 0 && !$allowNegative) {
					throw new InvalidValueException('This track doesn\'t allow negative values');
				}
				return $milli;
			}
			$number = TickService::parseWholeNumber($raw, false);
			if ($number === null) {
				throw new InvalidValueException('Counter goals take a whole number, 0 or more');
			}
			if ($number > TickService::MAX_VALUE) {
				throw new InvalidValueException('Counter goals can be at most ' . TickService::MAX_VALUE);
			}
			return $number;
		};

		$value = $readValue($params['value'] ?? null);
		/** @var mixed $raw2 */
		$raw2 = $params['value2'] ?? null;
		$sent2 = $raw2 !== null && $raw2 !== '';
		if ($comparison === 'between' && !$sent2) {
			throw new InvalidValueException('Between needs two values');
		}
		if ($comparison !== 'between' && $sent2) {
			throw new InvalidValueException('value2 is only for between');
		}
		$value2 = $sent2 ? $readValue($raw2) : null;

		// A Number's goal may sit at or below 0 (a temperature, a balance); counts and Counters can't
		if ($comparison === 'atLeast' && $type !== 'number' && $value < 1) {
			throw new InvalidValueException('At least starts at 1');
		}
		if ($value2 !== null && $value >= $value2) {
			throw new InvalidValueException('The first value must be below the second');
		}

		return new self($comparison, $value, $value2, $aggregate, $periodType, $unit, $count, $options);
	}

	/**
	 * The fields for an `Idempotency-Key` fingerprint: whole numbers as read
	 * when they can be (so `"3"` and `3` match, as `delta` elsewhere), anything
	 * else as sent, strings trimmed.
	 *
	 * @param array<array-key, mixed> $params
	 * @return list<mixed>
	 */
	public static function fingerprint(array $params): array {
		$read = static fn (mixed $v): mixed => TickService::parseWholeNumber($v, true) ?? (is_string($v) ? trim($v) : $v);
		/** @var mixed $period */
		$period = $params['period'] ?? null;
		/** @var mixed $options */
		$options = $params['options'] ?? null;
		return [
			$params['comparison'] ?? null,
			$read($params['value'] ?? null),
			$read($params['value2'] ?? null),
			$params['aggregate'] ?? null,
			is_array($period) ? [$period['type'] ?? null, $period['unit'] ?? null, $read($period['count'] ?? null)] : $period,
			is_array($options) ? array_map($read, array_values($options)) : $options,
		];
	}

	/**
	 * "week", "2 weeks", "month", "3 months", "day": what a period is called in messages.
	 */
	public static function periodText(string $unit, int $count): string {
		return $count === 1 ? $unit : $count . ' ' . $unit . 's';
	}

	/**
	 * The period's type (missing or empty is calendar), unit and count.
	 *
	 * @return array{0: string, 1: string, 2: int}
	 * @throws InvalidValueException
	 */
	private static function period(mixed $period): array {
		if (!is_array($period)) {
			$period = [];
		}
		/** @var mixed $type */
		$type = $period['type'] ?? null;
		if ($type === null || $type === '') {
			$type = GoalEvaluator::PERIOD_CALENDAR;
		}
		if (!is_string($type) || !in_array($type, GoalEvaluator::PERIOD_TYPES, true)) {
			throw new InvalidValueException('Unknown value "' . self::shown($type) . '" for period type');
		}
		/** @var mixed $unit */
		$unit = $period['unit'] ?? null;
		if (!is_string($unit) || !in_array($unit, GoalEvaluator::UNITS, true)) {
			throw new InvalidValueException('Unknown value "' . self::shown($unit) . '" for period unit');
		}
		/** @var mixed $rawCount */
		$rawCount = $period['count'] ?? null;
		$count = $rawCount === null || $rawCount === '' ? null : TickService::parseWholeNumber($rawCount, false);
		if ($unit === 'day') {
			if ($rawCount !== null && $rawCount !== '' && $count !== 1) {
				throw new InvalidValueException('A day period has a count of 1');
			}
			return [$type, $unit, 1];
		}
		if ($count === null || $count < 1 || $count > self::MAX_PERIOD_COUNT) {
			throw new InvalidValueException('Periods can be 1 to ' . self::MAX_PERIOD_COUNT . ' weeks or months');
		}
		return [$type, $unit, $count];
	}

	/**
	 * @throws InvalidValueException
	 */
	private static function aggregate(mixed $aggregate, string $type, string $unit): ?string {
		$sent = $aggregate !== null && $aggregate !== '';
		if ($type !== 'number') {
			if ($sent) {
				throw new InvalidValueException('aggregate is only for number tracks');
			}
			return null;
		}
		if ($sent && (!is_string($aggregate) || !in_array($aggregate, GoalEvaluator::AGGREGATES, true))) {
			throw new InvalidValueException('Unknown value "' . self::shown($aggregate) . '" for aggregate');
		}
		if ($unit === 'day') {
			// An empty day isn't evaluated, so a day's sum would be its one entry: stored as an average
			if ($aggregate === 'sum') {
				throw new InvalidValueException('A goal per day is always an average');
			}
			return 'average';
		}
		if (!$sent) {
			throw new InvalidValueException('Number goals need sum or average');
		}
		/** @var string $aggregate */
		return $aggregate;
	}

	/**
	 * @return ?list<int>
	 * @throws InvalidValueException
	 */
	private static function options(mixed $options, string $type, int $optionCount): ?array {
		$sent = $options !== null && $options !== '' && $options !== [];
		if ($type !== 'choice') {
			if ($sent) {
				throw new InvalidValueException('options is only for choice tracks');
			}
			return null;
		}
		if (!$sent) {
			throw new InvalidValueException('Choice goals need at least one option');
		}
		$places = [];
		/** @var mixed $raw */
		foreach (is_array($options) ? $options : [$options] as $raw) {
			$place = TickService::parseWholeNumber($raw, false);
			if ($place === null || $place < 1 || $place > $optionCount) {
				throw new InvalidValueException(TickService::choiceMessage($optionCount));
			}
			if (isset($places[$place])) {
				throw new InvalidValueException('An option can only be chosen once');
			}
			$places[$place] = $place;
		}
		ksort($places);
		return array_values($places);
	}

	private static function shown(mixed $value): string {
		if ($value === null) {
			return '';
		}
		return is_scalar($value) ? (string)$value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}
}
