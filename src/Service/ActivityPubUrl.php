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

use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use RuntimeException;

/** Canonical server origin. Never derive public IDs from request headers. */
final class ActivityPubUrl {

	public function __construct(private readonly IConfiguration $configuration) {}

	public function base(): string {
		$url = rtrim($this->configuration->getString('base', 'url'), '/');
		if (!preg_match('#^https://[a-zA-Z0-9][a-zA-Z0-9.-]+$#D', $url)) throw new RuntimeException('ActivityPub requires a canonical HTTPS origin in [base] url.');
		return $url;
	}

	public function host(): string { return (string)parse_url($this->base(), PHP_URL_HOST); }

	public function actor(string $name): string {
		if (!ActivityPubAccountService::validId($name)) throw new RuntimeException('Invalid actor identifier.');
		return $this->base() . '/users/' . $name;
	}

	public function object(string $actor, string $post): string {
		if (!ActivityPubAccountService::validId($actor) || !ActivityPubAccountService::validId($post)) throw new RuntimeException('Invalid object identifier.');
		return $this->base() . '/ap/objects/' . $actor . '.' . $post;
	}

	/** Canonical same-origin URI for a public hashtag collection. */
	public function hashtag(string $key): string {
		if (ActivityPubHashtags::key($key) !== $key) throw new RuntimeException('Invalid hashtag identifier.');
		return $this->base() . '/ap/tags/' . rawurlencode($key);
	}

	/** @return array{string,string}|null */
	public function parseObject(string $uri): ?array {
		$prefix = $this->base() . '/ap/objects/';
		if (!str_starts_with($uri, $prefix)) return null;
		return preg_match('/^([a-z0-9_]{1,64})\.([a-z0-9_]{1,64})$/D', substr($uri, strlen($prefix)), $m) ? [$m[1], $m[2]] : null;
	}

	/** A human-readable page must be an HTTPS URL on the configured origin. */
	public function publicPage(string $source, string $technical): string {
		$url = $this->media($source);
		if (!str_starts_with($url, $this->base() . '/') || $url === $technical
			|| str_starts_with($url, $this->base() . '/users/') || str_starts_with($url, $this->base() . '/ap/objects/')) {
			throw new RuntimeException('Invalid canonical public page.');
		}
		return $url;
	}

	public function media(string $source): string {
		if (str_starts_with($source, '/') && !str_starts_with($source, '//')) $source = $this->base() . $source;
		if (!filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https'
			|| parse_url($source, PHP_URL_USER) !== null || parse_url($source, PHP_URL_PASS) !== null) {
			throw new RuntimeException('Public media must have a resolved HTTPS URL.');
		}
		return $source;
	}
}
