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

use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CommunicationFoundation\Api\ICommunicationPostMedia;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;
use RuntimeException;

final class ActivityPubDocuments {

	public const AS = 'https://www.w3.org/ns/activitystreams';
	public const PUBLIC = self::AS . '#Public';
	public const CONTEXT = [self::AS, 'https://w3id.org/security/v1', ['toot' => 'http://joinmastodon.org/ns#', 'featured' => ['@id' => 'toot:featured', '@type' => '@id'], 'discoverable' => 'toot:discoverable', 'indexable' => 'toot:indexable']];
	
	public function __construct(
		private readonly ActivityPubUrl $url,
		private readonly IActivityPubKeyService $keys,
		private readonly IActivityPubRepository $repository,
		private readonly IActivityPubAccountService $accounts
	) {}

	public function actor(ICommunicationAccount $account, ?string $handle = null): array {
		$id = $this->url->actor($account->getId());
		$pem = $this->keys->getPublicKeyPem($account->getId());
		if ($pem === '') throw new ProtocolException(503, 'actor_key_unavailable');
		$metadata = $this->accounts->getAccountMetadata($account->getId());
		[$context, $tags, $hashtagHtml] = $this->tags($account->getId(), $metadata?->hashtags ?? [], $metadata?->relatedAccountIds ?? []);
		$page = $account->getProfileUrl() === null ? $id : $this->url->publicPage($account->getProfileUrl(), $id);
		$result = [
			'@context' => $context, 'id' => $id, 'type' => 'Person',
			'preferredUsername' => $handle ?? $account->getPreferredUsername(), 'name' => $account->getName(),
			// Keep relationship tags structured; some remote profile renderers flatten mention anchors.
			'summary' => ($hashtagHtml === '' ? '' : $hashtagHtml . ' ') . self::html($account->getSummary()), 'url' => $page,
			'inbox' => $id . '/inbox', 'outbox' => $id . '/outbox', 'followers' => $id . '/followers',
			'following' => $id . '/following', 'featured' => $id . '/collections/featured',
			'manuallyApprovesFollowers' => false, 'discoverable' => true, 'indexable' => true,
			'published' => gmdate('c', $account->getPublishedAt()->getTimestamp()),
			'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => $pem]
		];
		$result['tag'] = $tags;
		$result['attachment'] = [];
		if ($page !== $id) {
			$result['@context'][] = ['schema' => 'http://schema.org#', 'PropertyValue' => 'schema:PropertyValue', 'value' => 'schema:value'];
			$result['attachment'][] = ['type' => 'PropertyValue', 'name' => 'Website',
				'value' => '<a href="' . self::escape($page) . '" rel="nofollow noopener noreferrer">' . self::escape($page) . '</a>'];
		}
		if ($account->getAvatar() !== null) $result['icon'] = $this->media($account->getAvatar(), true);
		if ($account->getHeader() !== null) $result['image'] = $this->media($account->getHeader(), true);
		return $result;
	}

	/** Retains only the technical identity needed to verify signed withdrawals. */
	public function pausedActor(string $local, string $handle): array {
		$id = $this->url->actor($local);
		$pem = $this->keys->getPublicKeyPem($local);
		if ($pem === '') throw new ProtocolException(503, 'actor_key_unavailable');
		return [
			'@context' => self::CONTEXT, 'id' => $id, 'type' => 'Person',
			'preferredUsername' => $handle, 'name' => $handle, 'summary' => '', 'tag' => [], 'attachment' => [],
			'url' => $id, 'inbox' => $id . '/inbox', 'outbox' => $id . '/outbox',
			'followers' => $id . '/followers', 'following' => $id . '/following',
			'manuallyApprovesFollowers' => true, 'discoverable' => false, 'indexable' => false,
			'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => $pem]
		];
	}

	public function note(ICommunicationPublishedPost $published, ?string $occurrenceId = null, ?array $revision = null): array {
		$id = $this->url->object($published->getAccountId(), $occurrenceId ?? $published->getId());
		$actor = $this->url->actor($published->getAccountId());
		$post = $published->getPost();
		$text = trim(implode("\n\n", array_filter([$post->getTitle(), $post->getCaption()], static fn($s) => $s !== null && $s !== '')));
		$html = self::html($text);
		if ($post->getLink() !== null && $post->getLink() !== '') {
			$link = $this->url->media($post->getLink());
			$html .= '<p><a href="' . self::escape($link) . '" rel="nofollow noopener noreferrer">' . self::escape($link) . '</a></p>';
		}
		[$context, $tags, $hashtagHtml, $mentionHtml] = $this->tags($published->getAccountId(), $post->getTags(), $published->getRelatedAccountIds());
		$html .= $hashtagHtml . $mentionHtml;

		$attachments = [];
		foreach ($post->getMedia() as $media) {
			if (!$media instanceof ICommunicationPostMedia) throw new RuntimeException('Invalid media.');
			$attachments[] = $this->media($media);
		}
		$note = [
			'@context' => $context, 'id' => $id, 'type' => 'Note', 'attributedTo' => $actor,
			// A Note URL identifies this occurrence, never the source photo shared by several actors.
			'url' => $id, 'published' => gmdate('c', $published->getPublishedAt()->getTimestamp()),
			'to' => [self::PUBLIC], 'cc' => [$actor . '/followers'], 'content' => $html,
			'attachment' => $attachments, 'tag' => $tags, 'sensitive' => false
		];
		if ($published->getUpdatedAt() !== null) $note['updated'] = gmdate('c', $published->getUpdatedAt()->getTimestamp());
		if ($post->getLanguage() !== null) $note['contentMap'] = [$post->getLanguage() => $html];
		return $revision === null ? $note : $this->withRevision($note, (int)($revision['revision'] ?? 0), (int)($revision['revision_time'] ?? 0));
	}

