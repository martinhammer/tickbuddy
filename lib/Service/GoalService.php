<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use OCA\Tickbuddy\Db\Goal;
use OCA\Tickbuddy\Db\GoalMapper;
use OCA\Tickbuddy\Db\GoalOptionMapper;
use OCA\Tickbuddy\Db\GoalVersion;
use OCA\Tickbuddy\Db\GoalVersionMapper;
use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\Db\TrackMapper;
use OCA\Tickbuddy\Db\TrackOptionMapper;
use OCA\Tickbuddy\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

/**
 * Goals and their versions. A goal keeps its id; each change is a version
 * with its own dates (`since`, and `until`, not counted, null while
 * current), and each day belongs to at most one version. Results are never
 * stored: {@see GoalEvaluator} works them out on every stats read.
 *
 * Every write checks, in order, before anything is written: the track or
 * goal (404), the fields (400), the dates' form (400), the dates against the
 * other versions (409), then an archived track (423, for every client: no
 * client that predates 423 calls these). Deletes work on an archived track
 * as on an active one. Each write is one transaction.
 *
 * @psalm-import-type TickbuddyGoalVersion from ResponseDefinitions
 * @psalm-import-type GoalVersionData from GoalEvaluator
 */
class GoalService {
	public function __construct(
		private GoalMapper $goalMapper,
		private GoalVersionMapper $versionMapper,
		private GoalOptionMapper $optionMapper,
		private TrackMapper $trackMapper,
		private TrackOptionMapper $trackOptionMapper,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
		private PublicLinkService $publicLinks,
	) {
	}

	/**
	 * The user's goals with every version, oldest first: every track's or one track's.
	 *
	 * @param ?int $trackId One track's (an archived one's too), or null for every track's
	 * @return list<GoalRecord>
	 * @throws DoesNotExistException if the track isn't the user's
	 */
	public function list(string $userId, ?int $trackId): array {
		if ($trackId !== null) {
			$this->trackMapper->findByIdAndUser($trackId, $userId);
		}
		return $this->records($this->goalMapper->findByUser($userId, $trackId), $userId);
	}

	/**
	 * The goals of several tracks, as track id => goals, for stats.
	 *
	 * @return array<int, list<GoalRecord>>
	 */
	public function forTracks(string $userId, ?int $trackId): array {
		$byTrack = [];
		foreach ($this->records($this->goalMapper->findByUser($userId, $trackId), $userId) as $record) {
			$byTrack[$record->goal->getTrackId()][] = $record;
		}
		return $byTrack;
	}

	/**
	 * Each track's current goal version, as track id => version as the API
	 * answers it; tracks without one (no goal, or an ended one) are absent.
	 * Three queries for any number of tracks.
	 *
	 * @param Track[] $tracks
	 * @return array<int, TickbuddyGoalVersion>
	 */
	public function currentFor(array $tracks, string $userId): array {
		if ($tracks === []) {
			return [];
		}
		$types = [];
		foreach ($tracks as $track) {
			$types[$track->getId()] = $track->getType();
		}
		$trackId = count($tracks) === 1 ? array_key_first($types) : null;
		/** @var array<int, int> $trackOfGoal */
		$trackOfGoal = [];
		foreach ($this->goalMapper->findByUser($userId, $trackId) as $goal) {
			if (isset($types[$goal->getTrackId()])) {
				$trackOfGoal[$goal->getId()] = $goal->getTrackId();
			}
		}
		$current = $this->versionMapper->findCurrentByGoals(array_keys($trackOfGoal), $userId);
		$options = $this->optionMapper->findByVersions(array_values(array_map(fn (GoalVersion $v) => $v->getId(), $current)), $userId);

		$byTrack = [];
		// Goals oldest first: with several goals on a track later, the first one's
		foreach ($trackOfGoal as $goalId => $id) {
			if (isset($current[$goalId]) && !isset($byTrack[$id])) {
				$version = $current[$goalId];
				$byTrack[$id] = GoalRecord::versionToWire($version, $types[$id], $options[$version->getId()] ?? []);
			}
		}
		return $byTrack;
	}

