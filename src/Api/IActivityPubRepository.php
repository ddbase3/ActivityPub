<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Api;

/** Persistence boundary of the single ActivityPub repository. Read failures throw; writes are scoped to the owning federation records and never modify source content. */
interface IActivityPubRepository {

	/** Run callback in one database transaction; rollback on failure. @throws \RuntimeException On invalid state or database failure. */
	public function transaction(callable $work): mixed;

	/**
	 * List current verified followers for one account, with their current Follow reference.
	 * @param string $local Local actor ID.
	 * @return array Rows with remote_uri, inbox, follow_id and follow_signed_at (epoch seconds, zero for legacy).
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function followers(string $local): array;

	/** Check the exact local/remote relationship. @throws \RuntimeException On invalid state or database failure. */
	public function isFollowing(string $local, string $remote): bool;

	/** Lock the actor row inside a transaction; optionally permit pause for undo/delete. @throws \RuntimeException On invalid state or database failure. */
	public function lockActiveActor(string $local, bool $allowPaused = false): bool;

	/** Check the active Follow episode's reference hash (includes the verified transition instant for new relations). @throws \RuntimeException On invalid state or database failure. */
	public function hasFollowReference(string $local, string $remote, string $referenceHash): bool;

	/** Record signed activity receipt once; conflicting replay throws. @throws \RuntimeException On invalid state or database failure. */
	public function recordReceipt(string $local, string $remote, string $activity, string $fingerprint): bool;

	/**
	 * Apply a verified Follow transition after recordReceipt() in the same actor-locked transaction.
	 * @param string $local Local actor ID.
	 * @param string $remote Verified remote actor URI.
	 * @param string $inbox Verified remote inbox URI.
	 * @param string $followId Immutable remote activity ID, which some senders reuse after Undo.
	 * @param int $signedAt Verified HTTP Date epoch seconds, not a payload timestamp.
	 * @return bool True only for a newly accepted relationship episode; schedules bounded backfill.
	 * Same-state duplicates and stale/equal timestamps do not change state or enqueue work.
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function follow(string $local, string $remote, string $inbox, string $followId, int $signedAt): bool;

	/**
	 * Apply a verified Undo of a Follow after recordReceipt() in the same actor-locked transaction.
	 * @param string $local Local actor ID.
	 * @param string $remote Verified remote actor URI.
	 * @param string $followId Referenced original Follow ID.
	 * @param string $undoId Verified Undo activity ID.
	 * @param int $signedAt Verified HTTP Date epoch seconds.
	 * @param bool $explicit Whether the signed embedded object is a Follow to this actor.
	 * @return void Removes only the matching active relation; an explicit newer Undo can also order an absent relation.
	 * A stale/equal timestamp or a mismatched active Follow cannot revoke a newer relation.
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function undoFollow(string $local, string $remote, string $followId, string $undoId, int $signedAt, bool $explicit = false): void;

	/** Persist one verified interaction with its original activity identity. @throws \RuntimeException On invalid state or database failure. */
	public function interaction(string $local, string $remote, string $activity, string $object, string $target, string $kind, string $body): void;

	/** Remove only the original signed Like from this actor. @throws \RuntimeException On invalid state or database failure. */
	public function undoLike(string $local, string $remote, string $original): void;

	/** Remove stored replies or direct messages owned by the verified actor. @throws \RuntimeException On invalid state or database failure. */
	public function deleteRemoteObject(string $local, string $remote, string $object): void;

	/** Delete relationship and data for the exact remote actor in this local account. @throws \RuntimeException On invalid state or database failure. */
	public function removeRemoteActor(string $local, string $remote): void;

	/** Clear relationships and interactions on permanent retirement. @throws \RuntimeException On invalid state or database failure. */
	public function removeLocalActor(string $local): void;

	/** Read existing federation ledger, optionally scoped to one account and active rows. @throws \RuntimeException On invalid state or database failure. */
	public function publications(?string $local = null, bool $activeOnly = false): array;

	/** Read the exact technical occurrence or actor, null if absent. @throws \RuntimeException On invalid state or database failure. */
	public function publication(string $key): ?array;

	/** Find the permanently reserved handle, including inactive actors. @throws \RuntimeException On invalid state or database failure. */
	public function actorByHandle(string $handle): ?array;

	/** List active actor source IDs for withdrawal reconciliation. @throws \RuntimeException On invalid state or database failure. */
	public function actorIds(): array;

	/**
	 * Read reserved actor records, including paused and permanently retired actors.
	 * The complete technical identity inventory contains no note bodies or keys.
	 * @return array<string,array> Actor rows keyed by their stable local ID.
	 * @throws \RuntimeException On database failure; never returns a partial snapshot.
	 */
	public function actorRecords(): array;

	/** Count active actors and notes using ledger rows, not provider payloads. @throws \RuntimeException On invalid state or database failure. */
	public function activeCounts(): array;

	/** Find newest occurrence for a source publication key and account. @throws \RuntimeException On invalid state or database failure. */
	public function latestPublication(string $local, string $sourceId): ?array;

