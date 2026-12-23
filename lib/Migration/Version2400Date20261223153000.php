<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version2400Date20261223153000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(ResolutionMapper::TABLE_NAME)) {
			$table = $schema->getTable(ResolutionMapper::TABLE_NAME);

			// Resolution result: unanimous|adopted|rejected (null = not yet voted)
			if (!$table->hasColumn('result')) {
				$table->addColumn('result', Types::STRING, [
					'notnull' => false,
					'length' => 32,
				]);
			}

			// Vote counter columns from the original Version2300 (dev only),
			// replaced by the single `result` column
			foreach (['votes_yes', 'votes_no', 'votes_abstention'] as $column) {
				if ($table->hasColumn($column)) {
					$table->dropColumn($column);
				}
			}
		}

		return $schema;
	}
}
