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

final class ActivityPubMigration004Publication implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration004publication'; }
	public function getVersion(): string { return '004'; }
	public function getDescription(): string { return 'Create ActivityPub publication storage'; }

	/** Creates one owned table; safe to repeat after interrupted creation. */
	public function up(): void {
		$this->database->connect();
		$this->database->nonQuery("CREATE TABLE IF NOT EXISTS base3_activitypub_publication (
			object_key VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			local_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			revision INT UNSIGNED NOT NULL,
			active TINYINT(1) NOT NULL,
			PRIMARY KEY (object_key), KEY local_active (local_id, active)
		) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
		if ($this->database->isError()) throw new MigrationException('ActivityPub publication schema creation failed.');
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_publication");
		if ($this->database->isError() || array_column($columns, 'Field') !== ['object_key', 'local_id', 'fingerprint', 'revision', 'active']) {
			throw new MigrationException('Unexpected ActivityPub publication schema.');
		}
	}
}