	/** Serialize public tags once, returning separate hashtag and mention HTML fragments. */
	private function tags(string $local, array $profileTags, array $relatedIds): array {
		$hashtagHtml = '';
		$tags = [];
		$hashtags = [];
		$context = self::CONTEXT;
		foreach (ActivityPubHashtags::keys($profileTags) as $tag) {
			$href = $this->url->hashtag($tag);
			$tags[] = ['type' => 'Hashtag', 'name' => '#' . $tag, 'href' => $href];
			$hashtags[] = '<a href="' . self::escape($href) . '" class="mention hashtag" rel="tag">#<span>' . self::escape($tag) . '</span></a>';
		}
		if ($hashtags) {
			$context[] = ['Hashtag' => self::AS . '#Hashtag'];
			$hashtagHtml = '<p>' . implode(' ', $hashtags) . '</p>';
		}
		$mentions = [];
		foreach ($relatedIds as $related) {
			if (!is_string($related) || !ActivityPubAccountService::validId($related) || $related === $local || isset($mentions[$related])) continue;
			// A source reference alone never authorizes a mention of an unprepared or retired actor.
			$row = $this->repository->publication($related);
			if ($row === null || !(bool)$row['active'] || (bool)$row['retired'] || $row['source_id'] !== null ||
				!is_string($row['handle']) || !ActivityPubAccountService::validId($row['handle'])) continue;
			$relatedUri = $this->url->actor($related);
			$name = '@' . $row['handle'] . '@' . $this->url->host();
			$tags[] = ['type' => 'Mention', 'href' => $relatedUri, 'name' => $name];
			$mentions[$related] = '<a class="u-url mention" href="' . self::escape($relatedUri) . '">' . self::escape($name) . '</a>';
		}
		$mentionHtml = $mentions ? '<p>' . implode(' ', array_values($mentions)) . '</p>' : '';
		return [$context, $tags, $hashtagHtml, $mentionHtml];
	}

	/** Delivery and GET expose the same persisted revision instant; never hash this delivery-only timestamp. */
	public function withRevision(array $note, int $revision, int $instant): array {
		if ($revision > 1 && $instant > 0) {
			$original = isset($note['updated']) ? strtotime($note['updated']) : false;
			$note['updated'] = gmdate('c', max($instant, $original === false ? 0 : $original));
		}
		return $note;
	}

	/** Stable local reference for a confirmed Follow episode; zero preserves pre-upgrade identities. */
	public static function followReference(string $followId, int $signedAt = 0): string {
		return $signedAt > 0 ? $followId . "\n" . $signedAt : $followId;
	}

	/** Create delivery deduplication is scoped to the current Follow episode when known. */
	public static function createReference(string $followId, int $signedAt = 0): string {
		return $signedAt > 0 ? self::followReference($followId, $signedAt) : '';
	}

	/** Accept retains one identity for this verified episode, including retries and resumption. */
	public function accept(string $local, string $remote, string $followId, int $signedAt = 0): array {
		$actor = $this->url->actor($local);
		return ['@context' => self::CONTEXT, 'id' => $actor . '/accept/' . hash('sha256', $remote . "\n" . self::followReference($followId, $signedAt)),
			'type' => 'Accept', 'actor' => $actor, 'to' => [$remote],
			'object' => ['id' => $followId, 'type' => 'Follow', 'actor' => $remote, 'object' => $actor]];
	}

	public function create(array $note): array {
		return ['@context' => $note['@context'], 'id' => $note['id'] . '/activity', 'type' => 'Create', 'actor' => $note['attributedTo'],
			'published' => $note['published'], 'to' => $note['to'], 'cc' => $note['cc'], 'object' => $note];
	}

	private function media(ICommunicationPostMedia $media, bool $profile = false): array {
		$mime = $media->getMimeType();
		if ($mime === null || !preg_match('#^(image|video)/[a-zA-Z0-9.+-]+$#D', $mime) || ($profile && !str_starts_with($mime, 'image/'))) {
			throw new RuntimeException('Missing or unsupported public media MIME type.');
		}
		$result = ['type' => $profile ? 'Image' : 'Document', 'mediaType' => $mime, 'url' => $this->url->media($media->getSource())];
		if ($media->getAltText() !== null) $result['name'] = $media->getAltText();
		return $result;
	}

	public static function escape(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
	public static function html(string $value): string { return '<p>' . nl2br(self::escape($value)) . '</p>'; }
	public static function json(array $doc): string { return json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
}
