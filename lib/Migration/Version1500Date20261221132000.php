<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\TodoAssigneeMapper;
use OCA\Sitzungen\Db\TodoMapper;
use OCA\Sitzungen\Db\Todo;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1500Date20261221132000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable(TodoMapper::TABLE_NAME)) {
			$table = $schema->createTable(TodoMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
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
			$table->addColumn('deadline', Types::DATETIME, [
				'notnull' => false,
			]);
			$table->addColumn('status', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => Todo::STATUS_OPEN,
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
			$table->addIndex(['agenda_item_id'], 'sitzungen_todo_item_id');
			$table->addForeignKeyConstraint(
				$schema->getTable(AgendaItemMapper::TABLE_NAME),
				['agenda_item_id'],
				['id'],
			);
		}

		if (!$schema->hasTable(TodoAssigneeMapper::TABLE_NAME)) {
			$table = $schema->createTable(TodoAssigneeMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('todo_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['todo_id'], 'sitzungen_todo_assignee_todo_id');
		}

		return $schema;
	}
}