	/**
	 * Create the track's goal with its first version from $since.
	 *
	 * @param array<array-key, mixed> $params The version's fields as sent
	 * @param ?string $since YYYY-MM-DD, not after today; today if null
	 * @throws DoesNotExistException if the track isn't the user's
	 * @throws InvalidValueException
	 * @throws GoalConflictException if the track already has a goal, ended or not
	 * @throws ReadOnlyTrackException if the track is archived
	 */
	public function create(string $userId, int $trackId, array $params, ?string $since): GoalRecord {
		$track = $this->trackMapper->findByIdAndUser($trackId, $userId);
		$fields = $this->fields($params, $track);
		$since = $this->date('Since', $since, $userId);
		if ($this->goalMapper->findByUser($userId, $trackId) !== []) {
			throw new GoalConflictException('This track already has a goal', ErrorReason::GOAL_EXISTS);
		}
		self::refuseArchived($track);

		$goalId = $this->transaction(function () use ($userId, $trackId, $fields, $since): int {
			$goal = new Goal();
			$goal->setUserId($userId);
			$goal->setTrackId($trackId);
			$goal->setCreatedAt($this->timeFactory->getTime());
			$goal = $this->goalMapper->insert($goal);
			$this->insertVersion($userId, $goal->getId(), $fields, $since);
			return $goal->getId();
		});
		return $this->record($goalId, $userId);
	}

	/**
	 * Add a version from $since. A running current version ends that day.
	 *
	 * @param array<array-key, mixed> $params
	 * @param ?string $since YYYY-MM-DD, not after today; today if null
	 * @throws GoalNotFoundException
	 * @throws InvalidValueException
	 * @throws GoalConflictException if $since doesn't come after the other versions
	 * @throws ReadOnlyTrackException
	 */
	public function addVersion(string $userId, int $goalId, array $params, ?string $since): GoalRecord {
		$record = $this->record($goalId, $userId);
		$track = $this->trackOf($record->goal, $userId);
		$fields = $this->fields($params, $track);
		$since = $this->date('Since', $since, $userId);
		$current = $record->current();
		if ($current !== null) {
			if ($since <= $current->getSinceDate()) {
				throw new GoalConflictException('A new goal must start after ' . $current->getSinceDate(), ErrorReason::GOAL_DATES_OVERLAP);
			}
		} else {
			$latest = '';
			foreach ($record->versions as $version) {
				$latest = max($latest, (string)$version->getUntilDate());
			}
			if ($since < $latest) {
				throw new GoalConflictException('A new goal can\'t start before ' . $latest, ErrorReason::GOAL_DATES_OVERLAP);
			}
		}
		self::refuseArchived($track);

		$this->transaction(function () use ($userId, $goalId, $fields, $since, $current): void {
			if ($current !== null) {
				$current->setUntilDate($since);
				$this->versionMapper->update($current);
			}
			$this->insertVersion($userId, $goalId, $fields, $since);
		});
		return $this->record($goalId, $userId);
	}

	/**
	 * Fix a version in place: every field is replaced, the dates stay, and its
	 * periods are evaluated again with the new fields.
	 *
	 * @param array<array-key, mixed> $params
	 * @throws GoalNotFoundException
	 * @throws InvalidValueException
	 * @throws ReadOnlyTrackException
	 */
	public function fixVersion(string $userId, int $goalId, int $versionId, array $params): GoalRecord {
		$record = $this->record($goalId, $userId);
		$version = $record->find($versionId) ?? throw new GoalNotFoundException('Goal not found');
		$track = $this->trackOf($record->goal, $userId);
		// A Fix without a type keeps the version's own when it still fits
		$fields = $this->fields($params, $track, $version->getPeriodType());
		self::refuseArchived($track);

		$this->transaction(function () use ($userId, $version, $fields): void {
			self::apply($version, $fields);
			$this->versionMapper->update($version);
			$this->optionMapper->deleteByVersions([$version->getId()]);
			$this->optionMapper->insertPlaces($version->getId(), $userId, $fields->options ?? []);
		});
		return $this->record($goalId, $userId);
	}

