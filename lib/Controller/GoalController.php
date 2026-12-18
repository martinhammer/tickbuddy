<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Controller;

use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\ResponseDefinitions;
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
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Goals (flag `goals`): one goal per track for now, which keeps its id while
 * its versions change. Progress, states and goal streaks are in
 * `GET /api/stats` (`goals`), worked out on the server.
 *
 * @psalm-import-type TickbuddyError from ResponseDefinitions
 * @psalm-import-type TickbuddyGoal from ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class GoalController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private GoalService $goals,
		private TrackService $tracks,
		private IdempotencyService $idempotency,
		private string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List goals
	 *
	 * Every goal with every version, oldest first.
	 *
	 * @param int $trackId One track's goals (an archived track's too); 0 for every track's
	 * @return DataResponse<Http::STATUS_OK, list<TickbuddyGoal>, array{}>|DataResponse<Http::STATUS_NOT_FOUND, TickbuddyError, array{}>
	 *
	 * 200: Goals returned
	 * 404: Track not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/goals')]
	public function index(int $trackId = 0): DataResponse {
		try {
			$records = $this->goals->list($this->userId, $trackId !== 0 ? $trackId : null);
		} catch (DoesNotExistException) {
			return self::trackNotFound();
		}
		$types = [];
		foreach ($this->tracks->findAll($this->userId, true, true) as $track) {
			$types[$track->getId()] = $track->getType();
		}
		return new DataResponse(array_map(
			fn (GoalRecord $r) => $r->toWire($types[$r->goal->getTrackId()] ?? 'counter'),
			$records,
		));
	}

	/**
	 * Create a goal
	 *
	 * Creates the track's goal with its first version. A track has one goal for
	 * now: a second, also after the first ended, is 409 `goalExists`; add a
	 * version to it instead.
	 *
	 * With an `Idempotency-Key` header (a UUID), a retry with the same key and
	 * the same parameters is answered as the first request was and changes
	 * nothing; see the `idempotencyKey` capability.
	 *
	 * @param int $trackId Track ID
	 * @param ?string $comparison "atLeast", "atMost", "exactly" or "between"
	 * @param string|int|float|bool|null $value Yes/No and Choice: days, 0 to the days the period holds; Counter: a whole number, 0 to 2147483647; Number: a number at the track's decimal places. For between, the lower end. At least starts at 1 on every type but Number
	 * @param string|int|float|bool|null $value2 Between only: the upper end, above `value`
	 * @param ?string $aggregate Number only: "sum" or "average"; on a 1-day period "average" if omitted, on an "untilMet" one always "sum" (also if omitted), required otherwise
	 * @param ?array{type?: string, unit?: string, count?: string|int} $period `type` "calendar" (weeks, months, 1 day), "fixed" (days, so 1 day takes either) or "untilMet" (any unit; at least or exactly, a value above 0: each period ends the day the goal is met, see the `goalsUntilMet` capability); missing is "fixed" for 2 or more days, else "calendar"; a type that doesn't fit the unit is 400. `unit` "day", "week" or "month"; `count` 1 to 99 (a day's may be left out, meaning 1). N days count in blocks from the version's `since`. Form-encoded as `period[type]`, `period[unit]` and `period[count]`
	 * @param ?list<string|int> $options Choice only: the chosen options' places (1 for the first), at least one, each once. Form-encoded as `options[]`
	 * @param ?string $since The first day (YYYY-MM-DD), not after today; today if omitted. Earlier days count from the period holding it
	 * @return DataResponse<Http::STATUS_CREATED, TickbuddyGoal, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, TickbuddyError, array{}>
	 *
	 * 201: Goal created. With `Idempotency-Key`: a repeat of an earlier request answers as that request did, and changes nothing
	 * 400: A field or the date is wrong, or `Idempotency-Key` is not a UUID; nothing written
	 * 404: Track not found
	 * 409: The track already has a goal (`goalExists`), or a request with the same `Idempotency-Key` is still being handled
	 * 422: This `Idempotency-Key` was used for another request; nothing written
	 * 423: The track is archived, for every client; nothing written
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/goals')]
	public function create(
		int $trackId = 0,
		?string $comparison = null,
		string|int|float|bool|null $value = null,
		string|int|float|bool|null $value2 = null,
		?string $aggregate = null,
		?array $period = null,
		?array $options = null,
		?string $since = null,
	): DataResponse {
		$params = self::params($comparison, $value, $value2, $aggregate, $period, $options);
		return $this->idempotency->run($this->userId, 'goals.create', [$trackId, ...GoalFields::fingerprint($params), $since], function () use ($trackId, $params, $since): DataResponse {
			try {
				$record = $this->goals->create($this->userId, $trackId, $params, $since);
				return new DataResponse($this->toWire($record), Http::STATUS_CREATED);
			} catch (DoesNotExistException) {
				return self::trackNotFound();
			} catch (InvalidValueException|GoalConflictException|ReadOnlyTrackException $e) {
				return self::error($e);
			}
		});
	}

	/**
	 * Add a goal version
	 *
	 * The goal changes from `since` on ("New goal from this period", or a new
	 * goal after the last one ended). A running current version ends that day.
	 * Fields as on create.
	 *
	 * With an `Idempotency-Key` header, a retry answers as the first request did.
	 *
	 * @param int $id Goal ID
	 * @param ?string $comparison As on create
	 * @param string|int|float|bool|null $value As on create
	 * @param string|int|float|bool|null $value2 As on create
	 * @param ?string $aggregate As on create
	 * @param ?array{type?: string, unit?: string, count?: string|int} $period As on create
	 * @param ?list<string|int> $options As on create
	 * @param ?string $since The version's first day (YYYY-MM-DD), not after today; today if omitted. After the current version's first day, or, with no current version, on or after the last one's end
	 * @return DataResponse<Http::STATUS_CREATED, TickbuddyGoal, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, TickbuddyError, array{}>
	 *
	 * 201: Version added, the whole goal. With `Idempotency-Key`: a repeat answers as the first request did
	 * 400: A field or the date is wrong, or `Idempotency-Key` is not a UUID; nothing written
	 * 404: Goal not found
	 * 409: `since` clashes with the other versions (`goalDatesOverlap`), or a request with the same `Idempotency-Key` is still being handled
	 * 422: This `Idempotency-Key` was used for another request; nothing written
	 * 423: The track is archived; nothing written
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/goals/{id}/versions', requirements: ['id' => '\d+'])]
	public function addVersion(
		int $id,
		?string $comparison = null,
		string|int|float|bool|null $value = null,
		string|int|float|bool|null $value2 = null,
		?string $aggregate = null,
		?array $period = null,
		?array $options = null,
		?string $since = null,
	): DataResponse {
		$params = self::params($comparison, $value, $value2, $aggregate, $period, $options);
		return $this->idempotency->run($this->userId, 'goals.addVersion', [$id, ...GoalFields::fingerprint($params), $since], function () use ($id, $params, $since): DataResponse {
			try {
				$record = $this->goals->addVersion($this->userId, $id, $params, $since);
				return new DataResponse($this->toWire($record), Http::STATUS_CREATED);
			} catch (GoalNotFoundException) {
				return self::goalNotFound();
			} catch (InvalidValueException|GoalConflictException|ReadOnlyTrackException $e) {
				return self::error($e);
			}
		});
	}

	/**
	 * Fix or end a goal version
	 *
	 * Either every goal field, to fix the version in place for its whole life
	 * (its periods are evaluated again; its dates stay), or `until` alone, to
	 * end the current version on that day ("End goal"). Not both.
	 *
	 * @param int $id Goal ID
	 * @param int $versionId Version ID
	 * @param ?string $comparison As on create
	 * @param string|int|float|bool|null $value As on create
	 * @param string|int|float|bool|null $value2 As on create
	 * @param ?string $aggregate As on create
	 * @param ?array{type?: string, unit?: string, count?: string|int} $period As on create, but a missing `type` keeps the version's own while it still fits the unit and count
	 * @param ?list<string|int> $options As on create
	 * @param ?string $until End only: the first day the goal no longer applies (YYYY-MM-DD), after the version's first day and not after today
	 * @return DataResponse<Http::STATUS_OK, TickbuddyGoal, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED, TickbuddyError, array{}>
	 *
	 * 200: Version fixed or ended, the whole goal
	 * 400: A field or the date is wrong, or both fields and `until` were sent; nothing written
	 * 404: Goal or version not found
	 * 409: The version isn't the current one, or `until` isn't after its start (`goalDatesOverlap`)
	 * 423: The track is archived; nothing written
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/goals/{id}/versions/{versionId}', requirements: ['id' => '\d+', 'versionId' => '\d+'])]
	public function updateVersion(
		int $id,
		int $versionId,
		?string $comparison = null,
		string|int|float|bool|null $value = null,
		string|int|float|bool|null $value2 = null,
		?string $aggregate = null,
		?array $period = null,
		?array $options = null,
		?string $until = null,
	): DataResponse {
		$params = self::params($comparison, $value, $value2, $aggregate, $period, $options);
		$fieldsSent = array_filter($params, fn ($v) => $v !== null) !== [];
		try {
			if ($until !== null && $fieldsSent) {
				throw new InvalidValueException('Send goal fields or until, not both');
			}
			$record = $until !== null
				? $this->goals->endVersion($this->userId, $id, $versionId, $until)
				: $this->goals->fixVersion($this->userId, $id, $versionId, $params);
			return new DataResponse($this->toWire($record));
		} catch (GoalNotFoundException) {
			return self::goalNotFound();
		} catch (InvalidValueException|GoalConflictException|ReadOnlyTrackException $e) {
			return self::error($e);
		}
	}

	/**
	 * Delete a goal version
	 *
	 * Its days become a gap without a goal; the versions either side keep
	 * their dates. Deleting the only version deletes the goal. Works on an
	 * archived track as on an active one.
	 *
	 * @param int $id Goal ID
	 * @param int $versionId Version ID
	 * @return DataResponse<Http::STATUS_NO_CONTENT, null, array{}>|DataResponse<Http::STATUS_NOT_FOUND, TickbuddyError, array{}>
	 *
	 * 204: Version deleted, also when it already was
	 * 404: Goal not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/goals/{id}/versions/{versionId}', requirements: ['id' => '\d+', 'versionId' => '\d+'])]
	public function destroyVersion(int $id, int $versionId): DataResponse {
		try {
			$this->goals->deleteVersion($this->userId, $id, $versionId);
			return new DataResponse(null, Http::STATUS_NO_CONTENT);
		} catch (GoalNotFoundException) {
			return self::goalNotFound();
		}
	}

	/**
	 * Delete a goal
	 *
	 * Deletes the goal and every version, and so their results. Ticks and
	 * notes aren't affected. Works on an archived track as on an active one.
	 *
	 * @param int $id Goal ID
	 * @return DataResponse<Http::STATUS_NO_CONTENT, null, array{}>
	 *
	 * 204: Goal deleted, also when it already was
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/goals/{id}', requirements: ['id' => '\d+'])]
	public function destroy(int $id): DataResponse {
		$this->goals->delete($this->userId, $id);
		return new DataResponse(null, Http::STATUS_NO_CONTENT);
	}

	/**
	 * @return array{comparison: ?string, value: string|int|float|bool|null, value2: string|int|float|bool|null, aggregate: ?string, period: ?array<array-key, mixed>, options: ?array<array-key, mixed>}
	 */
	private static function params(?string $comparison, string|int|float|bool|null $value, string|int|float|bool|null $value2, ?string $aggregate, ?array $period, ?array $options): array {
		return [
			'comparison' => $comparison,
			'value' => $value,
			'value2' => $value2,
			'aggregate' => $aggregate,
			'period' => $period,
			'options' => $options,
		];
	}

	/**
	 * @return TickbuddyGoal
	 */
	private function toWire(GoalRecord $record): array {
		try {
			$type = $this->tracks->find($record->goal->getTrackId(), $this->userId)->getType();
		} catch (DoesNotExistException) {
			$type = 'counter';
		}
		return $record->toWire($type);
	}

	/**
	 * @return DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_CONFLICT|Http::STATUS_LOCKED, TickbuddyError, array{}>
	 */
	private static function error(InvalidValueException|GoalConflictException|ReadOnlyTrackException $e): DataResponse {
		return match (true) {
			$e instanceof GoalConflictException => new DataResponse(['message' => $e->getMessage(), 'reason' => $e->getReason()], Http::STATUS_CONFLICT),
			$e instanceof ReadOnlyTrackException => new DataResponse(['message' => $e->getMessage(), 'reason' => $e->getReason()], Http::STATUS_LOCKED),
			default => new DataResponse(['message' => $e->getMessage(), 'reason' => ErrorReason::INVALID_VALUE], Http::STATUS_BAD_REQUEST),
		};
	}

	/**
	 * @return DataResponse<Http::STATUS_NOT_FOUND, TickbuddyError, array{}>
	 */
	private static function trackNotFound(): DataResponse {
		return new DataResponse(['message' => 'Track not found', 'reason' => ErrorReason::TRACK_NOT_FOUND], Http::STATUS_NOT_FOUND);
	}

	/**
	 * @return DataResponse<Http::STATUS_NOT_FOUND, TickbuddyError, array{}>
	 */
	private static function goalNotFound(): DataResponse {
		return new DataResponse(['message' => 'Goal not found', 'reason' => ErrorReason::GOAL_NOT_FOUND], Http::STATUS_NOT_FOUND);
	}
}
