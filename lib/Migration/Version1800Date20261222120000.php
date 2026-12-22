<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version1800Date20261222120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(MeetingTypeMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingTypeMapper::TABLE_NAME);
			if (!$table->hasColumn('default_time')) {
				$table->addColumn('default_time', Types::STRING, [
					'notnull' => false,
					'length' => 8,
				]);
			}
		}

		return $schema;
	}
}
