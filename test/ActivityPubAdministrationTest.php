<?php declare(strict_types=1);

namespace Base3\ActivityPub\Test;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Service\ActivityPubDiagnostics;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubPublicationService;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\CommunicationFoundation\Model\CommunicationAccount;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\State\Api\IStateStore;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ActivityPubAdministrationTest extends TestCase {

	private function accountFixture(string $id): CommunicationAccount {
		return new CommunicationAccount($id, $id, '', new DateTimeImmutable('2024-01-01'), null, null, $id, '/v/' . $id);
	}

	private function actorFixture(string $id, bool $active, bool $retired = false): array {
		return ['local_id'=>$id,'object_key'=>$id,'handle'=>$id,'active'=>$active,'retired'=>$retired,'source_id'=>null,'revision_time'=>123];
	}

	private function administrationFixture(IActivityPubAccountService $accounts, IActivityPubRepository $repository, IStateStore $state, ILogger $logger): array {
		$config = $this->createMock(IConfiguration::class);
		$config->method('getString')->willReturn('https://local.example');
		$url = new ActivityPubUrl($config);
		$keys = $this->createMock(IActivityPubKeyService::class);
		$keys->method('getPublicKeyPem')->willReturnCallback(static fn($id) => $id === 'published' ? 'test-key' : '');
		$docs = new ActivityPubDocuments($url,$keys,$repository,$accounts);
		$publication = new ActivityPubPublicationService($accounts,$keys,$docs,$repository,$url,$state);
		$work = new ActivityPubWorkService($publication,$repository,$this->createMock(IActivityPubTransport::class),$state,$accounts,$docs,$logger);
		return [new ActivityPubDiagnostics($accounts,$keys,$repository,$url,$work,$docs,$logger),$publication,$work];
	}

	public function testInventoryIncludesEverySourceIdentityEvenWithoutLedgerAndShowsWithdrawal(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$source = ['published'=>$this->accountFixture('published'),'new_account'=>$this->accountFixture('new_account')];
		for ($i=0; $i<61; $i++) {
			$id = 'gallery_' . $i;
			$source[$id] = $this->accountFixture($id);
		}
		$catalog->method('getAccounts')->willReturn($source);
		$catalog->expects(self::never())->method('getPosts');
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('actorRecords')->willReturn([
			'published'=>$this->actorFixture('published',true),'withdrawn'=>$this->actorFixture('withdrawn',false)
		]);
		$repo->method('status')->willReturn(['followers'=>[['local_id'=>'published','total'=>2]],
			'publications'=>[['local_id'=>'published','active'=>1,'total'=>4]],'interactions'=>[],
			'deliveries'=>[['local_id'=>'published','kind'=>'Create','status'=>'delivered','total'=>3],
				['local_id'=>'published','kind'=>'Update','status'=>'retry','total'=>1]]]);
		[$diag] = $this->administrationFixture($catalog,$repo,$this->createMock(IStateStore::class),$this->createMock(ILogger::class));
		$rows = array_column($diag->queryInventory(),'id','id');
		self::assertCount(64,$rows);
		$byId = array_column($diag->queryInventory(),null,'id');
		self::assertSame('published',$byId['published']['status']);
		self::assertSame(3,$byId['published']['active_notes']);
		self::assertSame(3,$byId['published']['accepted']);
		self::assertSame(1,$byId['published']['pending']);
		self::assertSame('not_prepared',$byId['new_account']['status']);
		self::assertTrue($byId['withdrawn']['can_retire']);
		self::assertSame(['gallery_60'],array_column($diag->queryInventory(['search'=>'gallery_60','filters'=>['status'=>'not_prepared']]),'id'));
		self::assertCount(63,$diag->queryInventory(['filters'=>['source_released'=>'1']]));
	}

	public function testDiagnosticReportsUnavailableLoggerWithoutDiscardingSourceAndLedger(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccount')->willReturn($this->accountFixture('new_account'));
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('publication')->willReturn(null);
		$repo->method('accountDiagnostics')->willReturn(['followers'=>['total'=>0]]);
		$logger = $this->createMock(ILogger::class);
		$logger->method('getLogs')->willThrowException(new \RuntimeException('Remote logger unavailable.'));
		[$diag] = $this->administrationFixture($catalog,$repo,$this->createMock(IStateStore::class),$logger);
		$result = $diag->accountById('new_account');
		self::assertSame('not_prepared',$result['discovery']);
		self::assertSame(['followers'=>['total'=>0]],$result['ledger']);
		self::assertNull($result['recent_http']);
		self::assertSame(\RuntimeException::class,$result['recent_http_error']['exception']);
		self::assertArrayHasKey('http_error',$diag->logs());
	}

	public function testSelectedBatchRetainsBudgetAndDoesNotAdvanceAutomaticCursor(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccounts')->willReturn([]);
		$catalog->method('getAccount')->willReturn(null);
		$actors = [];
		for ($i=0; $i<30; $i++) {
			$id='retired_' . $i;
			$actors[$id]=$this->actorFixture($id,false,true);
		}
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('actorRecords')->willReturn($actors);
		$repo->method('publication')->willReturnCallback(static fn($id) => $actors[$id] ?? null);
		$repo->method('activeCounts')->willReturn(['actors'=>0,'posts'=>0]);
		$repo->expects(self::never())->method('transaction');
		$state = $this->createMock(IStateStore::class);
		$state->expects(self::never())->method('set');
		$state->expects(self::never())->method('delete');
		[, $publication] = $this->administrationFixture($catalog,$repo,$state,$this->createMock(ILogger::class));
		$result=$publication->synchronize(null,array_keys($actors));
		self::assertSame(25,$result['processed_accounts']);
		self::assertTrue($result['remaining']);
		self::assertSame(array_slice(array_keys($actors),25),$result['remaining_ids']);
	}

	public function testUnknownSelectionCannotStartLedgerMutation(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccounts')->willReturn([]);
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('actorRecords')->willReturn([]);
		$repo->expects(self::never())->method('transaction');
		[, $publication] = $this->administrationFixture($catalog,$repo,$this->createMock(IStateStore::class),$this->createMock(ILogger::class));
		$this->expectException(\InvalidArgumentException::class);
		$publication->synchronize(null,['unknown']);
	}

	public function testBulkRetirementRejectsStillReleasedActorBeforeAnyMutation(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->method('getAccounts')->willReturn(['published'=>$this->accountFixture('published')]);
		$row = $this->actorFixture('published',true);
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->method('actorRecords')->willReturn(['published'=>$row]);
		$repo->method('publication')->willReturn($row);
		$repo->expects(self::never())->method('transaction');
		[, $publication] = $this->administrationFixture($catalog,$repo,$this->createMock(IStateStore::class),$this->createMock(ILogger::class));
		$this->expectException(\RuntimeException::class);
		$publication->retireSelected(['published']);
	}
	public function testSelectedWorkUsesExistingPublicationLock(): void {
		$catalog = $this->createMock(IActivityPubAccountService::class);
		$catalog->expects(self::never())->method('getAccounts');
		$repo = $this->createMock(IActivityPubRepository::class);
		$repo->expects(self::never())->method('transaction');
		$state = $this->createMock(IStateStore::class);
		$state->expects(self::once())->method('setIfNotExists')->with('activitypub.jobs.lock',self::isType('string'),900)->willReturn(false);
		[, , $work] = $this->administrationFixture($catalog,$repo,$state,$this->createMock(ILogger::class));
		self::assertSame(['busy'=>true],$work->publishSelected(['gallery_a']));
	}

}
