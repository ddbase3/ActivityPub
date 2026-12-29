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
 * ActivityPub Favorites collection endpoint.
 * Returns favorited objects by this actor (OrderedCollection).
 */
final class ActivityPubCollectionsfavorites implements IActivityPubEndpoint {

	public static function getName(): string {
		return 'activitypubcollectionsfavorites';
	}

	public function getOutput(): string {
		$domain = $_SERVER['SERVER_NAME'];
		$path   = $_SERVER['REQUEST_URI'] ?? '';
		$url    = "https://$domain" . strtok($path, '?');

		return json_encode([
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id'       => $url,
			'type'     => 'OrderedCollection',
			'totalItems' => 0,
			'orderedItems' => []
		], JSON_UNESCAPED_SLASHES);
	}
}

