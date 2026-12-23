<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version2300Date20261223151500 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Drop the legacy per-user votes table. Literal table name because
		// the ResolutionVoteMapper class no longer exists. Installations that
		// ran the original Version2300 got vote counter columns on the
		// resolutions table, which Version2400 replaces with `result`.
		if ($schema->hasTable('sitzungen_resolution_votes')) {
			$schema->dropTable('sitzungen_resolution_votes');
		}

		return $schema;
	}
}
