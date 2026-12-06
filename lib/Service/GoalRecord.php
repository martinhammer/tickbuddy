<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use OCA\Tickbuddy\Db\Goal;
use OCA\Tickbuddy\Db\GoalVersion;
use OCA\Tickbuddy\ResponseDefinitions;

/**
 * A goal with its versions (oldest first) and each Choice version's options,
 * and how the API and the evaluator read them.
 *
 * @psalm-import-type TickbuddyGoal from ResponseDefinitions
 * @psalm-import-type TickbuddyGoalVersion from ResponseDefinitions
 * @psalm-import-type GoalVersionData from GoalEvaluator
 */
final class GoalRecord {
	/**
	 * @param list<GoalVersion> $versions Oldest first
	 * @param array<int, list<int>> $options Version id => chosen places
	 */
	public function __construct(
		public readonly Goal $goal,
		public readonly array $versions,
		public readonly array $options,
	) {
	}

	public function current(): ?GoalVersion {
		foreach ($this->versions as $version) {
			if ($version->getUntilDate() === null) {
				return $version;
			}
		}
		return null;
	}

	public function find(int $versionId): ?GoalVersion {
		foreach ($this->versions as $version) {
			if ($version->getId() === $versionId) {
				return $version;
			}
		}
		return null;
	}

	/**
	 * @return TickbuddyGoal
	 */
	public function toWire(string $trackType): array {
		return [
			'id' => $this->goal->getId(),
			'trackId' => $this->goal->getTrackId(),
			'versions' => array_map(fn (GoalVersion $v) => self::versionToWire($v, $trackType, $this->options[$v->getId()] ?? []), $this->versions),
		];
	}

	/**
	 * @return list<GoalVersionData>
	 */
	public function toEvaluator(): array {
		return array_map(fn (GoalVersion $v) => [
			'id' => $v->getId(),
			'comparison' => $v->getComparison(),
			'value' => $v->getValue(),
			'value2' => $v->getValue2(),
			'aggregate' => $v->getAggregate(),
			'periodType' => $v->getPeriodType(),
			'unit' => $v->getPeriodUnit(),
			'count' => $v->getPeriodCount(),
			'options' => $this->options[$v->getId()] ?? null,
			'since' => $v->getSinceDate(),
			'until' => $v->getUntilDate(),
		], $this->versions);
	}

	/**
	 * A version as the API answers it: a Number's values as decimals, options
	 * only on a Choice, null elsewhere.
	 *
	 * @param list<int> $options The version's chosen places
	 * @return TickbuddyGoalVersion
	 */
	public static function versionToWire(GoalVersion $version, string $trackType, array $options): array {
		$value2 = $version->getValue2();
		return [
			'id' => $version->getId(),
			'goalId' => $version->getGoalId(),
			'comparison' => $version->getComparison(),
			'value' => NumberValue::forWire($version->getValue(), $trackType),
			'value2' => $value2 === null ? null : NumberValue::forWire($value2, $trackType),
			'aggregate' => $trackType === 'number' ? $version->getAggregate() : null,
			'period' => ['type' => $version->getPeriodType(), 'unit' => $version->getPeriodUnit(), 'count' => $version->getPeriodCount()],
			'options' => $trackType === 'choice' ? $options : null,
			'since' => $version->getSinceDate(),
			'until' => $version->getUntilDate(),
		];
	}
}
