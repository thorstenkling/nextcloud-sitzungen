<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1700Date20261222100000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable(MeetingTypeMapper::TABLE_NAME)) {
			$table = $schema->createTable(MeetingTypeMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('name', Types::STRING, [
				'notnull' => true,
				'length' => 256,
			]);
			$table->addColumn('default_location', Types::STRING, [
				'notnull' => false,
				'length' => 256,
			]);
			$table->addColumn('position', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable(TypeItemMapper::TABLE_NAME)) {
			$table = $schema->createTable(TypeItemMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('type_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('title', Types::STRING, [
				'notnull' => true,
				'length' => 256,
			]);
			$table->addColumn('position', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['type_id'], 'sitzungen_type_item_type_id');
		}

		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('type_id')) {
				$table->addColumn('type_id', Types::BIGINT, [
					'notnull' => false,
				]);
				$table->addIndex(['type_id'], 'sitzungen_meeting_type_id');
			}
		}

		return $schema;
	}
}
