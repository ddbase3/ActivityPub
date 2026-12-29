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

final class ActivityPubMigration003Interaction implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration003interaction'; }
	public function getVersion(): string { return '003'; }
	public function getDescription(): string { return 'Create ActivityPub interaction storage'; }

	/** Creates one owned table; safe to repeat after interrupted creation. */
	public function up(): void {
		$this->database->connect();
		$this->database->nonQuery("CREATE TABLE IF NOT EXISTS base3_activitypub_interaction (
			interaction_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			local_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_uri TEXT NOT NULL,
			activity_id TEXT NOT NULL,
			object_id TEXT NOT NULL,
			target_uri TEXT NOT NULL,
			kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			body MEDIUMTEXT NOT NULL,
			received_at BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (interaction_key), KEY local_kind (local_id, kind), KEY received_at (received_at)
		) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
		if ($this->database->isError()) throw new MigrationException('ActivityPub interaction schema creation failed.');
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_interaction");
		if ($this->database->isError() || array_column($columns, 'Field') !== ['interaction_key', 'local_id', 'remote_hash', 'remote_uri', 'activity_id', 'object_id', 'target_uri', 'kind', 'body', 'received_at']) {
			throw new MigrationException('Unexpected ActivityPub interaction schema.');
		}
	}
}
