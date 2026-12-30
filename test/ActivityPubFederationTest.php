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
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Endpoint\ActivityPubEndpoint;
use Base3\ActivityPub\Federation\ActivityPubInboxService;
use Base3\ActivityPub\Federation\ActivityPubSignatureVerifier;
use Base3\ActivityPub\Federation\ActivityPubTransport;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubPublicationService;
use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ActivityPubAccountService;
use Base3\CommunicationFoundation\Api\ICommunicationAccountProvider;
use Base3\CommunicationFoundation\Model\CommunicationAccount;
use Base3\CommunicationFoundation\Dto\CommunicationAccountMetadata;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPublishedPost;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use RuntimeException;

final class ActivityPubFederationTest extends TestCase {

	private function url(string $origin = 'https://local.example'): ActivityPubUrl {
		$config = $this->createMock(IConfiguration::class);
		$config->method('getString')->willReturn($origin);
		return new ActivityPubUrl($config);
	}

	private function state(): IStateStore {
		$values = [];
		$state = $this->createMock(IStateStore::class);
		$state->method('get')->willReturnCallback(static function($key, $default = null) use (&$values) { return $values[$key] ?? $default; });
		$state->method('set')->willReturnCallback(static function($key, $value) use (&$values): void { $values[$key] = $value; });
		$state->method('delete')->willReturnCallback(static function($key) use (&$values): bool { unset($values[$key]); return true; });
		$state->method('setIfNotExists')->willReturnCallback(static function($key, $value) use (&$values): bool {
			if (array_key_exists($key, $values)) return false;
			$values[$key] = $value;
			return true;
		});
		return $state;
	}

	private function documents(): array {
		$url = $this->url();
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPublicKeyPem')->willReturn('test-public-key');
		return [$url, $keys, new ActivityPubDocuments($url, $keys, $this->createMock(IActivityPubRepository::class), $this->createStub(IActivityPubAccountService::class))];
	}

