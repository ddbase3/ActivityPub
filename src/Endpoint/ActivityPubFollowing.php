<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Endpoint;

use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\ActivityPub\Api\IActivityPubEndpoint;

/**
 * ActivityPub Following endpoint.
 * Returns only collection metadata (Pixelfed-compatible).
 */
final class ActivityPubFollowing implements IActivityPubEndpoint {

	public function __construct(
		private readonly IDatabase $database,
		private readonly ILogger $logger
	) {}

	public static function getName(): string {
		return 'activitypubfollowing';
	}

	public function getOutput(): string {
		$domain = $_SERVER['SERVER_NAME'];

		// ---- determine actor name ----
		$actorName = null;
		$path = $_SERVER['REQUEST_URI'] ?? '';
		if (preg_match('#^/users/([^/]+)/following#', $path, $m)) {
			$actorName = rawurldecode($m[1]);
		}
		if (!$actorName) {
			header('HTTP/1.0 400 Bad Request');
			return json_encode(['error' => 'Missing actor name']);
		}

		$followingUrl = "https://$domain/users/" . rawurlencode($actorName) . "/following";

		// DB: resolve local actor id
		$this->database->connect();
		$actorNameEsc = $this->database->escape($actorName);
		$localActor = $this->database->singleQuery("
			SELECT a.id, a.uri FROM actors a JOIN users u ON u.id = a.userId WHERE u.username = '$actorNameEsc'
		");

		if (!$localActor) {
			header('HTTP/1.0 404 Not Found');
			return json_encode(['error' => 'Local actor not found']);
		}
		$localActorId = (int)$localActor['id'];

		// DB: count following (actors this user follows)
		$row = $this->database->singleQuery("
			SELECT COUNT(*) AS cnt
			FROM followers f
			WHERE f.actorId = $localActorId AND f.accepted = 1
		");
		$total = (int)$row['cnt'];

		$this->logger->info(
			"Serving following metadata for $actorName at $followingUrl ($total items)",
			['scope' => 'ActivityPub']
		);

		return json_encode([
			'@context'   => 'https://www.w3.org/ns/activitystreams',
			'id'         => $followingUrl,
			'type'       => 'OrderedCollection',
			'totalItems' => $total
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	}
}

