<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Service;

use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\ActivityPub\Api\IActivityPubKeyService;

final class ActivityPubKeyService implements IActivityPubKeyService {

	private ?string $keyBaseDir = null;

	public function __construct(
		private readonly IConfiguration $configuration,
		private readonly IDatabase $database
	) {}

	public function getKeyDir(): string {
		if ($this->keyBaseDir !== null) return $this->keyBaseDir;
		$dataDir = rtrim($this->configuration->getString('directories', 'data'), '/');
		$keyDirCfg = $this->configuration->getString('activitypub', 'keydir');
		if ($dataDir === '' || $keyDirCfg === '') {
			throw new \RuntimeException('Config [directories].data or [activitypub].keydir missing.');
		}
		$directory = str_starts_with($keyDirCfg, '/') ? $keyDirCfg : $dataDir . '/' . ltrim($keyDirCfg, '/');
		if (!str_starts_with($directory, '/') || in_array('..', explode('/', $directory), true)) {
			throw new \RuntimeException('ActivityPub key directory must be an absolute private path.');
		}
		$directory = '/' . implode('/', array_filter(explode('/', $directory), static fn(string $part): bool => $part !== '' && $part !== '.'));
		$ancestor = $directory;
		while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
			$ancestor = dirname($ancestor);
		}
		$realAncestor = realpath($ancestor);
		if ($realAncestor === false) throw new \RuntimeException('Cannot resolve ActivityPub key directory.');
		$resolved = rtrim(rtrim($realAncestor, '/') . '/' . ltrim(substr($directory, strlen($ancestor)), '/'), '/');
		foreach ([DIR_ROOT, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $public) {
			$public = $public === '' ? false : realpath($public);
			if ($public !== false && ($resolved === $public || str_starts_with($resolved, rtrim($public, '/') . '/'))) {
				throw new \RuntimeException('ActivityPub keys cannot be stored inside the web root.');
			}
		}
		return $this->keyBaseDir = $directory;
	}

	/**
	 * PublicKey PEM from DB
	 */
	public function getPublicKeyPem(string $actorName): string {
			$this->database->connect();
			$actorNameEsc = $this->database->escape($actorName);
			$row = $this->database->singleQuery("
					SELECT a.publicKey FROM actors a JOIN users u ON u.id = a.userId
			WHERE u.username = '$actorNameEsc'
			");
			return $row['publicKey'] ?? '';
	}

	/**
	 * PrivateKey PEM from file
	 */
	public function getPrivateKeyPem(string $actorName): string {
			$this->ensureKeys($actorName);
			return file_get_contents($this->getPrivateFile($actorName)) ?: '';
	}

	/**
	 * Ensure private key exists, generate if missing
	 */
	public function ensureKeys(string $actorName): void {
			$dir = $this->getActorDir($actorName);
			if (is_link($dir) || (!is_dir($dir) && !mkdir($dir, 0700, true))) {
					throw new \RuntimeException("Cannot create actor key directory: " . $dir);
			}
			@chmod($dir, 0700);

			$privateFile = $this->getPrivateFile($actorName);

			if (is_link($privateFile)) throw new \RuntimeException('Invalid ActivityPub private key path.');
		if (!is_file($privateFile)) {
					$this->generateKeys($actorName, $privateFile);
			}
	}

	/**
	 * Generate RSA keypair: private → file, public → DB
	 */
	private function generateKeys(string $actorName, string $privateFile): void {
			$config = [
					"private_key_bits" => 4096,
					"private_key_type" => OPENSSL_KEYTYPE_RSA
			];

			$res = openssl_pkey_new($config);
			if ($res === false) {
					throw new \RuntimeException("Failed to generate RSA keypair: " . openssl_error_string());
			}

			// Private key → file
			if (!openssl_pkey_export($res, $privatePem)) {
					throw new \RuntimeException("Failed to export private key: " . openssl_error_string());
			}
			if (file_put_contents($privateFile, $privatePem, LOCK_EX) !== strlen($privatePem)) {
			throw new \RuntimeException('Unable to write ActivityPub key.');
		}
			@chmod($privateFile, 0600);

			// Public key → DB
			$details = openssl_pkey_get_details($res);
			if ($details === false || empty($details['key'])) {
					throw new \RuntimeException("Failed to extract public key");
			}
			$publicPem = $details['key'];

			$this->database->connect();
			$actorNameEsc = $this->database->escape($actorName);
			$pubEsc       = $this->database->escape($publicPem);

			$this->database->nonQuery("
					UPDATE actors a JOIN users u ON u.id = a.userId
			SET a.publicKey = '$pubEsc'
			WHERE u.username = '$actorNameEsc'
			");
	}

	private function getActorDir(string $actorName): string {
			return $this->getKeyDir() . '/' . $this->sanitize($actorName);
	}

	private function getPrivateFile(string $actorName): string {
			return $this->getActorDir($actorName) . '/private.pem';
	}

	private function sanitize(string $actorName): string {
			return preg_replace('/[^a-zA-Z0-9_\-]/', '_', strtolower($actorName));
	}
}

