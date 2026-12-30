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

use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Migration\Api\IDatabaseMigrationProvider;
use RuntimeException;

final class ActivityPubMigrationProvider implements IDatabaseMigrationProvider {

	public function __construct(private readonly IContainer $container) {}
	public static function getName(): string { return 'activitypubmigrationprovider'; }

	public function isActive(): bool {
		// The enabled plugin owns federation, regardless of available content providers.
		return $this->container->has(IDatabase::class);
	}

	public function getMigrations(): array {
		if (!$this->isActive()) return [];
		$db = $this->container->get(IDatabase::class);
		if (!$db instanceof IDatabase) throw new RuntimeException('ActivityPub database is unavailable.');
		return [
			new ActivityPubMigration001Follow($db),
			new ActivityPubMigration002Receipt($db),
			new ActivityPubMigration003Interaction($db),
			new ActivityPubMigration004Publication($db),
			new ActivityPubMigration005Delivery($db),
			new ActivityPubMigration006Identity($db),
			new ActivityPubMigration007Backfill($db),
			new ActivityPubMigration008RevisionTime($db),
			new ActivityPubMigration009Hashtags($db),
			new ActivityPubMigration010FollowTransitions($db),
			new ActivityPubMigration011DeliveryDiagnostics($db)
		];
	}
}
