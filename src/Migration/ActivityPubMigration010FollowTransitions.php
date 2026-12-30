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

final class ActivityPubMigration010FollowTransitions implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration010followtransitions'; }
	public function getVersion(): string { return '010'; }
	public function getDescription(): string { return 'Order verified Follow transitions in the existing receipt ledger'; }

	/** Preserve previous receipt fingerprints and all relationship/delivery records. */
	public function up(): void {
		$this->database->connect();
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_receipt");
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub receipt schema.');
		if (!in_array('follow_signed_at', array_column($columns,'Field'),true)) {
			$this->database->nonQuery("ALTER TABLE base3_activitypub_receipt ADD COLUMN follow_signed_at BIGINT UNSIGNED NULL DEFAULT NULL");
			if ($this->database->isError()) throw new MigrationException('ActivityPub migration 010 column failed.');
		}
		$indexes = $this->database->multiQuery("SHOW INDEX FROM base3_activitypub_receipt");
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub receipt indexes.');
		if (!in_array('follow_replay', array_column($indexes,'Key_name'),true)) {
			$this->database->nonQuery("ALTER TABLE base3_activitypub_receipt ADD KEY follow_replay (local_id,remote_hash,follow_signed_at)");
			if ($this->database->isError()) throw new MigrationException('ActivityPub migration 010 index failed.');
		}
	}
}
