<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Service;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\ActivityPub\Api\IActivityPubRepository;
use RuntimeException;
use Throwable;

/** Single owner of persistent federation state; never stores local profile or post content as authoritative records. */
final class ActivityPubRepository implements IActivityPubRepository {

	public function __construct(private readonly IDatabase $database) {}

	private function q(string $s): string { return "'" . $this->database->escape($s) . "'"; }
	private static function hash(string $s): string { return hash('sha256', $s); }

	private function write(string $sql): int {
		$this->database->nonQuery($sql);
		if ($this->database->isError()) throw new RuntimeException('ActivityPub database write failed.');
		return $this->database->affectedRows();
	}

	private function rows(string $sql): array {
		$rows = $this->database->multiQuery($sql);
		if ($this->database->isError()) throw new RuntimeException('ActivityPub database read failed.');
		return $rows;
	}

	private function one(string $sql): ?array {
		$row = $this->database->singleQuery($sql);
		if ($this->database->isError()) throw new RuntimeException('ActivityPub database read failed.');
		return $row;
	}

	public function transaction(callable $work): mixed {
		$this->database->connect();
		return $this->database->withConnectionScope(function() use ($work) {
			$this->database->beginTransaction();
			try {
				$result = $work();
				$this->database->commit();
				return $result;
			} catch (Throwable $e) {
				$this->database->rollback();
				throw $e;
			}
		});
	}

	// SHA2 returns the connection collation; receipt_key is explicitly ascii_bin.
	// Convert only the computed digest, preserving exact identity and the indexed column.
	private const FOLLOW_JOIN = " LEFT JOIN base3_activitypub_receipt r ON r.receipt_key=CONVERT(SHA2(CONCAT(f.remote_uri,CHAR(10),f.follow_id,CHAR(10),f.local_id),256) USING ascii) COLLATE ascii_bin";
	private const FOLLOW_TIME = 'COALESCE(r.follow_signed_at,0)';

	public function followers(string $local): array {
		return $this->rows("SELECT f.remote_uri,f.inbox,f.follow_id," . self::FOLLOW_TIME . " AS follow_signed_at FROM base3_activitypub_follow f" . self::FOLLOW_JOIN . " WHERE f.local_id=" . $this->q($local) . " ORDER BY f.remote_hash");
	}

	private function currentFollow(string $local, string $remote): ?array {
		return $this->one("SELECT f.follow_id," . self::FOLLOW_TIME . " AS follow_signed_at FROM base3_activitypub_follow f" . self::FOLLOW_JOIN . " WHERE f.local_id=" . $this->q($local) . " AND f.remote_hash=" . $this->q(self::hash($remote)));
	}

