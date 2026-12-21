<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1300Date20261221123000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('agenda_approved')) {
				$table->addColumn('agenda_approved', Types::BOOLEAN, [
					'notnull' => true,
					'default' => false,
				]);
			}
			if (!$table->hasColumn('protocol_status')) {
				$table->addColumn('protocol_status', Types::STRING, [
					'notnull' => true,
					'length' => 32,
					'default' => Meeting::PROTOCOL_STATUS_DRAFT,
				]);
			}
		}

		return $schema;
	}
}
