<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\MeetingMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version2000Date20261222150000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('agenda_sent_at')) {
				$table->addColumn('agenda_sent_at', Types::DATETIME, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
