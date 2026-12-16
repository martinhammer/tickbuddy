<?php

declare(strict_types=1);

namespace Service;

use OCA\Tickbuddy\Db\Goal;
use OCA\Tickbuddy\Db\GoalMapper;
use OCA\Tickbuddy\Db\GoalOptionMapper;
use OCA\Tickbuddy\Db\GoalVersion;
use OCA\Tickbuddy\Db\GoalVersionMapper;
use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\Db\TrackMapper;
use OCA\Tickbuddy\Db\TrackOption;
use OCA\Tickbuddy\Db\TrackOptionMapper;
use OCA\Tickbuddy\Service\ErrorReason;
use OCA\Tickbuddy\Service\GoalConflictException;
use OCA\Tickbuddy\Service\GoalNotFoundException;
use OCA\Tickbuddy\Service\GoalService;
use OCA\Tickbuddy\Service\InvalidValueException;
use OCA\Tickbuddy\Service\PublicLinkService;
use OCA\Tickbuddy\Service\ReadOnlyTrackException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * GoalService over in-memory mappers: what is stored after each write, and
 * every refusal (with nothing stored). Today is Thursday 2026-12-03.
 */
final class GoalServiceTest extends TestCase {
	private const USER = 'testuser';
	private const WEEKLY = ['comparison' => 'atLeast', 'value' => 3, 'period' => ['unit' => 'week', 'count' => 1]];

	/** @var array<int, Track> */
	private array $tracks = [];
	/** @var array<int, Goal> */
	private array $goals = [];
	/** @var array<int, GoalVersion> */
	private array $versions = [];
	/** @var array<int, list<int>> */
	private array $options = [];
	private int $nextId = 1;
	private IDBConnection $db;
	private GoalService $service;

	protected function setUp(): void {
		$this->tracks = [
			1 => $this->track(1, 'boolean'),
			2 => $this->track(2, 'number'),
			3 => $this->track(3, 'choice'),
			4 => $this->track(4, 'counter', '2026-11-01'),
		];

		$trackMapper = $this->createMock(TrackMapper::class);
		$trackMapper->method('findByIdAndUser')->willReturnCallback(function (int $id, string $user): Track {
			return $user === self::USER && isset($this->tracks[$id]) ? $this->tracks[$id] : throw new DoesNotExistException('');
		});
		$trackOptionMapper = $this->createMock(TrackOptionMapper::class);
		$trackOptionMapper->method('findByTrack')->willReturnCallback(fn (int $trackId) => $trackId === 3
			? array_map(fn () => new TrackOption(), range(1, 5))
			: []);

		$goalMapper = $this->createMock(GoalMapper::class);
		$goalMapper->method('find')->willReturnCallback(function (int $id, string $user): Goal {
			return $user === self::USER && isset($this->goals[$id]) ? $this->goals[$id] : throw new DoesNotExistException('');
		});
		$goalMapper->method('findByUser')->willReturnCallback(fn (string $user, ?int $trackId = null) => array_values(array_filter(
			$this->goals, fn (Goal $g) => $user === self::USER && ($trackId === null || $g->getTrackId() === $trackId))));
		$goalMapper->method('insert')->willReturnCallback(function (Goal $goal): Goal {
			$goal->setId($this->nextId++);
			$this->goals[$goal->getId()] = $goal;
			return $goal;
		});
		$goalMapper->method('delete')->willReturnCallback(function (Goal $goal): Goal {
			unset($this->goals[$goal->getId()]);
			return $goal;
		});
		$goalMapper->method('deleteByIds')->willReturnCallback(function (array $ids): void {
			foreach ($ids as $id) {
				unset($this->goals[$id]);
			}
		});

		$versionMapper = $this->createMock(GoalVersionMapper::class);
		$versionMapper->method('findByGoals')->willReturnCallback(function (array $goalIds): array {
			$byGoal = [];
			$sorted = $this->versions;
			usort($sorted, fn (GoalVersion $a, GoalVersion $b) => strcmp($a->getSinceDate(), $b->getSinceDate()));
			foreach ($sorted as $v) {
				if (in_array($v->getGoalId(), $goalIds, true)) {
					$byGoal[$v->getGoalId()][] = $v;
				}
			}
			return $byGoal;
		});
		$versionMapper->method('findCurrentByGoals')->willReturnCallback(function (array $goalIds): array {
			$current = [];
			foreach ($this->versions as $v) {
				if (in_array($v->getGoalId(), $goalIds, true) && $v->getUntilDate() === null) {
					$current[$v->getGoalId()] = $v;
				}
			}
			return $current;
		});
		$versionMapper->method('insert')->willReturnCallback(function (GoalVersion $v): GoalVersion {
			$v->setId($this->nextId++);
			$this->versions[$v->getId()] = $v;
			return $v;
		});
		$versionMapper->method('update')->willReturnCallback(fn (GoalVersion $v) => $v);
		$versionMapper->method('delete')->willReturnCallback(function (GoalVersion $v): GoalVersion {
			unset($this->versions[$v->getId()]);
			return $v;
		});
		$versionMapper->method('deleteByGoals')->willReturnCallback(function (array $goalIds): void {
			$this->versions = array_filter($this->versions, fn (GoalVersion $v) => !in_array($v->getGoalId(), $goalIds, true));
		});

		$optionMapper = $this->createMock(GoalOptionMapper::class);
		$optionMapper->method('findByVersions')->willReturnCallback(fn (array $ids) => array_intersect_key($this->options, array_flip($ids)));
		$optionMapper->method('insertPlaces')->willReturnCallback(function (int $versionId, string $user, array $places): void {
			if ($places !== []) {
				$this->options[$versionId] = $places;
			}
		});
		$optionMapper->method('deleteByVersions')->willReturnCallback(function (array $ids): void {
			foreach ($ids as $id) {
				unset($this->options[$id]);
			}
		});

		$this->db = $this->createMock(IDBConnection::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_796_000_000);
		$links = $this->createMock(PublicLinkService::class);
		$links->method('todayFor')->willReturn('2026-12-03');

		$this->service = new GoalService($goalMapper, $versionMapper, $optionMapper, $trackMapper, $trackOptionMapper, $this->db, $time, $links);
	}

