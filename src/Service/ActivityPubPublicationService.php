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

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;
use Base3\CoreFoundation\State\Api\IStateStore;
use RuntimeException;

/** Synchronizes the existing federation ledger in bounded, restartable account batches. */
final class ActivityPubPublicationService {

	private const CURSOR = 'activitypub.publication.cursor';
	private const ACCOUNT_LIMIT = 25;
	private const CHANGE_LIMIT = 200;

	public function __construct(
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubKeyService $keys,
		private readonly ActivityPubDocuments $documents,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly IStateStore $state
	) {}

	public function synchronize(): array {
		// Enumeration must complete successfully before considering any absent actor.
		$accounts = $this->accounts->getAccounts();
		$ids = array_values(array_unique(array_merge(array_keys($accounts), $this->repository->actorIds())));
		sort($ids, SORT_STRING);
		$cursor = (string)$this->state->get(self::CURSOR, '');
		// Give source withdrawals priority even when the ordinary sweep cursor has passed them.
		$missing = array_values(array_filter($ids, static fn($id) => !isset($accounts[$id])));
		$remaining = array_values(array_unique(array_merge($missing, array_filter($ids, static fn($id) => strcmp($id, $cursor) > 0))));
		$changed = 0;
		$withdrawn = 0;
		$processed = 0;
		$deadline = microtime(true) + 25;
		$complete = true;
		foreach ($remaining as $local) {
			if ($processed >= self::ACCOUNT_LIMIT || $changed + $withdrawn >= self::CHANGE_LIMIT || microtime(true) >= $deadline) {
				$complete = false;
				break;
			}
			// Recheck the candidate against the current source, not a persisted list.
			$account = $this->accounts->getAccount($local);
			if (!$this->synchronizeAccount($local, $account, $changed, $withdrawn, $deadline)) {
				$complete = false;
				break;
			}
			$processed++;
			// Prioritized missing actors do not skip earlier accounts in the normal sweep.
			if (!in_array($local, $missing, true)) $this->state->set(self::CURSOR, $local);
		}
		if ($complete) $this->state->delete(self::CURSOR);
		$counts = $this->repository->activeCounts();
		return ['active' => $counts['actors'] + $counts['posts'], 'changed' => $changed, 'withdrawn' => $withdrawn,
			'processed_accounts' => $processed, 'remaining' => !$complete];
	}

