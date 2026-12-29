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

final class ActivityPubMigration001Follow implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration001follow'; }
	public function getVersion(): string { return '001'; }
	public function getDescription(): string { return 'Create ActivityPub follow storage'; }

	/** Creates one owned table; safe to repeat after interrupted creation. */
	public function up(): void {
		$this->database->connect();
		$this->database->nonQuery("CREATE TABLE IF NOT EXISTS base3_activitypub_follow (
			local_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_uri TEXT NOT NULL,
			inbox TEXT NOT NULL,
			follow_id TEXT NOT NULL,
			PRIMARY KEY (local_id, remote_hash)
		) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
		if ($this->database->isError()) throw new MigrationException('ActivityPub follow schema creation failed.');
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_follow");
		if ($this->database->isError() || array_column($columns, 'Field') !== ['local_id', 'remote_hash', 'remote_uri', 'inbox', 'follow_id']) {
			throw new MigrationException('Unexpected ActivityPub follow schema.');
		}
	}
}