	private function track(int $id, string $type, ?string $archivedAt = null): Track {
		$track = new Track();
		$track->setId($id);
		$track->setUserId(self::USER);
		$track->setName('Track ' . $id);
		$track->setType($type);
		$track->setArchivedAt($archivedAt);
		if ($type === 'number') {
			$track->setDecimalPlaces(1);
			$track->setAllowNegative(0);
		}
		return $track;
	}

	/**
	 * @return list<array{string, ?string}> Each version's [since, until]
	 */
	private function dates(int $goalId): array {
		$versions = array_values(array_filter($this->versions, fn (GoalVersion $v) => $v->getGoalId() === $goalId));
		usort($versions, fn (GoalVersion $a, GoalVersion $b) => strcmp($a->getSinceDate(), $b->getSinceDate()));
		return array_map(fn (GoalVersion $v) => [$v->getSinceDate(), $v->getUntilDate()], $versions);
	}

	private function assertConflict(callable $write, string $message, string $reason): void {
		try {
			$write();
			$this->fail('Expected a conflict: ' . $message);
		} catch (GoalConflictException $e) {
			$this->assertSame($message, $e->getMessage());
			$this->assertSame($reason, $e->getReason());
		}
	}

	private function assertInvalid(callable $write, string $message): void {
		try {
			$write();
			$this->fail('Expected 400: ' . $message);
		} catch (InvalidValueException $e) {
			$this->assertSame($message, $e->getMessage());
		}
	}

	// --- Create ---

	public function testCreateStoresTheGoalAndItsFirstVersionFromToday(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, null);

