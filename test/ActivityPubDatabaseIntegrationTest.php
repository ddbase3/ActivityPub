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

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Federation\ActivityPubInboxService;
use Base3\ActivityPub\Federation\ActivityPubSignatureVerifier;
use Base3\ActivityPub\Federation\ActivityPubTransport;
use Base3\ActivityPub\Migration\ActivityPubMigrationProvider;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubPublicationService;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use Base3\CommunicationFoundation\Model\CommunicationAccount;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPublishedPost;
use Base3\Core\Database\Mysql\MysqlDatabase;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ActivityPubDatabaseIntegrationTest extends TestCase {

	public function testSignedFollowUndoReplayAndWithdrawalInIsolatedDatabase(): void {
		$name = (string)getenv('ACTIVITYPUB_TEST_DB');
		if ($name === '') self::markTestSkipped('Set ACTIVITYPUB_TEST_DB to a dedicated empty activitypub_test_* schema.');
		self::assertMatchesRegularExpression('/^activitypub_test_[a-z0-9_]+$/D', $name);
		$db = MysqlDatabase::getInstance(['name' => $name, 'host' => getenv('ACTIVITYPUB_TEST_HOST') ?: 'localhost',
			'user' => getenv('ACTIVITYPUB_TEST_USER'), 'pass' => getenv('ACTIVITYPUB_TEST_PASSWORD')]);
		$db->connect();
		self::assertTrue($db->connected());
		self::assertSame([], $db->listQuery('SHOW TABLES'), 'Integration test requires an empty disposable database.');
		$container = $this->createMock(IContainer::class);
		$container->method('has')->with(IDatabase::class)->willReturn(true);
		$container->method('get')->with(IDatabase::class)->willReturn($db);
		$migrations = (new ActivityPubMigrationProvider($container))->getMigrations();
		try {
			foreach ($migrations as $migration) { $migration->up(); $migration->up(); }
			$repo = new ActivityPubRepository($db);
			$config = $this->createMock(IConfiguration::class);
			$config->method('getString')->willReturn('https://local.example');
			$url = new ActivityPubUrl($config);
			$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
			self::assertTrue(openssl_pkey_export($key, $private));
			$public = openssl_pkey_get_details($key)['key'];
			$keys = $this->createMock(IActivityPubKeyService::class);
			$keys->method('getPublicKeyPem')->willReturn($public);
			$keys->method('getPrivateKeyPem')->willReturn($private);
			$docs = new ActivityPubDocuments($url, $keys);
			$date = new DateTimeImmutable('2020-01-01');
			$account = new CommunicationAccount('alice', 'Alice', '', $date);
			$post = new CommunicationPublishedPost('01', 'alice', new CommunicationPost('Hello'), $date);
			$posts = ['01' => $post];
			$catalog = $this->createMock(IActivityPubAccountService::class);
			$catalog->method('getAccounts')->willReturn(['alice' => $account]);
			$catalog->method('getAccount')->willReturn($account);
			$catalog->method('getPosts')->willReturnCallback(static function() use (&$posts) { return $posts; });
			$publisher = new ActivityPubPublicationService($catalog, $keys, $docs, $repo, $url);
			self::assertSame(2, $publisher->synchronize()['changed']);
			self::assertSame(0, $publisher->synchronize()['changed']);
			$remoteConfig = $this->createMock(IConfiguration::class);
			$remoteConfig->method('getString')->willReturn('https://remote.example');
			$remoteUrl = new ActivityPubUrl($remoteConfig);
			$signer = new ActivityPubTransport($remoteUrl, $keys);
			$actor = $remoteUrl->actor('bob');
			$network = $this->createMock(IActivityPubTransport::class);
			$network->method('getActor')->willReturn(['id' => $actor, 'inbox' => $actor . '/inbox',
				'publicKey' => ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $public]]);
			$inbox = new ActivityPubInboxService($catalog, $url, new ActivityPubSignatureVerifier($network, $url), $repo, $docs);
			$send = static function(array $activity) use ($signer, $url, $inbox): void {
				$body = ActivityPubDocuments::json($activity);
				$path = '/users/alice/inbox';
				$server = [];
				foreach ($signer->headers('POST', $url->base() . $path, 'bob', $body) as $n => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $n))] = $v;
				$inbox->receive('alice', $path, $server, $body);
			};
			$follow = ['id' => $actor . '#follows/1', 'type' => 'Follow', 'actor' => $actor, 'object' => $url->actor('alice')];
			$send($follow);
			$send($follow);
			self::assertCount(1, $repo->followers('alice'));
			$job = $repo->claim();
			self::assertSame('Accept', $job['kind']);
			$repo->complete($job, 'delivered');
			$job = $repo->claim();
			self::assertSame('Create', $job['kind']);
			$repo->complete($job, 'delivered');
			self::assertNull($repo->claim());
			$like = ['id' => $actor . '#likes/1', 'type' => 'Like', 'actor' => $actor, 'object' => $url->object('alice', '01')];
			$send($like);
			self::assertCount(1, $repo->status()['interactions']);
			$send(['id' => $actor . '#undo/like', 'type' => 'Undo', 'actor' => $actor, 'object' => $like]);
			self::assertSame([], $repo->status()['interactions']);
			$send(['id' => $actor . '#create/1', 'type' => 'Create', 'actor' => $actor, 'to' => [$url->actor('alice')],
				'object' => ['id' => $actor . '/notes/1', 'type' => 'Note', 'attributedTo' => $actor, 'to' => [$url->actor('alice')], 'content' => '<p>Private test</p>']]);
			self::assertSame('Message', $repo->messages()[0]['kind']);
			$send(['id' => $actor . '#undo/follow', 'type' => 'Undo', 'actor' => $actor, 'object' => $follow]);
			self::assertSame([], $repo->followers('alice'));
			$send($follow);
			self::assertSame([], $repo->followers('alice'), 'Replayed Follow must not restore an undone relation.');
			// A withdrawn post remains deleted even for a historical, no-longer-following recipient.
			$posts = [];
			self::assertSame(1, $publisher->synchronize()['withdrawn']);
			self::assertFalse((bool)$repo->publication('alice.01')['active']);
			$job = $repo->claim();
			self::assertSame('Delete', $job['kind']);
			$repo->complete($job, 'delivered');
			$posts = ['01' => $post];
			$this->expectException(\RuntimeException::class);
			$publisher->synchronize();
		} finally {
			foreach (['delivery','publication','interaction','receipt','follow'] as $table) $db->nonQuery('DROP TABLE IF EXISTS base3_activitypub_' . $table);
			$db->disconnect();
		}
	}
}