	/**
	 * End the current version on $until (not counted), leaving the goal without one.
	 *
	 * @throws GoalNotFoundException
	 * @throws InvalidValueException
	 * @throws GoalConflictException if the version isn't current, or $until isn't after its start
	 * @throws ReadOnlyTrackException
	 */
	public function endVersion(string $userId, int $goalId, int $versionId, string $until): GoalRecord {
		$record = $this->record($goalId, $userId);
		$version = $record->find($versionId) ?? throw new GoalNotFoundException('Goal not found');
		$track = $this->trackOf($record->goal, $userId);
		$until = $this->date('Until', $until, $userId);
		if ($version->getUntilDate() !== null) {
			throw new GoalConflictException('Only the current goal can be ended', ErrorReason::GOAL_DATES_OVERLAP);
		}
		if ($until <= $version->getSinceDate()) {
			throw new GoalConflictException('A goal must end after it starts', ErrorReason::GOAL_DATES_OVERLAP);
		}
		self::refuseArchived($track);

		$version->setUntilDate($until);
		$this->versionMapper->update($version);
		return $this->record($goalId, $userId);
	}

	/**
	 * Delete a version; its days become a gap, the versions either side keep
	 * their dates. Deleting the only version deletes the goal. A version
	 * already gone changes nothing. Works on an archived track too.
	 *
	 * @throws GoalNotFoundException if the goal isn't the user's
	 */
	public function deleteVersion(string $userId, int $goalId, int $versionId): void {
		$record = $this->record($goalId, $userId);
		$version = $record->find($versionId);
		if ($version === null) {
			return;
		}

		$this->transaction(function () use ($record, $version): void {
			$this->optionMapper->deleteByVersions([$version->getId()]);
			$this->versionMapper->delete($version);
			if (count($record->versions) === 1) {
				$this->goalMapper->delete($record->goal);
			}
		});
	}

	/**
	 * Delete a goal and every version. A goal already gone (or never the
	 * user's) changes nothing. Works on an archived track too.
	 */
	public function delete(string $userId, int $goalId): void {
		try {
			$goal = $this->goalMapper->find($goalId, $userId);
		} catch (DoesNotExistException) {
			return;
		}
		$this->transaction(fn () => $this->deleteGoals([$goal->getId()], $userId));
	}

	/**
	 * Delete a track's goals, versions and options (the caller deletes the track).
	 */
	public function deleteForTrack(int $trackId, string $userId): void {
		$this->deleteGoals(array_map(fn (Goal $g) => $g->getId(), $this->goalMapper->findByUser($userId, $trackId)), $userId);
	}

	/**
	 * Delete every goal of a user (a Replace import).
	 */
	public function deleteAllForUser(string $userId): void {
		$this->optionMapper->deleteAllByUser($userId);
		$this->versionMapper->deleteAllByUser($userId);
		$this->goalMapper->deleteAllByUser($userId);
	}

	/**
	 * Store a goal read from an import, inside the import's transaction.
	 *
	 * @param list<array{fields: GoalFields, since: string, until: ?string}> $versions Checked, oldest first
	 */
	public function insertImported(string $userId, int $trackId, array $versions): void {
		$goal = new Goal();
		$goal->setUserId($userId);
		$goal->setTrackId($trackId);
		$goal->setCreatedAt($this->timeFactory->getTime());
		$goal = $this->goalMapper->insert($goal);
		foreach ($versions as $version) {
			$this->insertVersion($userId, $goal->getId(), $version['fields'], $version['since'], $version['until']);
		}
	}

	/**
	 * @param list<int> $goalIds
	 */
	private function deleteGoals(array $goalIds, string $userId): void {
		if ($goalIds === []) {
			return;
		}
		$versionIds = [];
		foreach ($this->versionMapper->findByGoals($goalIds, $userId) as $versions) {
			foreach ($versions as $version) {
				$versionIds[] = $version->getId();
			}
		}
		$this->optionMapper->deleteByVersions($versionIds);
		$this->versionMapper->deleteByGoals($goalIds);
		$this->goalMapper->deleteByIds($goalIds);
	}

	private function insertVersion(string $userId, int $goalId, GoalFields $fields, string $since, ?string $until = null): void {
		$version = new GoalVersion();
		$version->setUserId($userId);
		$version->setGoalId($goalId);
		self::apply($version, $fields);
		$version->setSinceDate($since);
		$version->setUntilDate($until);
		$version = $this->versionMapper->insert($version);
		$this->optionMapper->insertPlaces($version->getId(), $userId, $fields->options ?? []);
	}

