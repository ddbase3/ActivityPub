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

use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\CoreFoundation\State\Api\IStateStore;
use Throwable;

final class ActivityPubWorkService {

	public function __construct(
		private readonly ActivityPubPublicationService $publication,
		private readonly IActivityPubRepository $repository,
		private readonly IActivityPubTransport $transport,
		private readonly IStateStore $state,
		private readonly IActivityPubAccountService $accounts,
		private readonly ActivityPubDocuments $documents
	) {}

	public function publish(): array {
		return $this->locked(fn() => $this->publication->synchronize());
	}

	public function retire(string $handle): array {
		return $this->locked(fn() => $this->publication->retire($handle));
	}

	public function deliver(): array {
		return $this->locked(function() {
			$result = ['delivered' => 0, 'retry' => 0, 'failed' => 0, 'cancelled' => 0];
			// A backfill is scheduled by the signed Follow, never by a public GET.
			// Failure must not prevent already queued Accept/Delete from being delivered.
			try { $this->backfill(); }
			catch (Throwable) { $result['backfill_error'] = true; }
			for ($i = 0; $i < 8; $i++) {
				$job = $this->repository->claim();
				if ($job === null) break;
				try {
					if (!$this->eligible($job)) {
						$disposition = 'cancelled';
					} else {
						$status = $this->transport->deliver($job['inbox'], $job['local_id'], $job['body']);
						$disposition = $status >= 200 && $status < 300 ? 'delivered'
							: (in_array($status, [408, 425, 429], true) || $status >= 500 ? 'retry' : 'failed');
					}
				} catch (Throwable) {
					$disposition = 'retry';
				}
				if ($disposition === 'retry' && (int)$job['attempts'] >= 8) $disposition = 'failed';
				$this->repository->complete($job, $disposition);
				$result[$disposition]++;
			}
			$this->repository->cleanup();
			return $result;
		});
	}

	private function backfill(): void {
		$follow = $this->repository->nextBackfill();
		if ($follow === null) return;
		$local = $follow['local_id'];
		// If a gallery was revoked but the job has not reconciled it yet, wait.
		if ($this->accounts->getAccount($local) === null) {
			$this->repository->advanceBackfill($follow, $follow['backfill_after'], false);
			return;
		}
		$rows = $this->repository->backfillRows($local, $follow['backfill_after'], 20);
		$this->repository->transaction(function() use ($follow, $local, $rows) {
			$signedAt = (int)$follow['follow_signed_at'];
			$reference = ActivityPubDocuments::followReference($follow['follow_id'], $signedAt);
			if (!$this->repository->lockActiveActor($local) ||
				!$this->repository->hasFollowReference($local, $follow['remote_uri'], hash('sha256', $reference))) return;
			$after = $follow['backfill_after'];
			foreach ($rows as $row) {
				$post = $this->accounts->getPost($local, $row['source_id']);
				if ($post !== null) {
					$doc = $this->documents->note($post, explode('.', $row['object_key'], 2)[1], $row);
					$this->repository->enqueue($local, $follow['remote_uri'], $follow['inbox'], $this->documents->create($doc), $row['object_key'], ActivityPubDocuments::createReference($follow['follow_id'], $signedAt));
				}
				$after = $row['object_key'];
			}
			$this->repository->advanceBackfill($follow, $after, count($rows) < 20);
		});
	}

	/** Recheck current public release before sending queued Create/Update/Accept. */
	private function eligible(array $job): bool {
		if ($job['kind'] === 'Delete') return true;
		$local = $job['local_id'];
		$actor = $this->repository->publication($local);
		if (!$actor || (bool)$actor['retired']) return false;
		$account = $this->accounts->getAccount($local);
		if ($job['kind'] === 'Update' && $job['object_key'] === $local && !(bool)$actor['active']) {
			// The redacted pause update may be sent even after a recipient unfollowed.
			$body = json_decode($job['body'], true, 64, JSON_THROW_ON_ERROR);
			return isset($body['object']) && is_array($body['object']) &&
				hash_equals($actor['fingerprint'], hash('sha256', ActivityPubDocuments::json($body['object'])));
		}
		if ($account === null || !(bool)$actor['active'] || !$this->repository->isFollowing($local, $job['remote_uri'])) return false;
		if ($job['kind'] === 'Accept') return $job['reference_hash'] !== hash('sha256', '') &&
			$this->repository->hasFollowReference($local, $job['remote_uri'], $job['reference_hash']);
		if ($job['kind'] === 'Create' && !$this->repository->hasFollowReference($local, $job['remote_uri'], $job['reference_hash'])) return false;
		if ($job['object_key'] === $local) return true;
		$row = $this->repository->publication($job['object_key']);
		return $row !== null && (bool)$row['active'] && $row['source_id'] !== null && $this->accounts->getPost($local, $row['source_id']) !== null;
	}

	private function locked(callable $work): array {
		$key = 'activitypub.jobs.lock';
		$token = bin2hex(random_bytes(16));
		if (!$this->state->setIfNotExists($key, $token, 900)) return ['busy' => true];
		try { return $work(); }
		finally { if ($this->state->get($key) === $token) $this->state->delete($key); }
	}
}
