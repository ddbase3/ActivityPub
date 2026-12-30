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

use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ProtocolException;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\TestCase;

final class ActivityPubFollowLifecycleTest extends TestCase {

	/** Verify the shared SQL expression without changing a live database or requiring a second database. */
	public function testFollowReceiptJoinUsesExactReceiptKeyCollation(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$remote = 'https://remote.example/users/bob';
		$follow = [
			'local_id'=>'alice', 'remote_uri'=>$remote, 'inbox'=>$remote.'/inbox',
			'follow_id'=>$remote.'#follow', 'follow_signed_at'=>1501, 'backfill_after'=>''
		];
		// All repository operations must compare the computed digest in the actual
		// receipt key's character set and binary collation, not the connection's.
		$join = 'r.receipt_key=CONVERT(SHA2(CONCAT(f.remote_uri,CHAR(10),f.follow_id,CHAR(10),f.local_id),256) USING ascii) COLLATE ascii_bin';
		$db->expects(self::once())->method('multiQuery')->willReturnCallback(static function($sql) use ($join,$follow) {
			self::assertStringContainsString($join,$sql);
			return [$follow];
		});
		$db->expects(self::exactly(2))->method('singleQuery')->willReturnCallback(static function($sql) use ($join,$follow) {
			self::assertStringContainsString($join,$sql);
			return $follow;
		});
		$db->expects(self::once())->method('nonQuery')->willReturnCallback(static function($sql) use ($join): void {
			self::assertStringContainsString($join,$sql);
			self::assertStringContainsString('COALESCE(r.follow_signed_at,0)=1501',$sql);
		});
		$repo = new ActivityPubRepository($db);
		self::assertSame([$follow],$repo->followers('alice'));
		self::assertTrue($repo->hasFollowReference('alice',$remote,hash('sha256',ActivityPubDocuments::followReference($follow['follow_id'],1501))));
		self::assertSame($follow,$repo->nextBackfill());
		$repo->advanceBackfill($follow,'alice.01',true);
	}

	public function testRepeatedFollowAndUndoAreOrderedByVerifiedDateUsingExistingReceipts(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$remote = 'https://remote.example/users/bob';
		$follow = $remote . '#follow';
		$undo = $remote . '#undo';
		$key = static fn($id) => hash('sha256',$remote . "\n" . $id . "\nalice");
		$legacyFollow = $key($follow);
		$legacyUndo = $key($undo);
		$current = null;
		$dates = [$legacyFollow=>null,$legacyUndo=>null];
		$latest = 0;
		$legacy = 1200;
		$writes = [];
		// Supply the repository with results from the existing receipt and follow rows.
		// No second database, external network or production data is used.
		$db->method('singleQuery')->willReturnCallback(static function($sql) use (&$current,&$dates,&$latest,&$legacy) {
			if (str_starts_with($sql,'SELECT f.follow_id,')) return $current;
			if (str_starts_with($sql,'SELECT MAX(follow_signed_at)')) return ['latest'=>$latest,'legacy'=>$legacy];
			if (preg_match("/^SELECT follow_signed_at FROM base3_activitypub_receipt WHERE receipt_key='([a-f0-9]{64})' FOR UPDATE$/",$sql,$m)) {
				return array_key_exists($m[1],$dates) ? ['follow_signed_at'=>$dates[$m[1]]] : null;
			}
			self::fail('Unexpected repository read: '.$sql);
		});
		$db->method('nonQuery')->willReturnCallback(static function($sql) use (&$writes): void { $writes[] = $sql; });
		$repo = new ActivityPubRepository($db);
		// Legacy exact replays within the old signature window cannot reconstruct missing relations.
		self::assertFalse($repo->follow('alice',$remote,$remote.'/inbox',$follow,1500));
		self::assertSame([],$writes);
		// Reusing the same signed activity ID after the legacy window is a legitimate new Follow.
		self::assertTrue($repo->follow('alice',$remote,$remote.'/inbox',$follow,1501));
		self::assertCount(3,$writes);
		self::assertStringContainsString("SET follow_signed_at=1501 WHERE receipt_key='$legacyFollow'",$writes[0]);
		self::assertStringContainsString("status IN ('pending','retry','sending')",$writes[1]);
		self::assertStringContainsString("backfill_pending=1,backfill_after=''",$writes[2]);
		$current = ['follow_id'=>$follow,'follow_signed_at'=>1501];
		$dates[$legacyFollow] = $latest = 1501;
		$reference1 = hash('sha256',ActivityPubDocuments::followReference($follow,1501));
		self::assertTrue($repo->hasFollowReference('alice',$remote,$reference1));
		self::assertFalse($repo->hasFollowReference('alice',$remote,hash('sha256','')));
		self::assertFalse($repo->follow('alice',$remote,$remote.'/inbox',$follow,1502));
		$repo->undoFollow('alice',$remote,$follow,$undo,1500,true);
		$repo->undoFollow('alice',$remote,$follow,$undo,1501,true);
		$repo->undoFollow('alice',$remote,$remote.'#another-follow',$undo,1502,true);
		self::assertCount(3,$writes);
		$repo->undoFollow('alice',$remote,$follow,$undo,1502,true);
		self::assertCount(6,$writes);
		self::assertStringContainsString("SET follow_signed_at=1502 WHERE receipt_key='$legacyUndo'",$writes[3]);
		self::assertStringContainsString("DELETE FROM base3_activitypub_follow",$writes[4]);
		$current = null;
		$dates[$legacyUndo] = $latest = 1502;
		self::assertFalse($repo->hasFollowReference('alice',$remote,$reference1));
		self::assertFalse($repo->follow('alice',$remote,$remote.'/inbox',$follow,1501));
		self::assertCount(6,$writes);
		self::assertTrue($repo->follow('alice',$remote,$remote.'/inbox',$follow,1503));
		$current = ['follow_id'=>$follow,'follow_signed_at'=>1503];
		$dates[$legacyFollow] = $latest = 1503;
		self::assertCount(9,$writes);
		self::assertFalse($repo->hasFollowReference('alice',$remote,$reference1));
		self::assertTrue($repo->hasFollowReference('alice',$remote,hash('sha256',ActivityPubDocuments::followReference($follow,1503))));
		$repo->undoFollow('alice',$remote,$follow,$undo,1502,true);
		self::assertCount(9,$writes);
		$repo->undoFollow('alice',$remote,$follow,$undo,1504,true);
		self::assertCount(12,$writes);
		self::assertStringContainsString("SET follow_signed_at=1504 WHERE receipt_key='$legacyUndo'",$writes[9]);
	}