	private function synchronizeAccount(string $local, ?ICommunicationAccount $account, int &$changed, int &$withdrawn, float $deadline): bool {
		$actor = $this->repository->publication($local);
		if ($actor && (bool)$actor['retired']) {
			// A permanent deletion can never be undone by editing a source tag.
			return true;
		}
		// Get a complete account-scoped source snapshot before any missing item is withdrawn.
		$posts = $account === null ? [] : $this->accounts->getPosts($local);
		$active = [];
		foreach ($this->repository->publications($local, true) as $row) {
			if ($row['source_id'] === null) continue;
			if (isset($active[$row['source_id']])) throw new RuntimeException('Multiple active occurrences of one source publication.');
			$active[$row['source_id']] = $row;
		}
		if ($account !== null) {
			$this->keys->ensureKeys($local);
			$handle = $actor['handle'] ?? $this->reserveHandle($account);
			$doc = $this->documents->actor($account, $handle);
			$hash = $this->fingerprint($doc);
			if (!$actor || !(bool)$actor['active'] || $actor['fingerprint'] !== $hash) {
				$revision = (int)($actor['revision'] ?? 0) + 1;
				$instant = max(time(), (int)($actor['revision_time'] ?? 0) + 1);
				$this->repository->transaction(function() use ($local, $actor, $handle, $doc, $hash, $revision, $instant) {
					if ($actor !== null && !$this->repository->lockActiveActor($local, true)) throw new RuntimeException('Actor identity unavailable.');
					$this->repository->markPublication($local, $local, $hash, $revision, true, null, null, $handle, 1, $instant);
					if ($actor !== null) {
						$wire = $this->documents->withRevision($doc, $revision, $instant);
						$update = $this->change('Update', $doc['id'], $local, $revision, $wire);
						foreach ($this->repository->followers($local) as $follower) {
							if (!(bool)$actor['active']) {
								// An Accept cancelled while paused can be delivered after resuming.
								$signedAt = (int)$follower['follow_signed_at'];
								$accept = $this->documents->accept($local, $follower['remote_uri'], $follower['follow_id'], $signedAt);
								$this->repository->enqueue($local, $follower['remote_uri'], $follower['inbox'], $accept, '', ActivityPubDocuments::followReference($follower['follow_id'], $signedAt));
							}
							$this->repository->enqueue($local, $follower['remote_uri'], $follower['inbox'], $update, $local);
						}
					}
				});
				$changed++;
			}
		}
		// Withdraw missing posts first, without equating a partial page or exception with absence.
		foreach ($active as $source => $row) {
			if (isset($posts[$source])) continue;
			if ($this->outOfBudget($changed, $withdrawn, $deadline)) return false;
			$this->withdrawNote($row);
			$withdrawn++;
		}
		if ($account === null) {
			if ($actor !== null && (bool)$actor['active']) {
				if ($this->outOfBudget($changed, $withdrawn, $deadline)) return false;
				$this->pause($actor);
				$withdrawn++;
			}
			return true;
		}
		foreach ($posts as $post) {
			$source = $post->getId();
			$row = $active[$source] ?? null;
			$generation = 1;
			if ($row === null) {
				$latest = $this->repository->latestPublication($local, $source);
				if ($latest !== null) {
					if ((bool)$latest['active']) throw new RuntimeException('Inconsistent active occurrence.');
					$generation = (int)$latest['generation'] + 1;
					if ($latest['content_id'] !== null && $latest['content_id'] !== $post->getContentId()) throw new RuntimeException('A source identifier was reassigned.');
				}
				$occurrence = $this->occurrenceId($local, $source, $generation);
				$key = $local . '.' . $occurrence;
			} else {
				$generation = (int)$row['generation'];
				$key = $row['object_key'];
				$occurrence = explode('.', $key, 2)[1];
				if ($row['content_id'] !== null && $row['content_id'] !== $post->getContentId()) throw new RuntimeException('A source identifier was reassigned.');
			}
			$doc = $this->documents->note($post, $occurrence);
			$hash = $this->fingerprint($doc);
			if ($row !== null && $row['fingerprint'] === $hash && $row['content_id'] === $post->getContentId()) continue;
			if ($this->outOfBudget($changed, $withdrawn, $deadline)) return false;
			$this->publishNote($post, $row, $key, $generation, $doc, $hash);
			$changed++;
		}
		return true;
	}

	private function outOfBudget(int $changed, int $withdrawn, float $deadline): bool {
		return $changed + $withdrawn >= self::CHANGE_LIMIT || ($changed + $withdrawn > 0 && microtime(true) >= $deadline);
	}

	private function occurrenceId(string $local, string $source, int $generation): string {
		if ($generation === 1) return $source;
		// First-generation IDs (including the previously deployed demo) remain unchanged.
		// Reserve the full hash for a subsequent occurrence; the ledger rejects collisions.
		return hash('sha256', $local . "\n" . $source . "\n" . $generation);
	}

	private function reserveHandle(ICommunicationAccount $account): string {
		$handle = $account->getPreferredUsername();
		$row = $this->repository->actorByHandle($handle);
		if ($row === null || $row['local_id'] === $account->getId()) return $handle;
		$handle = substr($handle, 0, 47) . '_' . substr(hash('sha256', $account->getId()), 0, 16);
		$row = $this->repository->actorByHandle($handle);
		if ($row !== null && $row['local_id'] !== $account->getId()) throw new RuntimeException('Unable to reserve public handle.');
		return $handle;
	}

	private function publishNote(ICommunicationPublishedPost $post, ?array $row, string $key, int $generation, array $doc, string $hash): void {
		$local = $post->getAccountId();
		$revision = (int)($row['revision'] ?? 0) + 1;
		$instant = max(time(), (int)($row['revision_time'] ?? 0) + 1);
		$this->repository->transaction(function() use ($post, $row, $key, $generation, $doc, $hash, $local, $revision, $instant) {
			if (!$this->repository->lockActiveActor($local)) throw new RuntimeException('Actor is no longer active.');
			$this->repository->markPublication($key, $local, $hash, $revision, true, $post->getId(), $post->getContentId(), null, $generation, $instant);
			$this->repository->replacePublicationTags($key, ActivityPubHashtags::keys($post->getPost()->getTags()), $post->getPublishedAt()->getTimestamp());
			$wire = $this->documents->withRevision($doc,$revision,$instant);
			$activity = $row === null ? $this->documents->create($wire) : $this->change('Update', $wire['id'], $local, $revision, $wire);
			foreach ($this->repository->followers($local) as $follower) {
				$reference = $activity['type'] === 'Create' ? ActivityPubDocuments::createReference($follower['follow_id'], (int)$follower['follow_signed_at']) : '';
				$this->repository->enqueue($local, $follower['remote_uri'], $follower['inbox'], $activity, $key, $reference);
			}
		});
	}

