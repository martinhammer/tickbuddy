<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Controller;

use OCA\Tickbuddy\AppInfo\Application;
use OCA\Tickbuddy\ResponseDefinitions;
use OCA\Tickbuddy\Service\EditableDays;
use OCA\Tickbuddy\Service\ErrorReason;
use OCA\Tickbuddy\Service\Flags;
use OCA\Tickbuddy\Service\InvalidValueException;
use OCA\Tickbuddy\Service\WeekStart;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\Config\IUserConfig;
use OCP\IRequest;

/**
 * The web's toolbar choices, one value per device class (desktop, mobile).
 * Only the web reads these; other clients keep their own. Beside them,
 * read-only, `firstDayOfWeek`: the user's Nextcloud setting, not Tickbuddy's,
 * which every client may read (goals' weeks start on it).
 *
 * @psalm-import-type TickbuddyError from ResponseDefinitions
 * @psalm-import-type TickbuddyPreferences from ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class PreferencesController extends OCSController {
	private const LAYOUTS = ['daysDown', 'tracksDown'];
	private const EDITABLE_DAYS = EditableDays::VALUES;
	private const GOAL_FILTERS = ['all', 'withGoal', 'neededToday'];

	/**
	 * Each choice that takes a name: its API field, user config key, allowed
	 * values and starting value (the first one listed for a field stored
	 * nowhere yet)
	 */
	private const STRING_FIELDS = [
		'journalLayoutDesktop' => ['journal_layout_desktop', self::LAYOUTS, 'daysDown'],
		'journalLayoutMobile' => ['journal_layout_mobile', self::LAYOUTS, 'daysDown'],
		'editableDaysDesktop' => ['editable_days_desktop', self::EDITABLE_DAYS, 'allDays'],
		'editableDaysMobile' => ['editable_days_mobile', self::EDITABLE_DAYS, 'activeDay'],
		'goalFilterDesktop' => ['goal_filter_desktop', self::GOAL_FILTERS, 'all'],
		'goalFilterMobile' => ['goal_filter_mobile', self::GOAL_FILTERS, 'all'],
	];

	/** Each yes/no choice: its API field and user config key. Both start off. */
	private const BOOL_FIELDS = [
		'showPrivateDesktop' => 'show_private_desktop',
		'showPrivateMobile' => 'show_private_mobile',
	];

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserConfig $config,
		private WeekStart $weekStart,
		private string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the current user's preferences
	 *
	 * The eight toolbar choices are the web's own. `firstDayOfWeek` (0 Sunday to
	 * 6 Saturday) is the user's first day of the week as Nextcloud has it
	 * (Personal settings, else the locale's), read-only, the day goals' weeks
	 * start on; see the `goals` capability.
	 *
	 * @return DataResponse<Http::STATUS_OK, TickbuddyPreferences, array{}>
	 *
	 * 200: Preferences returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/preferences')]
	public function index(): DataResponse {
		return new DataResponse($this->current());
	}

	/**
	 * Update the current user's preferences
	 *
	 * Only the fields sent change. Every value is checked before anything is
	 * saved, so one unknown value saves nothing. `firstDayOfWeek` can't be
	 * changed here (it is Nextcloud's) and is ignored if sent.
	 *
	 * @param ?string $journalLayoutDesktop Journal layout on desktop: "daysDown" or "tracksDown"
	 * @param ?string $journalLayoutMobile Journal layout on mobile: "daysDown" or "tracksDown"
	 * @param string|int|float|bool|null $showPrivateDesktop Whether private tracks are shown on desktop: true or false (also 1/0, on/off, yes/no)
	 * @param string|int|float|bool|null $showPrivateMobile Whether private tracks are shown on mobile: true or false, as `showPrivateDesktop`
	 * @param ?string $editableDaysDesktop Days a click can change on desktop: "activeDay", "activeAndPrevious", "oneWeek" or "allDays"
	 * @param ?string $editableDaysMobile Days a click can change on mobile: "activeDay", "activeAndPrevious", "oneWeek" or "allDays"
	 * @param ?string $goalFilterDesktop Tracks Today and the Journal show on desktop: "all", "withGoal" (a current goal) or "neededToday" (a goal that needed a tick today)
	 * @param ?string $goalFilterMobile Tracks Today and the Journal show on mobile: as `goalFilterDesktop`
	 * @return DataResponse<Http::STATUS_OK, TickbuddyPreferences, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, TickbuddyError, array{}>
	 *
	 * 200: Preferences updated, all of them returned
	 * 400: A value isn't one of the allowed ones; nothing saved
	 */
	// The flags are unions for the framework: typed bool, Nextcloud would read "no" as true
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/preferences')]
	public function update(
		?string $journalLayoutDesktop = null,
		?string $journalLayoutMobile = null,
		string|int|float|bool|null $showPrivateDesktop = null,
		string|int|float|bool|null $showPrivateMobile = null,
		?string $editableDaysDesktop = null,
		?string $editableDaysMobile = null,
		?string $goalFilterDesktop = null,
		?string $goalFilterMobile = null,
	): DataResponse {
		$strings = [
			'journalLayoutDesktop' => $journalLayoutDesktop,
			'journalLayoutMobile' => $journalLayoutMobile,
			'editableDaysDesktop' => $editableDaysDesktop,
			'editableDaysMobile' => $editableDaysMobile,
			'goalFilterDesktop' => $goalFilterDesktop,
			'goalFilterMobile' => $goalFilterMobile,
		];
		try {
			$bools = [
				'showPrivateDesktop' => Flags::readOptional('showPrivateDesktop', $showPrivateDesktop),
				'showPrivateMobile' => Flags::readOptional('showPrivateMobile', $showPrivateMobile),
			];
		} catch (InvalidValueException $e) {
			return new DataResponse(['message' => $e->getMessage(), 'reason' => ErrorReason::INVALID_VALUE], Http::STATUS_BAD_REQUEST);
		}

		foreach ($strings as $field => $value) {
			if ($value !== null && !in_array($value, self::STRING_FIELDS[$field][1], true)) {
				return new DataResponse([
					'message' => sprintf('Unknown value "%s" for %s', $value, $field),
					'reason' => ErrorReason::INVALID_VALUE,
				], Http::STATUS_BAD_REQUEST);
			}
		}

		foreach ($strings as $field => $value) {
			if ($value !== null) {
				$this->config->setValueString($this->userId, Application::APP_ID, self::STRING_FIELDS[$field][0], $value);
			}
		}
		foreach ($bools as $field => $value) {
			if ($value !== null) {
				$this->config->setValueBool($this->userId, Application::APP_ID, self::BOOL_FIELDS[$field], $value);
			}
		}

		return new DataResponse($this->current());
	}

	/**
	 * Every preference as stored, a missing or no longer valid value answering
	 * its starting value
	 *
	 * @return TickbuddyPreferences
	 */
	private function current(): array {
		$string = function (string $field): string {
			[$key, $allowed, $default] = self::STRING_FIELDS[$field];
			$value = $this->config->getValueString($this->userId, Application::APP_ID, $key, $default);
			return in_array($value, $allowed, true) ? $value : $default;
		};
		$bool = fn (string $field): bool => $this->config->getValueBool($this->userId, Application::APP_ID, self::BOOL_FIELDS[$field], false);

		return [
			'journalLayoutDesktop' => $string('journalLayoutDesktop'),
			'journalLayoutMobile' => $string('journalLayoutMobile'),
			'showPrivateDesktop' => $bool('showPrivateDesktop'),
			'showPrivateMobile' => $bool('showPrivateMobile'),
			'editableDaysDesktop' => $string('editableDaysDesktop'),
			'editableDaysMobile' => $string('editableDaysMobile'),
			'goalFilterDesktop' => $string('goalFilterDesktop'),
			'goalFilterMobile' => $string('goalFilterMobile'),
			'firstDayOfWeek' => $this->weekStart->forUser($this->userId),
		];
	}
}