	public function isFollowing(string $local, string $remote): bool {
		return $this->one("SELECT remote_hash FROM base3_activitypub_follow WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote))) !== null;
	}

	/** Must be called in the same transaction as the activity side effects. */
	public function lockActiveActor(string $local, bool $allowPaused = false): bool {
		$row = $this->one("SELECT active,retired FROM base3_activitypub_publication WHERE object_key=" . $this->q($local) . " FOR UPDATE");
		return $row !== null && !(bool)($row['retired'] ?? false) && ($allowPaused || (bool)$row['active']);
	}

	public function hasFollowReference(string $local, string $remote, string $referenceHash): bool {
		$row = $this->currentFollow($local, $remote);
		if ($row === null) return false;
		$at = (int)$row['follow_signed_at'];
		// Pre-upgrade Create rows had no episode reference; only the unchanged legacy relation may send them.
		if ($at === 0 && hash_equals(self::hash(''), $referenceHash)) return true;
		return hash_equals(self::hash(ActivityPubDocuments::followReference($row['follow_id'], $at)), $referenceHash);
	}

	private function receiptKey(string $local, string $remote, string $activity): string {
		return self::hash($remote . "\n" . $activity . "\n" . $local);
	}

	public function recordReceipt(string $local, string $remote, string $activity, string $fingerprint): bool {
		$hash = $this->receiptKey($local, $remote, $activity);
		$nonce = bin2hex(random_bytes(16));
		$values = array_map(fn($v) => $this->q($v), [$hash, $local, self::hash($remote), self::hash($activity), $fingerprint, $nonce]);
		// NULL is reserved for pre-upgrade receipts whose signed Date was not stored.
		$this->write("INSERT INTO base3_activitypub_receipt (receipt_key,local_id,remote_hash,activity_hash,fingerprint,nonce,received_at,follow_signed_at) VALUES (" . implode(',', $values) . "," . time() . ",0) ON DUPLICATE KEY UPDATE receipt_key=receipt_key");
		$row = $this->one("SELECT fingerprint,nonce FROM base3_activitypub_receipt WHERE receipt_key=" . $this->q($hash) . " FOR UPDATE");
		if (!$row || $row['fingerprint'] !== $fingerprint) throw new ProtocolException(409, 'activity_identity_conflict');
		return $row['nonce'] === $nonce;
	}

	/**
	 * Only verified Follow/Undo transitions use ordered replay semantics. The actor row is
	 * locked and the immutable receipt checked before this method is called. No signed
	 * event older than or equal to an accepted transition may change the relationship.
	 */
	private function markFollowTransition(string $local, string $remote, string $activity, int $signedAt): bool {
		if ($signedAt <= 0) throw new RuntimeException('Invalid verified Follow timestamp.');
		$key = $this->receiptKey($local, $remote, $activity);
		$receipt = $this->one("SELECT follow_signed_at FROM base3_activitypub_receipt WHERE receipt_key=" . $this->q($key) . " FOR UPDATE");
		if ($receipt === null) throw new RuntimeException('Verified activity receipt is missing.');
		$scope = "local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote));
		$latest = $this->one("SELECT MAX(follow_signed_at) AS latest,MAX(CASE WHEN follow_signed_at IS NULL THEN received_at ELSE 0 END) AS legacy FROM base3_activitypub_receipt WHERE " . $scope);
		if ($signedAt <= (int)($latest['latest'] ?? 0)) return false;
		// For a reused pre-upgrade ID, wait beyond the last legacy receipt's possible signed-Date window.
		// Its exact signed time/type is not recoverable from the historical hash alone.
		if ($receipt['follow_signed_at'] === null && $signedAt <= (int)($latest['legacy'] ?? 0) + 300) return false;
		$this->write("UPDATE base3_activitypub_receipt SET follow_signed_at=$signedAt WHERE receipt_key=" . $this->q($key));
		return true;
	}

	private function cancelFollowDeliveries(string $local, string $remote): void {
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='',lease='' WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote)) . " AND (kind IN ('Accept','Create') OR (kind='Update' AND object_key<>local_id)) AND status IN ('pending','retry','sending')");
	}

	public function follow(string $local, string $remote, string $inbox, string $followId, int $signedAt): bool {
		$current = $this->currentFollow($local, $remote);
		if ($current !== null && $current['follow_id'] === $followId) return false;
		if (!$this->markFollowTransition($local, $remote, $followId, $signedAt)) return false;
		$this->cancelFollowDeliveries($local, $remote);
		$values = array_map(fn($v) => $this->q($v), [$local, self::hash($remote), $remote, $inbox, $followId]);
		$this->write("INSERT INTO base3_activitypub_follow (local_id,remote_hash,remote_uri,inbox,follow_id,backfill_pending,backfill_after,backfill_updated) VALUES (" . implode(',', $values) . ",1,''," . time() . ") ON DUPLICATE KEY UPDATE inbox=VALUES(inbox),follow_id=VALUES(follow_id),backfill_pending=1,backfill_after='',backfill_updated=VALUES(backfill_updated)");
		return true;
	}

	public function undoFollow(string $local, string $remote, string $followId, string $undoId, int $signedAt, bool $explicit = false): void {
		$current = $this->currentFollow($local, $remote);
		if ($current === null && !$explicit) return;
		if ($current !== null && $current['follow_id'] !== $followId) return;
		if (!$this->markFollowTransition($local, $remote, $undoId, $signedAt)) return;
		if ($current === null) return;
		$where = "local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote));
		$this->write("DELETE FROM base3_activitypub_follow WHERE " . $where . " AND follow_id=" . $this->q($followId));
		$this->cancelFollowDeliveries($local, $remote);
	}

	public function interaction(string $local, string $remote, string $activity, string $object, string $target, string $kind, string $body): void {
		$key = self::hash($local . "\n" . $remote . "\n" . $activity);
		$values = array_map(fn($v) => $this->q($v), [$key, $local, self::hash($remote), $remote, $activity, $object, $target, $kind, $body]);
		$this->write("INSERT INTO base3_activitypub_interaction (interaction_key,local_id,remote_hash,remote_uri,activity_id,object_id,target_uri,kind,body,received_at) VALUES (" . implode(',', $values) . "," . time() . ") ON DUPLICATE KEY UPDATE interaction_key=interaction_key");
	}

	public function undoLike(string $local, string $remote, string $original): void {
		$this->write("DELETE FROM base3_activitypub_interaction WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote)) . " AND activity_id=" . $this->q($original) . " AND kind='Like'");
	}

	public function deleteRemoteObject(string $local, string $remote, string $object): void {
		$this->write("DELETE FROM base3_activitypub_interaction WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote)) . " AND object_id=" . $this->q($object) . " AND kind IN ('Reply','Message')");
	}

	public function removeRemoteActor(string $local, string $remote): void {
		$where = "local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote));
		$this->write("DELETE FROM base3_activitypub_follow WHERE " . $where);
		$this->write("DELETE FROM base3_activitypub_interaction WHERE " . $where);
		$this->write("DELETE FROM base3_activitypub_delivery WHERE " . $where);
	}

	public function removeLocalActor(string $local): void {
		$where = "local_id=" . $this->q($local);
		$this->write("DELETE FROM base3_activitypub_follow WHERE " . $where);
		$this->write("DELETE FROM base3_activitypub_interaction WHERE " . $where);
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='' WHERE " . $where . " AND kind<>'Delete' AND status IN ('pending','retry','sending')");
	}

	private const PUBLICATION_COLUMNS = 'object_key,local_id,fingerprint,revision,active,source_id,content_id,handle,generation,retired,revision_time';

	/** Existing federation records, not a local content copy. */
	public function publications(?string $local = null, bool $activeOnly = false): array {
		$where = [];
		if ($local !== null) $where[] = "local_id=" . $this->q($local);
		if ($activeOnly) $where[] = "active=1";
		$result = [];
		foreach ($this->rows("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication" . ($where ? " WHERE " . implode(' AND ', $where) : "")) as $row) {
			$result[$row['object_key']] = $row;
		}
		return $result;
	}

	public function publication(string $key): ?array {
		return $this->one("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication WHERE object_key=" . $this->q($key));
	}

	public function actorByHandle(string $handle): ?array {
		return $this->one("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication WHERE handle=" . $this->q($handle));
	}

	public function actorIds(): array {
		return array_column($this->rows("SELECT local_id FROM base3_activitypub_publication WHERE source_id IS NULL AND active=1 ORDER BY local_id"), 'local_id');
	}

	public function actorRecords(): array {
		$result = [];
		foreach ($this->rows("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication WHERE source_id IS NULL ORDER BY local_id") as $row) {
			$result[$row['local_id']] = $row;
		}
		return $result;
	}

	public function activeCounts(): array {
		$row = $this->one("SELECT COUNT(CASE WHEN source_id IS NULL THEN 1 END) AS actors, COUNT(CASE WHEN source_id IS NOT NULL THEN 1 END) AS posts FROM base3_activitypub_publication WHERE active=1");
		return ['actors' => (int)($row['actors'] ?? 0), 'posts' => (int)($row['posts'] ?? 0)];
	}

	public function latestPublication(string $local, string $sourceId): ?array {
		return $this->one("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication WHERE local_id=" . $this->q($local)
			. " AND source_id=" . $this->q($sourceId) . " ORDER BY generation DESC LIMIT 1");
	}

	public function markPublication(string $key, string $local, string $hash, int $revision, bool $active,
		?string $sourceId = null, ?string $contentId = null, ?string $handle = null, int $generation = 1, int $revisionTime = 0): void {
		$revisionTime = $revisionTime > 0 ? $revisionTime : time();
		$nullable = fn(?string $s): string => $s === null ? 'NULL' : $this->q($s);
		$values = array_map(fn($v) => $this->q($v), [$key, $local, $hash]);
		// Never change an existing occurrence's identity or reassign a reserved handle.
		$this->write("INSERT INTO base3_activitypub_publication (object_key,local_id,fingerprint,revision,active,source_id,content_id,handle,generation,revision_time) VALUES (" .
			implode(',', $values) . "," . $revision . "," . (int)$active . "," . $nullable($sourceId) . "," . $nullable($contentId) . "," .
			$nullable($handle) . "," . $generation . "," . $revisionTime . ") ON DUPLICATE KEY UPDATE fingerprint=IF(object_key=VALUES(object_key),VALUES(fingerprint),fingerprint),revision=IF(object_key=VALUES(object_key),VALUES(revision),revision),active=IF(object_key=VALUES(object_key),VALUES(active),active),revision_time=IF(object_key=VALUES(object_key),VALUES(revision_time),revision_time),content_id=IF(object_key=VALUES(object_key) AND content_id IS NULL,VALUES(content_id),content_id)");
		$row = $this->publication($key);
		if (!$row || $row['local_id'] !== $local || $row['source_id'] !== $sourceId || $row['handle'] !== $handle ||
			$row['content_id'] !== $contentId || (int)$row['generation'] !== $generation || (bool)$row['retired'] ||
			$row['fingerprint'] !== $hash || (int)$row['revision'] !== $revision || (bool)$row['active'] !== $active || (int)$row['revision_time'] !== $revisionTime) {
			throw new RuntimeException('Conflicting federation publication identity.');
		}
	}

	public function replacePublicationTags(string $key, array $tags, int $publishedAt): void {
		if (!preg_match('/^[a-z0-9_]{1,64}\.[a-z0-9_]{1,64}$/D', $key) || ActivityPubHashtags::keys($tags) !== $tags) {
			throw new RuntimeException('Invalid publication hashtag index input.');
		}
		$this->write("DELETE FROM base3_activitypub_publication_tag WHERE object_key=" . $this->q($key));
		if (!$tags) return;
		$rows = [];
		foreach ($tags as $tag) $rows[] = '(' . $this->q($tag) . ',' . $this->q($key) . ',' . $publishedAt . ')';
		$this->write("INSERT INTO base3_activitypub_publication_tag (tag_key,object_key,published_at) VALUES " . implode(',', $rows));
	}

	public function hashtagRows(string $tag, ?int $beforeTime, string $beforeKey, int $limit): array {
		if (ActivityPubHashtags::key($tag) !== $tag ||
			($beforeTime === null ? $beforeKey !== '' : !preg_match('/^[a-z0-9_]{1,64}\.[a-z0-9_]{1,64}$/D',$beforeKey))) {
			throw new RuntimeException('Invalid publication hashtag cursor.');
		}
		$cursor = $beforeTime === null ? '' : " AND (t.published_at<" . $beforeTime .
			" OR (t.published_at=" . $beforeTime . " AND t.object_key<" . $this->q($beforeKey) . "))";
		return $this->rows("SELECT p.object_key,p.local_id,p.source_id,t.published_at FROM base3_activitypub_publication_tag t
			JOIN base3_activitypub_publication p ON p.object_key=t.object_key
			JOIN base3_activitypub_publication a ON a.object_key=p.local_id
			WHERE t.tag_key=" . $this->q($tag) .
			" AND p.active=1 AND p.source_id IS NOT NULL AND a.active=1 AND a.retired=0 AND a.source_id IS NULL" .
			$cursor . " ORDER BY t.published_at DESC,t.object_key DESC LIMIT " . max(1,min(21,$limit)));
	}

	public function retireActor(string $local): void {
		$this->write("UPDATE base3_activitypub_publication SET retired=1,revision=revision+1 WHERE object_key=" . $this->q($local) . " AND active=0 AND source_id IS NULL");
	}

	/** Cancel pending non-delete deliveries without destroying followers or signing identity. */
	public function pauseLocalActor(string $local): void {
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='' WHERE local_id=" . $this->q($local) . " AND kind<>'Delete' AND status IN ('pending','retry','sending')");
	}

	public function nextBackfill(): ?array {
		return $this->one("SELECT f.local_id,f.remote_uri,f.inbox,f.follow_id,f.backfill_after," . self::FOLLOW_TIME . " AS follow_signed_at FROM base3_activitypub_follow f" . self::FOLLOW_JOIN . " JOIN base3_activitypub_publication p ON p.object_key=f.local_id WHERE f.backfill_pending=1 AND p.active=1 ORDER BY f.backfill_updated,f.local_id,f.remote_hash LIMIT 1");
	}

	public function backfillRows(string $local, string $after, int $limit): array {
		return $this->rows("SELECT " . self::PUBLICATION_COLUMNS . " FROM base3_activitypub_publication WHERE local_id=" . $this->q($local) .
			" AND active=1 AND source_id IS NOT NULL AND object_key>" . $this->q($after) . " ORDER BY object_key LIMIT " . max(1,min(100,$limit)));
	}

	public function advanceBackfill(array $follow, string $after, bool $done): void {
		$this->write("UPDATE base3_activitypub_follow f" . self::FOLLOW_JOIN . " SET f.backfill_after=" . $this->q($after) . ",f.backfill_pending=" . (int)!$done .
			",f.backfill_updated=" . time() . " WHERE f.local_id=" . $this->q($follow['local_id']) .
			" AND f.remote_hash=" . $this->q(self::hash($follow['remote_uri'])) . " AND f.follow_id=" . $this->q($follow['follow_id']) .
			" AND " . self::FOLLOW_TIME . "=" . (int)($follow['follow_signed_at'] ?? 0));
	}

	/** Aggregate only public interactions by shared source identity, never direct messages. */
	public function contentInteractions(string $contentId, string $base, int $offset = 0): array {
		$join = " FROM base3_activitypub_interaction i JOIN base3_activitypub_publication p ON p.local_id=i.local_id AND i.target_uri=CONCAT(" .
			$this->q($base . '/ap/objects/') . ",p.object_key) WHERE p.content_id=" . $this->q($contentId);
		$likes = $this->one("SELECT COUNT(DISTINCT i.remote_hash) AS total" . $join . " AND i.kind='Like'");
		$replies = $this->one("SELECT COUNT(DISTINCT i.remote_hash,i.object_id) AS total" . $join . " AND i.kind='Reply'");
		// A reply to multiple gallery copies of one item is shown once; its latest stored revision wins.
		$items = $this->rows("SELECT i.remote_uri,i.object_id,i.body,i.received_at" . $join . " AND i.kind='Reply' AND NOT EXISTS (SELECT 1 FROM base3_activitypub_interaction j JOIN base3_activitypub_publication q ON q.local_id=j.local_id AND j.target_uri=CONCAT(" .
			$this->q($base . '/ap/objects/') . ",q.object_key) WHERE q.content_id=p.content_id AND j.kind='Reply' AND j.remote_hash=i.remote_hash AND j.object_id=i.object_id AND (j.received_at>i.received_at OR (j.received_at=i.received_at AND j.interaction_key>i.interaction_key))) ORDER BY i.received_at DESC,i.interaction_key LIMIT 100 OFFSET " . max(0,$offset));
		return ['content_id' => $contentId, 'likes' => (int)($likes['total'] ?? 0), 'replies' => (int)($replies['total'] ?? 0), 'items' => $items, 'offset' => $offset];
	}

	public function historicalRecipients(string $key): array {
		return $this->rows("SELECT DISTINCT remote_uri,inbox FROM base3_activitypub_delivery WHERE object_key=" . $this->q($key) . " AND kind IN ('Create','Update') AND (attempts>0 OR status='delivered')");
	}

	public function cancelPublications(string $key): void {
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='' WHERE object_key=" . $this->q($key) . " AND kind IN ('Create','Update') AND status IN ('pending','retry','sending')");
	}

	public function enqueue(string $local, string $remote, string $inbox, array $activity, string $key = '', string $reference = ''): void {
		// A new verified Follow can trigger one fresh Create delivery of each existing Note.
		// Keep the previous delivery rows for withdrawal provenance; unchanged Note/Create IDs remain idempotent remotely.
		$dedup = self::hash($activity['id'] . "\n" . $remote . ($activity['type'] === 'Create' && $reference !== '' ? "\n" . $reference : ''));
		// If never attempted, a cancelled historical delivery can be enqueued after a new Accept.
		$this->write("DELETE FROM base3_activitypub_delivery WHERE delivery_key=" . $this->q($dedup) . " AND status='cancelled' AND attempts=0");
		$values = array_map(fn($v) => $this->q($v), [$dedup, $local, self::hash($remote), $remote, $inbox, $key, $activity['type'], self::hash($reference), ActivityPubDocuments::json($activity), 'pending']);
		$now = time();
		$this->write("INSERT INTO base3_activitypub_delivery (delivery_key,local_id,remote_hash,remote_uri,inbox,object_key,kind,reference_hash,body,status,next_at,created_at) VALUES (" . implode(',', $values) . ",$now,$now) ON DUPLICATE KEY UPDATE delivery_key=delivery_key");
	}

	/** Claims up to one due job. A lease is recoverable after a crashed worker. */
	public function claim(): ?array {
		return $this->transaction(function() {
			$now = time();
			// Earlier unresolved deliveries to the same recipient must complete before a later revision.
			$row = $this->one("SELECT d.* FROM base3_activitypub_delivery d WHERE d.status IN ('pending','retry','sending') AND d.next_at<=$now
				AND NOT EXISTS (SELECT 1 FROM base3_activitypub_delivery earlier WHERE earlier.id<d.id AND earlier.local_id=d.local_id AND earlier.remote_hash=d.remote_hash AND earlier.status IN ('pending','retry','sending'))
				ORDER BY d.next_at,d.id LIMIT 1 FOR UPDATE");
			if (!$row) return null;
			$lease = bin2hex(random_bytes(16));
			$id = (int)$row['id'];
			$this->write("UPDATE base3_activitypub_delivery SET status='sending',lease=" . $this->q($lease) . ",attempts=attempts+1,last_attempt_at=$now,next_at=" . ($now+120) . " WHERE id=$id");
			$row['lease'] = $lease;
			$row['attempts'] = (int)$row['attempts'] + 1;
			return $row;
		});
	}

	public function complete(array $job, string $result, ?int $httpStatus = null, ?string $reason = null): void {
		if (!in_array($result, ['delivered','retry','failed','cancelled'], true) ||
			($httpStatus !== null && ($httpStatus < 100 || $httpStatus > 599)) ||
			($reason !== null && !preg_match('/^[a-z_]{1,48}$/D', $reason))) throw new RuntimeException('Invalid delivery disposition.');
		$localFailure = $result === 'retry' && $reason === 'source_unavailable';
		$attempts = (int)$job['attempts'];
		if ($result === 'retry' && !$localFailure && $attempts >= 8) $result = 'failed';
		$now = time();
		$next = $now + ($localFailure ? 30 : min(21600, 30 * (2 ** min($attempts, 12))));
		$body = $result === 'retry' || $result === 'failed' ? '' : ",body=''";
		$undoAttempt = $localFailure || $result === 'cancelled' ? ",attempts=GREATEST(attempts-1,0)" : "";
		$this->write("UPDATE base3_activitypub_delivery SET status=" . $this->q($result) . ",next_at=$next,lease='',last_result_at=$now,last_http_status=" .
			($httpStatus === null ? 'NULL' : (string)$httpStatus) . ",last_error=" . ($reason === null ? 'NULL' : $this->q($reason)) .
			$undoAttempt . $body . " WHERE id=" . (int)$job['id'] . " AND lease=" . $this->q($job['lease']) . " AND status='sending'");
	}

	public function accountDiagnostics(string $local): array {
		$id = $this->q($local);
		return [
			'publications' => $this->rows("SELECT object_key,source_id,active,revision,revision_time,retired FROM base3_activitypub_publication WHERE local_id=$id ORDER BY object_key LIMIT 100"),
			'publication_counts' => $this->rows("SELECT active,COUNT(*) AS total FROM base3_activitypub_publication WHERE local_id=$id GROUP BY active"),
			'followers' => $this->one("SELECT COUNT(*) AS total,COALESCE(SUM(backfill_pending),0) AS backfill_pending FROM base3_activitypub_follow WHERE local_id=$id"),
			'delivery_counts' => $this->rows("SELECT kind,status,COUNT(*) AS total FROM base3_activitypub_delivery WHERE local_id=$id GROUP BY kind,status"),
			'deliveries' => $this->rows("SELECT id,kind,object_key,status,attempts,created_at,next_at,last_attempt_at,last_result_at,last_http_status,last_error FROM base3_activitypub_delivery WHERE local_id=$id ORDER BY id DESC LIMIT 100")
		];
	}

	/** Remove expired message content; retain replay fingerprints and delivery provenance for withdrawal. */
	public function cleanup(): void {
		$cutoff = time() - 30 * 86400;
		$this->write("DELETE FROM base3_activitypub_interaction WHERE kind IN ('Reply','Message') AND received_at<$cutoff LIMIT 500");
		$this->write("UPDATE base3_activitypub_delivery SET body='' WHERE status='failed' AND created_at<$cutoff AND body<>'' LIMIT 500");
		$this->write("DELETE FROM base3_activitypub_delivery WHERE object_key='' AND status IN ('delivered','failed','cancelled') AND created_at<$cutoff LIMIT 500");
	}

	public function status(): array {
		return [
			'followers' => $this->rows("SELECT local_id,COUNT(*) AS total FROM base3_activitypub_follow GROUP BY local_id"),
			'interactions' => $this->rows("SELECT local_id,kind,COUNT(*) AS total FROM base3_activitypub_interaction GROUP BY local_id,kind"),
			'deliveries' => $this->rows("SELECT local_id,kind,status,COUNT(*) AS total FROM base3_activitypub_delivery GROUP BY local_id,kind,status"),
			'publications' => $this->rows("SELECT local_id,active,COUNT(*) AS total FROM base3_activitypub_publication GROUP BY local_id,active")
		];
	}

	public function messages(): array {
		return $this->rows("SELECT local_id,remote_uri,kind,body,received_at FROM base3_activitypub_interaction WHERE kind IN ('Reply','Message') ORDER BY received_at DESC LIMIT 50");
	}
}
