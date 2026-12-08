<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

use Exception;

/**
 * A goal that doesn't exist or isn't the user's, or a version that isn't the
 * goal's. The controllers answer 404 `goalNotFound`.
 */
class GoalNotFoundException extends Exception {
}
