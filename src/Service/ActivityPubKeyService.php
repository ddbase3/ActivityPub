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
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use RuntimeException;

final class ActivityPubKeyService implements IActivityPubKeyService {

	public function __construct(private readonly IConfiguration $configuration) {}

	public function getKeyDir(): string {
		$data = $this->configuration->getString('directories', 'data');
		$dir = $this->configuration->getString('activitypub', 'keydir', 'activitypub/keys');
		$dir = $dir !== '' ? $dir : 'activitypub/keys';
		$path = str_starts_with($dir, '/') ? $dir : rtrim($data, '/') . '/' . $dir;
		if ($data === '' || !str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) throw new RuntimeException('Invalid ActivityPub key root.');
		$path = '/' . implode('/', array_filter(explode('/', $path), static fn($part) => $part !== '' && $part !== '.'));
		$ancestor = $path;
		while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) $ancestor = dirname($ancestor);
		$real = realpath($ancestor);
		if ($real === false) throw new RuntimeException('Cannot resolve private key path.');
		$res = rtrim($real, '/') . ($ancestor === '/' ? $path : substr($path, strlen($ancestor)));
		foreach ([defined('DIR_ROOT') ? DIR_ROOT : '', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
			$public = $root === '' ? false : realpath($root);
			if ($public !== false && ($res === $public || str_starts_with($res . '/', rtrim($public, '/') . '/'))) throw new RuntimeException('ActivityPub key root is public.');
		}
		if (is_link($path)) throw new RuntimeException('ActivityPub key root is a symlink.');
		return $path;
	}

	private function path(string $name): string {
		if (!ActivityPubAccountService::validId($name)) throw new RuntimeException('Invalid signing identity.');
		$dir = $this->getKeyDir() . '/' . $name;
		$file = $dir . '/private.pem';
		if (is_link($dir) || is_link($file)) throw new RuntimeException('Unsafe signing key location.');
		return $file;
	}

	public function getPrivateKeyPem(string $actorName): string {
		$path = $this->path($actorName);
		if (!is_file($path) || (fileperms($path) & 0077) !== 0) throw new RuntimeException('Signing key unavailable or has unsafe permissions.');
		$key = file_get_contents($path);
		if (!is_string($key) || openssl_pkey_get_private($key) === false) throw new RuntimeException('Invalid signing key.');
		return $key;
	}

	public function getPublicKeyPem(string $actorName): string {
		if (!is_file($this->path($actorName))) return '';
		$details = openssl_pkey_get_details(openssl_pkey_get_private($this->getPrivateKeyPem($actorName)));
		if (!$details || !isset($details['key'])) throw new RuntimeException('Invalid public key.');
		return $details['key'];
	}

	public function ensureKeys(string $actorName): void {
		$file = $this->path($actorName);
		$dir = dirname($file);
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create private actor directory.');
		if (is_link($dir) || !chmod($dir, 0700) || is_link($dir . '/key.lock')) throw new RuntimeException('Unsafe actor directory.');
		$lock = fopen($dir . '/key.lock', 'c');
		if (!$lock) throw new RuntimeException('Cannot lock actor key.');
		try {
			if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot acquire actor key lock.');
			if (is_file($file)) {
				$this->getPrivateKeyPem($actorName);
				return;
			}
			$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
			if (!$key || !openssl_pkey_export($key, $pem)) throw new RuntimeException('Cannot create actor RSA key.');
			$tmp = $dir . '/.' . bin2hex(random_bytes(12));
			try {
				$fp = fopen($tmp, 'x');
				if (!$fp) throw new RuntimeException('Cannot create actor key file.');
				try {
					if (!chmod($tmp, 0600) || fwrite($fp, $pem) !== strlen($pem)) throw new RuntimeException('Cannot write signing key.');
				} finally { fclose($fp); }
				if (!rename($tmp, $file)) throw new RuntimeException('Cannot install signing key.');
			} finally { if (is_file($tmp)) unlink($tmp); }
		} finally { fclose($lock); }
	}
}
