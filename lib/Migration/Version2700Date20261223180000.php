<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version2700Date20261223180000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// default rich text of a type's default agenda line item; copied
		// into the agenda items when a meeting is created from the type
		if ($schema->hasTable(TypeItemMapper::TABLE_NAME)) {
			$table = $schema->getTable(TypeItemMapper::TABLE_NAME);
			if (!$table->hasColumn('details')) {
				$table->addColumn('details', Types::TEXT, [
					'notnull' => false,
				]);
			}
		}

		// rich text details of a meeting's agenda line item (TOP)
		if ($schema->hasTable(AgendaItemMapper::TABLE_NAME)) {
			$table = $schema->getTable(AgendaItemMapper::TABLE_NAME);
			if (!$table->hasColumn('details')) {
				$table->addColumn('details', Types::TEXT, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
