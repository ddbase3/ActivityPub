<?php declare(strict_types=1);

namespace Base3\ActivityPub\Migration;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigration;
use Base3\CoreFoundation\Migration\Exception\MigrationException;

final class ActivityPubMigration011DeliveryDiagnostics implements IDatabaseMigration {

	public function __construct(private readonly IDatabase $database) {}
	public static function getName(): string { return 'activitypubmigration011deliverydiagnostics'; }
	public function getVersion(): string { return '011'; }
	public function getDescription(): string { return 'Preserve technical delivery outcomes in the existing delivery ledger'; }

	/** Add nullable metadata. Historical rows retain their original meaning. */
	public function up(): void {
		$this->database->connect();
		$columns = $this->database->multiQuery("SHOW COLUMNS FROM base3_activitypub_delivery");
		if ($this->database->isError()) throw new MigrationException('Unable to inspect ActivityPub delivery schema.');
		$existing = array_column($columns, 'Field');
		foreach ([
			'last_attempt_at' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
			'last_result_at' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
			'last_http_status' => 'SMALLINT UNSIGNED NULL DEFAULT NULL',
			'last_error' => 'VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL'
		] as $name => $definition) {
			if (in_array($name, $existing, true)) continue;
			$this->database->nonQuery("ALTER TABLE base3_activitypub_delivery ADD COLUMN $name $definition");
			if ($this->database->isError()) throw new MigrationException('ActivityPub migration 011 failed: ' . $name);
		}
	}
}