	private static function apply(GoalVersion $version, GoalFields $fields): void {
		$version->setComparison($fields->comparison);
		$version->setValue($fields->value);
		$version->setValue2($fields->value2);
		$version->setAggregate($fields->aggregate);
		$version->setPeriodType($fields->periodType);
		$version->setPeriodUnit($fields->unit);
		$version->setPeriodCount($fields->count);
	}

	/**
	 * @param array<array-key, mixed> $params
	 * @throws InvalidValueException
	 */
	private function fields(array $params, Track $track, ?string $keepType = null): GoalFields {
		$type = $track->getType();
		$optionCount = $type === 'choice' ? count($this->trackOptionMapper->findByTrack($track->getId(), $track->getUserId())) : 0;
		return GoalFields::parse($params, $type, $track->getDecimalPlaces() ?? TrackService::DEFAULT_DECIMAL_PLACES, $track->getAllowNegative() === 1, $optionCount, $keepType);
	}

	/**
	 * Today in the user's Nextcloud time zone: no goal date may be later.
	 */
	public function today(string $userId): string {
		return $this->publicLinks->todayFor($userId);
	}

	/**
	 * A date sent with a goal write, or today when none was sent. Today is the
	 * user's, in their Nextcloud time zone.
	 *
	 * @throws InvalidValueException if it isn't a date, or is after today
	 */
	private function date(string $name, ?string $value, string $userId): string {
		$today = $this->today($userId);
		if ($value === null || $value === '') {
			return $today;
		}
		if (!TrackService::isValidDate($value)) {
			throw new InvalidValueException($name . ' must be a date as YYYY-MM-DD');
		}
		if ($value > $today) {
			throw new InvalidValueException($name . ' can\'t be after today');
		}
		return $value;
	}

	/**
	 * @throws GoalNotFoundException
	 */
	private function record(int $goalId, string $userId): GoalRecord {
		try {
			$goal = $this->goalMapper->find($goalId, $userId);
		} catch (DoesNotExistException) {
			throw new GoalNotFoundException('Goal not found');
		}
		return $this->records([$goal], $userId)[0];
	}

	/**
	 * @param list<Goal> $goals
	 * @return list<GoalRecord>
	 */
	private function records(array $goals, string $userId): array {
		if ($goals === []) {
			return [];
		}
		$versions = $this->versionMapper->findByGoals(array_map(fn (Goal $g) => $g->getId(), $goals), $userId);
		$versionIds = [];
		foreach ($versions as $list) {
			foreach ($list as $version) {
				$versionIds[] = $version->getId();
			}
		}
		$options = $this->optionMapper->findByVersions($versionIds, $userId);
		return array_map(fn (Goal $g) => new GoalRecord($g, $versions[$g->getId()] ?? [], $options), $goals);
	}

	/**
	 * @throws GoalNotFoundException if the track is gone (it takes its goals with it)
	 */
	private function trackOf(Goal $goal, string $userId): Track {
		try {
			return $this->trackMapper->findByIdAndUser($goal->getTrackId(), $userId);
		} catch (DoesNotExistException) {
			throw new GoalNotFoundException('Goal not found');
		}
	}

	/**
	 * @throws ReadOnlyTrackException for every client
	 */
	private static function refuseArchived(Track $track): void {
		if ($track->getArchivedAt() !== null) {
			throw new ReadOnlyTrackException($track->getName() . ' is archived, so nothing was changed', ErrorReason::ARCHIVED);
		}
	}

	/**
	 * Run a write in one transaction. A unique violation (two versions starting
	 * the same day, written by two requests at once) is a date clash.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 * @throws GoalConflictException
	 */
	private function transaction(callable $write): mixed {
		$this->db->beginTransaction();
		try {
			$result = $write();
			$this->db->commit();
			return $result;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new GoalConflictException('The goal changed while saving; try again', ErrorReason::GOAL_DATES_OVERLAP);
			}
			throw $e;
		}
	}
}
