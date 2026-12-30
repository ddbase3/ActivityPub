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

final class ActivityPubMigration006Identity implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration006identity'; }
	public function getVersion(): string { return '006'; }
	public function getDescription(): string { return 'Add stable source keys and publication occurrence identity'; }

	private function execute(string $sql): void {
		$this->database->nonQuery($sql);
		if ($this->database->isError()) throw new MigrationException('ActivityPub migration 006 failed.');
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
		$table = 'base3_activitypub_publication';
		$this->column($table, 'source_id', 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
		$this->column($table, 'content_id', 'VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NULL');
		$this->column($table, 'handle', 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
		$this->column($table, 'generation', 'INT UNSIGNED NOT NULL DEFAULT 1');
		$this->column($table, 'retired', 'TINYINT(1) NOT NULL DEFAULT 0');
		// Old inactive actors had already been permanently deleted by 5.1.
		// Only yet-unconverted actor rows qualify for this classification.
		$this->execute("UPDATE " . $table . " SET handle=local_id,retired=IF(active=0,1,0) WHERE object_key=local_id AND handle IS NULL");
		$this->execute("UPDATE " . $table . " SET source_id=SUBSTRING_INDEX(object_key,'.',-1) WHERE object_key<>local_id AND source_id IS NULL");
		$this->index($table, 'actor_handle', 'UNIQUE KEY actor_handle (handle)');
		$this->index($table, 'source_generation', 'UNIQUE KEY source_generation (local_id,source_id,generation)');
		$this->index($table, 'content_identity', 'KEY content_identity (content_id)');
		$this->index($table, 'account_notes', 'KEY account_notes (local_id,active,object_key)');
	}
}
