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
use Base3\ActivityPub\Api\IActivityPubRepository;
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
use Base3\CommunicationFoundation\Dto\CommunicationAccountMetadata;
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
		$accountProvider->method('getAccount')->with('alice')->willReturn($account);
		$accountProvider->expects(self::never())->method('getAccounts');
		$accountProvider->method('getAccountMetadata')->with('alice')->willReturn(new CommunicationAccountMetadata(['ballet']));
		$postProvider = $this->createMock(ICommunicationPostProvider::class);
		$postProvider->method('getPosts')->with('alice')->willReturn([$future, $post]);
		$postProvider->method('getPost')->with('alice', '01')->willReturn($post);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturnMap([[ICommunicationAccountProvider::class, [$accountProvider]], [ICommunicationPostProvider::class, [$postProvider]]]);
		$catalog = new ActivityPubAccountService($map);
		self::assertSame($account, $catalog->getAccount('alice'));
		self::assertSame(['01' => $post], $catalog->getPosts('alice'));
		self::assertSame($post, $catalog->getPost('alice', '01'));
		self::assertTrue($post->isFeatured());
		[, $public] = $this->keyPair();
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPublicKeyPem')->with('alice')->willReturn($public);
		$docs = new ActivityPubDocuments($this->url(), $keys, $this->createMock(IActivityPubRepository::class), $catalog);
		$actor = $docs->actor($account);
		self::assertSame('https://local.example/users/alice', $actor['id']);
		self::assertSame($actor['id'], $actor['publicKey']['owner']);
		self::assertStringNotContainsString('<script>', $actor['summary']);
		self::assertSame('#ballet',$actor['tag'][0]['name']);
		self::assertStringStartsWith('#ballet ',strip_tags($actor['summary']));
		self::assertSame([], $actor['attachment']);
		$note = $docs->note($post);
		self::assertSame('https://local.example/ap/objects/alice.01', $note['id']);
		self::assertSame([$actor['id'] . '/followers'], $note['cc']);
		self::assertSame('https://local.example/image.jpg', $note['attachment'][0]['url']);
		self::assertSame('Alt text', $note['attachment'][0]['name']);
		self::assertStringNotContainsString('<img', $note['content']);
		self::assertSame($note, $docs->create($note)['object']);
	}


	public function testEditorialTagsOnlyMentionPreparedPublicAccountsAndStableRevision(): void {
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('publication')->willReturnMap([
			['gallery_b',['active'=>1,'retired'=>0,'source_id'=>null,'handle'=>'ballerina']],
			['gallery_c',['active'=>0,'retired'=>0,'source_id'=>null,'handle'=>'private']],
			['gallery_d',['active'=>1,'retired'=>1,'source_id'=>null,'handle'=>'retired']],
			['gallery_e',null]
		]);
		$date = new DateTimeImmutable('2025-01-01T10:00:00Z');
		$post = new CommunicationPublishedPost('01','contourz',new CommunicationPost('Ballet','Caption',null,['balletphotography','ballerina','ballet','#Ballet','bad/tag']),
			$date,null,false,'xrm:photo','/v/photo',['gallery_b','gallery_c','gallery_d','gallery_e']);
		$docs = new ActivityPubDocuments($this->url(),$this->createMock(IActivityPubKeyService::class),$repo,$this->createStub(IActivityPubAccountService::class));
		$raw = $docs->note($post);
		self::assertSame([
			['type'=>'Hashtag','name'=>'#balletphotography','href'=>'https://local.example/ap/tags/balletphotography'],
			['type'=>'Hashtag','name'=>'#ballerina','href'=>'https://local.example/ap/tags/ballerina'],
			['type'=>'Hashtag','name'=>'#ballet','href'=>'https://local.example/ap/tags/ballet'],
			['type'=>'Mention','href'=>'https://local.example/users/gallery_b','name'=>'@ballerina@local.example']
		],$raw['tag']);
		self::assertStringContainsString('#balletphotography #ballerina #ballet',strip_tags($raw['content']));
		foreach (array_slice($raw['tag'],0,3) as $hashtag) {
			self::assertStringContainsString('<a href="'.$hashtag['href'].'" class="mention hashtag" rel="tag">#<span>'.substr($hashtag['name'],1).'</span></a>',$raw['content']);
		}
		self::assertContains(['Hashtag'=>ActivityPubDocuments::AS.'#Hashtag'],$docs->create($raw)['@context']);
		self::assertStringContainsString('https://local.example/users/gallery_b',$raw['content']);
		self::assertStringNotContainsString('@private',$raw['content']);
		self::assertStringNotContainsString('@retired',$raw['content']);
		$row = ['revision'=>2,'revision_time'=>1760000000];
		$wire = $docs->note($post,null,$row);
		self::assertSame(gmdate('c',1760000000),$wire['updated']);
		self::assertSame($raw['id'],$wire['id']);
		self::assertSame($wire,$docs->withRevision($raw,2,1760000000));
		self::assertSame($wire,$docs->note($post,null,$row));
		self::assertArrayNotHasKey('updated',$raw);
	}

	public function testSharedPhotoHasDistinctPublicationUrls(): void {
		$date = new DateTimeImmutable('2025-01-01T10:00:00Z');
		$photo = new CommunicationPost('Photo', 'Caption', '/v/photo', ['ballet'], [new CommunicationPostMedia('/image.jpg', 'image', 'image/jpeg')]);
		$master = new CommunicationPublishedPost('01', 'contourz', $photo, $date, null, false, 'xrm:photo', '/v/photo');
		$gallery = new CommunicationPublishedPost('01', 'alana', $photo, $date, null, false, 'xrm:photo', '/v/photo');
		$docs = new ActivityPubDocuments($this->url(), $this->createMock(IActivityPubKeyService::class), $this->createMock(IActivityPubRepository::class), $this->createStub(IActivityPubAccountService::class));
		$a = $docs->note($master);
		$b = $docs->note($gallery);
		self::assertSame($master->getContentId(), $gallery->getContentId());
		self::assertSame($master->getPublicUrl(), $gallery->getPublicUrl());
		self::assertSame('https://local.example/ap/objects/contourz.01', $a['id']);
		self::assertSame('https://local.example/ap/objects/alana.01', $b['id']);
		self::assertSame($a['id'], $a['url']);
		self::assertSame($b['id'], $b['url']);
		self::assertNotSame($a['url'], $b['url']);
		self::assertSame($a['attachment'], $b['attachment']);
		self::assertStringContainsString('href="https://local.example/v/photo"', $a['content']);
		self::assertStringContainsString('href="https://local.example/v/photo"', $b['content']);
		self::assertSame($b, $docs->create($b)['object']);
		self::assertSame('https://local.example/ap/objects/alana.new_occurrence', $docs->note($gallery, 'new_occurrence')['url']);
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
		$signedAt = null;
		self::assertSame($document, $verifier->verify('alice', $actor, $target, $server, $body, $signedAt));
		self::assertSame(strtotime($server['HTTP_DATE']), $signedAt);
		try {
			$verifier->verify('alice', $actor, $target, $server, $body . ' ');
			self::fail('Tampered body accepted.');
		} catch (ProtocolException $e) {
			self::assertSame(401, $e->status);
			self::assertSame('digest_mismatch', $e->getMessage());
		}
		// Even a correctly signed relative Date must never act as a fresh transition.
		$server['HTTP_DATE'] = 'now';
		$signing = '(request-target): post ' . $target . "\nhost: " . $server['HTTP_HOST'] . "\ndate: now\ndigest: " . $server['HTTP_DIGEST'];
		self::assertTrue(openssl_sign($signing, $signature, $private, OPENSSL_ALGO_SHA256));
		$server['HTTP_SIGNATURE'] = 'keyId="' . $actor . '#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="' . base64_encode($signature) . '"';
		try {
			$verifier->verify('alice', $actor, $target, $server, $body, $signedAt);
			self::fail('Relative signed Date accepted.');
		} catch (ProtocolException $e) {
			self::assertSame(401, $e->status);
			self::assertSame('invalid_signed_headers', $e->getMessage());
			self::assertNull($signedAt);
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
			new ActivityPubRepository($db), new ActivityPubDocuments($url, $this->createMock(IActivityPubKeyService::class), $this->createMock(IActivityPubRepository::class), $this->createStub(IActivityPubAccountService::class)));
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
