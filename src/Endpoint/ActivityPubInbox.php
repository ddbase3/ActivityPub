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
 * ActivityPub Inbox endpoint.
 * GET: Returns an OrderedCollection (usually empty or with received activities).
 * Incoming activities require verified federation authentication before processing.
 */
final class ActivityPubInbox implements IActivityPubEndpoint {

	public static function getName(): string {
		return 'activitypubinbox';
	}

	public function getOutput(): string {
		$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
		$path   = $_SERVER['REQUEST_URI'] ?? '';

		// determine local actor name from path (/users/<name>/inbox)
		$actorName = null;
		if (preg_match('#^/users/([^/?]+)/inbox#', $path, $m)) {
			$actorName = rawurldecode($m[1]);
		}
		if (!$actorName) {
			header('HTTP/1.0 400 Bad Request');
			return json_encode(['error' => 'Missing actor name']);
		}

		// ---- GET: return OrderedCollection (like Mastodon/Pixelfed) ----
		if ($method === 'GET') {
			$domain = $_SERVER['SERVER_NAME'];
			$inboxUrl = "https://$domain/users/$actorName/inbox";

			return json_encode([
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'id' => $inboxUrl,
				'type' => 'OrderedCollection',
				'totalItems' => 0,
				'orderedItems' => []
			], JSON_UNESCAPED_SLASHES);
		}

		// The legacy Follow handler trusted arbitrary inbound actors and URL targets.
		// No inbound signature verifier is supplied by the existing implementation.
		// Do not mutate federation data or fetch remote URLs without verification.
		http_response_code($method === 'POST' ? 501 : 405);
		return '{"error":"unsupported_activity"}';
	}
}