	public function testCreateDeliveryKeysChangeOnlyForANewFollowEpisode(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$insertions = [];
		$db->method('nonQuery')->willReturnCallback(static function($sql) use (&$insertions): void {
			if (str_starts_with($sql,'INSERT INTO base3_activitypub_delivery')) {
				self::assertSame(1,preg_match("/VALUES \('([a-f0-9]{64})',/",$sql,$m));
				$insertions[] = $m[1];
			}
		});
		$repo = new ActivityPubRepository($db);
		$remote = 'https://remote.example/users/bob';
		$follow = $remote . '#follow';
		$note = 'https://local.example/ap/objects/alice.01';
		$activity = ['id'=>$note.'/activity','type'=>'Create','object'=>['id'=>$note]];
		foreach ([0,1501,1501,1503] as $at) $repo->enqueue('alice',$remote,$remote.'/inbox',$activity,'alice.01',ActivityPubDocuments::createReference($follow,$at));
		self::assertCount(4,$insertions);
		self::assertSame(hash('sha256',$activity['id']."\n".$remote),$insertions[0]);
		self::assertNotSame($insertions[0],$insertions[1]);
		self::assertSame($insertions[1],$insertions[2]);
		self::assertNotSame($insertions[2],$insertions[3]);
		$activity['type']='Update';
		$repo->enqueue('alice',$remote,$remote.'/inbox',$activity,'alice.01',ActivityPubDocuments::followReference($follow,1503));
		self::assertSame($insertions[0],$insertions[4]);
	}

	public function testReceiptFingerprintConflictStillFailsClosed(): void {
		$db = $this->createMock(IDatabase::class);
		$db->method('escape')->willReturnArgument(0);
		$db->method('isError')->willReturn(false);
		$db->expects(self::once())->method('nonQuery');
		$db->expects(self::once())->method('singleQuery')->willReturn(['fingerprint'=>str_repeat('a',64),'nonce'=>str_repeat('b',32)]);
		$this->expectException(ProtocolException::class);
		(new ActivityPubRepository($db))->recordReceipt('alice','https://remote.example/users/bob','https://remote.example/users/bob#follow',str_repeat('c',64));
	}
}
