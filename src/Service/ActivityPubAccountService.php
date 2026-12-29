<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Service;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;

/**
 * Account service for ActivityPub local users.
 * Handles creation, lookup and login verification.
 */
final class ActivityPubAccountService implements IActivityPubAccountService {

	public function __construct(
		private readonly IDatabase $database,
		private readonly IActivityPubKeyService $keyService,
		private readonly IConfiguration $configuration
	) {}

	/**
	 * Create a new local user + actor entry and generate keys.
	 */
	public function createAccount(string $username, string $email, string $password): int {
		$baseUrl = rtrim($this->configuration->getString('base', 'url'), '/');
		if (parse_url($baseUrl, PHP_URL_SCHEME) !== 'https' || !parse_url($baseUrl, PHP_URL_HOST)) {
			throw new \RuntimeException('ActivityPub requires a configured HTTPS base URL.');
		}
		$this->database->connect();
		$usernameEsc = $this->database->escape($username);
		$emailEsc    = $this->database->escape($email);
		$passHash    = password_hash($password, PASSWORD_BCRYPT);
		$passEsc     = $this->database->escape($passHash);

		// Insert user
		$sqlUser = "
			INSERT INTO users (username, email, passwordHash)
			VALUES ('$usernameEsc', '$emailEsc', '$passEsc')
		";
		$this->database->nonQuery($sqlUser);
		if ($this->database->isError()) {
			throw new \RuntimeException("Unable to insert ActivityPub user.");
		}
		$userId = (int)$this->database->insertId();
		if ($userId <= 0) {
			throw new \RuntimeException("ActivityPub user insert returned no ID.");
		}

		// Canonical URIs in /users/... style
		$actorUri = $baseUrl . "/users/" . rawurlencode($username);
		$inbox    = "$actorUri/inbox";
		$outbox   = "$actorUri/outbox";

		$actorUriEsc = $this->database->escape($actorUri);
		$inboxEsc    = $this->database->escape($inbox);
		$outboxEsc   = $this->database->escape($outbox);

		// Insert actor
		$sqlActor = "
			INSERT INTO actors (userId, uri, type, inbox, outbox, publicKey)
			VALUES ($userId, '$actorUriEsc', 'Person', '$inboxEsc', '$outboxEsc', '')
		";
		$this->database->nonQuery($sqlActor);
		if ($this->database->isError()) {
			throw new \RuntimeException("Unable to insert ActivityPub actor.");
		}
		$actorId = (int)$this->database->insertId();
		if ($actorId <= 0) {
			throw new \RuntimeException("ActivityPub actor insert returned no ID.");
		}

		// Generate keys and sync publicKey into DB
		$this->keyService->ensureKeys($username);

		return $actorId;
	}

	/**
	 * Resolve actorId by username.
	 */
	public function getActorIdByUsername(string $username): ?int {
		$this->database->connect();
		$usernameEsc = $this->database->escape($username);
		$row = $this->database->singleQuery("
			SELECT a.id FROM actors a JOIN users u ON u.id = a.userId WHERE u.username = '$usernameEsc'
		");
		return $row ? (int)$row['id'] : null;
	}

	/**
	 * Resolve actor by userId.
	 */
	public function getActorByUserId(int $userId): ?array {
		$this->database->connect();
		$row = $this->database->singleQuery("
			SELECT * FROM actors WHERE userId = $userId
		");
		return $row ?: null;
	}

	/**
	 * Verify login credentials, return userId or null.
	 */
	public function verifyLogin(string $username, string $password): ?int {
		$this->database->connect();
		$usernameEsc = $this->database->escape($username);
		$row = $this->database->singleQuery("
			SELECT id, passwordHash FROM users WHERE username='$usernameEsc'
		");
		if ($row && password_verify($password, $row['passwordHash'])) {
			return (int)$row['id'];
		}
		return null;
	}
}

