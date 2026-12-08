<?php

declare(strict_types=1);

namespace Controller;

use OCA\Tickbuddy\Controller\GoalController;
use OCA\Tickbuddy\Db\Goal;
use OCA\Tickbuddy\Db\GoalVersion;
use OCA\Tickbuddy\Db\IdempotencyKey;
use OCA\Tickbuddy\Db\IdempotencyKeyMapper;
use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\Service\ErrorReason;
use OCA\Tickbuddy\Service\GoalConflictException;
use OCA\Tickbuddy\Service\GoalFields;
use OCA\Tickbuddy\Service\GoalNotFoundException;
use OCA\Tickbuddy\Service\GoalRecord;
use OCA\Tickbuddy\Service\GoalService;
use OCA\Tickbuddy\Service\IdempotencyService;
use OCA\Tickbuddy\Service\InvalidValueException;
use OCA\Tickbuddy\Service\ReadOnlyTrackException;
use OCA\Tickbuddy\Service\TrackService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class GoalControllerTest extends TestCase {
	private const KEY = '2b0c8d4e-3f7a-4b1c-9d2e-5f6a7b8c9d0e';

	private IRequest $request;
	/** @var array<string, string> */
	private array $headers = [];
	private GoalService $goals;
	private TrackService $tracks;
	private IdempotencyKeyMapper $idempotencyMapper;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnCallback(fn (string $name) => $this->headers[$name] ?? '');
		$this->goals = $this->createMock(GoalService::class);
		$this->tracks = $this->createMock(TrackService::class);
		$track = new Track();
		$track->setId(7);
		$track->setType('number');
		$this->tracks->method('find')->willReturn($track);
		$this->tracks->method('findAll')->willReturn([$track]);
		$this->idempotencyMapper = $this->createMock(IdempotencyKeyMapper::class);
	}

	private function controller(): GoalController {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_796_000_000);
		$idempotency = new IdempotencyService($this->request, $this->idempotencyMapper, $time, $this->createMock(LoggerInterface::class));
		return new GoalController('tickbuddy', $this->request, $this->goals, $this->tracks, $idempotency, 'testuser');
	}

	private function record(): GoalRecord {
		$goal = new Goal();
		$goal->setId(12);
		$goal->setTrackId(7);
		$version = new GoalVersion();
		$version->setId(41);
		$version->setGoalId(12);
		$version->setComparison('between');
		$version->setValue(70000);
		$version->setValue2(72500);
		$version->setAggregate('average');
		$version->setPeriodUnit('week');
		$version->setPeriodCount(1);
		$version->setSinceDate('2026-12-02');
		return new GoalRecord($goal, [$version], []);
	}

	private function assertError(DataResponse $response, int $status, string $message, string $reason): void {
		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['message' => $message, 'reason' => $reason], $response->getData());
	}

	public function testIndexAnswersEveryVersionAsTheApiWritesIt(): void {
		$this->goals->expects($this->once())->method('list')->with('testuser', 7)->willReturn([$this->record()]);

		$response = $this->controller()->index(7);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([[
			'id' => 12,
			'trackId' => 7,
			'versions' => [[
				'id' => 41,
				'goalId' => 12,
				'comparison' => 'between',
				'value' => 70,
				'value2' => 72.5,
				'aggregate' => 'average',
				'period' => ['type' => 'calendar', 'unit' => 'week', 'count' => 1],
				'options' => null,
				'since' => '2026-12-02',
				'until' => null,
			]],
		]], $response->getData());
	}

	public function testIndexOfAnUnknownTrackIs404(): void {
		$this->goals->method('list')->willThrowException(new DoesNotExistException(''));

		$this->assertError($this->controller()->index(9), 404, 'Track not found', ErrorReason::TRACK_NOT_FOUND);
	}

	public function testCreatePassesTheFormEncodedFields(): void {
		$this->goals->expects($this->once())->method('create')
			->with('testuser', 7, [
				'comparison' => 'atLeast',
				'value' => '5',
				'value2' => null,
				'aggregate' => null,
				'period' => ['unit' => 'week', 'count' => '1'],
				'options' => ['3', '4'],
			], '2026-06-01')
			->willReturn($this->record());

		$response = $this->controller()->create(7, 'atLeast', '5', null, null, ['unit' => 'week', 'count' => '1'], ['3', '4'], '2026-06-01');

		$this->assertSame(201, $response->getStatus());
		$this->assertSame(12, $response->getData()['id']);
	}

	/**
	 * @return list<array{\Throwable, int, string, string}>
	 */
	public static function createErrors(): array {
		return [
			[new DoesNotExistException(''), 404, 'Track not found', ErrorReason::TRACK_NOT_FOUND],
			[new InvalidValueException('At least starts at 1'), 400, 'At least starts at 1', ErrorReason::INVALID_VALUE],
			[new GoalConflictException('This track already has a goal', ErrorReason::GOAL_EXISTS), 409, 'This track already has a goal', ErrorReason::GOAL_EXISTS],
			[new ReadOnlyTrackException('Run is archived, so nothing was changed', ErrorReason::ARCHIVED), 423, 'Run is archived, so nothing was changed', ErrorReason::ARCHIVED],
		];
	}

	/**
	 * @dataProvider createErrors
	 */
	public function testCreateErrors(\Throwable $e, int $status, string $message, string $reason): void {
		$this->goals->method('create')->willThrowException($e);

		$this->assertError($this->controller()->create(7, 'atLeast', 1), $status, $message, $reason);
	}

	public function testARepeatedCreateAnswersTheFirstGoal(): void {
		$this->headers['Idempotency-Key'] = self::KEY;
		$this->idempotencyMapper->method('claim')->willThrowException(new class('duplicate') extends \OCP\DB\Exception {
			public function getReason(): ?int {
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		});
		$params = ['comparison' => 'atLeast', 'value' => 3, 'value2' => null, 'aggregate' => null, 'period' => ['unit' => 'week', 'count' => 1], 'options' => null];
		$row = new IdempotencyKey();
		// "3" and 3 fingerprint alike
		$row->setFingerprint(IdempotencyService::fingerprint('goals.create', [7, ...GoalFields::fingerprint($params), null]));
		$row->setStatus(201);
		$row->setResponse('{"id":12}');
		$this->idempotencyMapper->method('find')->willReturn($row);
		$this->goals->expects($this->never())->method('create');

		$response = $this->controller()->create(7, 'atLeast', '3', null, null, ['unit' => 'week', 'count' => '1']);

		$this->assertSame(201, $response->getStatus());
		$this->assertSame(['id' => 12], $response->getData());
	}

	public function testARepeatedAddVersionAnswersTheFirstAnswer(): void {
		$this->headers['Idempotency-Key'] = self::KEY;
		$this->idempotencyMapper->method('claim')->willThrowException(new class('duplicate') extends \OCP\DB\Exception {
			public function getReason(): ?int {
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		});
		$params = ['comparison' => 'atLeast', 'value' => 4, 'value2' => null, 'aggregate' => null, 'period' => ['unit' => 'week', 'count' => 1], 'options' => null];
		$row = new IdempotencyKey();
		$row->setFingerprint(IdempotencyService::fingerprint('goals.addVersion', [12, ...GoalFields::fingerprint($params), '2026-12-02']));
		$row->setStatus(201);
		$row->setResponse('{"id":12}');
		$this->idempotencyMapper->method('find')->willReturn($row);
		$this->goals->expects($this->never())->method('addVersion');

		$response = $this->controller()->addVersion(12, 'atLeast', 4, null, null, ['unit' => 'week', 'count' => 1], null, '2026-12-02');

		$this->assertSame(201, $response->getStatus());
	}

	public function testAddVersionErrors(): void {
		$this->goals->method('addVersion')->willThrowException(new GoalNotFoundException('Goal not found'));
		$this->assertError($this->controller()->addVersion(99, 'atLeast', 1), 404, 'Goal not found', ErrorReason::GOAL_NOT_FOUND);
	}

	public function testAddVersionDateClash(): void {
		$this->goals->method('addVersion')->willThrowException(new GoalConflictException('A new goal must start after 2026-11-30', ErrorReason::GOAL_DATES_OVERLAP));
		$this->assertError($this->controller()->addVersion(12, 'atLeast', 1), 409, 'A new goal must start after 2026-11-30', ErrorReason::GOAL_DATES_OVERLAP);
	}

	public function testUntilAloneEndsTheVersion(): void {
		$this->goals->expects($this->once())->method('endVersion')->with('testuser', 12, 41, '2026-12-03')->willReturn($this->record());
		$this->goals->expects($this->never())->method('fixVersion');

		$this->assertSame(200, $this->controller()->updateVersion(12, 41, until: '2026-12-03')->getStatus());
	}

	public function testFieldsFixTheVersion(): void {
		$this->goals->expects($this->once())->method('fixVersion')->with('testuser', 12, 41, $this->anything())->willReturn($this->record());
		$this->goals->expects($this->never())->method('endVersion');

		$this->assertSame(200, $this->controller()->updateVersion(12, 41, 'atLeast', 4, null, null, ['unit' => 'week', 'count' => 1])->getStatus());
	}

	public function testFieldsAndUntilTogetherAre400(): void {
		$this->goals->expects($this->never())->method($this->anything());

		$this->assertError($this->controller()->updateVersion(12, 41, 'atLeast', until: '2026-12-03'), 400, 'Send goal fields or until, not both', ErrorReason::INVALID_VALUE);
	}

	public function testDeleteVersionAndGoalAnswer204(): void {
		$this->goals->expects($this->once())->method('deleteVersion')->with('testuser', 12, 41);
		$this->goals->expects($this->once())->method('delete')->with('testuser', 12);

		$this->assertSame(204, $this->controller()->destroyVersion(12, 41)->getStatus());
		$this->assertSame(204, $this->controller()->destroy(12)->getStatus());
	}

	public function testDeleteVersionOfAnotherUsersGoalIs404(): void {
		$this->goals->method('deleteVersion')->willThrowException(new GoalNotFoundException('Goal not found'));

		$this->assertError($this->controller()->destroyVersion(12, 41), 404, 'Goal not found', ErrorReason::GOAL_NOT_FOUND);
	}
}
