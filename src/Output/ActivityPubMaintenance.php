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
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ActivityPubWorkService;
use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IRequest;

final class ActivityPubMaintenance implements IOutput {

	public function __construct(
		private readonly IRequest $request,
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubKeyService $keys,
		private readonly ActivityPubRepository $repository,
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
			'status' => $this->status(),
			default => ['error' => 'unknown_action']
		};
		return ActivityPubDocuments::json($result) . "\n";
	}

	private function status(): array {
		$result = [];
		foreach ($this->accounts->getAccounts() as $account) {
			$local = $account->getId();
			$result[$local] = ['actor' => $this->url->actor($local), 'posts' => count($this->accounts->getPosts($local)),
				'key_ready' => $this->keys->getPublicKeyPem($local) !== '',
				'prepared' => (bool)($this->repository->publication($local)['active'] ?? false)];
		}
		return ['origin' => $this->url->base(), 'accounts' => $result, 'federation' => $this->repository->status()];
	}
}
