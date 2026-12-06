<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Goals: a goal per track that keeps its id (`tickbuddy_goals`), its versions
 * (`tickbuddy_goal_versions`, one row each) and a Choice version's chosen
 * options (`tickbuddy_goal_options`, one row per place). Results are never
 * stored: stats work them out on every read.
 *
 * The dates are `since_date` and `until_date`, clear of SQL keywords. The NOT
 * NULL columns whose entity property starts with a value a write may set
 * again (`comparison`, `value`, `period_type`, `period_unit`,
 * `period_count`) carry that
 * value as their default: the entity leaves an unchanged value out of the
 * INSERT.
 */
class Version1007Date20261203000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('tickbuddy_goals')) {
			$table = $schema->createTable('tickbuddy_goals');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('track_id', Types::BIGINT, [
				'notnull' => true,
			]);
			// Unix seconds
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			// No unique on track_id: several goals per track later
			$table->addIndex(['user_id', 'track_id'], 'tickbuddy_goals_uid_tid');
		}

		if (!$schema->hasTable('tickbuddy_goal_versions')) {
			$table = $schema->createTable('tickbuddy_goal_versions');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('goal_id', Types::BIGINT, [
				'notnull' => true,
			]);
			// atLeast, atMost, exactly, between
			$table->addColumn('comparison', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'atLeast',
			]);
			// A count, a Counter value, or a Number in thousandths, as ticks store them
			$table->addColumn('value', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			// Between's upper end
			$table->addColumn('value2', Types::INTEGER, [
				'notnull' => false,
			]);
			// Number only: sum or average
			$table->addColumn('aggregate', Types::STRING, [
				'notnull' => false,
				'length' => 16,
			]);
			// How periods are laid out: calendar (the only one for now)
			$table->addColumn('period_type', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'calendar',
			]);
			// day, week, month
			$table->addColumn('period_unit', Types::STRING, [
				'notnull' => true,
				'length' => 8,
				'default' => 'week',
			]);
			// 1 to 99; a day's is 1
			$table->addColumn('period_count', Types::SMALLINT, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('since_date', Types::DATE, [
				'notnull' => true,
			]);
			// The first day the version no longer applies; null while current
			$table->addColumn('until_date', Types::DATE, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['id']);
			// Two versions of a goal can't start on the same day
			$table->addUniqueIndex(['goal_id', 'since_date'], 'tickbuddy_gver_gid_since');
			$table->addIndex(['user_id'], 'tickbuddy_gver_uid');
		}

		if (!$schema->hasTable('tickbuddy_goal_options')) {
			$table = $schema->createTable('tickbuddy_goal_options');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('version_id', Types::BIGINT, [
				'notnull' => true,
			]);
			// The option's place on the track, the value a day stores
			$table->addColumn('place', Types::SMALLINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['version_id', 'place'], 'tickbuddy_gopt_vid_place');
			$table->addIndex(['user_id'], 'tickbuddy_gopt_uid');
		}

		return $schema;
	}
}
