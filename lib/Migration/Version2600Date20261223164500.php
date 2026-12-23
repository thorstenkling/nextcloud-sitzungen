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

class Version2600Date20261223164500 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// when the agenda (TOP list) was last changed; compared against
		// agenda_sent_at to re-enable "Tagesordnung verschicken" after
		// the agenda was modified post-send
		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('agenda_changed_at')) {
				$table->addColumn('agenda_changed_at', Types::DATETIME, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
