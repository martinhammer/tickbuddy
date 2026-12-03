<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One option chosen by a Choice goal's version, by its place on the track.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getVersionId()
 * @method void setVersionId(int $versionId)
 * @method int getPlace()
 * @method void setPlace(int $place)
 */
class GoalOption extends Entity {
	protected string $userId = '';
	protected int $versionId = 0;
	protected int $place = 0;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('versionId', 'integer');
		$this->addType('place', 'integer');
	}
}
