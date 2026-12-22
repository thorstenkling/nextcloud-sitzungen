<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1900Date20261222140000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(AgendaItemMapper::TABLE_NAME)) {
			$table = $schema->getTable(AgendaItemMapper::TABLE_NAME);
			if (!$table->hasColumn('from_type_default')) {
				$table->addColumn('from_type_default', Types::BOOLEAN, [
					'notnull' => true,
					'default' => false,
				]);
			}
		}

		return $schema;
	}
}
