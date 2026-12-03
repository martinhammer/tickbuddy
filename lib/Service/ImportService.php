<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use OCA\Tickbuddy\Db\Note;
use OCA\Tickbuddy\Db\NoteMapper;
use OCA\Tickbuddy\Db\PublicLinkMapper;
use OCA\Tickbuddy\Db\Tick;
use OCA\Tickbuddy\Db\TickMapper;
use OCA\Tickbuddy\Db\Track;
use OCA\Tickbuddy\Db\TrackMapper;
use OCA\Tickbuddy\Db\TrackOption;
use OCA\Tickbuddy\Db\TrackOptionMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class ImportService {
	public const MODE_REPLACE = 'replace';
	public const MODE_MERGE = 'merge';
	/** Added in Merge to an imported track whose name is already taken */
	private const IMPORTED_SUFFIX = ' (imported)';
	/** For a write that failed in the database; the driver's text goes to the log only */
	private const FAILED_MESSAGE = 'The import failed, so nothing was imported';
	/**
	 * Tickmate ticks one import reads. Each takes about 700 bytes of PHP memory
	 * while it is read, so this keeps a Tickmate import near 140 MB, well under
	 * the 512 MB Nextcloud asks for, while a 20 MB file could hold a million.
	 * It is 99 tracks ticked daily for five years.
	 */
	public const MAX_TICKMATE_TICKS = 200000;

	public function __construct(
		private TrackMapper $trackMapper,
		private TickMapper $tickMapper,
		private NoteMapper $noteMapper,
		private PublicLinkMapper $publicLinkMapper,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private TrackOptionMapper $optionMapper,
		private GoalService $goalService,
	) {
	}

	/**
	 * Import tracks and ticks from a Tickmate SQLite backup file.
	 *
	 * @param string $filePath Path to the uploaded SQLite file
	 * @param string $mode 'replace' or 'merge'
	 * @param string $userId Current user ID
	 * @return array{tracks: int, ticks: int, notes: int} Count of imported items
	 * @throws ImportException
	 */
	public function importTickmate(string $filePath, string $mode, string $userId): array {
		if (!in_array($mode, [self::MODE_REPLACE, self::MODE_MERGE], true)) {
			throw new ImportException('Invalid import mode');
		}

		if (!file_exists($filePath)) {
			throw new ImportException('Upload file not found');
		}

		[$tmTracks, $tmTicks] = $this->readTickmateFile($filePath);

		if (empty($tmTracks)) {
			throw new ImportException('No tracks found in the backup file');
		}

		$counterTracks = $this->detectCounterTracks($tmTracks, $tmTicks);

		$this->db->beginTransaction();
		try {
			$today = $this->timeFactory->getDateTime()->format('Y-m-d');
			$trackIdMap = $this->importTracks($tmTracks, $tmTicks, $counterTracks, $today, $mode, $userId);
			$tickCount = $this->importTicks($tmTicks, $trackIdMap, $counterTracks, $userId);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $this->failed($e);
		}

		// Tickmate has no notes
		return ['tracks' => count($trackIdMap), 'ticks' => $tickCount, 'notes' => 0];
	}

	/**
	 * Import tracks and ticks from a Tickbuddy JSON backup file.
	 *
	 * @param string $filePath Path to the uploaded JSON file
	 * @param string $mode 'replace' or 'merge'
	 * @param string $userId Current user ID
	 * @return array{tracks: int, ticks: int, notes: int, goals?: int} Count of imported items; `goals` only for a file with goals
	 * @throws ImportException
	 */
	public function importJson(string $filePath, string $mode, string $userId): array {
		if (!in_array($mode, [self::MODE_REPLACE, self::MODE_MERGE], true)) {
			throw new ImportException('Invalid import mode');
		}

		if (!file_exists($filePath)) {
			throw new ImportException('Upload file not found');
		}

		$json = file_get_contents($filePath);
		if ($json === false) {
			throw new ImportException('Could not read file');
		}

		$data = json_decode($json, true);
		if (!is_array($data)) {
			throw new ImportException('Invalid JSON file');
		}

		if (!isset($data['version']) || $data['version'] !== 1) {
			throw new ImportException('Unsupported backup version');
		}

		if (!isset($data['tracks']) || !is_array($data['tracks'])) {
			throw new ImportException('Invalid backup: missing tracks');
		}

		$jsonTracks = array_values($data['tracks']);
		$jsonTicks = self::optionalList($data, 'ticks');
		$jsonNotes = self::optionalList($data, 'notes');
		$hasGoals = array_key_exists('goals', $data);
		$jsonGoals = self::optionalList($data, 'goals');

		if (empty($jsonTracks)) {
			throw new ImportException('No tracks found in the backup file');
		}

		// Validate and normalize tracks
		$trackEntries = [];
		/** @var array<string, list<int>> $positionsByName */
		$positionsByName = [];
		foreach ($jsonTracks as $i => $t) {
			if (!self::isObject($t)) {
				throw new ImportException('Invalid backup: track ' . ($i + 1) . ' is not an object');
			}
			$name = $this->cleanJsonTrackName($t['name'] ?? '');
			self::checkNameLength($name);
			$type = (string)($t['type'] ?? 'boolean');
			if (!in_array($type, TrackService::VALID_TYPES, true)) {
				throw new ImportException("Track \"{$name}\" has invalid type \"{$type}\"");
			}
			// Missing or null: active (files from before archiving have no key)
			$archivedAt = $t['archivedAt'] ?? null;
			if ($archivedAt !== null && (!is_string($archivedAt) || !TrackService::isValidDate($archivedAt))) {
				$shown = is_string($archivedAt) ? $archivedAt : json_encode($archivedAt, JSON_THROW_ON_ERROR);
				throw new ImportException("Track \"{$name}\" has invalid archive date \"{$shown}\"");
			}
			$trackEntries[] = [
				'name' => $name,
				'type' => $type,
				'sortOrder' => (int)($t['sortOrder'] ?? $i + 1),
				'private' => self::jsonPrivate($name, $t['private'] ?? null),
				'archivedAt' => $archivedAt,
			] + self::jsonSettings($name, $type, $t);
			$positionsByName[$name][] = $i;
		}

		// Resolve and check every tick and note before writing anything, so a
		// file with one that can't be matched or read changes nothing
		$resolvedTicks = $this->resolveJsonTicks($jsonTicks, $positionsByName, $trackEntries);
		$resolvedNotes = $this->resolveJsonNotes($jsonNotes, $positionsByName, $trackEntries);
		$resolvedGoals = $this->resolveJsonGoals($jsonGoals, $positionsByName, $trackEntries, $this->goalService->today($userId));

		$this->db->beginTransaction();
		try {
			$trackIds = $this->importJsonTracks($trackEntries, $mode, $userId);
			$tickCount = $this->importJsonTicks($resolvedTicks, $trackIds, $userId);
			$noteCount = $this->importJsonNotes($resolvedNotes, $trackIds, $userId);
			foreach ($resolvedGoals as $goal) {
				$this->goalService->insertImported($userId, $trackIds[$goal['position']], $goal['versions']);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $this->failed($e);
		}

		$result = ['tracks' => count($trackIds), 'ticks' => $tickCount, 'notes' => $noteCount];
		// Only for a file with goals, so the answer to older files keeps its shape
		if ($hasGoals) {
			$result['goals'] = count($resolvedGoals);
		}
		return $result;
	}

	/**
	 * Refuse a track name longer than the column, before anything is written.
	 *
	 * @throws ImportException
	 */
	private static function checkNameLength(string $name): void {
		if (mb_strlen($name) > TrackService::MAX_NAME_LENGTH) {
			$shown = mb_substr($name, 0, 40) . '…';
			throw new ImportException("Track \"{$shown}\" has a name longer than " . TrackService::MAX_NAME_LENGTH . ' characters');
		}
	}

	/**
	 * Clean a track name from a JSON backup: trimmed, with blank meaning "Untitled".
	 */
	private function cleanJsonTrackName(mixed $name): string {
		$name = trim(is_scalar($name) ? (string)$name : '');
		return $name === '' ? 'Untitled' : $name;
	}

	/**
	 * The `ticks` or `notes` list of a backup: empty when the key is missing.
	 *
	 * @param array<array-key, mixed> $data
	 * @return list<mixed>
	 * @throws ImportException when the key is there but isn't a list
	 */
	private static function optionalList(array $data, string $key): array {
		if (!isset($data[$key])) {
			return [];
		}
		if (!is_array($data[$key]) || !array_is_list($data[$key])) {
			throw new ImportException("Invalid backup: {$key} is not a list");
		}
		return $data[$key];
	}

	/**
	 * Whether a decoded JSON value was an object. Decoded as arrays, `{}` and
	 * `[]` look the same, so an empty one counts as an object.
	 *
	 * @psalm-assert-if-true array<array-key, mixed> $value
	 */
	private static function isObject(mixed $value): bool {
		return is_array($value) && ($value === [] || !array_is_list($value));
	}

	/**
	 * A value from a backup, quoted in a message as it was written.
	 */
	/**
	 * What a failure inside the write transaction answers, after the rollback:
	 * the import's own refusals (the track limit) as they are, anything else
	 * logged and answered with a fixed sentence.
	 */
	private function failed(\Throwable $e): ImportException {
		if ($e instanceof ImportException) {
			return $e;
		}
		$this->logger->error('Import failed', ['exception' => $e]);
		return new ImportException(self::FAILED_MESSAGE);
	}

	private static function shown(mixed $value): string {
		return is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
	}

	/**
	 * Match each JSON tick to the position of its track in the file's tracks
	 * list, and check it.
	 *
	 * A tick's `trackIndex` wins when present; otherwise its `track` name must
	 * match exactly one track. A tick for a track that isn't in the file, with a
	 * date that isn't real, with a value its track can't take, or on a day its
	 * track already has a tick on fails the import. Ticks that mean "nothing"
	 * (a counter's 0, a yes/no track's false) are skipped.
	 *
	 * @param list<mixed> $jsonTicks
	 * @param array<string, list<int>> $positionsByName Cleaned track name → positions in the file
	 * @param list<array{name: string, type: string, options: list<string>, ...}> $trackEntries
	 * @return list<array{position: int, date: string, value: int}>
	 * @throws ImportException
	 */
	private function resolveJsonTicks(array $jsonTicks, array $positionsByName, array $trackEntries): array {
		$resolved = [];
		/** @var array<string, true> $seen "position date" of every tick so far */
		$seen = [];

		foreach ($jsonTicks as $t) {
			if (!self::isObject($t)) {
				throw new ImportException('Invalid backup: a tick is not an object');
			}

			$date = $t['date'] ?? '';
			if (!is_string($date) || !TrackService::isValidDate($date)) {
				$name = $this->cleanJsonTrackName($t['track'] ?? '');
				throw new ImportException("Tick on track \"{$name}\" has an invalid date \"" . self::shown($date) . '"');
			}

			$position = $this->resolveJsonTrackPosition($t, 'Tick', $date, $positionsByName, count($trackEntries));
			$track = $trackEntries[$position];

			// Missing: 1, as in files from before counters. A Number or Choice has no
			// default, so a missing value fails there
			$value = array_key_exists('value', $t)
				? self::jsonTickValue($track, $t['value'])
				: ($track['type'] === 'boolean' || $track['type'] === 'counter' ? 1 : null);
			if ($value === null) {
				throw new ImportException("Tick on {$date} has an invalid value \"" . self::shown($t['value'] ?? null) . '"');
			}

			if (isset($seen["{$position} {$date}"])) {
				throw new ImportException("Tick on {$date} for track \"{$track['name']}\" appears twice");
			}
			$seen["{$position} {$date}"] = true;

			// Every Number or Choice value is an entry (a Number's 0 is a reading);
			// on the other types 0 means no tick
			if ($value > 0 || ($track['type'] !== 'boolean' && $track['type'] !== 'counter')) {
				$resolved[] = ['position' => $position, 'date' => $date, 'value' => $value];
			}
		}

		return $resolved;
	}

	/**
	 * A tick value from a backup, as stored: yes/no tracks take what `set`
	 * takes (true is 1, false 0), counters a whole number from 0 to the counter
	 * limit (0 means no tick), a Number a JSON number with up to 3 decimals,
	 * taken as it was saved (more decimals than the track has now, or a
	 * negative value it no longer allows, are kept), a Choice an option's place.
	 *
	 * @param array{type: string, options: list<string>, ...} $track
	 * @return ?int Null when the track can't take the value
	 */
	private static function jsonTickValue(array $track, mixed $value): ?int {
		return match ($track['type']) {
			'boolean' => ($ticked = TickService::parseYesNo($value)) === null ? null : (int)$ticked,
			'number' => NumberValue::parseStored($value),
			'choice' => is_int($value) && $value >= 1 && $value <= count($track['options']) ? $value : null,
			default => is_int($value) && $value >= 0 && $value <= TickService::MAX_VALUE ? $value : null,
		};
	}

	/**
	 * A Number's or Choice's settings from a backup, with their defaults when
	 * missing. Settings of another type fail, so a hand-edited file can't hide one.
	 *
	 * @param array<array-key, mixed> $t
	 * @return array{unit: ?string, decimalPlaces: ?int, allowNegative: ?bool, options: list<string>, orderedScale: ?bool}
	 * @throws ImportException
	 */
	private static function jsonSettings(string $name, string $type, array $t): array {
		$foreign = array_values(array_filter(
			$type === 'number' ? ['options', 'orderedScale'] : ($type === 'choice' ? ['unit', 'decimalPlaces', 'allowNegative'] : ['unit', 'decimalPlaces', 'allowNegative', 'options', 'orderedScale']),
			fn (string $key) => array_key_exists($key, $t),
		));
		if ($foreign !== []) {
			throw new ImportException("Track \"{$name}\" has settings of another type: " . implode(', ', $foreign));
		}
		$settings = ['unit' => null, 'decimalPlaces' => null, 'allowNegative' => null, 'options' => [], 'orderedScale' => null];
		if ($type === 'number') {
			$unit = $t['unit'] ?? '';
			if (!is_string($unit) || mb_strlen(trim($unit)) > TrackService::MAX_NAME_LENGTH) {
				throw new ImportException("Track \"{$name}\" has an invalid unit");
			}
			$places = $t['decimalPlaces'] ?? TrackService::DEFAULT_DECIMAL_PLACES;
			if (!is_int($places) || $places < 0 || $places > TrackService::MAX_DECIMAL_PLACES) {
				throw new ImportException("Track \"{$name}\" has invalid decimal places \"" . self::shown($places) . '"');
			}
			$settings['unit'] = trim($unit) === '' ? null : trim($unit);
			$settings['decimalPlaces'] = $places;
			$settings['allowNegative'] = self::jsonFlag($name, 'allowNegative', $t['allowNegative'] ?? null);
		} elseif ($type === 'choice') {
			$options = $t['options'] ?? null;
			if (!is_array($options) || !array_is_list($options) || count($options) < TrackService::MIN_OPTIONS || count($options) > TrackService::MAX_OPTIONS) {
				throw new ImportException("Track \"{$name}\" needs " . TrackService::MIN_OPTIONS . ' to ' . TrackService::MAX_OPTIONS . ' options');
			}
			$seen = [];
			foreach ($options as $label) {
				if (!is_string($label) || trim($label) === '') {
					throw new ImportException("Track \"{$name}\" has an empty option");
				}
				$label = trim($label);
				if (mb_strlen($label) > TrackService::MAX_NAME_LENGTH) {
					throw new ImportException("Track \"{$name}\" has an option longer than " . TrackService::MAX_NAME_LENGTH . ' characters');
				}
				if (isset($seen[mb_strtolower($label)])) {
					throw new ImportException("Track \"{$name}\" has the option \"{$label}\" twice");
				}
				$seen[mb_strtolower($label)] = true;
				$settings['options'][] = $label;
			}
			$settings['orderedScale'] = self::jsonFlag($name, 'orderedScale', $t['orderedScale'] ?? null);
		}
		return $settings;
	}

	/**
	 * A track's flag from a backup, read as the API reads it; missing or null is false.
	 *
	 * @throws ImportException if it can't be read
	 */
	private static function jsonFlag(string $name, string $key, mixed $value): bool {
		$flag = $value === null ? false : TickService::parseYesNo($value);
		if ($flag === null) {
			throw new ImportException("Track \"{$name}\" has invalid {$key} value \"" . self::shown($value) . '"');
		}
		return $flag;
	}

	/**
	 * A track's `private` from a backup, read as the API reads the flag;
	 * missing or null is false.
	 *
	 * @throws ImportException if it can't be read
	 */
	private static function jsonPrivate(string $name, mixed $value): bool {
		$private = $value === null ? false : TickService::parseYesNo($value);
		if ($private === null) {
			throw new ImportException("Track \"{$name}\" has invalid private value \"" . self::shown($value) . '"');
		}
		return $private;
	}

	/**
	 * Match each JSON note to its track's position in the file, as for ticks,
	 * and check it with the API's rules. A note that can't be matched or read
	 * fails the import; one whose text is empty after cleaning is skipped, as
	 * empty text means "no note".
	 *
	 * @param list<mixed> $jsonNotes
	 * @param array<string, list<int>> $positionsByName Cleaned track name → positions in the file
	 * @param list<array{name: string, type: string, ...}> $trackEntries
	 * @return list<array{position: int, date: string, text: string}>
	 * @throws ImportException
	 */
	private function resolveJsonNotes(array $jsonNotes, array $positionsByName, array $trackEntries): array {
		$resolved = [];
		/** @var array<string, true> $seen "position date" of every note so far */
		$seen = [];

		foreach ($jsonNotes as $n) {
			if (!self::isObject($n)) {
				throw new ImportException('Invalid backup: a note is not an object');
			}

			$date = $n['date'] ?? '';
			if (!is_string($date) || !TrackService::isValidDate($date)) {
				throw new ImportException('Note has an invalid date "' . self::shown($date) . '"');
			}

			$position = $this->resolveJsonTrackPosition($n, 'Note', $date, $positionsByName, count($trackEntries));

			try {
				$text = NoteService::normalise($n['text'] ?? null);
			} catch (InvalidValueException $e) {
				throw new ImportException("Note on {$date}: " . $e->getMessage());
			}

			if (isset($seen["{$position} {$date}"])) {
				throw new ImportException("Note on {$date} for track \"{$trackEntries[$position]['name']}\" appears twice");
			}
			$seen["{$position} {$date}"] = true;

			if ($text !== '') {
				$resolved[] = ['position' => $position, 'date' => $date, 'text' => $text];
			}
		}

		return $resolved;
	}

	/**
	 * Check each JSON goal against its track, as the API checks a goal, and
	 * its versions' dates against each other: oldest first, each ended
	 * (`until`) on or before the next one's `since`, none after today. One
	 * goal per track, as the API allows for now.
	 *
	 * @param list<mixed> $jsonGoals
	 * @param array<string, list<int>> $positionsByName
	 * @param list<array{name: string, type: string, decimalPlaces: ?int, allowNegative: ?bool, options: list<string>, ...}> $trackEntries
	 * @return list<array{position: int, versions: list<array{fields: GoalFields, since: string, until: ?string}>}>
	 * @throws ImportException
	 */
	private function resolveJsonGoals(array $jsonGoals, array $positionsByName, array $trackEntries, string $today): array {
		$resolved = [];
		/** @var array<int, true> $seen */
		$seen = [];
		foreach ($jsonGoals as $g) {
			if (!self::isObject($g)) {
				throw new ImportException('Invalid backup: a goal is not an object');
			}
			if (array_key_exists('trackIndex', $g)) {
				$position = $g['trackIndex'];
				if (!is_int($position) || $position < 0 || $position >= count($trackEntries)) {
					throw new ImportException('A goal has an invalid track index "' . self::shown($position) . '"');
				}
			} else {
				$trackName = $this->cleanJsonTrackName($g['track'] ?? '');
				$positions = $positionsByName[$trackName] ?? [];
				if (count($positions) !== 1) {
					throw new ImportException(count($positions) === 0
						? "A goal is for a track \"{$trackName}\" that isn't in the backup"
						: "The backup has more than one track named \"{$trackName}\", so its goal can't be matched. Rename one of them in the file and import again.");
				}
				$position = $positions[0];
			}
			$track = $trackEntries[$position];
			$name = $track['name'];
			if (isset($seen[$position])) {
				throw new ImportException("Track \"{$name}\" has more than one goal");
			}
			$seen[$position] = true;

			$jsonVersions = $g['versions'] ?? null;
			if (!is_array($jsonVersions) || !array_is_list($jsonVersions) || $jsonVersions === []) {
				throw new ImportException("Goal of \"{$name}\" has no versions");
			}
			$versions = [];
			$previous = null;
			/** @var mixed $v */
			foreach ($jsonVersions as $v) {
				if (!self::isObject($v)) {
					throw new ImportException("Goal of \"{$name}\": a version is not an object");
				}
				try {
					// Values as stored (3 decimals, negatives whatever the track allows), as ticks
					$fields = GoalFields::parse($v, $track['type'], 3, true, count($track['options']));
				} catch (InvalidValueException $e) {
					throw new ImportException("Goal of \"{$name}\": " . $e->getMessage());
				}
				$since = $v['since'] ?? null;
				$until = $v['until'] ?? null;
				if (!is_string($since) || !TrackService::isValidDate($since) || $since > $today) {
					throw new ImportException("Goal of \"{$name}\" has an invalid start date \"" . self::shown($since) . '"');
				}
				if ($until !== null && (!is_string($until) || !TrackService::isValidDate($until) || $until > $today || $until <= $since)) {
					throw new ImportException("Goal of \"{$name}\" has an invalid end date \"" . self::shown($until) . '"');
				}
				if ($previous !== null && ($previous['until'] === null || $previous['until'] > $since)) {
					throw new ImportException("Goals of \"{$name}\" overlap on {$since}");
				}
				$previous = ['fields' => $fields, 'since' => $since, 'until' => $until];
				$versions[] = $previous;
			}
			$resolved[] = ['position' => $position, 'versions' => $versions];
		}
		return $resolved;
	}

	/**
	 * The position in the file's tracks list of the track a JSON tick or note
	 * belongs to: its `trackIndex` when present, else the one track with its
	 * `track` name.
	 *
	 * @param array<array-key, mixed> $item
	 * @param 'Tick'|'Note' $kind For the messages
	 * @param array<string, list<int>> $positionsByName
	 * @throws ImportException for an invalid index, a name no track has, or a name several tracks share
	 */
	private function resolveJsonTrackPosition(array $item, string $kind, string $date, array $positionsByName, int $trackCount): int {
		if (array_key_exists('trackIndex', $item)) {
			$index = $item['trackIndex'];
			if (!is_int($index) || $index < 0 || $index >= $trackCount) {
				throw new ImportException("{$kind} on {$date} has an invalid track index \"" . self::shown($index) . '"');
			}
			return $index;
		}

		$name = $this->cleanJsonTrackName($item['track'] ?? '');
		$positions = $positionsByName[$name] ?? [];
		if (count($positions) === 0) {
			throw new ImportException("{$kind} on {$date} is for a track \"{$name}\" that isn't in the backup");
		}
		if (count($positions) > 1) {
			$items = strtolower($kind) . 's';
			throw new ImportException(
				"The backup has more than one track named \"{$name}\", so its {$items} can't be matched. "
				. 'Rename one of them in the file and import again.'
			);
		}
		return $positions[0];
	}

	/**
	 * A clashing name with the Merge suffix, cut so the result fits the column.
	 */
	private static function withImportedSuffix(string $name): string {
		$room = TrackService::MAX_NAME_LENGTH - mb_strlen(self::IMPORTED_SUFFIX);
		return mb_substr($name, 0, $room) . self::IMPORTED_SUFFIX;
	}

	/**
	 * @param list<array{name: string, type: string, sortOrder: int, private: bool, archivedAt: ?string, unit: ?string, decimalPlaces: ?int, allowNegative: ?bool, options: list<string>, orderedScale: ?bool}> $trackEntries
	 * @return list<int> New Tickbuddy track IDs, in file order
	 * @throws ImportException
	 */
	private function importJsonTracks(array $trackEntries, string $mode, string $userId): array {
		$existingNames = [];

		if ($mode === self::MODE_REPLACE) {
			$this->publicLinkMapper->deleteAllByUser($userId);
			$this->goalService->deleteAllForUser($userId);
			$this->optionMapper->deleteAllByUser($userId);
			$this->noteMapper->deleteAllByUser($userId);
			$this->tickMapper->deleteAllByUser($userId);
			$this->trackMapper->deleteAllByUser($userId);
			$startSortOrder = 1;
		} else {
			$existingTracks = $this->trackMapper->findAllByUser($userId);
			$existingCount = count($existingTracks);

			if ($existingCount + count($trackEntries) > TrackService::MAX_TRACKS) {
				throw new ImportException(
					'Import would exceed the ' . TrackService::MAX_TRACKS . ' track limit. '
					. 'You have ' . $existingCount . ' tracks and the backup contains ' . count($trackEntries) . '.'
				);
			}

			foreach ($existingTracks as $t) {
				$existingNames[mb_strtolower($t->getName())] = true;
			}
			$startSortOrder = $this->trackMapper->getMaxSortOrder($userId) + 1;
		}

		if (count($trackEntries) > TrackService::MAX_TRACKS) {
			throw new ImportException(
				'The backup contains ' . count($trackEntries) . ' tracks, which exceeds the limit of ' . TrackService::MAX_TRACKS . '.'
			);
		}

		$trackIds = [];
		$sortOrder = $startSortOrder;

		foreach ($trackEntries as $entry) {
			$name = $entry['name'];

			if ($mode === self::MODE_MERGE && isset($existingNames[mb_strtolower($name)])) {
				$name = self::withImportedSuffix($name);
			}

			$track = new Track();
			$track->setUserId($userId);
			$track->setName($name);
			$track->setType($entry['type']);
			$track->setSortOrder($sortOrder);
			$track->setPrivate($entry['private'] ? 1 : 0);
			$track->setArchivedAt($entry['archivedAt']);
			$track->setUnit($entry['unit']);
			$track->setDecimalPlaces($entry['decimalPlaces']);
			$track->setAllowNegative($entry['allowNegative'] === null ? null : (int)$entry['allowNegative']);
			$track->setOrderedScale($entry['orderedScale'] === null ? null : (int)$entry['orderedScale']);
			$this->trackMapper->insert($track);
			foreach ($entry['options'] as $index => $label) {
				$option = new TrackOption();
				$option->setUserId($userId);
				$option->setTrackId($track->getId());
				$option->setPlace($index + 1);
				$option->setLabel($label);
				$this->optionMapper->insert($option);
			}

			$trackIds[] = $track->getId();
			$sortOrder++;
		}

		return $trackIds;
	}

	/**
	 * @param list<array{position: int, date: string, value: int}> $resolvedTicks
	 * @param list<int> $trackIds New track IDs, by position in the file
	 * @return int Number of ticks imported
	 */
	private function importJsonTicks(array $resolvedTicks, array $trackIds, string $userId): int {
		$tickCount = 0;

		foreach ($resolvedTicks as $t) {
			$tick = new Tick();
			$tick->setUserId($userId);
			$tick->setTrackId($trackIds[$t['position']]);
			$tick->setDate($t['date']);
			$tick->setValue($t['value']);
			$this->tickMapper->insert($tick);
			$tickCount++;
		}

		return $tickCount;
	}

	/**
	 * @param list<array{position: int, date: string, text: string}> $resolvedNotes
	 * @param list<int> $trackIds New track IDs, by position in the file
	 * @return int Number of notes imported
	 */
	private function importJsonNotes(array $resolvedNotes, array $trackIds, string $userId): int {
		$noteCount = 0;

		foreach ($resolvedNotes as $n) {
			$note = new Note();
			$note->setUserId($userId);
			$note->setTrackId($trackIds[$n['position']]);
			$note->setDate($n['date']);
			$note->setText($n['text']);
			$this->noteMapper->insert($note);
			$noteCount++;
		}

		return $noteCount;
	}

	/**
	 * Read a Tickmate backup's tracks and ticks. The file is the user's upload,
	 * so treated as hostile (https://www.sqlite.org/security.html): opened
	 * read-only, without trusting functions its schema names, and checked
	 * before any row is read. Any SQLite error is a 400, never a 500.
	 *
	 * @return array{0: array<int, array{id: int, name: string, order: int, counter: bool, enabled: bool}>, 1: array<int, list<array{date: string, trackId: int}>>}
	 * @throws ImportException
	 */
	private function readTickmateFile(string $filePath): array {
		$sqlite = null;
		try {
			$sqlite = new \SQLite3($filePath, SQLITE3_OPEN_READONLY);
			$sqlite->enableExceptions(true);
			$sqlite->exec('PRAGMA trusted_schema = OFF');
			$this->validateTickmateDb($sqlite);
			$tmTracks = $this->readTickmateTracks($sqlite);
			$tmTicks = $this->readTickmateTicks($sqlite, $tmTracks);
			return [$tmTracks, $tmTicks];
		} catch (ImportException $e) {
			throw $e;
		} catch (\Exception $e) {
			// Not an SQLite file, or a damaged one
			$this->logger->info('A Tickmate backup could not be read', ['exception' => $e]);
			throw new ImportException('Not a valid Tickmate backup: the file could not be read');
		} finally {
			$sqlite?->close();
		}
	}

	/**
	 * The two tables must be plain ones with stored columns only. A virtual
	 * generated column is worked out each time it is read, so a file of a few
	 * kilobytes can hold `zeroblob(1000000000)` and make SQLite allocate that
	 * much on the first read, outside PHP's memory_limit (substr() or CAST
	 * expand it all the same). Virtual tables run module code. Tickmate makes
	 * neither; with both refused, everything read comes from the file's own
	 * bytes, which the upload limit bounds.
	 *
	 * @throws ImportException
	 */
	private function validateTickmateDb(\SQLite3 $sqlite): void {
		$result = $sqlite->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name IN ('tracks', 'ticks')");
		$tables = [];
		while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
			$tables[(string)$row['name']] = (string)$row['sql'];
		}
		if (!isset($tables['tracks'], $tables['ticks'])) {
			throw new ImportException('Not a valid Tickmate backup: missing tracks or ticks table');
		}
		foreach ($tables as $name => $sql) {
			if (preg_match('/^\s*CREATE\s+VIRTUAL\s/i', $sql) === 1) {
				throw new ImportException('Not a valid Tickmate backup: unexpected table structure');
			}
			// table_xinfo lists generated columns (hidden 2 or 3) without working them out
			$columns = $sqlite->query("PRAGMA table_xinfo({$name})");
			while ($column = $columns->fetchArray(SQLITE3_ASSOC)) {
				if ((int)$column['hidden'] !== 0) {
					throw new ImportException('Not a valid Tickmate backup: unexpected table structure');
				}
			}
		}
	}

	/**
	 * Read tracks from Tickmate DB, enabled and disabled, ordered by `order` column (or `_id` fallback).
	 *
	 * @return array<int, array{id: int, name: string, order: int, counter: bool, enabled: bool}>
	 */
	private function readTickmateTracks(\SQLite3 $sqlite): array {
		// Older Tickmate databases lack `order` and `multiple_entries_per_day`
		$columns = [];
		$pragma = $sqlite->query('PRAGMA table_info(tracks)');
		while ($col = $pragma->fetchArray(SQLITE3_ASSOC)) {
			$columns[(string)$col['name']] = true;
		}

		$orderCol = isset($columns['order']) ? '"order"' : '_id';
		$counterCol = isset($columns['multiple_entries_per_day']) ? 'multiple_entries_per_day' : '0';
		// SQLite columns take any value: read numbers as numbers and no more of
		// a name than the length check needs, so a long value never reaches PHP
		$result = $sqlite->query('SELECT CAST(_id AS INTEGER) AS _id, substr(name, 1, ' . (TrackService::MAX_NAME_LENGTH + 1) . ') AS name, '
			. "CAST(enabled AS INTEGER) AS enabled, CAST({$orderCol} AS INTEGER) AS sort_col, CAST({$counterCol} AS INTEGER) AS counter "
			. 'FROM tracks ORDER BY sort_col ASC, _id ASC');

		$tracks = [];
		while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
			$id = (int)$row['_id'];
			$name = trim((string)$row['name']);
			self::checkNameLength($name);
			$tracks[$id] = [
				'id' => $id,
				'name' => $name,
				'order' => (int)$row['sort_col'],
				'counter' => (int)$row['counter'] === 1,
				'enabled' => (int)$row['enabled'] === 1,
			];
		}
		return $tracks;
	}

	/**
	 * Read ticks from Tickmate DB for the tracks read.
	 *
	 * @param array<int, array{id: int, name: string, order: int, counter: bool, enabled: bool}> $tmTracks
	 * @return array<int, list<array{date: string, trackId: int}>> Grouped by Tickmate track ID
	 */
	private function readTickmateTicks(\SQLite3 $sqlite, array $tmTracks): array {
		$trackIds = array_keys($tmTracks);
		if (empty($trackIds)) {
			return [];
		}

		$placeholders = implode(',', $trackIds);
		$count = $sqlite->querySingle("SELECT count(*) FROM ticks WHERE _track_id IN ({$placeholders})");
		if (!is_int($count)) {
			throw new ImportException('Not a valid Tickmate backup: the file could not be read');
		}
		if ($count > self::MAX_TICKMATE_TICKS) {
			throw new ImportException("The backup contains {$count} ticks, which exceeds the limit of " . self::MAX_TICKMATE_TICKS . '.');
		}
		$result = $sqlite->query('SELECT CAST(_track_id AS INTEGER) AS _track_id, CAST(year AS INTEGER) AS year, CAST(month AS INTEGER) AS month, CAST(day AS INTEGER) AS day '
			. "FROM ticks WHERE _track_id IN ({$placeholders}) ORDER BY _track_id, year, month, day");

		$ticks = [];
		while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
			$trackId = (int)$row['_track_id'];
			// Tickmate months are 0-indexed (Java Calendar convention)
			$month = (int)$row['month'] + 1;
			$year = (int)$row['year'];
			$day = (int)$row['day'];
			$date = sprintf('%04d-%02d-%02d', $year, $month, $day);
			if (!TrackService::isValidDate($date)) {
				$name = $tmTracks[$trackId]['name'];
				throw new ImportException("Tickmate tick on track \"{$name}\" has an invalid date \"{$date}\"");
			}

			$ticks[$trackId][] = [
				'date' => $date,
				'trackId' => $trackId,
			];
		}
		return $ticks;
	}

	/**
	 * Detect which Tickmate tracks are counters: those with "multiple entries per day"
	 * switched on, and those with several rows on one date (older backups lack the
	 * setting, and a track switched off after counting still holds its counts).
	 *
	 * @param array<int, array{id: int, name: string, order: int, counter: bool, enabled: bool}> $tmTracks
	 * @param array<int, list<array{date: string, trackId: int}>> $tmTicks
	 * @return array<int, true> Set of Tickmate track IDs that are counters
	 */
	private function detectCounterTracks(array $tmTracks, array $tmTicks): array {
		$counters = [];
		foreach ($tmTracks as $trackId => $tmTrack) {
			if ($tmTrack['counter']) {
				$counters[$trackId] = true;
			}
		}
		foreach ($tmTicks as $trackId => $ticks) {
			$dateCounts = [];
			foreach ($ticks as $tick) {
				$dateCounts[$tick['date']] = ($dateCounts[$tick['date']] ?? 0) + 1;
			}
			foreach ($dateCounts as $count) {
				if ($count > 1) {
					$counters[$trackId] = true;
					break;
				}
			}
		}
		return $counters;
	}

	/**
	 * Import tracks into Tickbuddy, handling Replace/Merge and name collisions.
	 * Disabled Tickmate tracks come in archived.
	 *
	 * @param array<int, array{id: int, name: string, order: int, counter: bool, enabled: bool}> $tmTracks
	 * @param array<int, list<array{date: string, trackId: int}>> $tmTicks
	 * @param array<int, true> $counterTracks
	 * @param string $today Import date as YYYY-MM-DD
	 * @return array<int, int> Map of Tickmate track ID → Tickbuddy track ID
	 * @throws ImportException
	 */
	private function importTracks(array $tmTracks, array $tmTicks, array $counterTracks, string $today, string $mode, string $userId): array {
		$existingNames = [];

		if ($mode === self::MODE_REPLACE) {
			$this->publicLinkMapper->deleteAllByUser($userId);
			$this->goalService->deleteAllForUser($userId);
			$this->optionMapper->deleteAllByUser($userId);
			$this->noteMapper->deleteAllByUser($userId);
			$this->tickMapper->deleteAllByUser($userId);
			$this->trackMapper->deleteAllByUser($userId);
			$startSortOrder = 1;
		} else {
			// Merge: imported tracks come after existing ones
			$existingTracks = $this->trackMapper->findAllByUser($userId);
			$existingCount = count($existingTracks);

			if ($existingCount + count($tmTracks) > TrackService::MAX_TRACKS) {
				throw new ImportException(
					'Import would exceed the ' . TrackService::MAX_TRACKS . ' track limit. '
					. 'You have ' . $existingCount . ' tracks and the backup contains ' . count($tmTracks) . '.'
				);
			}

			foreach ($existingTracks as $t) {
				$existingNames[mb_strtolower($t->getName())] = true;
			}
			$startSortOrder = $this->trackMapper->getMaxSortOrder($userId) + 1;
		}

		if (count($tmTracks) > TrackService::MAX_TRACKS) {
			throw new ImportException(
				'The backup contains ' . count($tmTracks) . ' tracks, which exceeds the limit of ' . TrackService::MAX_TRACKS . '.'
			);
		}

		$trackIdMap = [];
		$sortOrder = $startSortOrder;

		foreach ($tmTracks as $tmId => $tmTrack) {
			$name = $tmTrack['name'];
			if ($name === '') {
				$name = 'Untitled';
			}

			// Handle name collision in merge mode
			if ($mode === self::MODE_MERGE && isset($existingNames[mb_strtolower($name)])) {
				$name = self::withImportedSuffix($name);
			}

			$type = isset($counterTracks[$tmId]) ? 'counter' : 'boolean';

			$track = new Track();
			$track->setUserId($userId);
			$track->setName($name);
			$track->setType($type);
			$track->setSortOrder($sortOrder);
			if (!$tmTrack['enabled']) {
				$track->setArchivedAt(self::tickmateArchiveDate($tmTicks[$tmId] ?? [], $today));
			}
			$this->trackMapper->insert($track);

			$trackIdMap[$tmId] = $track->getId();
			$sortOrder++;
		}

		return $trackIdMap;
	}

	/**
	 * Tickmate doesn't record when a track was disabled: take its last tick as the
	 * closest guess, or the import date when that is earlier or there are no ticks.
	 *
	 * @param list<array{date: string, trackId: int}> $ticks
	 */
	private static function tickmateArchiveDate(array $ticks, string $today): string {
		if ($ticks === []) {
			return $today;
		}
		return min(max(array_column($ticks, 'date')), $today);
	}

	/**
	 * Import ticks into Tickbuddy.
	 *
	 * @param array<int, list<array{date: string, trackId: int}>> $tmTicks
	 * @param array<int, int> $trackIdMap Tickmate ID → Tickbuddy ID
	 * @param array<int, true> $counterTracks
	 * @return int Number of ticks imported
	 */
	private function importTicks(array $tmTicks, array $trackIdMap, array $counterTracks, string $userId): int {
		$tickCount = 0;

		foreach ($tmTicks as $tmTrackId => $ticks) {
			if (!isset($trackIdMap[$tmTrackId])) {
				continue;
			}
			$buddyTrackId = $trackIdMap[$tmTrackId];

			if (isset($counterTracks[$tmTrackId])) {
				// Counter track: aggregate rows per date
				$dateCounts = [];
				foreach ($ticks as $t) {
					$dateCounts[$t['date']] = ($dateCounts[$t['date']] ?? 0) + 1;
				}
				foreach ($dateCounts as $date => $value) {
					$tick = new Tick();
					$tick->setUserId($userId);
					$tick->setTrackId($buddyTrackId);
					$tick->setDate($date);
					$tick->setValue($value);
					$this->tickMapper->insert($tick);
					$tickCount++;
				}
			} else {
				// Boolean track: one tick per date (deduplicate just in case)
				$seenDates = [];
				foreach ($ticks as $t) {
					if (isset($seenDates[$t['date']])) {
						continue;
					}
					$seenDates[$t['date']] = true;

					$tick = new Tick();
					$tick->setUserId($userId);
					$tick->setTrackId($buddyTrackId);
					$tick->setDate($t['date']);
					$tick->setValue(1);
					$this->tickMapper->insert($tick);
					$tickCount++;
				}
			}
		}

		return $tickCount;
	}
}