		$wire = $record->toWire('boolean');
		$this->assertSame(1, $wire['trackId']);
		$this->assertSame([[
			'id' => 2,
			'goalId' => 1,
			'comparison' => 'atLeast',
			'value' => 3,
			'value2' => null,
			'aggregate' => null,
			'period' => ['type' => 'calendar', 'unit' => 'week', 'count' => 1],
			'options' => null,
			'since' => '2026-12-03',
			'until' => null,
		]], $wire['versions']);
	}

	public function testAPeriodTypeMissingOrCalendarIsStoredAsCalendar(): void {
		$missing = $this->service->create(self::USER, 1, self::WEEKLY, null);
		$calendar = $this->service->create(self::USER, 2, ['comparison' => 'atLeast', 'value' => 70, 'aggregate' => 'sum', 'period' => ['type' => 'calendar', 'unit' => 'month', 'count' => 1]], null);

		$this->assertSame(['calendar', 'calendar'], [$missing->versions[0]->getPeriodType(), $calendar->versions[0]->getPeriodType()]);
		$this->assertSame(['type' => 'calendar', 'unit' => 'month', 'count' => 1], $calendar->toWire('number')['versions'][0]['period']);
	}

	public function testAMissingPeriodTypeIsFixedFromTwoDays(): void {
		$threeDays = $this->service->create(self::USER, 1, ['comparison' => 'atLeast', 'value' => 2, 'period' => ['unit' => 'day', 'count' => 3]], null);
		$oneDay = $this->service->create(self::USER, 2, ['comparison' => 'atLeast', 'value' => 7, 'period' => ['unit' => 'day']], null);

		$this->assertSame(['type' => 'fixed', 'unit' => 'day', 'count' => 3], $threeDays->toWire('boolean')['versions'][0]['period']);
		$this->assertSame('calendar', $oneDay->versions[0]->getPeriodType());
	}

	public function testAFixWithoutAPeriodTypeKeepsTheVersionsOwn(): void {
		$record = $this->service->create(self::USER, 1, ['comparison' => 'atLeast', 'value' => 1, 'period' => ['type' => 'fixed', 'unit' => 'day', 'count' => 1]], '2026-11-02');
		$goal = $record->goal->getId();
		$versionId = $record->versions[0]->getId();

		$kept = $this->service->fixVersion(self::USER, $goal, $versionId, ['comparison' => 'exactly', 'value' => 1, 'period' => ['unit' => 'day', 'count' => 1]]);
		$this->assertSame('fixed', $kept->versions[0]->getPeriodType());

		// To a week, where fixed doesn't fit: calendar
		$week = $this->service->fixVersion(self::USER, $goal, $versionId, self::WEEKLY);
		$this->assertSame('calendar', $week->versions[0]->getPeriodType());
	}

	public function testAnUntilMetGoalIsStoredAndAnsweredOnEveryUnitAndKeptByAFix(): void {
		foreach (['day', 'week', 'month'] as $i => $unit) {
			$record = $this->service->create(self::USER, 1, ['comparison' => 'atLeast', 'value' => 1, 'period' => ['type' => 'untilMet', 'unit' => $unit, 'count' => 1]], '2026-11-02');
			$goal = $record->goal->getId();
			$versionId = $record->versions[0]->getId();
			$this->assertSame(['type' => 'untilMet', 'unit' => $unit, 'count' => 1], $record->toWire('boolean')['versions'][0]['period'], (string)$i);

			$kept = $this->service->fixVersion(self::USER, $goal, $versionId, ['comparison' => 'exactly', 'value' => 1, 'period' => ['unit' => $unit, 'count' => 2]]);
			$this->assertSame('untilMet', $kept->versions[0]->getPeriodType());
			$this->service->delete(self::USER, $goal);
		}
	}

	public function testAFixWithAnotherTypeChangesAnUntilMetGoal(): void {
		$record = $this->service->create(self::USER, 1, ['comparison' => 'atLeast', 'value' => 1, 'period' => ['type' => 'untilMet', 'unit' => 'day', 'count' => 10]], null);

		$fixed = $this->service->fixVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId(), ['comparison' => 'atLeast', 'value' => 1, 'period' => ['type' => 'fixed', 'unit' => 'day', 'count' => 10]]);

		$this->assertSame('fixed', $fixed->versions[0]->getPeriodType());
	}

	public function testAnUntilMetNumberGoalIsSavedInTotal(): void {
		$record = $this->service->create(self::USER, 2, ['comparison' => 'atLeast', 'value' => 10, 'period' => ['type' => 'untilMet', 'unit' => 'day', 'count' => 1]], null);

		$this->assertSame('sum', $record->toWire('number')['versions'][0]['aggregate']);
	}

	public function testAPeriodTypeThatDoesntFitTheUnitIsRefusedWithNothingSaved(): void {
		$calendarDays = ['comparison' => 'atLeast', 'value' => 2, 'period' => ['type' => 'calendar', 'unit' => 'day', 'count' => 3]];
		$fixedWeek = ['comparison' => 'atLeast', 'value' => 3, 'period' => ['type' => 'fixed', 'unit' => 'week', 'count' => 1]];
		$this->assertInvalid(fn () => $this->service->create(self::USER, 1, $calendarDays, null), 'Unknown value "calendar" for period type');
		$this->assertInvalid(fn () => $this->service->create(self::USER, 1, $fixedWeek, null), 'Unknown value "fixed" for period type');
		$this->assertSame([[], []], [$this->goals, $this->versions]);

		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-11-02');
		$this->assertInvalid(fn () => $this->service->fixVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId(), $fixedWeek), 'Unknown value "fixed" for period type');
		$this->assertSame('calendar', $record->versions[0]->getPeriodType());
	}

	public function testAnotherPeriodTypeIsRefusedWithNothingSaved(): void {
		$rolling = ['comparison' => 'atLeast', 'value' => 3, 'period' => ['type' => 'rolling', 'unit' => 'week', 'count' => 1]];
		$this->assertInvalid(fn () => $this->service->create(self::USER, 1, $rolling, null), 'Unknown value "rolling" for period type');
		$this->assertSame([[], []], [$this->goals, $this->versions]);

		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-11-02');
		$goal = $record->goal->getId();
		$this->assertInvalid(fn () => $this->service->addVersion(self::USER, $goal, $rolling, '2026-12-01'), 'Unknown value "rolling" for period type');
		$this->assertInvalid(fn () => $this->service->fixVersion(self::USER, $goal, $record->versions[0]->getId(), $rolling), 'Unknown value "rolling" for period type');
		$this->assertSame([['2026-11-02', null]], $this->dates($goal));
		$this->assertSame('calendar', $record->versions[0]->getPeriodType());
	}

	public function testCreateBackDated(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-06-01');

		$this->assertSame([['2026-06-01', null]], $this->dates($record->goal->getId()));
	}

	public function testANumberGoalStoresThousandthsAndAnswersDecimals(): void {
		$record = $this->service->create(self::USER, 2, ['comparison' => 'between', 'value' => '70', 'value2' => 72.5, 'aggregate' => 'average', 'period' => ['unit' => 'week', 'count' => '1']], null);

		$version = $record->versions[0];
		$this->assertSame([70000, 72500], [$version->getValue(), $version->getValue2()]);
		$this->assertSame([70, 72.5], [$record->toWire('number')['versions'][0]['value'], $record->toWire('number')['versions'][0]['value2']]);
	}

	public function testAChoiceGoalStoresItsOptionsAscending(): void {
		$record = $this->service->create(self::USER, 3, ['comparison' => 'atLeast', 'value' => 5, 'period' => ['unit' => 'week', 'count' => 1], 'options' => ['5', 3, 4]], null);

		$this->assertSame([3, 4, 5], $record->toWire('choice')['versions'][0]['options']);
	}

	public function testASecondGoalOnATrackIsRefusedEvenAfterTheFirstEnded(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-11-01');
		$this->service->endVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId(), '2026-12-01');

		$this->assertConflict(fn () => $this->service->create(self::USER, 1, self::WEEKLY, null), 'This track already has a goal', ErrorReason::GOAL_EXISTS);
	}

	public function testCreateOnAnotherUsersTrackIs404(): void {
		$this->expectException(DoesNotExistException::class);
		$this->service->create('someone', 1, self::WEEKLY, null);
	}

	public function testCreateOnAnArchivedTrackIsRefusedForEveryClient(): void {
		$this->expectException(ReadOnlyTrackException::class);
		try {
			$this->service->create(self::USER, 4, self::WEEKLY, null);
		} finally {
			$this->assertSame([], $this->goals);
		}
	}

	public function testFieldsAreCheckedBeforeTheArchive(): void {
		$this->assertInvalid(fn () => $this->service->create(self::USER, 4, ['comparison' => 'often'] + self::WEEKLY, null), 'Unknown value "often" for comparison');
	}

	public function testDatesMustBeRealAndNotAfterToday(): void {
		$this->assertInvalid(fn () => $this->service->create(self::USER, 1, self::WEEKLY, '2026-02-30'), 'Since must be a date as YYYY-MM-DD');
		$this->assertInvalid(fn () => $this->service->create(self::USER, 1, self::WEEKLY, '2026-12-04'), 'Since can\'t be after today');
		$this->assertSame([], $this->goals);
	}

	// --- Versions ---

	public function testAddVersionEndsTheCurrentOneThatDay(): void {
		$goal = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05')->goal->getId();
		$this->service->addVersion(self::USER, $goal, ['value' => 4] + self::WEEKLY, '2026-12-02');

		$this->assertSame([['2026-10-05', '2026-12-02'], ['2026-12-02', null]], $this->dates($goal));
	}

	public function testAddVersionMustStartAfterTheCurrentOne(): void {
		$goal = $this->service->create(self::USER, 1, self::WEEKLY, '2026-11-30')->goal->getId();

		$this->assertConflict(fn () => $this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-30'), 'A new goal must start after 2026-11-30', ErrorReason::GOAL_DATES_OVERLAP);
		$this->assertConflict(fn () => $this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-01'), 'A new goal must start after 2026-11-30', ErrorReason::GOAL_DATES_OVERLAP);
		$this->assertSame([['2026-11-30', null]], $this->dates($goal));
	}

	public function testAfterEndANewVersionCantStartBeforeTheEnd(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05');
		$goal = $record->goal->getId();
		$this->service->endVersion(self::USER, $goal, $record->versions[0]->getId(), '2026-12-02');

		$this->assertConflict(fn () => $this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-12-01'), 'A new goal can\'t start before 2026-12-02', ErrorReason::GOAL_DATES_OVERLAP);
		$this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-12-02');
		$this->assertSame([['2026-10-05', '2026-12-02'], ['2026-12-02', null]], $this->dates($goal));
	}

	public function testFixReplacesTheFieldsAndKeepsTheDates(): void {
		$record = $this->service->create(self::USER, 3, ['options' => [1, 2]] + self::WEEKLY, '2026-10-05');
		$versionId = $record->versions[0]->getId();

		$fixed = $this->service->fixVersion(self::USER, $record->goal->getId(), $versionId, ['comparison' => 'atMost', 'value' => 1, 'period' => ['unit' => 'month', 'count' => 2], 'options' => [5]]);

		$wire = $fixed->toWire('choice')['versions'][0];
		$this->assertSame(['atMost', 1, ['type' => 'calendar', 'unit' => 'month', 'count' => 2], [5], '2026-10-05'], [$wire['comparison'], $wire['value'], $wire['period'], $wire['options'], $wire['since']]);
	}

	public function testAFixMissingAFieldIs400(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, null);

		$this->assertInvalid(fn () => $this->service->fixVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId(), ['comparison' => 'atLeast', 'value' => 3]), 'Unknown value "" for period unit');
	}

	public function testEndOnlyTheCurrentVersionAndAfterItStarts(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05');
		$goal = $record->goal->getId();
		$first = $record->versions[0]->getId();

		$this->assertConflict(fn () => $this->service->endVersion(self::USER, $goal, $first, '2026-10-05'), 'A goal must end after it starts', ErrorReason::GOAL_DATES_OVERLAP);
		$this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-02');
		$this->assertConflict(fn () => $this->service->endVersion(self::USER, $goal, $first, '2026-12-01'), 'Only the current goal can be ended', ErrorReason::GOAL_DATES_OVERLAP);
		$this->assertInvalid(fn () => $this->service->endVersion(self::USER, $goal, $first, '2026-12-04'), 'Until can\'t be after today');
		$this->assertInvalid(fn () => $this->service->endVersion(self::USER, $goal, $first, 'today'), 'Until must be a date as YYYY-MM-DD');
	}

	public function testDeleteAVersionLeavesAGap(): void {
		$goal = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05')->goal->getId();
		$this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-02');
		$middle = $this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-16')->versions[1]->getId();
		$this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-30');

		$this->service->deleteVersion(self::USER, $goal, $middle);

		$this->assertSame([['2026-10-05', '2026-11-02'], ['2026-11-16', '2026-11-30'], ['2026-11-30', null]], $this->dates($goal));
		// Already gone: nothing changes
		$this->service->deleteVersion(self::USER, $goal, $middle);
	}

	public function testDeletingTheLastVersionDeletesTheGoal(): void {
		$record = $this->service->create(self::USER, 3, ['options' => [2]] + self::WEEKLY, null);

		$this->service->deleteVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId());

		$this->assertSame([], $this->goals);
		$this->assertSame([], $this->versions);
		$this->assertSame([], $this->options);
	}

	public function testDeleteGoalDeletesEveryVersionAndIsQuietWhenGone(): void {
		$goal = $this->service->create(self::USER, 3, ['options' => [2]] + self::WEEKLY, '2026-10-05')->goal->getId();
		$this->service->addVersion(self::USER, $goal, ['options' => [3]] + self::WEEKLY, '2026-11-02');

		$this->service->delete(self::USER, $goal);
		$this->service->delete(self::USER, $goal);

		$this->assertSame([[], [], []], [$this->goals, $this->versions, $this->options]);
	}

	public function testAnotherUsersGoalIsNotFound(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, null);

		$this->expectException(GoalNotFoundException::class);
		$this->service->addVersion('someone', $record->goal->getId(), self::WEEKLY, null);
	}

	public function testAVersionOfAnotherGoalIsNotFound(): void {
		$one = $this->service->create(self::USER, 1, self::WEEKLY, null);
		$two = $this->service->create(self::USER, 3, ['options' => [1]] + self::WEEKLY, null);

		$this->expectException(GoalNotFoundException::class);
		$this->service->fixVersion(self::USER, $one->goal->getId(), $two->versions[0]->getId(), self::WEEKLY);
	}

	public function testWritesOtherThanDeletesOnAnArchivedTracksGoalAre423(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05');
		$this->tracks[1]->setArchivedAt('2026-12-01');
		$goal = $record->goal->getId();
		$version = $record->versions[0]->getId();

		foreach ([
			fn () => $this->service->addVersion(self::USER, $goal, self::WEEKLY, null),
			fn () => $this->service->fixVersion(self::USER, $goal, $version, self::WEEKLY),
			fn () => $this->service->endVersion(self::USER, $goal, $version, '2026-12-01'),
		] as $write) {
			try {
				$write();
				$this->fail('Expected 423');
			} catch (ReadOnlyTrackException $e) {
				$this->assertSame(ErrorReason::ARCHIVED, $e->getReason());
			}
		}
		$this->assertSame([['2026-10-05', null]], $this->dates($goal));
	}

	public function testDeletesWorkOnAnArchivedTrack(): void {
		$one = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05');
		$goal = $one->goal->getId();
		$this->service->addVersion(self::USER, $goal, self::WEEKLY, '2026-11-02');
		$two = $this->service->create(self::USER, 3, ['options' => [1]] + self::WEEKLY, null);
		$this->tracks[1]->setArchivedAt('2026-12-01');
		$this->tracks[3]->setArchivedAt('2026-12-01');

		$this->service->deleteVersion(self::USER, $goal, $one->versions[0]->getId());
		$this->assertSame([['2026-11-02', null]], $this->dates($goal));
		$this->service->delete(self::USER, $two->goal->getId());
		$this->assertSame([$goal], array_keys($this->goals));
	}

	public function testCurrentForAnswersEachTracksCurrentVersionOnly(): void {
		$record = $this->service->create(self::USER, 1, self::WEEKLY, '2026-10-05');
		$this->service->endVersion(self::USER, $record->goal->getId(), $record->versions[0]->getId(), '2026-12-01');
		$this->service->create(self::USER, 3, ['options' => [4, 2]] + self::WEEKLY, null);

		$current = $this->service->currentFor([$this->tracks[1], $this->tracks[3]], self::USER);

		$this->assertSame([3], array_keys($current));
		$this->assertSame([2, 4], $current[3]['options']);
	}

	public function testAWriteIsOneTransaction(): void {
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');

		$this->service->create(self::USER, 1, self::WEEKLY, null);
	}
}
