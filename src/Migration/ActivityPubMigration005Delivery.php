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

final class ActivityPubMigration005Delivery implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration005delivery'; }
	public function getVersion(): string { return '005'; }
	public function getDescription(): string { return 'Create ActivityPub delivery storage'; }

	/** Creates one owned table; safe to repeat after interrupted creation. */
	public function up(): void {
		$this->database->connect();
		$this->database->nonQuery("CREATE TABLE IF NOT EXISTS base3_activitypub_delivery (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			delivery_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			local_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			remote_uri TEXT NOT NULL,
			inbox TEXT NOT NULL,
			object_key VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			reference_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			body MEDIUMTEXT NOT NULL,
			status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			next_at BIGINT UNSIGNED NOT NULL,
			lease CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
			created_at BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY delivery_key (delivery_key), KEY scheduled (status, next_at, id), KEY object_key (object_key), KEY recipient (local_id, remote_hash)
		) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
		if ($this->database->isError()) throw new MigrationException('ActivityPub delivery schema creation failed.');
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_delivery");
		if ($this->database->isError() || array_column($columns, 'Field') !== ['id', 'delivery_key', 'local_id', 'remote_hash', 'remote_uri', 'inbox', 'object_key', 'kind', 'reference_hash', 'body', 'status', 'attempts', 'next_at', 'lease', 'created_at']) {
			throw new MigrationException('Unexpected ActivityPub delivery schema.');
		}
	}
}
