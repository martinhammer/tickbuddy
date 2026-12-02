<?php

declare(strict_types=1);

namespace Db;

use OCA\Tickbuddy\Db\TrackMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackMapperTest extends TestCase {
	/**
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function lockCases(): array {
		return [
			// Doctrine throws "Operation 'FOR UPDATE' is not supported" on SQLite (issue #160)
			'sqlite, locked' => [IDBConnection::PLATFORM_SQLITE, true, false],
			'mysql, locked' => [IDBConnection::PLATFORM_MYSQL, true, true],
			'mariadb, locked' => [IDBConnection::PLATFORM_MARIADB, true, true],
			'postgres, locked' => [IDBConnection::PLATFORM_POSTGRES, true, true],
			'oracle, locked' => [IDBConnection::PLATFORM_ORACLE, true, true],
			'mysql, not locked' => [IDBConnection::PLATFORM_MYSQL, false, false],
		];
	}

	#[DataProvider('lockCases')]
	public function testFindAllByUserLocksExceptOnSqlite(string $provider, bool $forUpdate, bool $expectLock): void {
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(false);

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		foreach (['select', 'from', 'where', 'orderBy'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('executeQuery')->willReturn($result);
		$qb->expects($expectLock ? $this->once() : $this->never())
			->method('forUpdate')
			->willReturnSelf();

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		$db->method('getDatabaseProvider')->willReturn($provider);

		$mapper = new TrackMapper($db);
		$this->assertSame([], $mapper->findAllByUser('user', $forUpdate));
	}
}
