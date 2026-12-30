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

use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CommunicationFoundation\Dto\CommunicationAccountMetadata;
use Base3\CommunicationFoundation\Api\ICommunicationPublishedPost;

/** Single catalog of currently public provider-backed identities and publications. */
interface IActivityPubAccountService {

	/** Complete public account enumeration, indexed by stable account ID. @return array<string,ICommunicationAccount> @throws \RuntimeException Invalid or incomplete provider data. */
	public function getAccounts(): array;

	/** @param string $id Public account ID. @return ?ICommunicationAccount Null only if absent. */
	public function getAccount(string $id): ?ICommunicationAccount;

	/**
	 * Read the optional metadata of the existing account provider.
	 * @param string $id Stable public account ID.
	 * @return ?CommunicationAccountMetadata Null when no public metadata is supplied.
	 * @throws \RuntimeException On conflicting or unavailable provider data.
	 * Read-only; never creates or activates an actor.
	 */
	public function getAccountMetadata(string $id): ?CommunicationAccountMetadata;

	/** @param string $id Public account ID. @return array<string,ICommunicationPublishedPost> Complete published snapshot, newest first. @throws \RuntimeException On incomplete/conflicting results. */
	public function getPosts(string $id): array;

	/**
	 * Resolve one currently eligible provider item without full account enumeration.
	 * @param string $id Stable source account ID.
	 * @param string $postId Stable source publication ID.
	 * @return ?ICommunicationPublishedPost Null if not currently publishable.
	 * @throws \RuntimeException On conflicting or unavailable provider data.
	 */
	public function getPost(string $id, string $postId): ?ICommunicationPublishedPost;
}
