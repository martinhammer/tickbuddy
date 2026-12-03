<?php

declare(strict_types=1);

namespace Service;

use OCA\Tickbuddy\Db\NoteMapper;
use OCA\Tickbuddy\Db\PublicLinkMapper;
use OCA\Tickbuddy\Db\TickMapper;
use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\Db\TrackMapper;
use OCA\Tickbuddy\Db\TrackOption;
use OCA\Tickbuddy\Db\TrackOptionMapper;
use OCA\Tickbuddy\Service\GoalService;
use OCA\Tickbuddy\Service\InvalidArchiveDateException;
use OCA\Tickbuddy\Service\InvalidTrackNameException;
use OCA\Tickbuddy\Service\InvalidTrackTypeException;
use OCA\Tickbuddy\Service\InvalidValueException;
use OCA\Tickbuddy\Service\OptionNotFoundException;
use OCA\Tickbuddy\Service\ReadOnlyTrackException;
use OCA\Tickbuddy\Service\StrictHandling;
use OCA\Tickbuddy\Service\TrackLimitReachedException;
use OCA\Tickbuddy\Service\TrackOrderConflictException;
use OCA\Tickbuddy\Service\TrackService;
use OCA\Tickbuddy\Service\TrackSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class TrackServiceTest extends TestCase {
	private TrackMapper $trackMapper;
	private TrackOptionMapper $optionMapper;
	private TickMapper $tickMapper;
	private NoteMapper $noteMapper;
	private PublicLinkMapper $publicLinkMapper;
	private ITimeFactory $timeFactory;
	private StrictHandling $strictHandling;
	private IDBConnection $db;
	private TrackService $service;
	private GoalService $goalService;
	private string $userId = 'testuser';

	protected function setUp(): void {
		$this->trackMapper = $this->createMock(TrackMapper::class);
		$this->tickMapper = $this->createMock(TickMapper::class);
		$this->noteMapper = $this->createMock(NoteMapper::class);
		$this->publicLinkMapper = $this->createMock(PublicLinkMapper::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-10-15 01:30:00'));
		// A mock's refuseArchived() does nothing, so tests get the legacy answers unless they call strict()
		$this->strictHandling = $this->createMock(StrictHandling::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->optionMapper = $this->createMock(TrackOptionMapper::class);
		$this->goalService = $this->createMock(GoalService::class);
		$this->service = new TrackService($this->trackMapper, $this->tickMapper, $this->noteMapper, $this->publicLinkMapper, $this->timeFactory, $this->strictHandling, $this->db, $this->optionMapper, $this->goalService);
	}

	/** The client sent Prefer: handling=strict: writes to archived tracks are refused. */
	private function strict(): void {
		$this->strictHandling->method('refuseArchived')->willReturnCallback(function (Track $track): void {
			throw new ReadOnlyTrackException($track->getName() . ' is archived, so nothing was changed', 'archived');
		});
	}

	private function makeTrack(int $id, ?string $archivedAt = null, int $sortOrder = 3): Track {
		$track = new Track();
		$track->setId($id);
		$track->setUserId($this->userId);
		$track->setName('Exercise');
		$track->setSortOrder($sortOrder);
		$track->setArchivedAt($archivedAt);
		return $track;
	}

	/** Mock lookups of $track and return it from update() unchanged. */
	private function givenTrack(Track $track): void {
		$this->trackMapper->method('findByIdAndUser')->willReturn($track);
		$this->trackMapper->method('update')->willReturnCallback(fn (Track $t) => $t);
	}

	public function testCreateBooleanTrack(): void {
		$this->trackMapper->method('countByUser')->willReturn(0);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(0);
		$this->trackMapper->method('insert')->willReturnCallback(fn (Track $t) => $t);

		$track = $this->service->create('Exercise', 'boolean', $this->userId);

		$this->assertEquals('Exercise', $track->getName());
		$this->assertEquals('boolean', $track->getType());
		$this->assertEquals(1, $track->getSortOrder());
	}

	public function testCreateCounterTrack(): void {
		$this->trackMapper->method('countByUser')->willReturn(0);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(3);
		$this->trackMapper->method('insert')->willReturnCallback(fn (Track $t) => $t);

		$track = $this->service->create('Coffee', 'counter', $this->userId);

		$this->assertEquals('Coffee', $track->getName());
		$this->assertEquals('counter', $track->getType());
		$this->assertEquals(4, $track->getSortOrder());
	}

	public function testCreateTakesTheNextEndWhenAnotherCreateTookIt(): void {
		$this->trackMapper->method('countByUser')->willReturnOnConsecutiveCalls(3, 4);
		$this->trackMapper->method('getMaxSortOrder')->willReturnOnConsecutiveCalls(3, 4);
		$orders = [];
		$this->trackMapper->expects($this->exactly(2))->method('insert')
			->willReturnCallback(function (Track $t) use (&$orders): Track {
				$orders[] = $t->getSortOrder();
				if (count($orders) === 1) {
					throw $this->uniqueViolation();
				}
				return $t;
			});

		$this->assertSame(5, $this->service->create('Coffee', 'counter', $this->userId)->getSortOrder());
		$this->assertSame([4, 5], $orders);
	}

	public function testCreateChecksTheLimitAgainAfterLosingTheEnd(): void {
		$this->trackMapper->method('countByUser')->willReturnOnConsecutiveCalls(98, 99);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(98);
		$this->trackMapper->expects($this->once())->method('insert')->willThrowException($this->uniqueViolation());

		$this->expectException(TrackLimitReachedException::class);
		$this->service->create('Coffee', 'counter', $this->userId);
	}

	public function testCreateGivesUpAfterThreeLostRaces(): void {
		$this->trackMapper->method('countByUser')->willReturn(3);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(3);
		$e = $this->uniqueViolation();
		$this->trackMapper->expects($this->exactly(3))->method('insert')->willThrowException($e);

		$this->expectExceptionObject($e);
		$this->service->create('Coffee', 'counter', $this->userId);
	}

	public function testCreateDoesNotRetryOtherDatabaseErrors(): void {
		$this->trackMapper->method('countByUser')->willReturn(3);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(3);
		$e = new DbException('Connection lost');
		$this->trackMapper->expects($this->once())->method('insert')->willThrowException($e);

		$this->expectExceptionObject($e);
		$this->service->create('Coffee', 'counter', $this->userId);
	}

	public function testCreateWithInvalidTypeThrows(): void {
		$this->expectException(InvalidTrackTypeException::class);
		$this->service->create('Bad', 'invalid', $this->userId);
	}

	public function testCreateAtLimitThrows(): void {
		$this->trackMapper->method('countByUser')->willReturn(99);

		$this->expectException(TrackLimitReachedException::class);
		$this->service->create('One too many', 'boolean', $this->userId);
	}

	/**
	 * The `private` flag must be persisted as an integer (0/1), never a PHP bool.
	 * The physical column is INTEGER on every database; binding a boolean
	 * parameter renders as 't'/'f' on Postgres, which the integer column rejects.
	 * If the entity's type drifts back to 'boolean', getPrivate() returns a bool
	 * and these assertSame() checks against integers fail — catching the regression
	 * before it reaches a Postgres install.
	 */
	public function testUpdatePrivateStoresInteger(): void {
		$track = new Track();
		$track->setId(7);
		$track->setUserId($this->userId);
		$this->trackMapper->method('findByIdAndUser')->willReturn($track);
		$this->trackMapper->method('update')->willReturnCallback(fn (Track $t) => $t);

		$updated = $this->service->update(7, $this->userId, private: true);
		$this->assertSame(1, $updated->getPrivate());

		$updated = $this->service->update(7, $this->userId, private: false);
		$this->assertSame(0, $updated->getPrivate());
	}

	public function testArchiveStoresTheClientDate(): void {
		$this->givenTrack($this->makeTrack(7));

		$updated = $this->service->update(7, $this->userId, archived: true, archivedAt: '2026-10-14');

		$this->assertSame('2026-10-14', $updated->getArchivedAt());
		$this->assertSame(3, $updated->getSortOrder());
	}

	public function testArchiveRevokesThatTracksPublicLinks(): void {
		$this->givenTrack($this->makeTrack(7));
		$this->timeFactory->method('getTime')->willReturn(1_794_000_000);
		$this->publicLinkMapper->expects($this->once())->method('revokeByTrack')->with(7, 1_794_000_000);

		$this->service->update(7, $this->userId, archived: true, archivedAt: '2026-10-14');
	}

	public function testRestoreBringsNoPublicLinksBack(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);
		$this->publicLinkMapper->expects($this->never())->method($this->anything());

		$this->service->update(7, $this->userId, archived: false);
	}

	public function testReArchivingRevokesNothing(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->publicLinkMapper->expects($this->never())->method('revokeByTrack');

		$this->service->update(7, $this->userId, archived: true);
	}

	public function testOtherChangesRevokeNothing(): void {
		$this->givenTrack($this->makeTrack(7));
		$this->publicLinkMapper->expects($this->never())->method('revokeByTrack');

		$this->service->update(7, $this->userId, name: 'Run', private: true);
	}

	public function testArchiveWithoutDateUsesTheServerDate(): void {
		$this->givenTrack($this->makeTrack(7));

		$updated = $this->service->update(7, $this->userId, archived: true);

		$this->assertSame('2026-10-15', $updated->getArchivedAt());
	}

	public static function invalidArchiveDateProvider(): array {
		return [
			'not a real day' => ['2026-02-30'],
			'not a date' => ['14 Oct'],
		];
	}

	/**
	 * @dataProvider invalidArchiveDateProvider
	 */
	public function testArchiveWithInvalidDateSavesNothing(string $date): void {
		$track = $this->makeTrack(7);
		$this->trackMapper->method('findByIdAndUser')->willReturn($track);
		$this->trackMapper->expects($this->never())->method('update');

		try {
			$this->service->update(7, $this->userId, name: 'Running', archived: true, archivedAt: $date);
			$this->fail('Expected InvalidArchiveDateException');
		} catch (InvalidArchiveDateException $e) {
			$this->assertSame('Archive date must be a date as YYYY-MM-DD', $e->getMessage());
		}
		$this->assertSame('Exercise', $track->getName());
		$this->assertNull($track->getArchivedAt());
	}

	public function testReArchiveKeepsTheFirstDate(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->expects($this->never())->method('update');

		$updated = $this->service->update(7, $this->userId, archived: true, archivedAt: '2026-10-20');

		$this->assertSame('2026-08-14', $updated->getArchivedAt());
		$this->assertSame(3, $updated->getSortOrder());
	}

	public function testReArchiveWithoutDateKeepsTheFirstDate(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->expects($this->never())->method('update');

		$updated = $this->service->update(7, $this->userId, archived: true);

		$this->assertSame('2026-08-14', $updated->getArchivedAt());
	}

	public static function isValidDateProvider(): array {
		return [
			'leap day' => ['2024-02-29', true],
			'no leap day' => ['2026-02-29', false],
			'month 13' => ['2026-13-01', false],
			'no padding' => ['2026-1-1', false],
			'empty' => ['', false],
		];
	}

	/**
	 * @dataProvider isValidDateProvider
	 */
	public function testIsValidDate(string $value, bool $valid): void {
		$this->assertSame($valid, TrackService::isValidDate($value));
	}

	public function testRestoreMovesTheTrackToTheEnd(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);

		$updated = $this->service->update(7, $this->userId, archived: false);

		$this->assertNull($updated->getArchivedAt());
		$this->assertSame(10, $updated->getSortOrder());
	}

	public function testRestoreTakesTheNextEndWhenAnotherWriteTookIt(): void {
		$this->trackMapper->method('findByIdAndUser')->willReturn($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturnOnConsecutiveCalls(9, 10);
		$orders = [];
		$this->trackMapper->expects($this->exactly(2))->method('update')
			->willReturnCallback(function (Track $t) use (&$orders): Track {
				$orders[] = $t->getSortOrder();
				if (count($orders) === 1) {
					throw $this->uniqueViolation();
				}
				return $t;
			});

		$updated = $this->service->update(7, $this->userId, archived: false);

		$this->assertNull($updated->getArchivedAt());
		$this->assertSame([10, 11], $orders);
	}

	public function testRestoreOfActiveTrackChangesNothing(): void {
		$this->givenTrack($this->makeTrack(7));
		$this->trackMapper->expects($this->never())->method('getMaxSortOrder');

		$updated = $this->service->update(7, $this->userId, archived: false);

		$this->assertNull($updated->getArchivedAt());
		$this->assertSame(3, $updated->getSortOrder());
	}

	public function testRestorePositionWinsOverSortOrder(): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);

		$updated = $this->service->update(7, $this->userId, sortOrder: 1, archived: false);

		$this->assertSame(10, $updated->getSortOrder());
	}

	public function testRenameAndArchiveInOneCall(): void {
		$this->givenTrack($this->makeTrack(7));

		$updated = $this->service->update(7, $this->userId, name: ' Running ', archived: true, archivedAt: '2026-10-14');

		$this->assertSame('Running', $updated->getName());
		$this->assertSame('2026-10-14', $updated->getArchivedAt());
	}

	public function testFindAllLeavesArchivedOutByDefault(): void {
		$active = [$this->makeTrack(1)];
		$this->trackMapper->expects($this->once())->method('findActiveByUser')->with($this->userId)->willReturn($active);
		$this->trackMapper->expects($this->never())->method('findAllByUser');

		$this->assertSame($active, $this->service->findAll($this->userId));
	}

	public function testFindAllIncludesArchivedWhenAsked(): void {
		$all = [$this->makeTrack(1), $this->makeTrack(2, '2026-08-14')];
		$this->trackMapper->expects($this->once())->method('findAllByUser')->with($this->userId)->willReturn($all);
		$this->trackMapper->expects($this->never())->method('findActiveByUser');

		$this->assertSame($all, $this->service->findAll($this->userId, includeArchived: true));
	}

	public static function fullOrderProvider(): array {
		return [
			'unlisted go after, in their order' => [[3, 1], [1, 2, 3, 4], [3, 1, 2, 4]],
			'unknown ids dropped' => [[3, 99, 1], [1, 2, 3], [3, 1, 2]],
			'duplicates kept once, at the first place' => [[2, 1, 2], [1, 2, 3], [2, 1, 3]],
			'no current tracks' => [[1, 2], [], []],
		];
	}

	/**
	 * @dataProvider fullOrderProvider
	 */
	public function testFullOrder(array $wanted, array $current, array $expected): void {
		$this->assertSame($expected, TrackService::fullOrder($wanted, $current));
	}

	public function testReorderSendsTheFullOrderAndReturnsActiveTracks(): void {
		$this->trackMapper->method('findAllByUser')->willReturn([
			$this->makeTrack(1, null, 1),
			$this->makeTrack(2, '2026-08-14', 2),
			$this->makeTrack(3, null, 3),
		]);
		$active = [$this->makeTrack(3, null, 1), $this->makeTrack(1, null, 2)];
		$this->trackMapper->method('findActiveByUser')->willReturn($active);
		$this->trackMapper->expects($this->once())->method('reorder')->with($this->userId, [3, 1, 2]);

		$this->assertSame($active, $this->service->reorder([3, 1], $this->userId));
	}

	public function testReorderReadsLockedTracksInOneTransaction(): void {
		$this->trackMapper->expects($this->once())->method('findAllByUser')->with($this->userId, true)
			->willReturn([$this->makeTrack(1, null, 1), $this->makeTrack(2, null, 2)]);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->service->reorder([2, 1], $this->userId);
	}

	private function uniqueViolation(): DbException {
		$e = $this->createMock(DbException::class);
		$e->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		return $e;
	}

	public function testReorderRollsBackAndRetriesWhenAnotherWriteTookANumber(): void {
		// A track created elsewhere meanwhile is in the second read, and in the order sent
		$this->trackMapper->expects($this->exactly(2))->method('findAllByUser')->willReturnOnConsecutiveCalls(
			[$this->makeTrack(1, null, 1), $this->makeTrack(2, null, 2)],
			[$this->makeTrack(1, null, 1), $this->makeTrack(2, null, 2), $this->makeTrack(3, null, 3)],
		);
		$calls = [];
		$this->trackMapper->expects($this->exactly(2))->method('reorder')
			->willReturnCallback(function (string $userId, array $ids) use (&$calls): void {
				$calls[] = $ids;
				if (count($calls) === 1) {
					throw $this->uniqueViolation();
				}
			});
		$this->db->expects($this->exactly(2))->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->once())->method('commit');

		$this->service->reorder([2, 1], $this->userId);
		$this->assertSame([[2, 1], [2, 1, 3]], $calls);
	}

	public function testReorderGivesUpAfterThreeConflicts(): void {
		$this->trackMapper->method('findAllByUser')->willReturn([$this->makeTrack(1, null, 1), $this->makeTrack(2, null, 2)]);
		$this->trackMapper->expects($this->exactly(3))->method('reorder')->willThrowException($this->uniqueViolation());
		$this->db->expects($this->exactly(3))->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(TrackOrderConflictException::class);
		$this->service->reorder([2, 1], $this->userId);
	}

	public function testReorderRollsBackAndRethrowsOtherDatabaseErrors(): void {
		$this->trackMapper->method('findAllByUser')->willReturn([$this->makeTrack(1, null, 1)]);
		$e = new DbException('Connection lost');
		$this->trackMapper->expects($this->once())->method('reorder')->willThrowException($e);
		$this->db->expects($this->once())->method('rollBack');

		$this->expectExceptionObject($e);
		$this->service->reorder([1], $this->userId);
	}

	public function testDeleteRemovesTicksNotesAndPublicLinksToo(): void {
		$track = new Track();
		$track->setId(5);
		$track->setUserId($this->userId);
		$this->trackMapper->method('findByIdAndUser')->willReturn($track);

		$this->tickMapper->expects($this->once())
			->method('deleteByTrackId')
			->with(5);
		$this->noteMapper->expects($this->once())
			->method('deleteByTrackId')
			->with(5);
		$this->publicLinkMapper->expects($this->once())
			->method('deleteByTrackId')
			->with(5);
		$this->trackMapper->expects($this->once())
			->method('delete')
			->with($track);

		$this->service->delete(5, $this->userId);
	}

	// --- track names ---

	private function givenRoomForATrack(): void {
		$this->trackMapper->method('countByUser')->willReturn(0);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(0);
		$this->trackMapper->method('insert')->willReturnCallback(fn (Track $t) => $t);
	}

	public function testCreateTakes255Characters(): void {
		$this->givenRoomForATrack();
		$name = str_repeat('a', 255);

		$this->assertSame($name, $this->service->create($name, 'boolean', $this->userId)->getName());
	}

	public function testCreateCountsCharactersNotBytes(): void {
		$this->givenRoomForATrack();
		$name = str_repeat('é', 255);

		$this->assertSame($name, $this->service->create($name, 'boolean', $this->userId)->getName());
	}

	public function testCreateRefuses256Characters(): void {
		$this->trackMapper->expects($this->never())->method('insert');

		$this->expectException(InvalidTrackNameException::class);
		$this->expectExceptionMessage('Track names can be at most 255 characters');
		$this->service->create(str_repeat('a', 256), 'boolean', $this->userId);
	}

	public function testRenameRefuses256Characters(): void {
		$this->trackMapper->method('findByIdAndUser')->willReturn($this->makeTrack(5));
		$this->trackMapper->expects($this->never())->method('update');

		$this->expectException(InvalidTrackNameException::class);
		$this->expectExceptionMessage('Track names can be at most 255 characters');
		$this->service->update(5, $this->userId, str_repeat('a', 256));
	}

	public function testRenameRefuses256CharactersAlsoWhenArchiving(): void {
		$track = $this->makeTrack(5);
		$this->trackMapper->method('findByIdAndUser')->willReturn($track);
		$this->trackMapper->expects($this->never())->method('update');

		try {
			$this->service->update(5, $this->userId, str_repeat('a', 256), archived: true, archivedAt: '2026-10-17');
			$this->fail('Expected InvalidTrackNameException');
		} catch (InvalidTrackNameException) {
			$this->assertNull($track->getArchivedAt());
			$this->assertSame('Exercise', $track->getName());
		}
	}

	public function testRenameToBlankThrows(): void {
		$this->trackMapper->method('findByIdAndUser')->willReturn($this->makeTrack(5));
		$this->trackMapper->expects($this->never())->method('update');

		$this->expectException(InvalidTrackNameException::class);
		$this->expectExceptionMessage('Track name cannot be empty');
		$this->service->update(5, $this->userId, '   ');
	}

	// --- archived tracks: only restore and delete ---

	public static function changesToAnArchivedTrack(): array {
		return [
			'rename' => [['name' => 'Running']],
			'rename to the same name' => [['name' => 'Exercise']],
			'private' => [['private' => true]],
			'sort order' => [['sortOrder' => 1]],
			're-archive' => [['archived' => true, 'archivedAt' => '2026-10-20']],
			're-archive without a date' => [['archived' => true]],
			're-archive with a rename' => [['name' => 'Running', 'archived' => true]],
		];
	}

	/**
	 * Without Prefer: handling=strict, the change is quietly ignored.
	 *
	 * @dataProvider changesToAnArchivedTrack
	 */
	public function testArchivedTrackIgnoresChanges(array $fields): void {
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->expects($this->never())->method('update');

		$updated = $this->service->update(7, $this->userId, ...$fields);

		$this->assertSame('Exercise', $updated->getName());
		$this->assertSame(3, $updated->getSortOrder());
		$this->assertSame(0, $updated->getPrivate());
		$this->assertSame('2026-08-14', $updated->getArchivedAt());
	}

	/**
	 * @dataProvider changesToAnArchivedTrack
	 */
	public function testStrictRefusesChangesToAnArchivedTrack(array $fields): void {
		$this->strict();
		$track = $this->makeTrack(7, '2026-08-14');
		$this->givenTrack($track);
		$this->trackMapper->expects($this->never())->method('update');

		try {
			$this->service->update(7, $this->userId, ...$fields);
			$this->fail('Expected ReadOnlyTrackException');
		} catch (ReadOnlyTrackException $e) {
			$this->assertSame('Exercise is archived, so nothing was changed', $e->getMessage());
			$this->assertSame('archived', $e->getReason());
		}
		$this->assertSame('Exercise', $track->getName());
		$this->assertSame('2026-08-14', $track->getArchivedAt());
	}

	public function testStrictAllowsAnUpdateWithNoFields(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));

		$updated = $this->service->update(7, $this->userId);
		$this->assertSame('2026-08-14', $updated->getArchivedAt());

		$updated = $this->service->update(7, $this->userId, archivedAt: '2026-10-20');
		$this->assertSame('2026-08-14', $updated->getArchivedAt());
	}

	public function testStrictAllowsARestore(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);

		$updated = $this->service->update(7, $this->userId, archived: false);

		$this->assertNull($updated->getArchivedAt());
		$this->assertSame(10, $updated->getSortOrder());
	}

	public function testStrictAppliesNameAndPrivateWithARestore(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);

		$updated = $this->service->update(7, $this->userId, name: 'Running', private: true, archived: false);

		$this->assertNull($updated->getArchivedAt());
		$this->assertSame('Running', $updated->getName());
		$this->assertSame(1, $updated->getPrivate());
	}

	public function testStrictRestorePositionWinsOverSortOrder(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));
		$this->trackMapper->method('getMaxSortOrder')->willReturn(9);

		$updated = $this->service->update(7, $this->userId, sortOrder: 1, archived: false);

		$this->assertSame(10, $updated->getSortOrder());
	}

	public function testStrictStillReportsABlankNameFirst(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));

		$this->expectException(InvalidTrackNameException::class);
		$this->service->update(7, $this->userId, '   ');
	}

	public function testStrictStillReportsABadArchiveDateFirst(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7, '2026-08-14'));

		$this->expectException(InvalidArchiveDateException::class);
		$this->service->update(7, $this->userId, archived: true, archivedAt: '20.10.2026');
	}

	public function testStrictRenamesAndArchivesAnActiveTrackInOneCall(): void {
		$this->strict();
		$this->givenTrack($this->makeTrack(7));

		$updated = $this->service->update(7, $this->userId, name: ' Running ', archived: true, archivedAt: '2026-10-14');

		$this->assertSame('Running', $updated->getName());
		$this->assertSame('2026-10-14', $updated->getArchivedAt());
	}

	private function givenTracksWithOneArchived(): void {
		$this->trackMapper->method('findAllByUser')->willReturn([
			$this->makeTrack(1, null, 1),
			$this->makeTrack(2, '2026-08-14', 2),
			$this->makeTrack(3, null, 3),
		]);
	}

	public function testReorderListingAnArchivedTrackChangesNothing(): void {
		$this->givenTracksWithOneArchived();
		$active = [$this->makeTrack(1, null, 1), $this->makeTrack(3, null, 3)];
		$this->trackMapper->method('findActiveByUser')->willReturn($active);
		$this->trackMapper->expects($this->never())->method('reorder');

		$this->assertSame($active, $this->service->reorder([3, 2, 1], $this->userId));
	}

	public function testStrictRefusesAReorderListingAnArchivedTrack(): void {
		$this->strict();
		$this->givenTracksWithOneArchived();
		$this->trackMapper->expects($this->never())->method('reorder');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(ReadOnlyTrackException::class);
		$this->service->reorder([3, 1, 2], $this->userId);
	}

	public function testStrictReordersActiveTracksAndKeepsUnlistedArchivedOnes(): void {
		$this->strict();
		$this->givenTracksWithOneArchived();
		$this->trackMapper->expects($this->once())->method('reorder')->with($this->userId, [3, 1, 2]);

		$this->service->reorder([3, 1], $this->userId);
	}

	public function testStrictIgnoresIdsThatAreNotTheUsers(): void {
		$this->strict();
		$this->givenTracksWithOneArchived();
		$this->trackMapper->expects($this->once())->method('reorder')->with($this->userId, [3, 1, 2]);

		$this->service->reorder([99, 3, 1], $this->userId);
	}

	// --- Number and Choice ---

	/** Mock a create that succeeds, and collect the options it inserts. */
	private function givenCreate(): \ArrayObject {
		$this->trackMapper->method('countByUser')->willReturn(0);
		$this->trackMapper->method('getMaxSortOrder')->willReturn(0);
		$this->trackMapper->method('insert')->willReturnCallback(function (Track $t): Track {
			$t->setId(7);
			return $t;
		});
		$options = new \ArrayObject();
		$this->optionMapper->method('insert')->willReturnCallback(function (TrackOption $o) use ($options): TrackOption {
			$options[] = [$o->getTrackId(), $o->getPlace(), $o->getLabel(), $o->getUserId()];
			return $o;
		});
		return $options;
	}

	public function testCreateNumberWithDefaults(): void {
		$this->givenCreate();

		$track = $this->service->create('Run', 'number', $this->userId);

		$this->assertSame('number', $track->getType());
		$this->assertNull($track->getUnit());
		$this->assertSame(1, $track->getDecimalPlaces());
		$this->assertSame(0, $track->getAllowNegative());
		$this->assertNull($track->getOrderedScale());
	}

	public function testCreateNumberWithSettings(): void {
		$this->givenCreate();

		$track = $this->service->create('Greenhouse low', 'number', $this->userId, new TrackSettings(unit: ' °C ', decimalPlaces: '2', allowNegative: 'yes'));

		$this->assertSame('°C', $track->getUnit());
		$this->assertSame(2, $track->getDecimalPlaces());
		$this->assertSame(1, $track->getAllowNegative());
	}

	public function testCreateNumberStoresAnEmptyUnitAsNull(): void {
		$this->givenCreate();

		$this->assertNull($this->service->create('Run', 'number', $this->userId, new TrackSettings(unit: '  '))->getUnit());
	}

	public function testCreateChoiceWritesItsOptionsInOneTransaction(): void {
		$options = $this->givenCreate();
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');

		$track = $this->service->create("Mum's mood", 'choice', $this->userId, new TrackSettings(options: [' Excited ', 'Happy', 'Normal', 'Sad'], orderedScale: true));

		$this->assertSame(1, $track->getOrderedScale());
		$this->assertNull($track->getDecimalPlaces());
		$this->assertSame([
			[7, 1, 'Excited', $this->userId],
			[7, 2, 'Happy', $this->userId],
			[7, 3, 'Normal', $this->userId],
			[7, 4, 'Sad', $this->userId],
		], $options->getArrayCopy());
	}

	public function testCreateChoiceTakesTwoAndNinetyNineOptions(): void {
		$options = $this->givenCreate();

		$this->service->create('A', 'choice', $this->userId, new TrackSettings(options: ['a', 'b']));
		$this->service->create('B', 'choice', $this->userId, new TrackSettings(options: array_map(fn (int $i) => "o{$i}", range(1, 99))));

		$this->assertCount(101, $options);
		$this->assertSame(0, $this->service->create('C', 'choice', $this->userId, new TrackSettings(options: ['a', 'b']))->getOrderedScale());
	}

	public function testAFailingOptionRollsTheTrackBack(): void {
		$this->givenCreate();
		$this->optionMapper->method('insert')->willThrowException(new \RuntimeException('disk full'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->service->create('Mood', 'choice', $this->userId, new TrackSettings(options: ['a', 'b']));
	}

	public static function refusedCreateProvider(): array {
		return [
			'one option' => ['choice', new TrackSettings(options: ['a']), 'Choice tracks need 2 to 99 options'],
			'100 options' => ['choice', new TrackSettings(options: array_map(fn (int $i) => "o{$i}", range(1, 100))), 'Choice tracks need 2 to 99 options'],
			'no options' => ['choice', new TrackSettings(), 'Choice tracks need 2 to 99 options'],
			'options not a list' => ['choice', new TrackSettings(options: ['x' => 'a', 'y' => 'b']), 'Choice tracks need 2 to 99 options'],
			'blank option' => ['choice', new TrackSettings(options: ['a', '  ']), 'Option labels cannot be empty'],
			'option not text' => ['choice', new TrackSettings(options: ['a', ['b']]), 'Options must be a list of labels'],
			'long option' => ['choice', new TrackSettings(options: ['a', str_repeat('x', 256)]), 'Option labels can be at most 255 characters'],
			'same label ignoring case' => ['choice', new TrackSettings(options: ['Happy', 'Sad', ' happy']), 'Two options can\'t have the same label: "happy"'],
			'unreadable orderedScale' => ['choice', new TrackSettings(options: ['a', 'b'], orderedScale: 'maybe'), 'orderedScale must be true or false'],
			'decimal places 4' => ['number', new TrackSettings(decimalPlaces: 4), 'Decimal places must be 0, 1, 2 or 3'],
			'decimal places 1.5' => ['number', new TrackSettings(decimalPlaces: 1.5), 'Decimal places must be 0, 1, 2 or 3'],
			'decimal places negative' => ['number', new TrackSettings(decimalPlaces: '-1'), 'Decimal places must be 0, 1, 2 or 3'],
			'long unit' => ['number', new TrackSettings(unit: str_repeat('x', 256)), 'Units can be at most 255 characters'],
			'unreadable allowNegative' => ['number', new TrackSettings(allowNegative: 'maybe'), 'allowNegative must be true or false'],
			'options on a number' => ['number', new TrackSettings(options: ['a', 'b']), 'options and orderedScale are only for choice tracks'],
			'unit on a choice' => ['choice', new TrackSettings(unit: 'km', options: ['a', 'b']), 'unit, decimalPlaces and allowNegative are only for number tracks'],
			'unit on a counter' => ['counter', new TrackSettings(unit: 'km'), 'unit, decimalPlaces and allowNegative are only for number tracks'],
			'orderedScale on yes/no' => ['boolean', new TrackSettings(orderedScale: true), 'options and orderedScale are only for choice tracks'],
		];
	}

	/**
	 * @dataProvider refusedCreateProvider
	 */
	public function testCreateRefusesBadSettingsWithNothingWritten(string $type, TrackSettings $settings, string $message): void {
		$this->trackMapper->expects($this->never())->method('insert');
		$this->optionMapper->expects($this->never())->method('insert');

		$this->expectException(InvalidValueException::class);
		$this->expectExceptionMessage($message);
		$this->service->create('Track', $type, $this->userId, $settings);
	}

	public function testCreateChecksTheSettingsBeforeTheLimit(): void {
		$this->trackMapper->method('countByUser')->willReturn(99);

		$this->expectException(InvalidValueException::class);
		$this->service->create('Mood', 'choice', $this->userId, new TrackSettings(options: ['a']));
	}

	private function makeNumberTrack(?string $archivedAt = null): Track {
		$track = $this->makeTrack(5, $archivedAt);
		$track->setType('number');
		$track->setUnit('km');
		$track->setDecimalPlaces(2);
		$track->setAllowNegative(0);
		return $track;
	}

	private function makeChoiceTrack(?string $archivedAt = null): Track {
		$track = $this->makeTrack(6, $archivedAt);
		$track->setType('choice');
		$track->setOrderedScale(0);
		return $track;
	}

	public function testUpdateChangesNumberSettings(): void {
		$track = $this->makeNumberTrack();
		$this->givenTrack($track);
		$this->tickMapper->expects($this->never())->method($this->anything());

		$this->service->update(5, $this->userId, settings: new TrackSettings(unit: ' mi ', decimalPlaces: 0, allowNegative: 'on'));

		$this->assertSame('mi', $track->getUnit());
		$this->assertSame(0, $track->getDecimalPlaces());
		$this->assertSame(1, $track->getAllowNegative());
	}

	public function testUpdateEmptiesTheUnit(): void {
		$track = $this->makeNumberTrack();
		$this->givenTrack($track);

		$this->service->update(5, $this->userId, settings: new TrackSettings(unit: ''));

		$this->assertNull($track->getUnit());
		$this->assertSame(2, $track->getDecimalPlaces());
	}

	public function testUpdateChangesOrderedScale(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);

		$this->service->update(6, $this->userId, settings: new TrackSettings(orderedScale: 'true'));

		$this->assertSame(1, $track->getOrderedScale());
	}

	public static function refusedUpdateProvider(): array {
		return [
			'number setting on a choice' => ['choice', new TrackSettings(decimalPlaces: 2), 'unit, decimalPlaces and allowNegative are only for number tracks'],
			'orderedScale on a number' => ['number', new TrackSettings(orderedScale: true), 'options and orderedScale are only for choice tracks'],
			'options on a choice' => ['choice', new TrackSettings(options: ['a', 'b']), 'Options can\'t be changed here: rename one with PUT /api/tracks/{id}/options/{value}'],
			'decimal places 9' => ['number', new TrackSettings(decimalPlaces: 9), 'Decimal places must be 0, 1, 2 or 3'],
		];
	}

	/**
	 * @dataProvider refusedUpdateProvider
	 */
	public function testUpdateRefusesBadSettings(string $type, TrackSettings $settings, string $message): void {
		$track = $type === 'number' ? $this->makeNumberTrack('2026-10-01') : $this->makeChoiceTrack('2026-10-01');
		$this->strict();
		$this->givenTrack($track);
		$this->trackMapper->expects($this->never())->method('update');

		// A 400 comes first, on an archived track too
		$this->expectException(InvalidValueException::class);
		$this->expectExceptionMessage($message);
		$this->service->update($track->getId(), $this->userId, settings: $settings);
	}

	public function testArchivedTrackIgnoresSettings(): void {
		$track = $this->makeNumberTrack('2026-10-01');
		$this->givenTrack($track);
		$this->trackMapper->expects($this->never())->method('update');

		$this->assertSame($track, $this->service->update(5, $this->userId, settings: new TrackSettings(decimalPlaces: 0)));
		$this->assertSame(2, $track->getDecimalPlaces());
	}

	public function testStrictRefusesSettingsOnAnArchivedTrack(): void {
		$this->strict();
		$this->givenTrack($this->makeChoiceTrack('2026-10-01'));

		$this->expectException(ReadOnlyTrackException::class);
		$this->service->update(6, $this->userId, settings: new TrackSettings(orderedScale: true));
	}

	private function givenOptions(Track $track, string ...$labels): void {
		$options = [];
		foreach ($labels as $index => $label) {
			$option = new TrackOption();
			$option->setId(100 + $index);
			$option->setUserId($this->userId);
			$option->setTrackId($track->getId());
			$option->setPlace($index + 1);
			$option->setLabel($label);
			$options[] = $option;
		}
		$this->optionMapper->method('findByTrack')->willReturn($options);
	}

	public function testRenameOption(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy', 'Normal');
		$this->optionMapper->expects($this->once())->method('update')
			->with($this->callback(fn (TrackOption $o) => $o->getPlace() === 3 && $o->getLabel() === 'Calm'));

		$this->assertSame($track, $this->service->renameOption(6, $this->userId, 3, ' Calm '));
	}

	public function testRenameOptionToItsOwnLabelChangesNothing(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy');
		$this->optionMapper->expects($this->never())->method('update');

		$this->service->renameOption(6, $this->userId, 2, 'Happy');
	}

	public function testRenameOptionCanChangeItsOwnCase(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'happy');
		$this->optionMapper->expects($this->once())->method('update');

		$this->service->renameOption(6, $this->userId, 2, 'Happy');
	}

	public function testRenameOptionRefusesAnotherOptionsLabel(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy');
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(InvalidValueException::class);
		$this->expectExceptionMessage('Two options can\'t have the same label: "EXCITED"');
		$this->service->renameOption(6, $this->userId, 2, 'EXCITED');
	}

	public function testRenameOptionRefusesABlankLabel(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy');

		$this->expectException(InvalidValueException::class);
		$this->expectExceptionMessage('Option labels cannot be empty');
		$this->service->renameOption(6, $this->userId, 2, ' ');
	}

	public function testRenameUnknownOption(): void {
		$track = $this->makeChoiceTrack();
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy');

		$this->expectException(OptionNotFoundException::class);
		$this->service->renameOption(6, $this->userId, 3, 'Sad');
	}

	public function testRenameOptionOnAnotherType(): void {
		$this->givenTrack($this->makeNumberTrack());

		$this->expectException(InvalidTrackTypeException::class);
		$this->expectExceptionMessage('Only choice tracks have options');
		$this->service->renameOption(5, $this->userId, 1, 'Sad');
	}

	public function testRenameOptionOnAnArchivedTrackIsRefusedWithoutStrictHandling(): void {
		$track = $this->makeChoiceTrack('2026-10-01');
		$this->givenTrack($track);
		$this->givenOptions($track, 'Excited', 'Happy');
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(ReadOnlyTrackException::class);
		$this->service->renameOption(6, $this->userId, 2, 'Glad');
	}

	public function testDeleteRemovesOptions(): void {
		$this->givenTrack($this->makeChoiceTrack());
		$this->optionMapper->expects($this->once())->method('deleteByTrackId')->with(6);

		$this->service->delete(6, $this->userId);
	}

	public function testFindAllOnlyBaseTypesWhenAsked(): void {
		$this->trackMapper->expects($this->once())->method('findActiveByUser')->with($this->userId, ['boolean', 'counter'])->willReturn([]);
		$this->trackMapper->expects($this->once())->method('findAllByUser')->with($this->userId, false, null)->willReturn([]);

		$this->service->findAll($this->userId, false, false);
		$this->service->findAll($this->userId, true, true);
	}
}
