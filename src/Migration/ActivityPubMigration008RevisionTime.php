<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Migration;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

final class ActivityPubMigration008RevisionTime implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration008revisiontime'; }
	public function getVersion(): string { return '008'; }
	public function getDescription(): string { return 'Persist federation revision instants for editorial updates'; }

	/** Preserve previous ledger rows and identities; zero denotes a pre-upgrade unknown instant. */
	public function up(): void {
		$this->database->connect();
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_publication");
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub schema.');
		if (!in_array('revision_time', array_column($columns,'Field'),true)) {
			$this->database->nonQuery("ALTER TABLE base3_activitypub_publication ADD COLUMN revision_time BIGINT UNSIGNED NOT NULL DEFAULT 0");
			if ($this->database->isError()) throw new MigrationException('ActivityPub migration 008 failed.');
		}
	}
}
