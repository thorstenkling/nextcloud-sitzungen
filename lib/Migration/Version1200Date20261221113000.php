<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\AuditLogMapper;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Db\MeetingMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1200Date20261221113000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('minute_taker')) {
				$table->addColumn('minute_taker', Types::STRING, [
					'notnull' => false,
					'length' => 64,
				]);
			}
			if (!$table->hasColumn('started_at')) {
				$table->addColumn('started_at', Types::DATETIME, [
					'notnull' => false,
				]);
			}
			if (!$table->hasColumn('ended_at')) {
				$table->addColumn('ended_at', Types::DATETIME, [
					'notnull' => false,
				]);
			}
		}

		if (!$schema->hasTable(ProtocolEntryMapper::TABLE_NAME)) {
			$table = $schema->createTable(ProtocolEntryMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('agenda_item_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('author', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('content', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['agenda_item_id'], 'sitzungen_protocol_entry_item_id');
		}

		if (!$schema->hasTable(ParticipantMapper::TABLE_NAME)) {
			$table = $schema->createTable(ParticipantMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('meeting_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('participant_timestamp', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['meeting_id'], 'sitzungen_participant_meeting_id');
		}

		if (!$schema->hasTable(AuditLogMapper::TABLE_NAME)) {
			$table = $schema->createTable(AuditLogMapper::TABLE_NAME);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('meeting_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('action', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('entity_type', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('entity_id', Types::BIGINT, [
				'notnull' => false,
			]);
			$table->addColumn('details', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['meeting_id'], 'sitzungen_audit_log_meeting_id');
		}

		return $schema;
	}
}
