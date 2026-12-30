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

use Base3\ActivityPub\Migration\ActivityPubMigration006Identity;
use Base3\ActivityPub\Migration\ActivityPubMigration007Backfill;
use Base3\ActivityPub\Migration\ActivityPubMigration008RevisionTime;
use Base3\ActivityPub\Migration\ActivityPubMigration009Hashtags;
use Base3\ActivityPub\Migration\ActivityPubMigration010FollowTransitions;
use Base3\ActivityPub\Migration\ActivityPubMigration011DeliveryDiagnostics;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\TestCase;

final class ActivityPubMigrationTest extends TestCase {

	public function testNewMigrationsAreAdditiveAndRepeatable(): void {
		$db=$this->createMock(IDatabase::class);
		$db->method('isError')->willReturn(false);
		$cols=[]; $indexes=[]; $commands=[];
		$db->method('multiQuery')->willReturnCallback(static function($sql) use (&$cols,&$indexes) {
			if (preg_match('/^SHOW COLUMNS FROM (\w+)$/',$sql,$m)) return array_map(static fn($name)=>['Field'=>$name],$cols[$m[1]]??[]);
			if (preg_match('/^SHOW INDEX FROM (\w+)$/',$sql,$m)) return array_map(static fn($name)=>['Key_name'=>$name],$indexes[$m[1]]??[]);
			self::fail('Unexpected schema query: '.$sql);
		});
		$db->method('nonQuery')->willReturnCallback(static function($sql) use (&$cols,&$indexes,&$commands): void {
			$commands[]=$sql;
			if (preg_match('/^ALTER TABLE (\w+) ADD COLUMN (\w+)/',$sql,$m)) $cols[$m[1]][]=$m[2];
			if (preg_match('/^ALTER TABLE (\w+) ADD (?:UNIQUE )?KEY (\w+)/',$sql,$m)) $indexes[$m[1]][]=$m[2];
			self::assertStringNotContainsString('DROP TABLE',$sql);
		});
		foreach ([new ActivityPubMigration006Identity($db),new ActivityPubMigration007Backfill($db),new ActivityPubMigration008RevisionTime($db),new ActivityPubMigration010FollowTransitions($db),new ActivityPubMigration011DeliveryDiagnostics($db)] as $migration) {
			$migration->up(); $once=count(array_filter($commands,static fn($s)=>str_starts_with($s,'ALTER TABLE')));
			$migration->up(); self::assertSame($once,count(array_filter($commands,static fn($s)=>str_starts_with($s,'ALTER TABLE'))));
		}
		self::assertContains('revision_time',$cols['base3_activitypub_publication']);
		self::assertContains('content_id',$cols['base3_activitypub_publication']);
		self::assertContains('backfill_pending',$cols['base3_activitypub_follow']);
		self::assertContains('actor_handle',$indexes['base3_activitypub_publication']);
		self::assertContains('follow_signed_at',$cols['base3_activitypub_receipt']);
		self::assertContains('follow_replay',$indexes['base3_activitypub_receipt']);
		self::assertContains('last_http_status',$cols['base3_activitypub_delivery']);
	}

	public function testHashtagIndexMigrationIsRepeatableAndAdditive(): void {
		$db=$this->createMock(IDatabase::class);
		$db->method('isError')->willReturn(false);
		$db->expects(self::exactly(2))->method('nonQuery')->willReturnCallback(static function($sql): void {
			self::assertStringContainsString('CREATE TABLE IF NOT EXISTS base3_activitypub_publication_tag',$sql);
			self::assertStringContainsString('PRIMARY KEY (tag_key,object_key)',$sql);
			self::assertStringContainsString('KEY tag_timeline (tag_key,published_at,object_key)',$sql);
			self::assertStringNotContainsString('DROP',$sql);
		});
		$db->method('multiQuery')->willReturnCallback(static fn($sql) => match($sql) {
			'SHOW COLUMNS FROM base3_activitypub_publication_tag' => [['Field'=>'tag_key'],['Field'=>'object_key'],['Field'=>'published_at']],
			'SHOW INDEX FROM base3_activitypub_publication_tag' => [['Key_name'=>'PRIMARY'],['Key_name'=>'occurrence'],['Key_name'=>'tag_timeline']],
			default => throw new \RuntimeException('Unexpected schema query: '.$sql)
		});
		$migration = new ActivityPubMigration009Hashtags($db);
		$migration->up();
		$migration->up();
	}

	public function testHashtagRepositoryUsesBoundedIndexAndClearsWithdrawnRows(): void {
		$db=$this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$writes=[];
		$db->expects(self::exactly(3))->method('nonQuery')->willReturnCallback(static function($sql) use (&$writes): void { $writes[]=$sql; });
		$db->expects(self::once())->method('multiQuery')->willReturnCallback(static function($sql) {
			self::assertStringContainsString("t.tag_key='ballet'",$sql);
			self::assertStringContainsString('p.active=1',$sql);
			self::assertStringContainsString('a.active=1 AND a.retired=0',$sql);
			self::assertStringContainsString("t.object_key<'alice.01'",$sql);
			self::assertStringContainsString('ORDER BY t.published_at DESC,t.object_key DESC LIMIT 21',$sql);
			return [];
		});
		$repo=new ActivityPubRepository($db);
		$repo->replacePublicationTags('alice.01',['ballet'],1760000000);
		$repo->replacePublicationTags('alice.01',[],0);
		self::assertStringContainsString("DELETE FROM base3_activitypub_publication_tag WHERE object_key='alice.01'",$writes[0]);
		self::assertStringContainsString("('ballet','alice.01',1760000000)",$writes[1]);
		self::assertSame($writes[0],$writes[2]);
		self::assertSame([],$repo->hashtagRows('ballet',1760000000,'alice.01',1000));
	}

	public function testInteractionAggregationDoesNotReadMessagesOrWriteData(): void {
		$db=$this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$db->expects(self::never())->method('nonQuery');
		$db->expects(self::exactly(2))->method('singleQuery')->willReturnCallback(static function($sql) {
			self::assertStringContainsString('p.content_id=',$sql);
			self::assertStringNotContainsString("'Message'",$sql);
			return ['total'=>'2'];
		});
		$db->expects(self::once())->method('multiQuery')->willReturnCallback(static function($sql) {
			self::assertStringContainsString("i.kind='Reply'",$sql);
			self::assertStringContainsString('LIMIT 100 OFFSET 0',$sql);
			return [['body'=>'test','remote_uri'=>'https://remote.example/actor','object_id'=>'https://remote.example/post','received_at'=>1]];
		});
		$summary=(new ActivityPubRepository($db))->contentInteractions('xrm:photo','https://local.example');
		self::assertSame(2,$summary['likes']);
		self::assertSame(2,$summary['replies']);
		self::assertCount(1,$summary['items']);
	}
	public function testSourceDeferralPreservesDeliveryAttemptBudget(): void {
		$db=$this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$db->expects(self::once())->method('nonQuery')->willReturnCallback(static function($sql): void {
			self::assertStringContainsString("status='retry'",$sql);
			self::assertStringContainsString("last_error='source_unavailable'",$sql);
			self::assertStringContainsString('last_http_status=NULL',$sql);
			self::assertStringContainsString('attempts=GREATEST(attempts-1,0)',$sql);
			self::assertStringNotContainsString("body=''",$sql);
			self::assertStringContainsString("WHERE id=42 AND lease='lease' AND status='sending'",$sql);
		});
		(new ActivityPubRepository($db))->complete(['id'=>42,'lease'=>'lease','attempts'=>8],'retry',null,'source_unavailable');
	}

}
