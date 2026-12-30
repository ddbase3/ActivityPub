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
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CommunicationFoundation\Dto\CommunicationAccountMetadata;
use Base3\CommunicationFoundation\Api\ICommunicationAccountProvider;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;
use Base3\CommunicationFoundation\Api\ICommunicationPostProvider;
use Base3\CoreFoundation\Api\IClassMap;
use RuntimeException;

final class ActivityPubAccountService implements IActivityPubAccountService {

	private array $providerInstances = [];

	public function __construct(private readonly IClassMap $classmap) {}

	private function providers(string $interface): array {
		$providers = $this->providerInstances[$interface] ?? $this->classmap->getInstancesByInterface($interface);
		if (!$providers) throw new RuntimeException('Communication provider unavailable.');
		foreach ($providers as $provider) {
			if (!$provider instanceof $interface) throw new RuntimeException('Communication provider unavailable.');
		}
		return $this->providerInstances[$interface] = $providers;
	}

	public function getAccounts(): array {
		$accounts = [];
		foreach ($this->providers(ICommunicationAccountProvider::class) as $provider) {
			foreach ($provider->getAccounts() as $account) {
				$this->validateAccount($account);
				$id = $account->getId();
				if (isset($accounts[$id])) throw new RuntimeException('Duplicate account ID.');
				$accounts[$id] = $account;
			}
		}
		return $accounts;
	}

	public function getAccount(string $id): ?ICommunicationAccount {
		if (!self::validId($id) || ctype_digit($id)) return null;
		$result = null;
		foreach ($this->providers(ICommunicationAccountProvider::class) as $provider) {
			$account = $provider->getAccount($id);
			if ($account === null) continue;
			$this->validateAccount($account);
			if ($account->getId() !== $id || $result !== null) throw new RuntimeException('Conflicting account identity.');
			$result = $account;
		}
		return $result;
	}

	public function getAccountMetadata(string $id): ?CommunicationAccountMetadata {
		if (!self::validId($id) || ctype_digit($id)) return null;
		$result = null;
		foreach ($this->providers(ICommunicationAccountProvider::class) as $provider) {
			$metadata = $provider->getAccountMetadata($id);
			if ($metadata === null) continue;
			if ($result !== null) throw new RuntimeException('Conflicting account metadata.');
			$result = $metadata;
		}
		return $result;
	}

	public function getPosts(string $id): array {
		if ($this->getAccount($id) === null) return [];
		$posts = [];
		$seen = [];
		foreach ($this->providers(ICommunicationPostProvider::class) as $provider) {
			foreach ($provider->getPosts($id) as $post) {
				$this->validatePost($post, $id);
				if (isset($seen[$post->getId()])) throw new RuntimeException('Duplicate source publication ID.');
				$seen[$post->getId()] = true;
				if ($post->getPublishedAt()->getTimestamp() <= time()) $posts[$post->getId()] = $post;
			}
		}
		uasort($posts, static fn($a, $b) => $b->getPublishedAt() <=> $a->getPublishedAt() ?: strcmp($b->getId(), $a->getId()));
		return $posts;
	}

	public function getPost(string $id, string $postId): ?ICommunicationPublishedPost {
		if (!self::validId($postId) || $this->getAccount($id) === null) return null;
		$result = null;
		foreach ($this->providers(ICommunicationPostProvider::class) as $provider) {
			$post = $provider->getPost($id, $postId);
			if ($post === null) continue;
			$this->validatePost($post, $id);
			if ($post->getId() !== $postId || $result !== null) throw new RuntimeException('Conflicting publication identity.');
			$result = $post;
		}
		return $result !== null && $result->getPublishedAt()->getTimestamp() <= time() ? $result : null;
	}

	private function validateAccount(mixed $account): void {
		if (!$account instanceof ICommunicationAccount || !self::validId($account->getId()) || ctype_digit($account->getId())
			|| !self::validId($account->getPreferredUsername()) || ctype_digit($account->getPreferredUsername())) {
			throw new RuntimeException('Invalid public account.');
		}
	}

	private function validatePost(mixed $post, string $id): void {
		if (!$post instanceof ICommunicationPublishedPost || $post->getAccountId() !== $id || !self::validId($post->getId())) {
			throw new RuntimeException('Invalid source publication identity.');
		}
		$contentId = $post->getContentId();
		if ($contentId !== null && (strlen($contentId) > 191 || !preg_match('/^[a-z0-9_]+:[a-zA-Z0-9_:.\-]+$/D', $contentId))) {
			throw new RuntimeException('Invalid shared content identity.');
		}
	}

	public static function validId(string $id): bool {
		return preg_match('/^[a-z0-9_]{1,64}$/D', $id) === 1;
	}
}
