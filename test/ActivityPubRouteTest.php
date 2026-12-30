<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Test;

use Base3\ActivityPub\Api\IActivityPubEndpoint;
use Base3\ActivityPub\Route\ActivityPubRoute;
use PHPUnit\Framework\TestCase;

final class ActivityPubRouteTest extends TestCase {

	public function testPublicPathsAndOrdinaryPageSeparation(): void {
		$route = new ActivityPubRoute($this->createMock(IActivityPubEndpoint::class));
		self::assertSame(['ap' => 'webfinger'], $route->match('/.well-known/webfinger?resource=acct:a@example.org'));
		self::assertSame(['ap' => 'nodeinfo', 'version' => '2.1'], $route->match('/nodeinfo/2.1'));
		self::assertSame(['ap'=>'hashtag','tag'=>'balletphotography'],$route->match('/ap/tags/balletphotography?page=1'));
		self::assertSame(['ap'=>'hashtag','tag'=>'ballet'],$route->match('/ap/tags/Ballet'));
		self::assertSame(['ap'=>'hashtag','tag'=>'写真'],$route->match('/ap/tags/%E5%86%99%E7%9C%9F'));
		self::assertSame(['ap'=>'hashtag','tag'=>null],$route->match('/ap/tags/bad%2Ftag'));
		self::assertSame(['ap' => 'actor', 'user' => 'alice'], $route->match('/users/alice'));
		self::assertSame(['ap' => 'inbox', 'user' => 'alice'], $route->match('/users/alice/inbox'));
		self::assertSame(['ap' => 'feed', 'user' => 'alice'], $route->match('/users/alice.atom'));
		self::assertSame(['ap' => 'object', 'user' => 'alice', 'id' => '01'], $route->match('/ap/objects/alice.01'));
		self::assertSame(['ap' => 'activity', 'user' => 'alice', 'id' => '01'], $route->match('/ap/objects/alice.01/activity'));
		foreach (['/', '/chat.php', '/users/alice/inbox/extra', '/ap/objects/42', '/users/../inbox'] as $path) self::assertNull($route->match($path));
	}

	public function testDispatchUsesSingleEndpoint(): void {
		$endpoint = $this->createMock(IActivityPubEndpoint::class);
		$endpoint->expects(self::once())->method('getOutput')->with(['ap' => 'actor', 'user' => 'alice'])->willReturn('actor');
		self::assertSame('actor', (new ActivityPubRoute($endpoint))->dispatch(['ap' => 'actor', 'user' => 'alice']));
	}
}
