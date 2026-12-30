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
use Base3\CoreFoundation\Logger\Api\ILogger;
use Throwable;

final class ActivityPubWorkService {

	public function __construct(
		private readonly ActivityPubPublicationService $publication,
		private readonly IActivityPubRepository $repository,
		private readonly IActivityPubTransport $transport,
		private readonly IStateStore $state,
		private readonly IActivityPubAccountService $accounts,
		private readonly ActivityPubDocuments $documents,
		private readonly ILogger $logger
	) {}

	public function publish(?string $handle = null): array {
		return $this->locked('publish', fn() => $this->publication->synchronize($handle));
	}

	/** Reconcile explicit stable local IDs within the same publication lock and budget. */
	public function publishSelected(array $ids): array {
		return $this->locked('publish', fn() => $this->publication->synchronize(null, $ids));
	}

	public function retire(string $handle): array {
		return $this->locked('retire', fn() => $this->publication->retire($handle));
	}

	public function retireSelected(array $ids): array {
		return $this->locked('retire', fn() => $this->publication->retireSelected($ids));
	}

	public function deliver(): array {
		return $this->locked('deliver', function() {
			$result = ['delivered' => 0, 'retry' => 0, 'failed' => 0, 'cancelled' => 0];
			// A backfill is scheduled by the signed Follow, never by a public GET.
			// Failure must not prevent already queued Accept/Delete from being delivered.
			try { $this->backfill(); }
			catch (Throwable $e) { $result['backfill_error'] = self::failure($e); }
			for ($i = 0; $i < 8; $i++) {
				$job = $this->repository->claim();
				if ($job === null) break;
				$status = null;
				$reason = null;
				try {
					$eligible = $this->eligible($job);
				} catch (Throwable $e) {
					// No network request was attempted. Preserve the queued activity.
					$this->repository->complete($job, 'retry', null, 'source_unavailable');
					$result['retry']++;
					$this->log('warning', ['delivery_id'=>$job['id'] ?? null,'reason'=>'source_unavailable'] + self::failure($e));
					continue;
				}
				if (!$eligible) {
					$disposition = 'cancelled';
					$reason = 'no_longer_eligible';
				} else {
					try {
						$status = $this->transport->deliver($job['inbox'], $job['local_id'], $job['body']);
						$disposition = $status >= 200 && $status < 300 ? 'delivered'
							: (in_array($status, [408, 425, 429], true) || $status >= 500 ? 'retry' : 'failed');
						if ($disposition !== 'delivered') $reason = 'remote_http_error';
					} catch (Throwable $e) {
						$disposition = 'retry';
						$reason = 'transport_error';
						$this->log('warning', ['delivery_id'=>$job['id'] ?? null,'reason'=>$reason] + self::failure($e));
					}
				}
				if ($disposition === 'retry' && (int)$job['attempts'] >= 8) $disposition = 'failed';
				$this->repository->complete($job, $disposition, $status, $reason);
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

	/** Read operational markers without acquiring a work lease or starting jobs. */
	public function status(): array {
		$result = ['busy'=>$this->state->get('activitypub.jobs.lock') !== null];
		foreach (['publish','deliver','retire'] as $action) $result[$action] = $this->state->get('activitypub.jobs.' . $action . '.last');
		return $result;
	}

	private static function failure(Throwable $e): array {
		return ['exception'=>$e::class,'location'=>basename($e->getFile()) . ':' . $e->getLine()];
	}

	private function log(string $level, array $metadata): void {
		try { $this->logger->logLevel($level, ActivityPubDocuments::json($metadata), ['scope'=>'activitypub.jobs']); }
		catch (Throwable) { /* Observability must not invalidate committed work. */ }
	}

	private function locked(string $action, callable $work): array {
		$key = 'activitypub.jobs.lock';
		$token = bin2hex(random_bytes(16));
		if (!$this->state->setIfNotExists($key, $token, 900)) return ['busy' => true];
		$start = time();
		$marker = 'activitypub.jobs.' . $action . '.last';
		try {
			$this->state->set($marker, ['started_at'=>$start,'outcome'=>'running']);
			try {
				$result = $work();
				$outcome = isset($result['account_errors']) || isset($result['backfill_error']) || !empty($result['failed']) || !empty($result['retry']) ? 'attention' : 'finished';
			} catch (Throwable $e) {
				$result = ['error'=>'work_failed'] + self::failure($e);
				$outcome = 'failed';
			}
			$record = ['started_at'=>$start,'finished_at'=>time(),'outcome'=>$outcome,'result'=>$result];
			$this->state->set($marker, $record);
			$this->log($outcome === 'finished' ? 'info' : 'warning', ['action'=>$action] + $record);
			return $result;
		} finally { if ($this->state->get($key) === $token) $this->state->delete($key); }
	}
}
