<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Gary Bajaj
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * AI-NOTICE:Schema-Version=0.1
 * AI-NOTICE:License=AGPL-3.0-or-later
 * AI-NOTICE:Project=mail
 * AI-NOTICE:Repository=https://github.com/pi0n00r/mail
 * AI-NOTICE:Network-Service=AGPL §13 applies when this file is part of a network-exposed service
 */

namespace OCA\Mail\Migration;

use Closure;
use Doctrine\DBAL\Types\Type;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[ModifyColumn(table: 'mail_mailboxes', name: 'state', type: ColumnType::TEXT, description: 'Store opaque JMAP Email state without truncation')]
class Version6000Date20261209000000 extends SimpleMigrationStep {
	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$mailboxes = $schema->getTable('mail_mailboxes');
		if ($mailboxes->hasColumn('state')) {
			$mailboxes->modifyColumn('state', [
				'type' => Type::getType(Types::TEXT),
				'notnull' => false,
			]);
		}
		return $schema;
	}
}
