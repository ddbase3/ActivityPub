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
use Base3\CommunicationFoundation\Api\ICommunicationAccountProvider;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;
use Base3\CommunicationFoundation\Api\ICommunicationPostProvider;
use Base3\CoreFoundation\Api\IClassMap;
use RuntimeException;

final class ActivityPubAccountService implements IActivityPubAccountService {

	private ?array $accounts = null;
	private array $posts = [];

	public function __construct(private readonly IClassMap $classmap) {}

	public function getAccounts(): array {
		if ($this->accounts !== null) return $this->accounts;
		$accounts = [];
		foreach ($this->classmap->getInstancesByInterface(ICommunicationAccountProvider::class) as $provider) {
			if (!$provider instanceof ICommunicationAccountProvider) throw new RuntimeException('Account provider unavailable.');
			foreach ($provider->getAccounts() as $account) {
				if (!$account instanceof ICommunicationAccount) throw new RuntimeException('Invalid public account.');
				$id = $account->getId();
				if (!self::validId($id) || ctype_digit($id) || isset($accounts[$id])) throw new RuntimeException('Invalid or duplicate account ID.');
				if (count($accounts) >= 500) throw new RuntimeException('Account enumeration exceeds the current bound.');
				$accounts[$id] = $account;
			}
		}
		return $this->accounts = $accounts;
	}

	public function getAccount(string $id): ?ICommunicationAccount {
		return $this->getAccounts()[$id] ?? null;
	}

	public function getPosts(string $id): array {
		if ($this->getAccount($id) === null) return [];
		if (isset($this->posts[$id])) return $this->posts[$id];
		$posts = [];
		$seen = [];
		foreach ($this->classmap->getInstancesByInterface(ICommunicationPostProvider::class) as $provider) {
			if (!$provider instanceof ICommunicationPostProvider) throw new RuntimeException('Post provider unavailable.');
			foreach ($provider->getPosts($id) as $post) {
				if (!$post instanceof ICommunicationPublishedPost || $post->getAccountId() !== $id || !self::validId($post->getId())) {
					throw new RuntimeException('Invalid publication identity.');
				}
				if (isset($seen[$post->getId()]) || count($seen) >= 2000) throw new RuntimeException('Duplicate or oversized publication enumeration.');
				$seen[$post->getId()] = true;
				if ($post->getPublishedAt()->getTimestamp() <= time()) $posts[$post->getId()] = $post;
			}
		}
		uasort($posts, static fn($a, $b) => $b->getPublishedAt() <=> $a->getPublishedAt() ?: strcmp($b->getId(), $a->getId()));
		return $this->posts[$id] = $posts;
	}

	public static function validId(string $id): bool {
		return preg_match('/^[a-z0-9_]{1,64}$/D', $id) === 1;
	}
}
