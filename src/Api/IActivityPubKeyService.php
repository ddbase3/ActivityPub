<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Api;

/**
 * Interface for ActivityPub key management.
 */
interface IActivityPubKeyService {

		/**
		 * Returns absolute path to key directory (base dir for all actors).
		 */
		public function getKeyDir(): string;

		/**
		 * Returns stored PEM-encoded public key for a local actor, or an empty string.
		 * @param string $actorName Local username.
		 * @return string Stored public key or empty string.
		 */
		public function getPublicKeyPem(string $actorName): string;

		/**
		 * Returns PEM-encoded private key for given actor (creates if missing).
		 */
		public function getPrivateKeyPem(string $actorName): string;

		/**
		 * Ensure keypair exists for given actor (creates if missing).
		 */
		public function ensureKeys(string $actorName): void;
}

