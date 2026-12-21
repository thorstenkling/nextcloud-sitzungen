<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Db\ResolutionVoteMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1400Date20261221131000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable(ResolutionMapper::TABLE_NAME)) {
			$table = $schema->createTable(ResolutionMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('meeting_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('agenda_item_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('title', Types::STRING, [
				'notnull' => true,
				'length' => 256,
			]);
			$table->addColumn('description', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('created_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['meeting_id'], 'sitzungen_resolution_meeting_id');
			$table->addIndex(['agenda_item_id'], 'sitzungen_resolution_item_id');
		}

		if (!$schema->hasTable(ResolutionVoteMapper::TABLE_NAME)) {
			$table = $schema->createTable(ResolutionVoteMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('resolution_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('vote', Types::STRING, [
				'notnull' => true,
				'length' => 16,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			// one vote per user per resolution; also indexes resolution_id lookups
			$table->addUniqueIndex(['resolution_id', 'user_id'], 'sitzungen_resolution_vote_unique');
		}

		return $schema;
	}
}
