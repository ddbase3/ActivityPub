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
use Base3\ActivityPub\Service\ActivityPubAccountService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use Base3\CommunicationFoundation\Api\ICommunicationAccountProvider;
use Base3\CommunicationFoundation\Api\ICommunicationPostProvider;
use Base3\CommunicationFoundation\Model\CommunicationAccount;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPostMedia;
use Base3\CommunicationFoundation\Model\CommunicationPublishedPost;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ActivityPubProtocolTest extends TestCase {

	private function url(string $origin = 'https://local.example'): ActivityPubUrl {
		$config = $this->createMock(IConfiguration::class);
		$config->method('getString')->willReturn($origin);
		return new ActivityPubUrl($config);
	}

	private function keyPair(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::assertNotFalse($key);
		self::assertTrue(openssl_pkey_export($key, $private));
		return [$private, openssl_pkey_get_details($key)['key']];
	}

	public function testProviderSnapshotAndDocuments(): void {
		$date = new DateTimeImmutable('2020-01-01T10:00:00Z');
		$account = new CommunicationAccount('alice', '<Alice>', '<script>alert(1)</script>', $date);
		$content = new CommunicationPost('Title', '<img onerror=bad>', null, ['ballet'], [new CommunicationPostMedia('/image.jpg', 'image', 'image/jpeg', null, 'Alt text')], 'en');
		$post = new CommunicationPublishedPost('01', 'alice', $content, $date, null, true);
		$future = new CommunicationPublishedPost('02', 'alice', $content, new DateTimeImmutable('2099-01-01'));
		$accountProvider = $this->createMock(ICommunicationAccountProvider::class);
		$accountProvider->method('getAccounts')->willReturn([$account]);
		$postProvider = $this->createMock(ICommunicationPostProvider::class);
		$postProvider->method('getPosts')->with('alice')->willReturn([$future, $post]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturnMap([[ICommunicationAccountProvider::class, [$accountProvider]], [ICommunicationPostProvider::class, [$postProvider]]]);
		$catalog = new ActivityPubAccountService($map);
		self::assertSame($account, $catalog->getAccount('alice'));
		self::assertSame(['01' => $post], $catalog->getPosts('alice'));
		self::assertTrue($post->isFeatured());
		[, $public] = $this->keyPair();
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPublicKeyPem')->with('alice')->willReturn($public);
		$docs = new ActivityPubDocuments($this->url(), $keys);
		$actor = $docs->actor($account);
		self::assertSame('https://local.example/users/alice', $actor['id']);
		self::assertSame($actor['id'], $actor['publicKey']['owner']);
		self::assertStringNotContainsString('<script>', $actor['summary']);
		$note = $docs->note($post);
		self::assertSame('https://local.example/ap/objects/alice.01', $note['id']);
		self::assertSame([$actor['id'] . '/followers'], $note['cc']);
		self::assertSame('https://local.example/image.jpg', $note['attachment'][0]['url']);
		self::assertSame('Alt text', $note['attachment'][0]['name']);
		self::assertStringNotContainsString('<img', $note['content']);
		self::assertSame($note, $docs->create($note)['object']);
	}

	public function testDuplicateProviderIdentityIsRejected(): void {
		$account = new CommunicationAccount('alice', 'Alice', '', new DateTimeImmutable('2020-01-01'));
		$p = $this->createMock(ICommunicationAccountProvider::class);
		$p->method('getAccounts')->willReturn([$account, $account]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$p]);
		$this->expectException(RuntimeException::class);
		(new ActivityPubAccountService($map))->getAccounts();
	}

	public function testValidRsaSignatureAndTamperedBody(): void {
		[$private, $public] = $this->keyPair();
		$remoteUrl = $this->url('https://remote.example');
		$localUrl = $this->url();
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPrivateKeyPem')->with('bob')->willReturn($private);
		$signer = new ActivityPubTransport($remoteUrl, $keys);
		$actor = $remoteUrl->actor('bob');
		$document = ['id' => $actor, 'publicKey' => ['id' => $actor . '#main-key', 'owner' => $actor, 'publicKeyPem' => $public]];
		$network = $this->createMock(IActivityPubTransport::class);
		$network->expects(self::once())->method('getActor')->with($actor, 'alice')->willReturn($document);
		$body = '{"type":"Follow"}';
		$target = '/users/alice/inbox';
		$headers = $signer->headers('POST', $localUrl->base() . $target, 'bob', $body);
		$server = [];
		foreach ($headers as $name => $value) $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
		$verifier = new ActivityPubSignatureVerifier($network, $localUrl);
		self::assertSame($document, $verifier->verify('alice', $actor, $target, $server, $body));
		try {
			$verifier->verify('alice', $actor, $target, $server, $body . ' ');
			self::fail('Tampered body accepted.');
		} catch (ProtocolException $e) {
			self::assertSame(401, $e->status);
			self::assertSame('digest_mismatch', $e->getMessage());
		}
	}

	public function testUnsignedInboxNeverWrites(): void {
		$account = new CommunicationAccount('alice', 'Alice', '', new DateTimeImmutable('2020-01-01'));
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn($account);
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('singleQuery')->willReturn(['active' => 1]);
		$db->expects(self::never())->method('nonQuery');
		$db->expects(self::never())->method('beginTransaction');
		$network = $this->createMock(IActivityPubTransport::class);
		$network->expects(self::never())->method('getActor');
		$url = $this->url();
		$inbox = new ActivityPubInboxService($catalog, $url, new ActivityPubSignatureVerifier($network, $url),
			new ActivityPubRepository($db), new ActivityPubDocuments($url, $this->createMock(IActivityPubKeyService::class)));
		try {
			$inbox->receive('alice', '/users/alice/inbox', [], '{"id":"https://remote.example/users/bob#follows/1","actor":"https://remote.example/users/bob","type":"Follow","object":"https://local.example/users/alice"}');
			self::fail('Unsigned Follow accepted.');
		} catch (ProtocolException $e) {
			self::assertSame(401, $e->status);
		}
	}

	public function testTransportRejectsUnsafeTargets(): void {
		foreach (['http://remote.example/','https://127.0.0.1/','https://remote.example:8443/','https://user@remote.example/','https://remote.example/#key'] as $uri) {
			try { ActivityPubTransport::target($uri); self::fail('Accepted unsafe: ' . $uri); }
			catch (RuntimeException) { self::assertTrue(true); }
		}
		foreach (['127.0.0.1','10.0.0.3','169.254.169.254','::1','::ffff:127.0.0.1'] as $ip) self::assertFalse(ActivityPubTransport::isPublicIp($ip));
		self::assertTrue(ActivityPubTransport::isPublicIp('8.8.8.8'));
	}
}
