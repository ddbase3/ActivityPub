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
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CommunicationFoundation\Api\ICommunicationPostMedia;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;
use RuntimeException;

final class ActivityPubDocuments {

	public const AS = 'https://www.w3.org/ns/activitystreams';
	public const PUBLIC = self::AS . '#Public';
	public const CONTEXT = [self::AS, 'https://w3id.org/security/v1', ['toot' => 'http://joinmastodon.org/ns#', 'featured' => ['@id' => 'toot:featured', '@type' => '@id'], 'discoverable' => 'toot:discoverable', 'indexable' => 'toot:indexable']];
	
	public function __construct(private readonly ActivityPubUrl $url, private readonly IActivityPubKeyService $keys) {}

	public function actor(ICommunicationAccount $account): array {
		$id = $this->url->actor($account->getId());
		$pem = $this->keys->getPublicKeyPem($account->getId());
		if ($pem === '') throw new ProtocolException(503, 'actor_key_unavailable');
		$result = [
			'@context' => self::CONTEXT, 'id' => $id, 'type' => 'Person',
			'preferredUsername' => $account->getId(), 'name' => $account->getName(),
			'summary' => self::html($account->getSummary()), 'url' => $id,
			'inbox' => $id . '/inbox', 'outbox' => $id . '/outbox', 'followers' => $id . '/followers',
			'following' => $id . '/following', 'featured' => $id . '/collections/featured',
			'manuallyApprovesFollowers' => false, 'discoverable' => true, 'indexable' => true,
			'published' => gmdate('c', $account->getPublishedAt()->getTimestamp()),
			'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => $pem]
		];
		if ($account->getAvatar() !== null) $result['icon'] = $this->media($account->getAvatar(), true);
		if ($account->getHeader() !== null) $result['image'] = $this->media($account->getHeader(), true);
		return $result;
	}

	public function note(ICommunicationPublishedPost $published): array {
		$id = $this->url->object($published->getAccountId(), $published->getId());
		$actor = $this->url->actor($published->getAccountId());
		$post = $published->getPost();
		$text = trim(implode("\n\n", array_filter([$post->getTitle(), $post->getCaption()], static fn($s) => $s !== null && $s !== '')));
		$html = self::html($text);
		if ($post->getLink() !== null && $post->getLink() !== '') {
			$link = $this->url->media($post->getLink());
			$html .= '<p><a href="' . self::escape($link) . '" rel="nofollow noopener noreferrer">' . self::escape($link) . '</a></p>';
		}
		$tags = [];
		foreach ($post->getTags() as $tag) {
			$tag = ltrim($tag, '#');
			if (!preg_match('/^[\pL\pN_]{1,80}$/uD', $tag)) continue;
			$tags[] = ['type' => 'Hashtag', 'name' => '#' . $tag];
			$html .= ' #' . self::escape($tag);
		}
		$attachments = [];
		foreach ($post->getMedia() as $media) {
			if (!$media instanceof ICommunicationPostMedia) throw new RuntimeException('Invalid media.');
			$attachments[] = $this->media($media);
		}
		$note = [
			'@context' => self::CONTEXT, 'id' => $id, 'type' => 'Note', 'attributedTo' => $actor,
			'url' => $id, 'published' => gmdate('c', $published->getPublishedAt()->getTimestamp()),
			'to' => [self::PUBLIC], 'cc' => [$actor . '/followers'], 'content' => $html,
			'attachment' => $attachments, 'tag' => $tags, 'sensitive' => false
		];
		if ($published->getUpdatedAt() !== null) $note['updated'] = gmdate('c', $published->getUpdatedAt()->getTimestamp());
		if ($post->getLanguage() !== null) $note['contentMap'] = [$post->getLanguage() => $html];
		return $note;
	}

	public function create(array $note): array {
		return ['@context' => self::CONTEXT, 'id' => $note['id'] . '/activity', 'type' => 'Create', 'actor' => $note['attributedTo'],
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
