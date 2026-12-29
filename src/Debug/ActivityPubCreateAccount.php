<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Debug;

use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IHelp;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Logger\Api\ILogger;

/**
 * Simple account creation endpoint for local users.
 * Restricted to local CLI maintenance; never accepts web requests.
 * Also inserts a first demo post with an image.
 */
final class ActivityPubCreateAccount implements IOutput, IHelp {

	public function __construct(
		private readonly IActivityPubAccountService $accountService,
		private readonly IRequest $request,
		private readonly IDatabase $database,
		private readonly ILogger $logger,
		private readonly IConfiguration $configuration
	) {}

	public static function getName(): string {
		return 'activitypubcreateaccount';
	}

	public function getOutput(string $out = 'html', bool $final = false): string {
		if (!$this->request->isCli()) {
			http_response_code(403);
			return '{"error":"forbidden"}';
		}
		$username = trim((string)($this->request->get('username') ?? ''));
		$email    = trim((string)($this->request->get('email') ?? ''));
		$password = trim((string)($this->request->get('password') ?? ''));

		if ($username === '' || $email === '' || $password === '') {
			header('HTTP/1.0 400 Bad Request');
			$msg = "Missing parameter: username, email and password are required.";
			$this->logger->warning("Account creation failed: $msg", ['scope' => 'ActivityPub']);
			return json_encode(['error' => $msg]);
		}

		try {
			// create local actor
			$actorId = $this->accountService->createAccount($username, $email, $password);

			$baseUrl = rtrim($this->configuration->getString('base', 'url'), '/');
			$actorUrl = $baseUrl . '/users/' . rawurlencode($username);

			// insert demo post
			$this->database->connect();
			$content   = "My first Fediverse post! 🎉";
			$mediaUrl  = $baseUrl . "/userfiles/ActivityPub/vyara.jpg";
			$createdAt = gmdate('Y-m-d H:i:s');
			$objectUri = $baseUrl . "/ap/objects/" . uniqid();

			$this->database->nonQuery("
				INSERT INTO objects (actorId, uri, type, content, mediaUrl, visibility, createdAt)
				VALUES ($actorId, '{$this->database->escape($objectUri)}', 'Note',
				        '{$this->database->escape($content)}', '{$this->database->escape($mediaUrl)}',
				        'public', '{$this->database->escape($createdAt)}')
			");
			$postId = (int)$this->database->insertId();

			$this->logger->info(
				"Created local account: $username (actorId=$actorId, url=$actorUrl, firstPost=$postId)",
				['scope' => 'ActivityPub']
			);

			return json_encode([
				'status'    => 'ok',
				'username'  => $username,
				'actorId'   => $actorId,
				'actorUrl'  => $actorUrl,
				'firstPost' => [
					'id'       => $postId,
					'uri'      => $objectUri,
					'content'  => $content,
					'mediaUrl' => $mediaUrl
				]
			]);

		} catch (\Throwable $e) {
			header('HTTP/1.0 500 Internal Server Error');
			$this->logger->error(
				"Account creation failed",
				['scope' => 'ActivityPub']
			);
			return json_encode(['error' => 'account_creation_failed']);
		}
	}

	public function getHelp(): string {
		return 'Creates a new local ActivityPub account. Params: username, email, password. Also inserts a first post with an image.';
	}
}
