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

class Version2300Date20261223151500 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Vote counters move onto the resolution itself; the per-user
		// votes table is dropped. Literal table name because the
		// ResolutionVoteMapper class no longer exists.
		if ($schema->hasTable(ResolutionMapper::TABLE_NAME)) {
			$table = $schema->getTable(ResolutionMapper::TABLE_NAME);
			if (!$table->hasColumn('votes_yes')) {
				$table->addColumn('votes_yes', Types::INTEGER, [
					'notnull' => true,
					'default' => 0,
				]);
				$table->addColumn('votes_no', Types::INTEGER, [
					'notnull' => true,
					'default' => 0,
				]);
				$table->addColumn('votes_abstention', Types::INTEGER, [
					'notnull' => true,
					'default' => 0,
				]);
			}
		}

		if ($schema->hasTable('sitzungen_resolution_votes')) {
			$schema->dropTable('sitzungen_resolution_votes');
		}

		return $schema;
	}
}
