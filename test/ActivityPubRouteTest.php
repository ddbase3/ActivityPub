<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 ***************************************************************/

namespace Base3\ActivityPub\Test;

use Base3\ActivityPub\Endpoint\ActivityPubInbox;
use Base3\ActivityPub\Route\ActivityPubRoute;
use Base3\CoreFoundation\Api\IClassMap;
use PHPUnit\Framework\TestCase;

final class ActivityPubRouteTest extends TestCase {

	public function testPublicPathsAndOrdinaryPageSeparation(): void {
		$route = new ActivityPubRoute($this->createMock(IClassMap::class));
		self::assertSame(['ap' => 'webfinger'], $route->match('/.well-known/webfinger?resource=acct:a@example.org'));
		self::assertSame(['ap' => 'nodeinfo', 'version' => '2.0'], $route->match('/nodeinfo/2.0'));
		self::assertSame(['ap' => 'actor', 'user' => 'alice'], $route->match('/users/alice'));
		self::assertSame(['ap' => 'inbox', 'user' => 'alice'], $route->match('/users/alice/inbox'));
		self::assertSame(['ap' => 'feed', 'user' => 'alice'], $route->match('/users/alice.atom'));
		self::assertSame(['ap' => 'object', 'id' => '42'], $route->match('/ap/objects/42'));
		self::assertNull($route->match('/'));
		self::assertNull($route->match('/chat.php'));
		self::assertNull($route->match('/users/alice/inbox/extra'));
	}

	public function testUnverifiedIncomingActivityDoesNotEnterWritePath(): void {
		$server = $_SERVER;
		$previousStatus = http_response_code();
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['REQUEST_URI'] = '/users/alice/inbox';
			$_SERVER['SERVER_NAME'] = 'example.org';
			$result = (new ActivityPubInbox())->getOutput();
			self::assertSame(501, http_response_code());
			self::assertSame(['error' => 'unsupported_activity'], json_decode($result, true));
		} finally {
			$_SERVER = $server;
			http_response_code(is_int($previousStatus) ? $previousStatus : 200);
		}
	}
}