	/** Insert an occurrence or revise its fingerprint, active flag and revision instant without reassigning identity. Zero revisionTime means current time. Must run inside a transaction. @throws \RuntimeException On invalid state or database failure. */
	public function markPublication(string $key, string $local, string $hash, int $revision, bool $active,
		?string $sourceId = null, ?string $contentId = null, ?string $handle = null, int $generation = 1, int $revisionTime = 0): void;

	/**
	 * Replace the derived hashtag index for one reconciled occurrence, inside the
	 * same transaction as the publication change; pass [] on withdrawal.
	 * @param string $key Existing technical occurrence key, not an actor ID.
	 * @param string[] $tags Canonical, distinct public hashtag keys.
	 * @param int $publishedAt Source publication Unix time (not delivery time).
	 * @return void
	 * @throws \RuntimeException On invalid keys or database failure.
	 */
	public function replacePublicationTags(string $key, array $tags, int $publishedAt): void;

	/**
	 * Read a bounded, newest-first page of indexed active public occurrences.
	 * Caller must recheck the current source post and tag membership before exposing it.
	 * @param string $tag Canonical public hashtag key.
	 * @param ?int $beforeTime Optional exclusive cursor publication time.
	 * @param string $beforeKey Cursor occurrence key, used with beforeTime; empty without cursor.
	 * @param int $limit Maximum rows, bounded to 21.
	 * @return array[] Candidate occurrence rows; no content or private data.
	 * @throws \RuntimeException On invalid input or database failure.
	 */
	public function hashtagRows(string $tag, ?int $beforeTime, string $beforeKey, int $limit): array;

	/** Permanently retire an already paused actor inside the same transaction. @throws \RuntimeException On invalid state or database failure. */
	public function retireActor(string $local): void;

	/** Cancel pending non-Delete deliveries and retain technical actor and relationships. @throws \RuntimeException On invalid state or database failure. */
	public function pauseLocalActor(string $local): void;

	/**
	 * Return the next pending active follower backfill.
	 * @return array|null Row with local_id, remote_uri, inbox, follow_id, follow_signed_at and backfill_after, or null.
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function nextBackfill(): ?array;

	/** Read a bounded ordered page of active note occurrence rows after an exclusive key. @throws \RuntimeException On invalid state or database failure. */
	public function backfillRows(string $local, string $after, int $limit): array;

	/** Advance only the still-matching Follow relation atomically; safe outside a transaction for deferring a page. @throws \RuntimeException On invalid state or database failure. */
	public function advanceBackfill(array $follow, string $after, bool $done): void;

	/** Read aggregate public Likes and replies by common source identity with bounded reply pagination. Excludes messages. @throws \RuntimeException On invalid state or database failure. */
	public function contentInteractions(string $contentId, string $base, int $offset = 0): array;

	/** Read attempted delivery recipients of an occurrence for withdrawal. @throws \RuntimeException On invalid state or database failure. */
	public function historicalRecipients(string $key): array;

	/** Cancel unresolved Create/Update for an exact occurrence. @throws \RuntimeException On invalid state or database failure. */
	public function cancelPublications(string $key): void;

	/**
	 * Enqueue one idempotent signed-activity payload for later delivery. Create may be delivered
	 * once per verified Follow episode (nonempty reference); the object and activity IDs do not change.
	 * Accept references identify a specific episode; other activities retain their existing deduplication.
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function enqueue(string $local, string $remote, string $inbox, array $activity, string $key = '', string $reference = ''): void;

	/** Claim at most one due delivery using an expiring lease. @throws \RuntimeException On invalid state or database failure. */
	public function claim(): ?array;

	/**
	 * Complete the exact leased delivery and persist its technical outcome.
	 * @param array $job Claimed delivery with its lease and attempt count.
	 * @param string $result delivered, retry, failed or cancelled.
	 * @param int|null $httpStatus Actual remote response, if one was received.
	 * @param string|null $reason Technical reason code, never remote content. source_unavailable
	 *        postpones delivery without exhausting the remote attempt budget.
	 * @return void
	 * @throws \RuntimeException On invalid state or database failure.
	 */
	public function complete(array $job, string $result, ?int $httpStatus = null, ?string $reason = null): void;

	/**
	 * Read bounded delivery and publication diagnostics for one local actor.
	 * @param string $local Reserved local identity.
	 * @return array Operational metadata only, without private bodies or recipient identifiers.
	 * @throws \RuntimeException On database failure.
	 */
	public function accountDiagnostics(string $local): array;

	/** Apply bounded retention cleanup to existing federation records. @throws \RuntimeException On invalid state or database failure. */
	public function cleanup(): void;

	/** Read aggregated operational counters without message bodies. @throws \RuntimeException On invalid state or database failure. */
	public function status(): array;

	/** Read a bounded recent list of private and public incoming messages for CLI. @throws \RuntimeException On invalid state or database failure. */
	public function messages(): array;

}
