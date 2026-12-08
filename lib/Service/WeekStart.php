<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use OCP\Config\IUserConfig;
use OCP\L10N\IFactory;

/**
 * The user's first day of the week, 0 (Sunday) to 6 (Saturday), worked out as
 * Nextcloud works out `firstDay` for the web (`JSConfigHelper::getConfig`): the
 * user's `core` `first_day_of_week` (Personal settings), else the first day of
 * the user's locale (`IL10N::l('firstday')` of the `lib` translations). Read on
 * every call, never stored, so a change moves every weekly result.
 *
 * Source: nextcloud/server stable34, lib/private/Template/JSConfigHelper.php
 * (lines 143-148) and lib/private/L10N/L10N.php (`firstday`).
 */
class WeekStart {
	/**
	 * The key Nextcloud stores it under, `AUserDataOCSController::USER_FIELD_FIRST_DAY_OF_WEEK`,
	 * written out rather than read from provisioning_api, which an app can't depend on
	 */
	private const USER_KEY = 'first_day_of_week';

	public function __construct(
		private IUserConfig $userConfig,
		private IFactory $l10nFactory,
	) {
	}

	public function forUser(string $userId): int {
		$value = $this->userConfig->getValueString($userId, 'core', self::USER_KEY, '');
		if (preg_match('/^[0-6]$/D', $value) === 1) {
			return (int)$value;
		}
		$locale = $this->userConfig->getValueString($userId, 'core', 'locale', '');
		$firstDay = $this->l10nFactory->get('lib', null, $locale !== '' ? $locale : null)->l('firstday', null);
		return is_numeric($firstDay) ? ((int)$firstDay % 7 + 7) % 7 : 1;
	}
}
