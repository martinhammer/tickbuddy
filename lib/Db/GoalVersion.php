<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One version of a goal, applying from `sinceDate` up to the day before
 * `untilDate` (null while current). Dates are YYYY-MM-DD strings on DATE
 * columns, as `Tick::date` and `Track::archivedAt`. `value` and `value2` are
 * stored as ticks are: a count or a Counter value as is, a Number in
 * thousandths.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getGoalId()
 * @method void setGoalId(int $goalId)
 * @method string getComparison()
 * @method void setComparison(string $comparison)
 * @method int getValue()
 * @method void setValue(int $value)
 * @method ?int getValue2()
 * @method void setValue2(?int $value2)
 * @method ?string getAggregate()
 * @method void setAggregate(?string $aggregate)
 * @method string getPeriodType()
 * @method void setPeriodType(string $periodType)
 * @method string getPeriodUnit()
 * @method void setPeriodUnit(string $periodUnit)
 * @method int getPeriodCount()
 * @method void setPeriodCount(int $periodCount)
 * @method string getSinceDate()
 * @method void setSinceDate(string $sinceDate)
 * @method ?string getUntilDate()
 * @method void setUntilDate(?string $untilDate)
 */
class GoalVersion extends Entity {
	protected string $userId = '';
	protected int $goalId = 0;
	// The migration gives these five columns the same defaults: the setter
	// skips a value equal to this one, so the INSERT leaves the column out
	protected string $comparison = 'atLeast';
	protected int $value = 0;
	protected ?int $value2 = null;
	protected ?string $aggregate = null;
	protected string $periodType = 'calendar';
	protected string $periodUnit = 'week';
	protected int $periodCount = 1;
	protected string $sinceDate = '';
	protected ?string $untilDate = null;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('goalId', 'integer');
		$this->addType('comparison', 'string');
		$this->addType('value', 'integer');
		$this->addType('value2', 'integer');
		$this->addType('aggregate', 'string');
		$this->addType('periodType', 'string');
		$this->addType('periodUnit', 'string');
		$this->addType('periodCount', 'integer');
		$this->addType('sinceDate', 'string');
		$this->addType('untilDate', 'string');
	}
}
