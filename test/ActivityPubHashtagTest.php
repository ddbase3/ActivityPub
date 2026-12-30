<?php declare(strict_types=1);

namespace Base3\ActivityPub\Test;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Endpoint\ActivityPubEndpoint;
use Base3\ActivityPub\Federation\ActivityPubInboxService;
use Base3\ActivityPub\Federation\ActivityPubSignatureVerifier;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubHashtags;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPublishedPost;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

final class ActivityPubHashtagTest extends TestCase {

	private function endpoint(IActivityPubRepository $repo,IActivityPubAccountService $accounts,array $query=[],string $accept='application/activity+json',?IMvcView $view=null): ActivityPubEndpoint {
		$config=$this->createMock(IConfiguration::class);
		$config->method('getString')->willReturn('https://local.example');
		$url=new ActivityPubUrl($config);
		$docs=new ActivityPubDocuments($url,$this->createMock(IActivityPubKeyService::class),$repo,$accounts);
		$request=$this->createMock(IRequest::class);
		$request->method('get')->willReturnCallback(static fn($key,$default=null) => $query[$key] ?? $default);
		$request->method('server')->willReturnCallback(static fn($key,$default=null) => ['REQUEST_METHOD'=>'GET','HTTP_ACCEPT'=>$accept][$key] ?? $default);
		$inbox=new ActivityPubInboxService($accounts,$url,new ActivityPubSignatureVerifier($this->createMock(IActivityPubTransport::class),$url),$repo,$docs);
		return new ActivityPubEndpoint($request,$accounts,$repo,$url,$docs,$inbox,$this->createMock(ILogger::class),
			$view ?? $this->createMock(IMvcView::class),$this->createMock(ITranslation::class));
	}

	private function post(string $id,array $tags): CommunicationPublishedPost {
		return new CommunicationPublishedPost($id,'alice',new CommunicationPost('Photo',null,null,$tags),
			new DateTimeImmutable('2025-01-01'),null,false,'xrm:'.$id,'/v/'.$id);
	}

	public function testCanonicalTags(): void {
		self::assertSame(['ballet','photography','写真'],ActivityPubHashtags::keys(['#Ballet','ballet','photography','写真','bad/tag','bad tag','']));
		self::assertNull(ActivityPubHashtags::key(str_repeat('a',81)));
		self::assertNull(ActivityPubHashtags::key('"><script>'));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTagPageUsesCurrentSourceAndNeverExposesWithdrawnOrChangedTags(): void {
		$repo=$this->createMock(IActivityPubRepository::class);
		$accounts=$this->createMock(IActivityPubAccountService::class);
		$accounts->expects(self::never())->method('getAccounts');
		$accounts->expects(self::never())->method('getPosts');
		$posts=['01'=>$this->post('01',['ballet']),'03'=>$this->post('03',['dance']),'04'=>$this->post('04',['ballet'])];
		$accounts->method('getPost')->willReturnCallback(static fn($local,$id) => $posts[$id] ?? null);
		$rows=[];
		foreach (['01','02','03','04'] as $id) $rows[]=['object_key'=>'alice.'.$id,'local_id'=>'alice','source_id'=>$id,'published_at'=>1735689600];
		$repo->expects(self::once())->method('hashtagRows')->with('ballet',null,'',21)->willReturn($rows);
		$repo->method('publication')->willReturnCallback(static fn($key) => $key==='alice'
			? ['active'=>1,'retired'=>0,'source_id'=>null]
			: ['active'=>$key!=='alice.04','retired'=>0,'source_id'=>substr($key,6)]);
		$repo->expects(self::never())->method('replacePublicationTags');
		$ep=$this->endpoint($repo,$accounts,['page'=>'1']);
		$document=json_decode($ep->getOutput(['ap'=>'hashtag','tag'=>'ballet']),true,512,JSON_THROW_ON_ERROR);
		self::assertSame(200,http_response_code());
		self::assertSame('OrderedCollectionPage',$document['type']);
		self::assertSame(['https://local.example/ap/objects/alice.01'],$document['orderedItems']);
		self::assertSame('https://local.example/ap/tags/ballet',$document['partOf']);
		self::assertArrayNotHasKey('next',$document);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testCursorBoundAndRealBrowserRepresentation(): void {
		$repo=$this->createMock(IActivityPubRepository::class);
		$accounts=$this->createMock(IActivityPubAccountService::class);
		$accounts->expects(self::never())->method('getAccounts');
		$accounts->expects(self::never())->method('getPosts');
		$accounts->expects(self::exactly(20))->method('getPost')->willReturnCallback(fn($local,$id) => $this->post($id,['ballet']));
		$rows=[];
		for ($i=21;$i>=1;$i--) {
			$id=(string)$i;
			$rows[]=['object_key'=>'alice.'.$id,'local_id'=>'alice','source_id'=>$id,'published_at'=>1735689600+$i];
		}
		$repo->expects(self::once())->method('hashtagRows')->with('ballet',1735689700,'alice.prior',21)->willReturn($rows);
		$repo->method('publication')->willReturnCallback(static fn($key) => $key==='alice'
			? ['active'=>1,'retired'=>0,'source_id'=>null]
			: ['active'=>1,'retired'=>0,'source_id'=>substr($key,6)]);
		$view=$this->createMock(IMvcView::class);
		$assigned=[];
		$view->method('assign')->willReturnCallback(static function($key,$value) use (&$assigned): void { $assigned[$key]=$value; });
		$view->expects(self::once())->method('setTemplate')->with('Display/ActivityPubHashtag.php');
		$view->method('loadTemplate')->willReturn('rendered HTML');
		$ep=$this->endpoint($repo,$accounts,['page'=>'1','before'=>'1735689700:alice.prior'],'text/html',$view);
		self::assertSame('rendered HTML',$ep->getOutput(['ap'=>'hashtag','tag'=>'ballet']));
		self::assertSame('#ballet',$assigned['tag']);
		self::assertCount(20,$assigned['items']);
		self::assertSame('https://local.example/v/21',$assigned['items'][0]['url']);
		self::assertSame('https://local.example/ap/tags/ballet?page=1&before=1735689602%3Aalice.2',$assigned['nextUrl']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testRootAndInvalidCursorDoNotScanCatalog(): void {
		$repo=$this->createMock(IActivityPubRepository::class);
		$accounts=$this->createMock(IActivityPubAccountService::class);
		$repo->expects(self::never())->method('hashtagRows');
		$accounts->expects(self::never())->method('getPost');
		$root=json_decode($this->endpoint($repo,$accounts)->getOutput(['ap'=>'hashtag','tag'=>'ballet']),true);
		self::assertSame('https://local.example/ap/tags/ballet?page=1',$root['first']);
		self::assertSame('#ballet',$root['name']);
		$bad=json_decode($this->endpoint($repo,$accounts,['page'=>'1','before'=>"1:alice.bad'"])->getOutput(['ap'=>'hashtag','tag'=>'ballet']),true);
		self::assertSame(400,http_response_code());
		self::assertSame('invalid_hashtag_cursor',$bad['error']);
	}
}
