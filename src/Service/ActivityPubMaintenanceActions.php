<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Service;

use Base3\ActivityPub\Api\IActivityPubRepository;
use InvalidArgumentException;

/**
 * One maintenance action dispatcher for the CLI and authorized administration.
 * The entry points own authorization and request protection; the work service
 * owns the existing federation lock, limits and persistent job results.
 */
final class ActivityPubMaintenanceActions {

	public function __construct(
		private readonly ActivityPubDiagnostics $diagnostics,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubWorkService $work
	) {}

	/**
	 * @param string $action Maintenance action (CLI and UI share all names).
	 * @param array $parameters Validated transport-independent parameters.
	 * @return array Actual read or work result, including partial/error markers.
	 * @throws InvalidArgumentException On invalid input.
	 */
	public function execute(string $action, array $parameters = []): array {
		return match($action) {
			'prepare' => $this->work->publish(isset($parameters['account']) ? $this->handle($parameters['account']) : null),
			'prepare_selected' => $this->work->publishSelected($this->selection($parameters['ids'] ?? null)),
			'deliver' => $this->work->deliver(),
			'messages' => ['messages' => $this->repository->messages()],
			'interactions' => $this->interactions($parameters),
			'retire' => $this->work->retire($this->handle($parameters['account'] ?? null)),
			'retire_selected' => $this->work->retireSelected($this->selection($parameters['ids'] ?? null)),
			'preview' => $this->diagnostics->status(true),
			'status' => $this->diagnostics->status(),
			'diagnose' => $this->diagnostics->account($this->handle($parameters['account'] ?? null)),
			'diagnose_id' => $this->diagnostics->accountById($this->handle($parameters['id'] ?? null)),
			'logs' => $this->diagnostics->logs(),
			default => ['error' => 'unknown_action']
		};
	}

	private function selection(mixed $value): array {
		if (!is_array($value) || !$value || count($value) > 5000 || !array_is_list($value)) {
			throw new InvalidArgumentException('Invalid account selection.');
		}
		foreach ($value as $id) $this->handle($id);
		return $value;
	}

	private function handle(mixed $value): string {
		if (!is_string($value) || !ActivityPubAccountService::validId($value)) throw new InvalidArgumentException('A valid account handle or ID is required.');
		return $value;
	}

	private function interactions(array $parameters): array {
		$id = $parameters['content_id'] ?? null;
		$offset = $parameters['offset'] ?? '0';
		if (!is_string($id) || strlen($id) > 191 || !preg_match('/^[a-z0-9_]+:[a-zA-Z0-9_:.\-]+$/D', $id)) throw new InvalidArgumentException('A valid content_id is required.');
		if (!is_scalar($offset) || !preg_match('/^[0-9]{1,7}$/D', (string)$offset)) throw new InvalidArgumentException('Invalid offset.');
		return $this->repository->contentInteractions($id, $this->url->base(), (int)$offset);
	}
}
