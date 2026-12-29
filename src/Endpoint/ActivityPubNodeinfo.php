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
 * ActivityPub NodeInfo endpoint (/nodeinfo/2.0 or /2.1).
 * Returns instance metadata for Fediverse discovery.
 */
final class ActivityPubNodeinfo implements IActivityPubEndpoint {

	public static function getName(): string {
		return 'activitypubnodeinfo';
	}

	public function getOutput(): string {
		$domain = $_SERVER['SERVER_NAME'];

		// TODO: replace static values with DB queries if needed
		// e.g. count users, posts, active users
		return json_encode([
			'version' => '2.0',
			'software' => [
				'name'    => 'base3',
				'version' => '5.0.0'
			],
			'protocols' => ['activitypub'],
			'services' => [
				'inbound'  => [],
				'outbound' => []
			],
			'openRegistrations' => false,
			'usage' => [
				'users' => [
					'total'          => 1,
					'activeMonth'    => 1,
					'activeHalfyear' => 1
				],
				'localPosts' => 0
			],
			'metadata' => [
				'domain' => $domain
			]
		], JSON_UNESCAPED_SLASHES);
	}
}

