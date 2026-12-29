<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Endpoint;

use Base3\ActivityPub\Api\IActivityPubEndpoint;

/**
 * ActivityPub NodeInfo Well-Known endpoint.
 * Returns discovery links to /nodeinfo/2.0 or /nodeinfo/2.1.
 */
final class ActivityPubNodeinfowellknown implements IActivityPubEndpoint {

	public static function getName(): string {
		return 'activitypubnodeinfowellknown';
	}

	public function getOutput(): string {
		$domain = $_SERVER['SERVER_NAME'];
		return json_encode([
			'links' => [[
				'rel'  => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
				'href' => "https://$domain/nodeinfo/2.0"
			]]
		], JSON_UNESCAPED_SLASHES);
	}
}

