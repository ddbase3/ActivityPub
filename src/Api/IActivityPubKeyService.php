<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Api;

/** Persistent local signing keys; public reads never provision keys. */
interface IActivityPubKeyService {
	/** @return string Absolute private key root. @throws \RuntimeException On unsafe configuration. */
	public function getKeyDir(): string;
	/** @param string $actorName Stable account ID. @return string Public PEM, empty only if absent. */
	public function getPublicKeyPem(string $actorName): string;
	/** @param string $actorName Stable account ID. @return string Private PEM. @throws \RuntimeException If unavailable. */
	public function getPrivateKeyPem(string $actorName): string;
	/** @param string $actorName Stable account ID. @return void Idempotently provisions a private key using exclusive locking. */
	public function ensureKeys(string $actorName): void;
}
