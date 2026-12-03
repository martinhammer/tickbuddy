<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GoalVersion>
 */
class GoalVersionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tickbuddy_goal_versions', GoalVersion::class);
	}

	/**
	 * Several goals' versions in one query, as goal id => versions oldest
	 * first. Goals without versions are absent.
	 *
	 * @param list<int> $goalIds
	 * @return array<int, list<GoalVersion>>
	 */
	public function findByGoals(array $goalIds, string $userId): array {
		if ($goalIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('goal_id', $qb->createNamedParameter($goalIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('goal_id', 'ASC')
			->addOrderBy('since_date', 'ASC');
		$byGoal = [];
		foreach ($this->findEntities($qb) as $version) {
			$byGoal[$version->getGoalId()][] = $version;
		}
		return $byGoal;
	}

	/**
	 * The current version (no end date) of each of several goals, in one
	 * query, as goal id => version. Ended goals are absent.
	 *
	 * @param list<int> $goalIds
	 * @return array<int, GoalVersion>
	 */
	public function findCurrentByGoals(array $goalIds, string $userId): array {
		if ($goalIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('goal_id', $qb->createNamedParameter($goalIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->isNull('until_date'));
		$byGoal = [];
		foreach ($this->findEntities($qb) as $version) {
			$byGoal[$version->getGoalId()] = $version;
		}
		return $byGoal;
	}

	/**
	 * @param list<int> $goalIds
	 */
	public function deleteByGoals(array $goalIds): void {
		if ($goalIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('goal_id', $qb->createNamedParameter($goalIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	public function deleteAllByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
