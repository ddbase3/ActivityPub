<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Output;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IRequest;
use InvalidArgumentException;

final class ActivityPubMaintenance implements IOutput {

	public function __construct(
		private readonly IRequest $request,
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubKeyService $keys,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubWorkService $work
	) {}

	public static function getName(): string { return 'activitypubmaintenance'; }

	public function getOutput(string $out = 'html', bool $final = false): string {
		if (PHP_SAPI !== 'cli' || !$this->request->isCli()) {
			http_response_code(403);
			return '{"error":"cli_only"}';
		}
		$result = match($this->request->get('action', 'status')) {
			'prepare' => $this->work->publish(),
			'deliver' => $this->work->deliver(),
			'messages' => ['messages' => $this->repository->messages()],
			'interactions' => $this->interactions(),
			'retire' => $this->work->retire($this->requiredHandle()),
			'preview' => $this->status(true),
			'status' => $this->status(),
			default => ['error' => 'unknown_action']
		};
		return ActivityPubDocuments::json($result) . "\n";
	}

	private function requiredHandle(): string {
		$handle = $this->request->get('account');
		if (!is_string($handle) || !preg_match('/^[a-z0-9_]{1,64}$/D', $handle)) throw new InvalidArgumentException('A valid --account handle is required.');
		return $handle;
	}

	private function interactions(): array {
		$id = $this->request->get('content_id');
		$offset = $this->request->get('offset', '0');
		if (!is_string($id) || strlen($id) > 191 || !preg_match('/^[a-z0-9_]+:[a-zA-Z0-9_:.\-]+$/D', $id)) throw new InvalidArgumentException('A valid --content_id is required.');
		if (!is_scalar($offset) || !preg_match('/^[0-9]{1,7}$/D', (string)$offset)) throw new InvalidArgumentException('Invalid offset.');
		return $this->repository->contentInteractions($id, $this->url->base(), (int)$offset);
	}

	private function status(bool $preview = false): array {
		$result = [];
		foreach ($this->accounts->getAccounts() as $account) {
			$local = $account->getId();
			$row = $this->repository->publication($local);
			$handle = $row['handle'] ?? $account->getPreferredUsername();
			$result[$local] = ['actor' => $this->url->actor($local), 'handle' => $handle, 'address' => '@' . $handle . '@' . $this->url->host(),
				'profile' => $account->getProfileUrl(), 'posts' => count($this->accounts->getPosts($local)),
				'key_ready' => !$preview && $this->keys->getPublicKeyPem($local) !== '',
				'prepared' => (bool)($row['active'] ?? false), 'retired' => (bool)($row['retired'] ?? false)];
		}
		return ['origin' => $this->url->base(), 'accounts' => (object)$result, 'federation' => $this->repository->status()];
	}
}
