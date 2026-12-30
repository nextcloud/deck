<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version11002Date20261201000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('deck_calendar_sync')) {
			return null;
		}

		$table = $schema->createTable('deck_calendar_sync');
		$table->addColumn('token', 'string', ['length' => 64, 'notnull' => true]);
		$table->addColumn('scope', 'string', ['length' => 64, 'notnull' => true]);
		$table->addColumn('snapshot', 'text', ['length' => 16777215, 'notnull' => true]);
		$table->addColumn('expires_at', 'bigint', ['notnull' => true]);
		$table->setPrimaryKey(['token']);
		$table->addIndex(['expires_at'], 'deck_calendar_sync_exp');
		return $schema;
	}
}