	private function withdrawNote(array $row): void {
		$key = $row['object_key'];
		$local = $row['local_id'];
		$id = $this->url->object($local, explode('.', $key, 2)[1]);
		$revision = (int)$row['revision'] + 1;
		$this->repository->transaction(function() use ($row, $key, $local, $id, $revision) {
			if (!$this->repository->lockActiveActor($local, true)) throw new RuntimeException('Actor identity unavailable.');
			$recipients = [];
			foreach (array_merge($this->repository->historicalRecipients($key), $this->repository->followers($local)) as $f) $recipients[$f['remote_uri']] = $f['inbox'];
			$this->repository->cancelPublications($key);
			$activity = $this->change('Delete', $id, $local, $revision, ['id' => $id, 'type' => 'Tombstone']);
			foreach ($recipients as $remote => $inbox) $this->repository->enqueue($local, $remote, $inbox, $activity, $key);
			$this->repository->markPublication($key, $local, $row['fingerprint'], $revision, false, $row['source_id'], $row['content_id'], null, (int)$row['generation']);
			$this->repository->replacePublicationTags($key, [], 0);
		});
	}

	private function pause(array $row): void {
		$local = $row['local_id'];
		$doc = $this->documents->pausedActor($local, $row['handle']);
		$revision = (int)$row['revision'] + 1;
		$this->repository->transaction(function() use ($row, $local, $doc, $revision) {
			if (!$this->repository->lockActiveActor($local)) throw new RuntimeException('Actor is no longer active.');
			$this->repository->pauseLocalActor($local);
			$update = $this->change('Update', $doc['id'], $local, $revision, $doc);
			$recipients = [];
			foreach (array_merge($this->repository->historicalRecipients($local), $this->repository->followers($local)) as $f) $recipients[$f['remote_uri']] = $f['inbox'];
			foreach ($recipients as $remote => $inbox) $this->repository->enqueue($local, $remote, $inbox, $update, $local);
			$this->repository->markPublication($local, $local, $this->fingerprint($doc), $revision, false, null, null, $row['handle'], 1, max(time(), (int)($row['revision_time'] ?? 0) + 1));
		});
	}

	/** Explicit irreversible retirement; never called as a result of a source tag change. */
	public function retire(string $handle): array {
		$row = $this->repository->actorByHandle($handle);
		if (!$row) throw new RuntimeException('Unknown account handle.');
		if ((bool)$row['retired']) return ['retired' => true, 'account' => $handle];
		$local = $row['local_id'];
		if ((bool)$row['active'] || $this->accounts->getAccount($local) !== null || $this->repository->publications($local, true)) {
			throw new RuntimeException('Remove the source release and complete synchronization before retirement.');
		}
		$this->repository->transaction(function() use ($row, $local) {
			if (!$this->repository->lockActiveActor($local, true)) throw new RuntimeException('Actor identity unavailable.');
			$id = $this->url->actor($local);
			$recipients = [];
			foreach (array_merge($this->repository->historicalRecipients($local), $this->repository->followers($local)) as $f) $recipients[$f['remote_uri']] = $f['inbox'];
			$delete = $this->change('Delete', $id, $local, (int)$row['revision'] + 1, ['id' => $id, 'type' => 'Tombstone']);
			$this->repository->removeLocalActor($local);
			foreach ($recipients as $remote => $inbox) $this->repository->enqueue($local, $remote, $inbox, $delete, $local);
			$this->repository->retireActor($local);
		});
		return ['retired' => true, 'account' => $handle];
	}

	private function fingerprint(array $doc): string {
		return hash('sha256', ActivityPubDocuments::json($doc));
	}

	private function change(string $type, string $id, string $local, int $revision, array $object): array {
		$actor = $this->url->actor($local);
		return ['@context' => $object['@context'] ?? ActivityPubDocuments::CONTEXT, 'id' => $id . '/' . strtolower($type) . '/' . $revision,
			'type' => $type, 'actor' => $actor, 'to' => [ActivityPubDocuments::PUBLIC], 'cc' => [$actor . '/followers'], 'object' => $object];
	}
}
