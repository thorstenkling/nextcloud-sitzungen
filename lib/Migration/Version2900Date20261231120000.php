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

/**
 * Adds details lock columns to the agenda items table so concurrent
 * editing of the TOP details can be locked to a single user.
 */
class Version2900Date20261231120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(AgendaItemMapper::TABLE_NAME)) {
			$table = $schema->getTable(AgendaItemMapper::TABLE_NAME);
			if (!$table->hasColumn('details_locked_by')) {
				$table->addColumn('details_locked_by', Types::STRING, [
					'notnull' => false,
					'length' => 64,
				]);
			}
			if (!$table->hasColumn('details_locked_at')) {
				$table->addColumn('details_locked_at', Types::DATETIME, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
