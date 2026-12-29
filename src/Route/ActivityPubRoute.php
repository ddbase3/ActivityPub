<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Route;

use Base3\CoreFoundation\Route\Api\IRoute;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\ActivityPub\Api\IActivityPubEndpoint;

/**
 * Central ActivityPub route.
 * Supports:
 *   - .well-known/webfinger
 *   - .well-known/nodeinfo
 *   - /nodeinfo/2.0, /nodeinfo/2.1
 *   - /users/<user>.atom (feed)
 *   - /users/<user>
 *   - /users/<user>/inbox
 *   - /users/<user>/followers
 *   - /users/<user>/following
 *   - /users/<user>/outbox
 *   - /users/<user>/collections/featured
 *   - /users/<user>/collections/media
 *   - /users/<user>/collections/favorites
 *   - /users/<user>/liked
 *   - /ap/objects/<objectid>
 */
final class ActivityPubRoute implements IRoute {

	public function __construct(
		private readonly IClassMap $classmap
	) {}

	public function match(string $path): ?array {
		$path = explode('?', $path, 2)[0];

		$patterns = [
			'nodeinfowellknown' => '#^/\.well-known/nodeinfo$#',
			'nodeinfo'          => '#^/nodeinfo/(2\.0|2\.1)$#',
			'webfinger'         => '#^/\.well-known/webfinger$#',
			'feed'              => '#^/users/([^/]+)\.atom$#',
			'actor'             => '#^/users/([^/]+)$#',
			'inbox'             => '#^/users/([^/]+)/inbox$#',
			'followers'         => '#^/users/([^/]+)/followers$#',
			'following'         => '#^/users/([^/]+)/following$#',
			'outbox'            => '#^/users/([^/]+)/outbox$#',
			'collectionsfeatured' => '#^/users/([^/]+)/collections/featured$#',
			'collectionsmedia'    => '#^/users/([^/]+)/collections/media$#',
			'collectionsfavorites'=> '#^/users/([^/]+)/collections/favorites$#',
			'liked'               => '#^/users/([^/]+)/liked$#',
			'object'              => '#^/ap/objects/(\d+)$#',
		];

		foreach ($patterns as $key => $regex) {
			if (preg_match($regex, $path, $m)) {
				$match = ['ap' => $key];
				if (isset($m[1])) {
					if ($key === 'object') {
						$match['id'] = $m[1];
					} elseif ($key === 'nodeinfo') {
						$match['version'] = $m[1];
					} else {
						$match['user'] = $m[1];
					}
				}
				return $match;
			}
		}
		return null;
	}

	public function dispatch(array $match): string {
		// default ActivityPub endpoints
		$name = 'activitypub' . $match['ap'];
		$instance = $this->classmap->getInstanceByInterfaceName(IActivityPubEndpoint::class, $name);
		if (!is_object($instance)) {
			header('HTTP/1.0 404 Not Found');
			return "404 Not Found\n";
		}

		switch ($match['ap']) {
			case 'webfinger':
				header('Content-Type: application/jrd+json; charset=utf-8');
				break;

			case 'feed':
				header('Content-Type: application/atom+xml; charset=utf-8');
				break;

			case 'nodeinfowellknown':
			case 'nodeinfo':
				header('Content-Type: application/json; charset=utf-8');
				break;

			default:
				header('Content-Type: application/activity+json; charset=utf-8');
				break;
		}

		$out = (string)$instance->getOutput();
		return $out;
	}
}

