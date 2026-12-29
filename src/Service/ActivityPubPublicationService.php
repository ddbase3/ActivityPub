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
use RuntimeException;

/** Synchronizes delivery state, never an authoritative copy of provider content. */
final class ActivityPubPublicationService {

	public function __construct(
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubKeyService $keys,
		private readonly ActivityPubDocuments $documents,
		private readonly ActivityPubRepository $repository,
		private readonly ActivityPubUrl $url
	) {}

	public function synchronize(): array {
		$snapshot = [];
		// Complete and validate the provider snapshot before changing publication state.
		foreach ($this->accounts->getAccounts() as $account) {
			$local = $account->getId();
			$this->keys->ensureKeys($local);
			$snapshot[$local] = [$local, $this->documents->actor($account)];
			foreach ($this->accounts->getPosts($local) as $post) {
				if (count($snapshot) >= 5000) throw new RuntimeException('Publication snapshot exceeds bound.');
				$snapshot[$local . '.' . $post->getId()] = [$local, $this->documents->note($post)];
			}
		}
		$changed = 0;
		$withdrawn = 0;
		$old = $this->repository->publications();
		// Do not partially update if a provider attempted to reuse a withdrawn identity.
		foreach ($snapshot as $key => $entry) {
			if (isset($old[$key]) && !(bool)$old[$key]['active']) throw new RuntimeException('Withdrawn publication ID cannot be reused: ' . $key);
		}
		foreach ($snapshot as $key => [$local, $doc]) {
			$row = $old[$key] ?? null;
			if ($row !== null && !(bool)$row['active']) throw new RuntimeException('Withdrawn publication ID cannot be reused: ' . $key);
			$hash = hash('sha256', ActivityPubDocuments::json($doc));
			if ($row !== null && $row['fingerprint'] === $hash) continue;
			$revision = (int)($row['revision'] ?? 0) + 1;
			$this->repository->transaction(function() use ($key, $local, $doc, $hash, $revision, $row) {
				if ($row !== null || $doc['type'] === 'Note') {
					if (!$this->repository->lockActiveActor($local)) throw new RuntimeException('Actor is no longer active.');
				}
				$activity = $row === null && $doc['type'] === 'Note'
					? $this->documents->create($doc)
					: $this->change('Update', $doc['id'], $local, $revision, $doc);
				if ($row !== null || $doc['type'] === 'Note') {
					foreach ($this->repository->followers($local) as $follower) {
						$this->repository->enqueue($local, $follower['remote_uri'], $follower['inbox'], $activity, $key);
					}
				}
				$this->repository->markPublication($key, $local, $hash, $revision, true);
			});
			$changed++;
		}
		// Withdraw notes before their actors.
		uksort($old, static fn($a, $b) => (int)str_contains((string)$b, '.') <=> (int)str_contains((string)$a, '.'));
		foreach ($old as $key => $row) {
			if (!(bool)$row['active'] || isset($snapshot[$key])) continue;
			$local = $row['local_id'];
			$actor = $key === $local;
			$id = $actor ? $this->url->actor($local) : $this->url->object($local, explode('.', $key, 2)[1]);
			$revision = (int)$row['revision'] + 1;
			$this->repository->transaction(function() use ($key, $local, $id, $revision, $actor, $row) {
				if (!$this->repository->lockActiveActor($local)) throw new RuntimeException('Actor is no longer active.');
				$recipients = [];
				foreach (array_merge($this->repository->historicalRecipients($key), $this->repository->followers($local)) as $f) $recipients[$f['remote_uri']] = $f['inbox'];
				$this->repository->cancelPublications($key);
				$activity = $this->change('Delete', $id, $local, $revision, ['id' => $id, 'type' => 'Tombstone']);
				foreach ($recipients as $remote => $inbox) $this->repository->enqueue($local, $remote, $inbox, $activity, $key);
				$this->repository->markPublication($key, $local, $row['fingerprint'], $revision, false);
				if ($actor) $this->repository->removeLocalActor($local);
			});
			$withdrawn++;
		}
		return ['active' => count($snapshot), 'changed' => $changed, 'withdrawn' => $withdrawn];
	}

	private function change(string $type, string $id, string $local, int $revision, array $object): array {
		$actor = $this->url->actor($local);
		return ['@context' => ActivityPubDocuments::CONTEXT, 'id' => $id . '/' . strtolower($type) . '/' . $revision,
			'type' => $type, 'actor' => $actor, 'to' => [ActivityPubDocuments::PUBLIC], 'cc' => [$actor . '/followers'], 'object' => $object];
	}
}
