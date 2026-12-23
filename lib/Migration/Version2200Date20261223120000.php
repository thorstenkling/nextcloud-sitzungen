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

class Version2200Date20261223120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(MeetingMapper::TABLE_NAME)) {
			$table = $schema->getTable(MeetingMapper::TABLE_NAME);
			if (!$table->hasColumn('protocol_pdf_path')) {
				$table->addColumn('protocol_pdf_path', Types::STRING, [
					'notnull' => false,
					'length' => 512,
				]);
			}
			if (!$table->hasColumn('protocol_pdf_owner')) {
				$table->addColumn('protocol_pdf_owner', Types::STRING, [
					'notnull' => false,
					'length' => 64,
				]);
			}
		}

		return $schema;
	}
}
