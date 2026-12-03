<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A track's goal. It only holds an id and its owner, so the goal keeps its id
 * for life while what it asks changes from version to version
 * ({@see GoalVersion}).
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getTrackId()
 * @method void setTrackId(int $trackId)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Goal extends Entity {
	protected string $userId = '';
	protected int $trackId = 0;
	// Unix seconds
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('trackId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
