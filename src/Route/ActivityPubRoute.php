<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Route;

use Base3\CoreFoundation\Route\Api\IRoute;
use Base3\ActivityPub\Api\IActivityPubEndpoint;
use Base3\ActivityPub\Service\ActivityPubHashtags;

final class ActivityPubRoute implements IRoute {

	public function __construct(private readonly IActivityPubEndpoint $endpoint) {}

	public function match(string $path): ?array {
		$path = explode('?', $path, 2)[0];
		if (str_starts_with($path, '/ap/tags/')) {
			$segment = substr($path, strlen('/ap/tags/'));
			$key = strlen($segment) <= 960 ? ActivityPubHashtags::key(rawurldecode($segment)) : null;
			return ['ap'=>'hashtag','tag'=>$key];
		}
		if ($path === '/.well-known/webfinger') return ['ap' => 'webfinger'];
		if ($path === '/.well-known/nodeinfo') return ['ap' => 'nodeinfowellknown'];
		if (preg_match('#^/nodeinfo/(2\.[01])$#D', $path, $m)) return ['ap' => 'nodeinfo', 'version' => $m[1]];
		if (preg_match('#^/ap/objects/([a-z0-9_]{1,64})\.([a-z0-9_]{1,64})(/activity)?$#D', $path, $m)) {
			return ['ap' => isset($m[3]) ? 'activity' : 'object', 'user' => $m[1], 'id' => $m[2]];
		}
		if (preg_match('#^/users/([a-z0-9_]{1,64})\.atom$#D', $path, $m)) return ['ap' => 'feed', 'user' => $m[1]];
		if (preg_match('#^/users/([a-z0-9_]{1,64})(?:/(inbox|outbox|followers|following|liked|collections/featured|collections/media|collections/favorites))?$#D', $path, $m)) {
			return ['ap' => $m[2] ?? 'actor', 'user' => $m[1]];
		}
		return null;
	}

	public function dispatch(array $match): string { return $this->endpoint->getOutput($match); }
}
