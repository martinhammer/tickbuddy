<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GoalOption>
 */
class GoalOptionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tickbuddy_goal_options', GoalOption::class);
	}

	/**
	 * Several versions' chosen places in one query, as version id => places
	 * ascending. Versions without options are absent.
	 *
	 * @param list<int> $versionIds
	 * @return array<int, list<int>>
	 */
	public function findByVersions(array $versionIds, string $userId): array {
		if ($versionIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('version_id', 'place')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('version_id', $qb->createNamedParameter($versionIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('version_id', 'ASC')
			->addOrderBy('place', 'ASC');
		$result = $qb->executeQuery();
		/** @var list<array{version_id: mixed, place: mixed}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$byVersion = [];
		foreach ($rows as $row) {
			$byVersion[(int)$row['version_id']][] = (int)$row['place'];
		}
		return $byVersion;
	}

	/**
	 * @param list<int> $places
	 */
	public function insertPlaces(int $versionId, string $userId, array $places): void {
		foreach ($places as $place) {
			$option = new GoalOption();
			$option->setUserId($userId);
			$option->setVersionId($versionId);
			$option->setPlace($place);
			$this->insert($option);
		}
	}

	/**
	 * @param list<int> $versionIds
	 */
	public function deleteByVersions(array $versionIds): void {
		if ($versionIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('version_id', $qb->createNamedParameter($versionIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	public function deleteAllByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
