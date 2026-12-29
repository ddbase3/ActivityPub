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
use RuntimeException;
use Throwable;

/** Single owner of persistent federation state; never stores local profile or post content as authoritative records. */
final class ActivityPubRepository {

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

	public function followers(string $local): array {
		return $this->rows("SELECT remote_uri, inbox FROM base3_activitypub_follow WHERE local_id=" . $this->q($local) . " ORDER BY remote_hash");
	}

	public function isFollowing(string $local, string $remote): bool {
		return $this->one("SELECT remote_hash FROM base3_activitypub_follow WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote))) !== null;
	}

	/** Must be called in the same transaction as the activity side effects. */
	public function lockActiveActor(string $local): bool {
		$row = $this->one("SELECT active FROM base3_activitypub_publication WHERE object_key=" . $this->q($local) . " FOR UPDATE");
		return $row !== null && (bool)$row['active'];
	}

	public function hasFollowReference(string $local, string $remote, string $referenceHash): bool {
		$row = $this->one("SELECT follow_id FROM base3_activitypub_follow WHERE local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote)));
		return $row !== null && hash_equals($referenceHash, self::hash($row['follow_id']));
	}

	public function recordReceipt(string $local, string $remote, string $activity, string $fingerprint): bool {
		$hash = self::hash($remote . "\n" . $activity . "\n" . $local);
		$nonce = bin2hex(random_bytes(16));
		$values = array_map(fn($v) => $this->q($v), [$hash, $local, self::hash($remote), self::hash($activity), $fingerprint, $nonce]);
		$this->write("INSERT INTO base3_activitypub_receipt (receipt_key,local_id,remote_hash,activity_hash,fingerprint,nonce,received_at) VALUES (" . implode(',', $values) . "," . time() . ") ON DUPLICATE KEY UPDATE receipt_key=receipt_key");
		$row = $this->one("SELECT fingerprint,nonce FROM base3_activitypub_receipt WHERE receipt_key=" . $this->q($hash) . " FOR UPDATE");
		if (!$row || $row['fingerprint'] !== $fingerprint) throw new ProtocolException(409, 'activity_identity_conflict');
		return $row['nonce'] === $nonce;
	}

	public function follow(string $local, string $remote, string $inbox, string $followId): void {
		$values = array_map(fn($v) => $this->q($v), [$local, self::hash($remote), $remote, $inbox, $followId]);
		$this->write("INSERT INTO base3_activitypub_follow (local_id,remote_hash,remote_uri,inbox,follow_id) VALUES (" . implode(',', $values) . ") ON DUPLICATE KEY UPDATE inbox=VALUES(inbox),follow_id=VALUES(follow_id)");
	}

	public function undoFollow(string $local, string $remote, string $followId): void {
		$where = "local_id=" . $this->q($local) . " AND remote_hash=" . $this->q(self::hash($remote));
		$this->write("DELETE FROM base3_activitypub_follow WHERE " . $where . " AND follow_id=" . $this->q($followId));
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='' WHERE " . $where . " AND kind='Accept' AND reference_hash=" . $this->q(self::hash($followId)) . " AND status IN ('pending','retry')");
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

	public function publications(): array {
		$result = [];
		foreach ($this->rows("SELECT object_key,local_id,fingerprint,revision,active FROM base3_activitypub_publication") as $row) $result[$row['object_key']] = $row;
		return $result;
	}

	public function publication(string $key): ?array {
		return $this->one("SELECT object_key,local_id,fingerprint,revision,active FROM base3_activitypub_publication WHERE object_key=" . $this->q($key));
	}

	public function markPublication(string $key, string $local, string $hash, int $revision, bool $active): void {
		$values = array_map(fn($v) => $this->q($v), [$key, $local, $hash]);
		$this->write("INSERT INTO base3_activitypub_publication (object_key,local_id,fingerprint,revision,active) VALUES (" . implode(',', $values) . "," . $revision . "," . (int)$active . ") ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint),revision=VALUES(revision),active=VALUES(active)");
	}

	public function historicalRecipients(string $key): array {
		return $this->rows("SELECT DISTINCT remote_uri,inbox FROM base3_activitypub_delivery WHERE object_key=" . $this->q($key) . " AND kind IN ('Create','Update') AND (attempts>0 OR status='delivered')");
	}

	public function cancelPublications(string $key): void {
		$this->write("UPDATE base3_activitypub_delivery SET status='cancelled',body='' WHERE object_key=" . $this->q($key) . " AND kind IN ('Create','Update') AND status IN ('pending','retry','sending')");
	}

	public function enqueue(string $local, string $remote, string $inbox, array $activity, string $key = '', string $reference = ''): void {
		$dedup = self::hash($activity['id'] . "\n" . $remote);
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
			$this->write("UPDATE base3_activitypub_delivery SET status='sending',lease=" . $this->q($lease) . ",attempts=attempts+1,next_at=" . ($now+120) . " WHERE id=$id");
			$row['lease'] = $lease;
			$row['attempts'] = (int)$row['attempts'] + 1;
			return $row;
		});
	}

	public function complete(array $job, string $result): void {
		if (!in_array($result, ['delivered','retry','failed','cancelled'], true)) throw new RuntimeException('Invalid delivery disposition.');
		$attempts = (int)$job['attempts'];
		if ($result === 'retry' && $attempts >= 8) $result = 'failed';
		$next = time() + min(21600, 30 * (2 ** min($attempts, 12)));
		$body = $result === 'retry' || $result === 'failed' ? '' : ",body=''";
		$this->write("UPDATE base3_activitypub_delivery SET status=" . $this->q($result) . ",next_at=$next,lease=''" . ($result === 'cancelled' ? ",attempts=GREATEST(attempts-1,0)" : "") . $body . " WHERE id=" . (int)$job['id'] . " AND lease=" . $this->q($job['lease']) . " AND status='sending'");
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
