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

final class ActivityPubMigration007Backfill implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration007backfill'; }
	public function getVersion(): string { return '007'; }
	public function getDescription(): string { return 'Schedule bounded follower gallery backfill'; }

	private function execute(string $sql): void {
		$this->database->nonQuery($sql);
		if ($this->database->isError()) throw new MigrationException('ActivityPub migration 007 failed.');
	}

	private function column(string $table, string $name, string $definition): void {
		$rows = $this->database->multiQuery("SHOW COLUMNS FROM " . $table);
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub schema.');
		if (!in_array($name, array_column($rows, 'Field'), true)) $this->execute("ALTER TABLE " . $table . " ADD COLUMN " . $name . " " . $definition);
	}

	private function index(string $table, string $name, string $definition): void {
		$rows = $this->database->multiQuery("SHOW INDEX FROM " . $table);
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub indexes.');
		if (!in_array($name, array_column($rows, 'Key_name'), true)) $this->execute("ALTER TABLE " . $table . " ADD " . $definition);
	}

	/** Existing rows and occurrence IDs are preserved. Re-running after partial DDL is safe. */
	public function up(): void {
		$this->database->connect();
		$table = 'base3_activitypub_follow';
		// Existing followers already received the 5.1 replay. Do not flood them.
		$this->column($table, 'backfill_pending', 'TINYINT(1) NOT NULL DEFAULT 0');
		$this->column($table, 'backfill_after', "VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''");
		$this->column($table, 'backfill_updated', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
		$this->index($table, 'pending_backfill', 'KEY pending_backfill (backfill_pending,backfill_updated)');
	}
}
