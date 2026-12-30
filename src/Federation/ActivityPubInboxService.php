<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Federation;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use JsonException;
use Throwable;

final class ActivityPubInboxService {

	public function __construct(
		private readonly IActivityPubAccountService $accounts,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubSignatureVerifier $verifier,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubDocuments $documents
	) {}

	/** Receives one signed activity for one local actor; all accepted effects and replay receipt commit together. */
	public function receive(string $local, string $target, array $server, string $body): void {
		$actorRow = $this->repository->publication($local);
		if (!$actorRow || (bool)($actorRow['retired'] ?? false)) throw new ProtocolException(404, 'actor_not_found');
		if (strlen($body) > 262144) throw new ProtocolException(413, 'activity_too_large');
		try { $activity = json_decode($body, true, 48, JSON_THROW_ON_ERROR); }
		catch (JsonException) { throw new ProtocolException(400, 'invalid_json'); }
		if (!is_array($activity)) throw new ProtocolException(400, 'invalid_activity');
		$type = $activity['type'] ?? null;
		$actor = $this->id($activity['actor'] ?? null);
		$id = $this->id($activity['id'] ?? null);
		if (!is_string($type) || !$actor || !$id || !$this->sameOrigin($actor, $id) || strtolower((string)parse_url($actor, PHP_URL_HOST)) === strtolower($this->url->host())) {
			throw new ProtocolException(400, 'invalid_activity_identity');
		}
		if (!in_array($type, ['Follow','Undo','Like','Create','Update','Delete'], true)) throw new ProtocolException(422, 'unsupported_activity');
		$allowPaused = in_array($type, ['Undo','Delete'], true);
		if (!$allowPaused && (!(bool)$actorRow['active'] || $this->accounts->getAccount($local) === null)) throw new ProtocolException(410, 'actor_unavailable');
		$signedAt = null;
		$document = $this->verifier->verify($local, $actor, $target, $server, $body, $signedAt);
		$object = $activity['object'] ?? null;
		$objectId = $this->id($object);
		if ($objectId === null) throw new ProtocolException(400, 'missing_object');
		$actorUri = $this->url->actor($local);
		$this->repository->transaction(function() use ($local, $actor, $id, $type, $body, $object, $objectId, $activity, $document, $actorUri, $allowPaused, $signedAt) {
			if (!$this->repository->lockActiveActor($local, $allowPaused) || (!$allowPaused && $this->accounts->getAccount($local) === null)) throw new ProtocolException(410, 'actor_withdrawn');
			$firstReceipt = $this->repository->recordReceipt($local, $actor, $id, hash('sha256', ActivityPubDocuments::json($activity)));
			if (!$firstReceipt && !in_array($type, ['Follow','Undo'], true)) return;
			switch ($type) {
				case 'Follow':
					if ($objectId !== $actorUri) throw new ProtocolException(403, 'wrong_recipient');
					$inbox = $document['inbox'] ?? null;
					if (!is_string($inbox) || str_contains($inbox, '#') || !$this->sameOrigin($actor, $inbox)) throw new ProtocolException(422, 'invalid_remote_inbox');
					if (!$this->repository->follow($local, $actor, $inbox, $id, $signedAt)) break;
					$accept = $this->documents->accept($local, $actor, $id, $signedAt);
					$this->repository->enqueue($local, $actor, $inbox, $accept, '', ActivityPubDocuments::followReference($id, $signedAt));
					// The Follow row schedules backfill in the existing delivery worker.
					// Accept was queued first; no gallery enumeration runs in the inbox.
					break;
				case 'Undo':
					if (is_array($object) && isset($object['actor']) && $this->id($object['actor']) !== $actor) throw new ProtocolException(403, 'actor_mismatch');
					$objectType = is_array($object) ? ($object['type'] ?? null) : null;
					if ($objectType === 'Follow') {
						if ((isset($object['object']) && $this->id($object['object']) !== $actorUri) ||
							$objectId === $id || !$this->sameOrigin($actor, $objectId)) throw new ProtocolException(403, 'wrong_recipient');
						// Only a complete, verified embedded Follow can order an already absent relation.
						$explicit = isset($object['actor'], $object['object']);
						$this->repository->undoFollow($local, $actor, $objectId, $id, $signedAt, $explicit);
					} else {
						// An untyped reference can undo only the matching active Follow.
						if ($objectType === null && $this->sameOrigin($actor, $objectId) && $objectId !== $id) {
							$this->repository->undoFollow($local, $actor, $objectId, $id, $signedAt);
						}
						if ($firstReceipt && ($objectType === 'Like' || $objectType === null)) $this->repository->undoLike($local, $actor, $objectId);
					}
					break;
				case 'Like':
					if (!$this->isLocalPost($local, $objectId)) throw new ProtocolException(404, 'post_not_found');
					$this->repository->interaction($local, $actor, $id, $objectId, $objectId, 'Like', '');
					break;
				case 'Create':
				case 'Update':
					if (!is_array($object) || !in_array($object['type'] ?? null, ['Note', 'Article'], true)
						|| $this->id($object['attributedTo'] ?? null) !== $actor || !$this->sameOrigin($actor, $objectId)) throw new ProtocolException(422, 'invalid_remote_object');
					$reply = $this->id($object['inReplyTo'] ?? null);
					$recipients = array_unique(array_merge($this->recipients($activity), $this->recipients($object)));
					$direct = in_array($actorUri, $recipients, true) && !in_array(ActivityPubDocuments::PUBLIC, $recipients, true);
					$isReply = $reply !== null && $this->isLocalPost($local, $reply);
					if (!$direct && $reply !== null && $this->url->parseObject($reply) !== null && !$isReply) throw new ProtocolException(404, 'post_not_found');
					if (!$direct && !($isReply && in_array(ActivityPubDocuments::PUBLIC, $recipients, true)) && !in_array($actorUri, $recipients, true)) throw new ProtocolException(403, 'wrong_recipient');
					$content = $object['content'] ?? '';
					if (!is_string($content) || strlen($content) > 65536) throw new ProtocolException(422, 'invalid_message');
					// No remote HTML is rendered; store only a bounded plain-text representation.
					$content = html_entity_decode(strip_tags(preg_replace('/<\/?(?:p|br|div)\b[^>]*>/i', "\n", $content) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
					if ($type === 'Update') $this->repository->deleteRemoteObject($local, $actor, $objectId);
					$this->repository->interaction($local, $actor, $id, $objectId, $reply ?? $actorUri, $direct ? 'Message' : 'Reply', $content);
					break;
				case 'Delete':
					if (!$this->sameOrigin($actor, $objectId)) throw new ProtocolException(403, 'actor_mismatch');
					$this->repository->deleteRemoteObject($local, $actor, $objectId);
					if ($objectId === $actor) $this->repository->removeRemoteActor($local, $actor);
					break;
			}
		});
	}

	private function id(mixed $value): ?string {
		if (is_array($value)) $value = $value['id'] ?? null;
		if (!is_string($value) || strlen($value) > 2048 || !filter_var($value, FILTER_VALIDATE_URL) || parse_url($value, PHP_URL_SCHEME) !== 'https') return null;
		return $value;
	}

	private function sameOrigin(string $a, string $b): bool {
		try { return ActivityPubTransport::target(explode('#', $a, 2)[0])['host'] === ActivityPubTransport::target(explode('#', $b, 2)[0])['host']; }
		catch (Throwable) { return false; }
	}

	private function recipients(array $object): array {
		$values = [];
		foreach (['to','cc','audience','bto','bcc'] as $name) {
			$list = $object[$name] ?? [];
			if (!is_array($list) || !array_is_list($list)) $list = [$list];
			foreach ($list as $item) {
				$id = $this->id($item);
				if ($id !== null) $values[] = $id;
			}
		}
		return $values;
	}

	private function isLocalPost(string $local, string $id): bool {
		$identity = $this->url->parseObject($id);
		if ($identity === null || $identity[0] !== $local) return false;
		$row = $this->repository->publication($local . '.' . $identity[1]);
		return $row !== null && (bool)$row['active'] && $row['source_id'] !== null && $this->accounts->getPost($local, $row['source_id']) !== null;
	}
}
