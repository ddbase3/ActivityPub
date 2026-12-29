<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Job;

use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\CoreFoundation\Worker\Api\IJob;

final class ActivityPubPublicationJob implements IJob {
	public function __construct(private readonly ActivityPubWorkService $work) {}
	public static function getName(): string { return 'activitypubpublicationjob'; }
	public function isActive(): bool { return true; }
	public function getPriority(): int { return 1; }
	public function go(): string { return ActivityPubDocuments::json($this->work->publish()); }
}
