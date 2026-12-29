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
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use JsonException;
use Throwable;

final class ActivityPubInboxService {

	public function __construct(
		private readonly IActivityPubAccountService $accounts,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubSignatureVerifier $verifier,
		private readonly ActivityPubRepository $repository,
		private readonly ActivityPubDocuments $documents
	) {}

	/** Receives one signed activity for one local actor; all accepted effects and replay receipt commit together. */
	public function receive(string $local, string $target, array $server, string $body): void {
		if ($this->accounts->getAccount($local) === null || !(bool)($this->repository->publication($local)['active'] ?? false)) throw new ProtocolException(404, 'actor_not_found');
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
		$document = $this->verifier->verify($local, $actor, $target, $server, $body);
		$object = $activity['object'] ?? null;
		$objectId = $this->id($object);
		if ($objectId === null) throw new ProtocolException(400, 'missing_object');
		$actorUri = $this->url->actor($local);
		$this->repository->transaction(function() use ($local, $actor, $id, $type, $body, $object, $objectId, $activity, $document, $actorUri) {
			if (!$this->repository->lockActiveActor($local)) throw new ProtocolException(410, 'actor_withdrawn');
			if (!$this->repository->recordReceipt($local, $actor, $id, hash('sha256', ActivityPubDocuments::json($activity)))) return;
			switch ($type) {
				case 'Follow':
					if ($objectId !== $actorUri) throw new ProtocolException(403, 'wrong_recipient');
					$inbox = $document['inbox'] ?? null;
					if (!is_string($inbox) || str_contains($inbox, '#') || !$this->sameOrigin($actor, $inbox)) throw new ProtocolException(422, 'invalid_remote_inbox');
					$first = !$this->repository->isFollowing($local, $actor);
					$this->repository->follow($local, $actor, $inbox, $id);
					$acceptId = $actorUri . '/accept/' . hash('sha256', $actor . "\n" . $id);
					$accept = ['@context' => ActivityPubDocuments::CONTEXT, 'id' => $acceptId, 'type' => 'Accept', 'actor' => $actorUri,
						'to' => [$actor], 'object' => ['id' => $id, 'type' => 'Follow', 'actor' => $actor, 'object' => $actorUri]];
					$this->repository->enqueue($local, $actor, $inbox, $accept, '', $id);
					// A bounded replay of current public posts after Accept helps a new follower discover the gallery.
					if ($first) {
						foreach (array_reverse(array_slice($this->accounts->getPosts($local), 0, 20, true)) as $post) {
							if (!$this->isLocalPost($local, $this->url->object($local, $post->getId()))) continue;
							$this->repository->enqueue($local, $actor, $inbox, $this->documents->create($this->documents->note($post)), $local . '.' . $post->getId());
						}
					}
					break;
				case 'Undo':
					if (is_array($object) && isset($object['actor']) && $this->id($object['actor']) !== $actor) throw new ProtocolException(403, 'actor_mismatch');
					// Both operations are scoped to this verified actor and exact original ID.
					$this->repository->undoFollow($local, $actor, $objectId);
					$this->repository->undoLike($local, $actor, $objectId);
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
		if ($identity === null || $identity[0] !== $local || !isset($this->accounts->getPosts($local)[$identity[1]])) return false;
		$row = $this->repository->publication($local . '.' . $identity[1]);
		return $row !== null && (bool)$row['active'];
	}
}
