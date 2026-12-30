<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCA\Sitzungen\Db\ImageMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds agenda_item_id to the images table so images can also be attached
 * to agenda item details (not only protocol entries).
 */
class Version2800Date20261230110000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(ImageMapper::TABLE_NAME)) {
			$table = $schema->getTable(ImageMapper::TABLE_NAME);
			if (!$table->hasColumn('agenda_item_id')) {
				$table->addColumn('agenda_item_id', Types::BIGINT, [
					'notnull' => false,
				]);
				$table->addIndex(['agenda_item_id'], 'sitzungen_image_item_id');
			}
		}

		return $schema;
	}
}
