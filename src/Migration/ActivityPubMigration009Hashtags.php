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

final class ActivityPubMigration009Hashtags implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration009hashtags'; }
	public function getVersion(): string { return '009'; }
	public function getDescription(): string { return 'Index public hashtags of prepared ActivityPub occurrences'; }

	/** Add only the derived occurrence/tag index. Existing publication identities remain unchanged. */
	public function up(): void {
		$this->database->connect();
		$this->database->nonQuery("CREATE TABLE IF NOT EXISTS base3_activitypub_publication_tag (
			tag_key VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
			object_key VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			published_at BIGINT NOT NULL,
			PRIMARY KEY (tag_key,object_key),
			KEY occurrence (object_key),
			KEY tag_timeline (tag_key,published_at,object_key)
		) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
		if ($this->database->isError()) throw new MigrationException('ActivityPub hashtag index creation failed.');
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_publication_tag");
		if ($this->database->isError() || array_column($columns,'Field') !== ['tag_key','object_key','published_at']) {
			throw new MigrationException('Unexpected ActivityPub hashtag index schema.');
		}
		$indexes = $this->database->multiQuery("SHOW INDEX FROM base3_activitypub_publication_tag");
		if ($this->database->isError() || array_diff(['PRIMARY','occurrence','tag_timeline'],array_column($indexes,'Key_name'))) {
			throw new MigrationException('Unexpected ActivityPub hashtag index keys.');
		}
	}
}
