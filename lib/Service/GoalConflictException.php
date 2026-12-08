<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use Exception;

/**
 * A goal write that clashes with what is stored: the track already has a goal
 * (`goalExists`), or a version's dates clash (`goalDatesOverlap`). The
 * controllers answer 409 with the reason. The message is the user-facing text.
 */
class GoalConflictException extends Exception {
	public function __construct(
		string $message,
		private string $reason,
	) {
		parent::__construct($message);
	}

	/**
	 * The `reason` for the answer, an {@see ErrorReason} value
	 */
	public function getReason(): string {
		return $this->reason;
	}
}
