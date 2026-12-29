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

use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\CoreFoundation\State\Api\IStateStore;
use Throwable;

final class ActivityPubWorkService {

	public function __construct(
		private readonly ActivityPubPublicationService $publication,
		private readonly ActivityPubRepository $repository,
		private readonly IActivityPubTransport $transport,
		private readonly IStateStore $state
	) {}

	public function publish(): array {
		return $this->locked(fn() => $this->publication->synchronize());
	}

	public function deliver(): array {
		return $this->locked(function() {
			$result = ['delivered' => 0, 'retry' => 0, 'failed' => 0, 'cancelled' => 0];
			for ($i = 0; $i < 8; $i++) {
				$job = $this->repository->claim();
				if ($job === null) break;
				if (($job['kind'] !== 'Delete' && !$this->repository->isFollowing($job['local_id'], $job['remote_uri']))
					|| ($job['kind'] === 'Accept' && !$this->repository->hasFollowReference($job['local_id'], $job['remote_uri'], $job['reference_hash']))) {
					$disposition = 'cancelled';
				} else {
					try {
						$status = $this->transport->deliver($job['inbox'], $job['local_id'], $job['body']);
						$disposition = $status >= 200 && $status < 300 ? 'delivered'
							: (in_array($status, [408, 425, 429], true) || $status >= 500 ? 'retry' : 'failed');
					} catch (Throwable) { $disposition = 'retry'; }
				}
				if ($disposition === 'retry' && (int)$job['attempts'] >= 8) $disposition = 'failed';
				$this->repository->complete($job, $disposition);
				$result[$disposition]++;
			}
			$this->repository->cleanup();
			return $result;
		});
	}

	private function locked(callable $work): array {
		$key = 'activitypub.jobs.lock';
		$token = bin2hex(random_bytes(16));
		if (!$this->state->setIfNotExists($key, $token, 900)) return ['busy' => true];
		try { return $work(); }
		finally { if ($this->state->get($key) === $token) $this->state->delete($key); }
	}
}