	public function testSourceIdentityAndOccurrenceLifecycle(): void {
		[$url, $keys] = $this->documents();
		$date = new DateTimeImmutable('2024-01-01');
		$account = new CommunicationAccount('xrm_alice', 'Gallery', 'Biography', $date, null, null, 'alice', '/v/alice');
		$original = new CommunicationPublishedPost('01', 'xrm_alice', new CommunicationPost('Photo'), $date, null, false, 'xrm:photo', '/view.php?id=photo');
		$posts = ['01' => $original];
		$peer = null;
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccounts')->willReturnCallback(static function() use (&$account, &$peer) {
			return array_filter(['xrm_alice'=>$account,'xrm_peer'=>$peer]);
		});
		$catalog->method('getAccount')->willReturnCallback(static function($id) use (&$account, &$peer) {
			return $id === 'xrm_alice' ? $account : ($id === 'xrm_peer' ? $peer : null);
		});
		$catalog->method('getAccountMetadata')->willReturnCallback(static function($id) use (&$account, &$peer) {
			$tags = ['balletphotography','ballerina','ballet'];
			if ($id === 'xrm_alice' && $account !== null) return new CommunicationAccountMetadata($tags,$peer === null ? [] : ['xrm_peer']);
			if ($id === 'xrm_peer' && $peer !== null) return new CommunicationAccountMetadata($tags,$account === null ? [] : ['xrm_alice']);
			return null;
		});
		$catalog->method('getPosts')->willReturnCallback(static function($id) use (&$posts) { return $id === 'xrm_alice' ? $posts : []; });
		$catalog->method('getPost')->willReturnCallback(static function($id,$source) use (&$posts) { return $id === 'xrm_alice' ? ($posts[$source] ?? null) : null; });
		$ledger = [];
		$queued = [];
		$tagIndex = [];
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('transaction')->willReturnCallback(static fn($work) => $work());
		$repo->method('publication')->willReturnCallback(static function($key) use (&$ledger) { return $ledger[$key] ?? null; });
		$repo->method('actorByHandle')->willReturnCallback(static function($handle) use (&$ledger) {
			foreach ($ledger as $row) if ($row['handle'] === $handle) return $row;
			return null;
		});
		$repo->method('publications')->willReturnCallback(static function($local = null, $activeOnly = false) use (&$ledger) {
			return array_filter($ledger, static fn($r) => ($local === null || $r['local_id'] === $local) && (!$activeOnly || $r['active']));
		});
		$repo->method('actorIds')->willReturnCallback(static function() use (&$ledger) {
			return array_column(array_filter($ledger, static fn($r) => $r['source_id'] === null && $r['active']), 'local_id');
		});
		$repo->method('activeCounts')->willReturnCallback(static function() use (&$ledger) {
			$active = array_filter($ledger, static fn($r) => $r['active']);
			$actors = count(array_filter($active, static fn($r) => $r['source_id'] === null));
			return ['actors' => $actors, 'posts' => count($active) - $actors];
		});
		$repo->method('latestPublication')->willReturnCallback(static function($local, $source) use (&$ledger) {
			$rows = array_filter($ledger, static fn($r) => $r['local_id'] === $local && $r['source_id'] === $source);
			usort($rows, static fn($a,$b) => $b['generation'] <=> $a['generation']);
			return $rows[0] ?? null;
		});
		$repo->method('markPublication')->willReturnCallback(static function($key, $local, $hash, $revision, $active, $source = null, $content = null, $handle = null, $generation = 1, $revisionTime = 0) use (&$ledger): void {
			$ledger[$key] = ['object_key'=>$key,'local_id'=>$local,'fingerprint'=>$hash,'revision'=>$revision,'active'=>$active,
				'source_id'=>$source,'content_id'=>$content,'handle'=>$handle,'generation'=>$generation,'retired'=>false,'revision_time'=>$revisionTime];
		});
		$repo->method('replacePublicationTags')->willReturnCallback(static function($key,$tags,$instant) use (&$ledger,&$tagIndex): void {
			self::assertArrayHasKey($key,$ledger);
			self::assertSame((bool)$ledger[$key]['active'] || $tags === [],true);
			$tagIndex[$key] = $tags;
		});
		$repo->method('lockActiveActor')->willReturn(true);
		$repo->method('followers')->willReturn([['remote_uri'=>'https://remote.example/users/bob','inbox'=>'https://remote.example/users/bob/inbox','follow_id'=>'https://remote.example/users/bob#follow','follow_signed_at'=>1730000000]]);
		$repo->method('historicalRecipients')->willReturn([]);
		$repo->method('enqueue')->willReturnCallback(static function($local,$remote,$inbox,$activity) use (&$queued): void { $queued[]=$activity; });
		$repo->method('retireActor')->willReturnCallback(static function($local) use (&$ledger): void { $ledger[$local]['retired'] = true; });
		$docs = new ActivityPubDocuments($url, $keys, $repo, $catalog);
		$publisher = new ActivityPubPublicationService($catalog, $keys, $docs, $repo, $url, $this->state());
		self::assertSame(2,$publisher->synchronize()['changed']);
		self::assertSame(0,$publisher->synchronize()['changed']);
		$first = $url->object('xrm_alice','01');
		self::assertSame($first,$queued[0]['object']['id']);
		self::assertSame('xrm:photo',$ledger['xrm_alice.01']['content_id']);
		// Simulate the fingerprint persisted by 5.3.1 for the same existing occurrence.
		$legacy = $queued[0]['object'];
		$legacy['url'] = 'https://local.example/view.php?id=photo';
		$ledger['xrm_alice.01']['fingerprint'] = hash('sha256', ActivityPubDocuments::json($legacy));
		self::assertSame(1,$publisher->synchronize()['changed']);
		$fixed = $queued[count($queued)-1];
		self::assertSame('Update',$fixed['type']);
		self::assertSame($first,$fixed['object']['id']);
		self::assertSame($first,$fixed['object']['url']);
		self::assertSame(1,$ledger['xrm_alice.01']['generation']);
		self::assertSame(0,$publisher->synchronize()['changed']);
		$account = new CommunicationAccount('xrm_alice','Renamed','',$date,null,null,'different','/v/different');
		$publisher->synchronize();
		self::assertSame('alice',$ledger['xrm_alice']['handle']);
		self::assertSame('alice',$queued[count($queued)-1]['object']['preferredUsername']);

		$posts = ['01'=>new CommunicationPublishedPost('01','xrm_alice',new CommunicationPost('Photo',null,null,['balletphotography']),$date,null,false,'xrm:photo','/view.php?id=photo')];
		self::assertSame(1,$publisher->synchronize()['changed']);
		$edit = $queued[count($queued)-1];
		self::assertSame('Update',$edit['type']);
		self::assertSame($first,$edit['object']['id']);
		self::assertSame('#balletphotography',$edit['object']['tag'][0]['name']);
		self::assertSame('https://local.example/ap/tags/balletphotography',$edit['object']['tag'][0]['href']);
		self::assertContains(['Hashtag'=>ActivityPubDocuments::AS.'#Hashtag'],$edit['@context']);
		self::assertSame(['balletphotography'],$tagIndex['xrm_alice.01']);
		self::assertSame((int)$ledger['xrm_alice.01']['revision_time'],strtotime($edit['object']['updated']));
		self::assertSame(0,$publisher->synchronize()['changed']);

		// The existing account is already followed when a connected gallery is released.
		$peer = new CommunicationAccount('xrm_peer','Shooting','Shooting bio',$date,null,null,'shooting','/v/shooting');
		$queuedBefore = count($queued);
		self::assertSame(1,$publisher->synchronize()['changed']); // prepare the new identity
		self::assertSame(1,$publisher->synchronize()['changed']); // revisit the existing actor
		self::assertSame($queuedBefore + 1,count($queued));
		$profileUpdate = $queued[count($queued)-1];
		self::assertSame('Update',$profileUpdate['type']);
		self::assertSame($url->actor('xrm_alice'),$profileUpdate['object']['id']);
		self::assertSame('https://local.example/users/xrm_peer',$profileUpdate['object']['tag'][3]['href']);
		self::assertSame('@shooting@local.example',$profileUpdate['object']['tag'][3]['name']);
		self::assertStringNotContainsString('https://local.example/users/xrm_peer',$profileUpdate['object']['summary']);
		self::assertStringNotContainsString('@shooting@local.example',$profileUpdate['object']['summary']);
		self::assertSame('#balletphotography',$profileUpdate['object']['tag'][0]['name']);
		self::assertSame('PropertyValue',$profileUpdate['object']['attachment'][0]['type']);
		self::assertStringContainsString('href="https://local.example/v/different"',$profileUpdate['object']['attachment'][0]['value']);
		self::assertSame((int)$ledger['xrm_alice']['revision_time'],strtotime($profileUpdate['object']['updated']));
		self::assertSame($profileUpdate['object'],$docs->withRevision($docs->actor($account,'alice'),$ledger['xrm_alice']['revision'],$ledger['xrm_alice']['revision_time']));
		self::assertSame('https://local.example/users/xrm_alice',$docs->actor($peer,'shooting')['tag'][3]['href']);
		self::assertSame(0,$publisher->synchronize()['changed']);

		// Changing existing text triggers Updates, not new actor/post IDs or new follows.
		$account = new CommunicationAccount('xrm_alice','Renamed','Full edited biography & details',$date,null,null,'different','/v/different');
		$posts = ['01'=>new CommunicationPublishedPost('01','xrm_alice',new CommunicationPost('Photo','Edited caption',null,['balletphotography']),$date,null,false,'xrm:photo','/view.php?id=photo')];
		self::assertSame(2,$publisher->synchronize()['changed']);
		$changes = array_slice($queued,-2);
		self::assertSame(['Update','Update'],array_column($changes,'type'));
		self::assertStringContainsString('Full edited biography &amp; details',$changes[0]['object']['summary']);
		self::assertStringContainsString('#ballet Full edited biography',strip_tags($changes[0]['object']['summary']));
		self::assertSame($first,$changes[1]['object']['id']);
		self::assertStringContainsString('Edited caption',$changes[1]['object']['content']);
		self::assertSame(0,$publisher->synchronize()['changed']);

		// The existing worker delivers these two queued revisions to the current follower.
		$remote = 'https://remote.example/users/bob';
		$job = ['local_id'=>'xrm_alice','remote_uri'=>$remote,'inbox'=>$remote.'/inbox','attempts'=>1,'kind'=>'Update'];
		$repo->method('isFollowing')->with('xrm_alice',$remote)->willReturn(true);
		$repo->method('nextBackfill')->willReturn(null);
		$repo->method('claim')->willReturnOnConsecutiveCalls(
			$job+['object_key'=>'xrm_alice','body'=>ActivityPubDocuments::json($changes[0])],
			$job+['object_key'=>'xrm_alice.01','body'=>ActivityPubDocuments::json($changes[1])],null);
		$delivered = [];
		$transport = $this->createMock(IActivityPubTransport::class);
		$transport->expects(self::exactly(2))->method('deliver')->willReturnCallback(static function($inbox,$local,$body) use (&$delivered,$remote): int {
			self::assertSame($remote.'/inbox',$inbox);
			self::assertSame('xrm_alice',$local);
			$delivered[] = json_decode($body,true,64,JSON_THROW_ON_ERROR);
			return 202;
		});
		$worker = new ActivityPubWorkService($publisher,$repo,$transport,$this->state(),$catalog,$docs,$this->createMock(ILogger::class));
		self::assertSame(2,$worker->deliver()['delivered']);
		self::assertSame($changes,$delivered);

		// Removing release redacts its own actor and removes the surviving actor's cross-link.
		$peer = null;
		$result = $publisher->synchronize();
		self::assertSame(1,$result['withdrawn']);
		self::assertSame(1,$result['changed']);
		$changes = array_slice($queued,-2);
		self::assertSame([],$changes[0]['object']['tag']);
		self::assertSame([],$changes[0]['object']['attachment']);
		self::assertSame(3,count($changes[1]['object']['tag']));
		self::assertStringNotContainsString('xrm_peer',$changes[1]['object']['summary']);
		self::assertSame(0,$publisher->synchronize()['changed']);

		$posts = [];
		self::assertSame(1,$publisher->synchronize()['withdrawn']);
		self::assertFalse($ledger['xrm_alice.01']['active']);
		self::assertSame([],$tagIndex['xrm_alice.01']);
		self::assertSame('Delete',$queued[count($queued)-1]['type']);
		self::assertSame($first,$queued[count($queued)-1]['object']['id']);
		$posts = ['01'=>$original];
		self::assertSame(1,$publisher->synchronize()['changed']);
		$new = $queued[count($queued)-1];
		self::assertSame('Create',$new['type']);
		self::assertNotSame($first,$new['object']['id']);
		self::assertSame($new['object']['id'],$new['object']['url']);
		self::assertNotSame($first,$new['object']['url']);
		self::assertFalse($ledger['xrm_alice.01']['active']);

		$account = null;
		self::assertSame(2,$publisher->synchronize()['withdrawn']);
		self::assertFalse($ledger['xrm_alice']['active']);
		self::assertFalse($queued[count($queued)-1]['object']['discoverable']);
		self::assertSame('', $queued[count($queued)-1]['object']['summary']);
		$account = new CommunicationAccount('xrm_alice','Gallery','Bio',$date,null,null,'different','/v/different');
		self::assertSame(2,$publisher->synchronize()['changed']);
		self::assertSame('alice',$ledger['xrm_alice']['handle']);
		$account = null;
		$publisher->synchronize();
		self::assertTrue($publisher->retire('alice')['retired']);
		$account = new CommunicationAccount('xrm_alice','Gallery','Bio',$date,null,null,'alice','/v/alice');
		self::assertSame(0,$publisher->synchronize()['changed']);
		self::assertTrue($ledger['xrm_alice']['retired']);
	}

	public function testLargeCatalogAndExplicitHtmlNegotiation(): void {
		$accounts = [];
		$date = new DateTimeImmutable('2024-01-01');
		for ($i=0; $i<1250; $i++) $accounts[] = new CommunicationAccount('gallery_' . $i, 'Gallery ' . $i, '', $date);
		$provider = $this->createMock(ICommunicationAccountProvider::class);
		$provider->expects(self::once())->method('getAccounts')->willReturn($accounts);
		$provider->method('getAccount')->with('gallery_1249')->willReturn($accounts[1249]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->with(ICommunicationAccountProvider::class)->willReturn([$provider]);
		$catalog = new ActivityPubAccountService($map);
		self::assertCount(1250,$catalog->getAccounts());
		self::assertSame($accounts[1249],$catalog->getAccount('gallery_1249'));
		self::assertTrue(ActivityPubEndpoint::wantsHtml('text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'));
		self::assertFalse(ActivityPubEndpoint::wantsHtml('application/activity+json,text/html;q=0.2'));
		self::assertFalse(ActivityPubEndpoint::wantsHtml('application/ld+json; profile="https://www.w3.org/ns/activitystreams",text/html'));
		self::assertFalse(ActivityPubEndpoint::wantsHtml('text/html;q=0,*/*'));
		self::assertFalse(ActivityPubEndpoint::wantsHtml('*/*'));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testObjectNegotiationKeepsCanonicalPageAndDeniesWithdrawal(): void {
		$url = $this->url();
		$date = new DateTimeImmutable('2025-01-01');
		$account = new CommunicationAccount('alana', 'Gallery', '', $date);
		$post = new CommunicationPublishedPost('01', 'alana', new CommunicationPost('Photo', null, '/v/photo'), $date, null, false, 'xrm:photo', '/v/photo');
		$repo = $this->createMock(IActivityPubRepository::class);
		$active = true;
		$repo->method('publication')->willReturnCallback(static function($key) use (&$active) {
			return match($key) {
				'alana' => ['active'=>1, 'retired'=>0, 'source_id'=>null],
				'alana.01' => ['active'=>$active, 'retired'=>0, 'source_id'=>'01', 'revision'=>1],
				default => null
			};
		});
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->with('alana')->willReturn($account);
		$catalog->expects(self::never())->method('getPosts');
		$catalog->expects(self::exactly(2))->method('getPost')->with('alana', '01')->willReturn($post);
		$keys = $this->createMock(IActivityPubKeyService::class);
		$docs = new ActivityPubDocuments($url, $keys, $repo, $catalog);
		$request = $this->createMock(IRequest::class);
		$accept = 'application/activity+json';
		$request->method('server')->willReturnCallback(static function($key, $default = null) use (&$accept) {
			return ['REQUEST_METHOD'=>'GET', 'HTTP_ACCEPT'=>$accept][$key] ?? $default;
		});
		$inbox = new ActivityPubInboxService($catalog, $url, new ActivityPubSignatureVerifier($this->createMock(IActivityPubTransport::class), $url), $repo, $docs);
		$ep = new ActivityPubEndpoint($request, $catalog, $repo, $url, $docs, $inbox, $this->createMock(ILogger::class), $this->createMock(IMvcView::class), $this->createMock(ITranslation::class));
		$route = ['ap'=>'object', 'user'=>'alana', 'id'=>'01'];
		$note = json_decode($ep->getOutput($route), true, 64, JSON_THROW_ON_ERROR);
		self::assertSame(200, http_response_code());
		self::assertSame($url->object('alana','01'), $note['url']);
		self::assertSame($note['id'], $note['url']);
		$accept = 'text/html';
		self::assertSame('', $ep->getOutput($route));
		self::assertSame(303, http_response_code());
		$active = false;
		self::assertSame(['error'=>'post_withdrawn'], json_decode($ep->getOutput($route), true, 64, JSON_THROW_ON_ERROR));
		self::assertSame(410, http_response_code());
		$accept = 'application/activity+json';
		self::assertSame(['error'=>'post_withdrawn'], json_decode($ep->getOutput($route), true, 64, JSON_THROW_ON_ERROR));
		self::assertSame(410, http_response_code());
	}

	public function testSignedFollowReplayUndoLikeAndMessageWithoutDatabase(): void {
		$url = $this->url();
		$remoteUrl = $this->url('https://remote.example');
		$key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
		self::assertNotFalse($key);
		self::assertTrue(openssl_pkey_export($key,$private));
		$public = openssl_pkey_get_details($key)['key'];
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPrivateKeyPem')->willReturn($private);
		$keys->method('getPublicKeyPem')->willReturn($public);
		$actor = $remoteUrl->actor('bob');
		$network = $this->createMock(IActivityPubTransport::class);
		$network->method('getActor')->willReturn(['id'=>$actor,'inbox'=>$actor.'/inbox','publicKey'=>['id'=>$actor.'#main-key','owner'=>$actor,'publicKeyPem'=>$public]]);
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('publication')->willReturnCallback(static fn($key) => ['active'=>1,'retired'=>0,'source_id'=>$key==='alice.01'?'01':null]);
		$repo->method('transaction')->willReturnCallback(static fn($work) => $work());
		$repo->method('lockActiveActor')->willReturn(true);
		$receipt = [];
		$repo->method('recordReceipt')->willReturnCallback(static function($local,$remote,$id) use (&$receipt) {
			if (isset($receipt[$id])) return false;
			$receipt[$id] = true; return true;
		});
		$repo->expects(self::exactly(4))->method('follow')->with('alice',$actor,$actor.'/inbox',$actor.'#follow',self::callback(static fn($v) => is_int($v)))->willReturnOnConsecutiveCalls(true,false,false,true);
		$accepts = [];
		$repo->expects(self::exactly(2))->method('enqueue')->willReturnCallback(static function($local,$remote,$inbox,$activity,$key,$reference) use (&$accepts): void {
			self::assertSame('Accept',$activity['type']);
			self::assertStringStartsWith($activity['object']['id'] . "\n", $reference);
			$accepts[] = $activity;
		});
		$undo = [];
		$repo->expects(self::exactly(2))->method('undoFollow')->willReturnCallback(static function($local,$remote,$id) use (&$undo): void { $undo[]=$id; });
		$repo->expects(self::once())->method('undoLike')->willReturnCallback(static function($local,$remote,$id) use (&$undo): void { $undo[]=$id; });
		$kinds = [];
		$repo->method('interaction')->willReturnCallback(static function($local,$remote,$activity,$object,$target,$kind,$body) use (&$kinds): void { $kinds[]=$kind; });
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn(new CommunicationAccount('alice','Alice','',new DateTimeImmutable('2020-01-01')));
		$catalog->method('getPost')->with('alice','01')->willReturn(new CommunicationPublishedPost('01','alice',new CommunicationPost('Hello'),new DateTimeImmutable('2020-01-01')));
		$catalog->expects(self::never())->method('getPosts');
		$inbox = new ActivityPubInboxService($catalog,$url,new ActivityPubSignatureVerifier($network,$url),$repo,new ActivityPubDocuments($url,$keys,$repo,$catalog));
		$signer = new ActivityPubTransport($remoteUrl,$keys);
		$now = time();
		$send = static function(array $activity, int $offset = 0) use ($signer,$url,$inbox,$private,$actor,$now): void {
			$body=ActivityPubDocuments::json($activity); $path='/users/alice/inbox'; $server=[];
			foreach ($signer->headers('POST',$url->base().$path,'bob',$body) as $n=>$v) $server['HTTP_'.strtoupper(str_replace('-','_',$n))]=$v;
			$server['HTTP_DATE'] = gmdate('D, d M Y H:i:s', $now + $offset) . ' GMT';
			$signed = "(request-target): post " . $path . "\nhost: " . $server['HTTP_HOST'] . "\ndate: " . $server['HTTP_DATE'] . "\ndigest: " . $server['HTTP_DIGEST'];
			self::assertTrue(openssl_sign($signed, $signature, $private, OPENSSL_ALGO_SHA256));
			$server['HTTP_SIGNATURE'] = 'keyId="' . $actor . '#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="' . base64_encode($signature) . '"';
			$inbox->receive('alice',$path,$server,$body);
		};
		$follow=['id'=>$actor.'#follow','actor'=>$actor,'type'=>'Follow','object'=>$url->actor('alice')];
		$send($follow,-30); $send($follow,-30);
		$like=['id'=>$actor.'#like','actor'=>$actor,'type'=>'Like','object'=>$url->object('alice','01')];
		$send($like);
		$undoLike=['id'=>$actor.'#undoLike','actor'=>$actor,'type'=>'Undo','object'=>$like];
		$send($undoLike); $send($undoLike);
		$undoFollow=['id'=>$actor.'#undoFollow','actor'=>$actor,'type'=>'Undo','object'=>$follow];
		$send($undoFollow,-20);
		$send($follow,-30);
		$send($follow,-10);
		$send($undoFollow,-20);
		self::assertCount(2,$accepts);
		self::assertNotSame($accepts[0]['id'],$accepts[1]['id']);
		self::assertSame($accepts[0]['object'],$accepts[1]['object']);
		$send(['id'=>$actor.'#message','actor'=>$actor,'type'=>'Create','to'=>[$url->actor('alice')],
			'object'=>['id'=>$actor.'/notes/1','type'=>'Note','attributedTo'=>$actor,'to'=>[$url->actor('alice')],'content'=>'Private test']]);
		$send(['id'=>$actor.'#reply','actor'=>$actor,'type'=>'Create','to'=>[ActivityPubDocuments::PUBLIC],
			'object'=>['id'=>$actor.'/notes/2','type'=>'Note','attributedTo'=>$actor,'to'=>[ActivityPubDocuments::PUBLIC],'inReplyTo'=>$url->object('alice','01'),'content'=>'Public reply']]);
		self::assertSame(['Like','Message','Reply'],$kinds);
		self::assertContains($actor.'#like',$undo);
		self::assertContains($actor.'#follow',$undo);
	}

	public function testWithdrawnSourceCancelsQueuedCreateButAllowsDelete(): void {
		[$url,$keys,$docs]=$this->documents();
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn(null);
		$repo=$this->createMock(IActivityPubRepository::class);
		$repo->method('nextBackfill')->willReturn(null);
		$repo->method('publication')->willReturn(['active'=>1,'retired'=>0]);
		$job=['local_id'=>'alice','remote_uri'=>'https://remote.example/users/bob','inbox'=>'https://remote.example/users/bob/inbox','object_key'=>'alice.01','attempts'=>1,'body'=>'{}'];
		$repo->method('claim')->willReturnOnConsecutiveCalls($job+['kind'=>'Create'],$job+['kind'=>'Delete'],null);
		$results=[];
		$repo->method('complete')->willReturnCallback(static function($job,$result) use (&$results): void { $results[]=$result; });
		$transport=$this->createMock(IActivityPubTransport::class);
		$transport->expects(self::once())->method('deliver')->willReturn(202);
		$state=$this->state();
		$publisher=new ActivityPubPublicationService($catalog,$keys,$docs,$repo,$url,$state);
		$worker=new ActivityPubWorkService($publisher,$repo,$transport,$state,$catalog,$docs,$this->createMock(ILogger::class));
		self::assertSame(1,$worker->deliver()['delivered']);
		self::assertSame(['cancelled','delivered'],$results);
	}

	public function testOldCreateEpisodeIsNotDeliveredAfterRefollow(): void {
		[$url,$keys,$docs]=$this->documents();
		$date=new DateTimeImmutable('2020-01-01');
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn(new CommunicationAccount('alice','Gallery','',$date));
		$catalog->method('getPost')->willReturn(new CommunicationPublishedPost('01','alice',new CommunicationPost('Photo'),$date));
		$repo=$this->createMock(IActivityPubRepository::class);
		$repo->method('nextBackfill')->willReturn(null);
		$repo->method('publication')->willReturn(['active'=>1,'retired'=>0,'source_id'=>'01']);
		$remote='https://remote.example/users/bob';
		$reference=hash('sha256',ActivityPubDocuments::followReference($remote.'#follow',1503));
		$repo->method('isFollowing')->willReturn(true);
		$repo->method('hasFollowReference')->willReturnCallback(static fn($local,$remote,$hash) => $hash===$reference);
		$job=['local_id'=>'alice','remote_uri'=>$remote,'inbox'=>$remote.'/inbox','object_key'=>'alice.01','attempts'=>1,'body'=>'{}','kind'=>'Create'];
		$repo->method('claim')->willReturnOnConsecutiveCalls($job+['reference_hash'=>hash('sha256',ActivityPubDocuments::followReference($remote.'#follow',1501))],$job+['reference_hash'=>$reference],null);
		$results=[];
		$repo->method('complete')->willReturnCallback(static function($job,$result) use (&$results): void { $results[]=$result; });
		$transport=$this->createMock(IActivityPubTransport::class);
		$transport->expects(self::once())->method('deliver')->willReturn(202);
		$state=$this->state();
		$publisher=new ActivityPubPublicationService($catalog,$keys,$docs,$repo,$url,$state);
		$worker=new ActivityPubWorkService($publisher,$repo,$transport,$state,$catalog,$docs,$this->createMock(ILogger::class));
		self::assertSame(1,$worker->deliver()['delivered']);
		self::assertSame(['cancelled','delivered'],$results);
	}

	public function testFollowerBackfillUsesOneBoundedPageWithoutRemoteInboxEnumeration(): void {
		[$url,$keys,$docs]=$this->documents();
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$date=new DateTimeImmutable('2020-01-01');
		$catalog->method('getAccount')->willReturn(new CommunicationAccount('alice','Gallery','',$date));
		$catalog->expects(self::never())->method('getPosts');
		$catalog->expects(self::exactly(20))->method('getPost')->willReturnCallback(static fn($local,$id) => new CommunicationPublishedPost($id,$local,new CommunicationPost('Photo'),$date));
		$repo=$this->createMock(IActivityPubRepository::class);
		$remote='https://remote.example/users/bob';
		$follow=['local_id'=>'alice','remote_uri'=>$remote,'inbox'=>$remote.'/inbox','follow_id'=>$remote.'#follow','backfill_after'=>'','follow_signed_at'=>1730000000];
		$repo->method('nextBackfill')->willReturn($follow);
		$rows=[];
		for ($n=1;$n<=20;$n++) {
			$id=sprintf('p%02d',$n);
			$rows[]=['source_id'=>$id,'object_key'=>'alice.'.$id];
		}
		$repo->expects(self::once())->method('backfillRows')->with('alice','',20)->willReturn($rows);
		$repo->method('transaction')->willReturnCallback(static fn($work) => $work());
		$repo->method('lockActiveActor')->willReturn(true);
		$reference=ActivityPubDocuments::followReference($follow['follow_id'],$follow['follow_signed_at']);
		$repo->expects(self::once())->method('hasFollowReference')->with('alice',$remote,hash('sha256',$reference))->willReturn(true);
		$repo->expects(self::exactly(20))->method('enqueue')->with('alice',$remote,$remote.'/inbox',self::callback(static fn($v) => is_array($v)),self::callback(static fn($v) => is_string($v)),$reference);
		$repo->expects(self::once())->method('advanceBackfill')->with($follow,'alice.p20',false);
		$repo->method('claim')->willReturn(null);
		$transport=$this->createMock(IActivityPubTransport::class);
		$transport->expects(self::never())->method('deliver');
		$state=$this->state();
		$publisher=new ActivityPubPublicationService($catalog,$keys,$docs,$repo,$url,$state);
		$worker=new ActivityPubWorkService($publisher,$repo,$transport,$state,$catalog,$docs,$this->createMock(ILogger::class));
		self::assertSame(0,$worker->deliver()['delivered']);
	}
	public function testUnavailableSourceDefersWithoutRemoteAttempt(): void {
		[$url,$keys,$docs]=$this->documents();
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willThrowException(new \RuntimeException('Local publication is busy.'));
		$repo=$this->createMock(IActivityPubRepository::class);
		$repo->method('publication')->willReturn(['active'=>1,'retired'=>0]);
		$job=['id'=>42,'kind'=>'Create','local_id'=>'alice','attempts'=>8];
		$repo->method('claim')->willReturnOnConsecutiveCalls($job,null);
		$repo->expects(self::once())->method('complete')->with($job,'retry',null,'source_unavailable');
		$transport=$this->createMock(IActivityPubTransport::class);
		$transport->expects(self::never())->method('deliver');
		$state=$this->state();
		$publisher=new ActivityPubPublicationService($catalog,$keys,$docs,$repo,$url,$state);
		$worker=new ActivityPubWorkService($publisher,$repo,$transport,$state,$catalog,$docs,$this->createMock(ILogger::class));
		self::assertSame(1,$worker->deliver()['retry']);
		self::assertSame('attention',$worker->status()['deliver']['outcome']);
		self::assertFalse($worker->status()['busy']);
	}

	public function testPausedIdentitiesDoNotStarveNewAccount(): void {
		[$url,$keys,$docs]=$this->documents();
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$account=new CommunicationAccount('z_new','Gallery','',new DateTimeImmutable('2020-01-01'));
		$catalog->method('getAccounts')->willReturn(['z_new'=>$account]);
		$catalog->method('getAccount')->willReturnCallback(static fn($id) => $id==='z_new' ? $account : null);
		$catalog->method('getPosts')->willThrowException(new \RuntimeException('Post source unavailable.'));
		$repo=$this->createMock(IActivityPubRepository::class);
		$paused=[];
		for ($n=1;$n<=30;$n++) $paused[]=sprintf('old_%02d',$n);
		$repo->method('actorIds')->willReturn($paused);
		$repo->method('publication')->willReturnCallback(static fn($id) => str_starts_with($id,'old_') ? ['active'=>0,'retired'=>0] : null);
		$repo->method('activeCounts')->willReturn(['actors'=>0,'posts'=>0]);
		$repo->method('transaction')->willReturnCallback(static fn($work) => $work());
		$repo->expects(self::once())->method('markPublication')->with('z_new','z_new',self::isType('string'),1,true);
		$state=$this->state();
		$publisher=new ActivityPubPublicationService($catalog,$keys,$docs,$repo,$url,$state);
		self::assertTrue($publisher->synchronize()['remaining']);
		$result=$publisher->synchronize();
		self::assertFalse($result['remaining']);
		self::assertSame(1,$result['changed']);
		self::assertArrayHasKey('z_new',$result['account_errors']);
	}


	public function testDiscoveryDoesNotDependOnPostsOrFollowers(): void {
		[$url,$keys]=$this->documents();
		$account=new CommunicationAccount('xrm_alice','Gallery','Bio',new DateTimeImmutable('2020-01-01'),null,null,'alice','/v/alice');
		$row=['handle'=>'alice','local_id'=>'xrm_alice','active'=>1,'retired'=>0,'revision'=>1];
		$repo=$this->createMock(IActivityPubRepository::class);
		$ready=true;
		$repo->method('actorByHandle')->willReturnCallback(static function($handle) use (&$ready,$row) {
			return $ready && $handle==='alice' ? $row : null;
		});
		$repo->method('publication')->willReturnCallback(static function($key) use (&$ready,$row) {
			return $ready && $key==='xrm_alice' ? $row : null;
		});
		$repo->expects(self::never())->method('followers');
		$catalog=$this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn($account);
		$catalog->expects(self::never())->method('getAccounts');
		$catalog->expects(self::never())->method('getPosts');
		$docs=new ActivityPubDocuments($url,$keys,$repo,$catalog);
		$request=$this->createMock(IRequest::class);
		$request->method('server')->willReturnCallback(static fn($key,$default=null) => ['REQUEST_METHOD'=>'GET','HTTP_ACCEPT'=>'application/activity+json'][$key] ?? $default);
		$resource='acct:alice@local.example';
		$request->method('get')->willReturnCallback(static function($key,$default=null) use (&$resource) {
			return $key==='resource' ? $resource : $default;
		});
		$inbox=new ActivityPubInboxService($catalog,$url,new ActivityPubSignatureVerifier($this->createMock(IActivityPubTransport::class),$url),$repo,$docs);
		$ep=new ActivityPubEndpoint($request,$catalog,$repo,$url,$docs,$inbox,$this->createMock(ILogger::class),$this->createMock(IMvcView::class),$this->createMock(ITranslation::class));
		$resource='acct:alice@'.$url->host();
		$wf=json_decode($ep->getOutput(['ap'=>'webfinger']),true);
		self::assertSame(200,http_response_code());
		self::assertSame($url->actor('xrm_alice'),$wf['links'][0]['href']);
		$actor=json_decode($ep->getOutput(['ap'=>'actor','user'=>'xrm_alice']),true);
		self::assertSame(200,http_response_code());
		self::assertSame('alice',$actor['preferredUsername']);
		self::assertTrue($actor['discoverable']);
		$ready=false;
		self::assertSame(['error'=>'actor_not_prepared'],json_decode($ep->getOutput(['ap'=>'actor','user'=>'xrm_alice']),true));
		self::assertSame(503,http_response_code());
		$resource=$url->actor('xrm_alice');
		self::assertSame(['error'=>'actor_not_prepared'],json_decode($ep->getOutput(['ap'=>'webfinger']),true));
		self::assertSame(503,http_response_code());
		$resource='acct:unknown@'.$url->host();
		self::assertSame(['error'=>'resource_not_found'],json_decode($ep->getOutput(['ap'=>'webfinger']),true));
		self::assertSame(404,http_response_code());
	}


}
