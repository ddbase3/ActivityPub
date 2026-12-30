<?php declare(strict_types=1);

namespace Base3\ActivityPub\Service;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use InvalidArgumentException;
use Throwable;

/** Read the source and federation ledger independently. Never creates or publishes content. */
final class ActivityPubDiagnostics {

	public function __construct(
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubKeyService $keys,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubWorkService $work,
		private readonly ActivityPubDocuments $documents,
		private readonly ILogger $logger
	) {}

	private static function failure(Throwable $e): array {
		return ['exception'=>$e::class,'location'=>basename($e->getFile()) . ':' . $e->getLine()];
	}

	private function accountStatus(string $local, ?ICommunicationAccount $account, ?array $row, bool $preview, bool $includePosts = true): array {
		$handle = $row['handle'] ?? $account?->getPreferredUsername();
		$result = ['actor'=>$this->url->actor($local),'handle'=>$handle,
			'address'=>$handle === null ? null : '@' . $handle . '@' . $this->url->host(),
			'profile'=>$account?->getProfileUrl(),'source_released'=>$account !== null,
			'posts'=>null,'key_ready'=>false,'prepared'=>(bool)($row['active'] ?? false),
			'retired'=>(bool)($row['retired'] ?? false)];
		if ($includePosts) {
			try { $result['posts'] = $account === null ? 0 : count($this->accounts->getPosts($local)); }
			catch (Throwable $e) { $result['post_source_error'] = self::failure($e); }
		}
		if (!$preview) {
			try { $result['key_ready'] = $this->keys->getPublicKeyPem($local) !== ''; }
			catch (Throwable $e) { $result['key_error'] = self::failure($e); }
		}
		return $result;
	}

	/** @return array Source readiness, persisted counters and last job results. */
	public function status(bool $preview = false): array {
		$result = ['origin'=>$this->url->base(),'accounts'=>(object)[],
			'federation'=>$this->repository->status(),'jobs'=>$this->work->status()];
		try { $accounts = $this->accounts->getAccounts(); }
		catch (Throwable $e) {
			$result['source_error'] = self::failure($e);
			return $result;
		}
		$items = [];
		foreach ($accounts as $local=>$account) {
			try { $items[$local] = $this->accountStatus($local, $account, $this->repository->publication($local), $preview); }
			catch (Throwable $e) { $items[$local] = ['error'=>'status_unavailable'] + self::failure($e); }
		}
		$result['accounts'] = (object)$items;
		return $result;
	}

	/**
	 * Shared read-only account inventory. The provider owns its complete public
	 * snapshot (including source identities without a ledger row), not a copy in
	 * the ActivityPub database. Only aggregate ledger data is joined here.
	 * @return list<array> Minimal public identities and local federation readiness.
	 * @throws \Throwable On incomplete source or database snapshots.
	 */
	public function inventory(): array {
		$source = $this->accounts->getAccounts();
		$actors = $this->repository->actorRecords();
		$totals = $this->repository->status();
		$counts = [];
		foreach ($totals['followers'] as $row) $counts[$row['local_id']]['followers'] = (int)$row['total'];
		foreach ($totals['publications'] as $row) {
			if ((bool)$row['active']) $counts[$row['local_id']]['active_count'] = (int)$row['total'];
		}
		foreach ($totals['deliveries'] as $row) {
			$key = match($row['status']) {
				'delivered' => 'accepted',
				'failed' => 'failed',
				'pending', 'retry', 'sending' => 'pending',
				default => null
			};
			if ($key !== null) {
				$id = $row['local_id'];
				$counts[$id][$key] = ($counts[$id][$key] ?? 0) + (int)$row['total'];
			}
		}
		$result = [];
		foreach (array_unique(array_merge(array_keys($source), array_keys($actors))) as $id) {
			$account = $source[$id] ?? null;
			$actor = $actors[$id] ?? null;
			$row = $this->accountStatus($id, $account, $actor, false, false);
			$prepared = $row['prepared'];
			$activeNotes = max(0, ($counts[$id]['active_count'] ?? 0) - (int)$prepared);
			$result[] = [
				'id'=>$id, 'name'=>$account?->getName() ?? $row['handle'] ?? $id,
				'handle'=>$row['handle'], 'actor'=>$row['actor'], 'address'=>$row['address'],
				'profile'=>$row['profile'], 'source_released'=>$row['source_released'],
				'prepared'=>$prepared, 'key_ready'=>$row['key_ready'],
				'status'=>match(true) {
					$row['retired'] => 'retired',
					$account === null && ($prepared || $activeNotes > 0) => 'withdrawal_pending',
					$account === null => 'withdrawn',
					$actor === null => 'not_prepared',
					!$prepared => 'paused',
					!$row['key_ready'] => 'key_unavailable',
					default => 'published'
				},
				'revision_time'=>$actor === null ? null : (int)$actor['revision_time'],
				'active_notes'=>$activeNotes, 'followers'=>$counts[$id]['followers'] ?? 0,
				'accepted'=>$counts[$id]['accepted'] ?? 0, 'pending'=>$counts[$id]['pending'] ?? 0,
				'failed'=>$counts[$id]['failed'] ?? 0,
				'can_retire'=>$actor !== null && !$row['retired'] && !$prepared && $account === null && $activeNotes === 0
			];
		}
		return $result;
	}

	/** The grid and its export share the same complete, authorized inventory query. */
	public function queryInventory(array $query = []): array {
		$search = $query['search'] ?? '';
		$sort = $query['sort'] ?? 'name';
		$direction = $query['direction'] ?? 'asc';
		$filters = $query['filters'] ?? [];
		$keys = ['id','name','handle','status','source_released','active_notes','followers','accepted','pending','failed','revision_time'];
		$states = ['published','not_prepared','paused','retired','withdrawn','withdrawal_pending','key_unavailable'];
		if (!is_string($search) || strlen($search) > 512 || !is_string($sort) || !in_array($sort, $keys, true) ||
			!in_array($direction, ['asc','desc'], true) || !is_array($filters) || array_diff(array_keys($filters), ['status','source_released'])) {
			throw new InvalidArgumentException('Invalid inventory query.');
		}
		$status = $filters['status'] ?? '';
		$released = $filters['source_released'] ?? '';
		if (!in_array($status, array_merge([''], $states), true) || !in_array($released, ['', '1', '0'], true)) {
			throw new InvalidArgumentException('Invalid inventory filters.');
		}
		$items = array_values(array_filter($this->inventory(), static function(array $row) use ($search, $status, $released): bool {
			if ($status !== '' && $row['status'] !== $status) return false;
			if ($released !== '' && (string)(int)$row['source_released'] !== $released) return false;
			if ($search === '') return true;
			foreach (['name','id','handle','address','profile'] as $key) {
				if (preg_match('/' . preg_quote($search, '/') . '/iu', (string)($row[$key] ?? '')) === 1) return true;
			}
			return false;
		}));
		usort($items, static function(array $a, array $b) use ($sort, $direction): int {
			$x = $a[$sort] ?? '';
			$y = $b[$sort] ?? '';
			$order = is_int($x) && is_int($y) || is_bool($x) && is_bool($y)
				? $x <=> $y : strnatcasecmp((string)$x, (string)$y);
			return ($direction === 'desc' ? -$order : $order) ?: strcmp($a['id'], $b['id']);
		});
		return $items;
	}

	/** Resolve a CLI handle exactly; preserve reserved identity precedence. */
	public function account(string $handle): array {
		if (!ActivityPubAccountService::validId($handle)) throw new InvalidArgumentException('Invalid handle.');
		$row = $this->repository->actorByHandle($handle);
		if ($row !== null) return $this->accountById($row['local_id'], $handle);
		try {
			$matches = array_filter($this->accounts->getAccounts(), static fn($account) => $account->getPreferredUsername() === $handle);
		} catch (Throwable $e) {
			return $this->diagnosticHeader($handle) + ['discovery'=>'source_unavailable','source_error'=>self::failure($e)] + $this->httpDiagnostics($handle, null);
		}
		if (count($matches) !== 1) {
			return $this->diagnosticHeader($handle) + ['discovery'=>count($matches) === 0 ? 'not_found' : 'ambiguous_source_handle'] + $this->httpDiagnostics($handle, null);
		}
		return $this->accountById(array_key_first($matches), $handle);
	}

	/**
	 * Read one exact source/ledger identity. The UI uses the stable ID, not an
	 * unreserved preferred handle which may be ambiguous.
	 * @param string $local Exact stable local ID.
	 * @param ?string $requestedHandle Previously validated CLI handle, if supplied.
	 * @return array Account readiness and bounded technical diagnostics.
	 * @throws InvalidArgumentException On malformed ID; unknown IDs return not_found.
	 */
	public function accountById(string $local, ?string $requestedHandle = null): array {
		if (!ActivityPubAccountService::validId($local) || ctype_digit($local)) throw new InvalidArgumentException('Invalid local ID.');
		$row = $this->repository->publication($local);
		$handle = $row['handle'] ?? $requestedHandle ?? $local;
		try {
			$account = $this->accounts->getAccount($local);
		} catch (Throwable $e) {
			return $this->diagnosticHeader($handle) + ['local_id'=>$local,'discovery'=>'source_unavailable','source_error'=>self::failure($e),
				'ledger'=>$this->repository->accountDiagnostics($local)] + $this->httpDiagnostics($handle, $local);
		}
		if ($row === null && $account === null) {
			return $this->diagnosticHeader($handle) + ['local_id'=>$local,'discovery'=>'not_found'] + $this->httpDiagnostics($handle, $local);
		}
		$handle = $row['handle'] ?? $account?->getPreferredUsername() ?? $handle;
		$result = $this->diagnosticHeader($handle);
		$status = $this->accountStatus($local, $account, $row, false);
		$result['account'] = $status;
		$result['discovery'] = match(true) {
			$status['retired'] => 'retired',
			$account === null => 'not_released',
			!$status['prepared'] => 'not_prepared',
			!$status['key_ready'] => 'key_unavailable',
			default => 'ready'
		};
		if ($result['discovery'] === 'ready') {
			try { $this->documents->actor($account, $status['handle']); }
			catch (Throwable $e) {
				$result['discovery'] = 'document_error';
				$result['document_error'] = self::failure($e);
			}
		}
		$result['local_id'] = $local;
		$result['ledger'] = $this->repository->accountDiagnostics($local);
		return $result + $this->httpDiagnostics($handle, $local);
	}

	private function diagnosticHeader(string $handle): array {
		return ['handle'=>$handle,'webfinger'=>$this->url->base() . '/.well-known/webfinger?resource=' .
			rawurlencode('acct:' . $handle . '@' . $this->url->host()),'jobs'=>$this->work->status()];
	}

	private function httpDiagnostics(string $handle, ?string $local): array {
		try {
			return ['recent_http'=>$this->recentHttp($handle, $local)];
		} catch (Throwable $e) {
			return ['recent_http'=>null, 'recent_http_error'=>self::failure($e)];
		}
	}

	private function recentHttp(string $handle, ?string $local): array {
		return array_values(array_filter($this->logger->getLogs('activitypub.http', 100),
			static function($entry) use ($handle, $local): bool {
				$event = json_decode((string)($entry['log'] ?? ''), true);
				return is_array($event) && (($event['handle'] ?? null) === $handle ||
					($local !== null && ($event['local_id'] ?? null) === $local));
			}));
	}

	/** @return array Bounded recent technical logs from existing BASE3 logging scopes. */
	public function logs(): array {
		$result = [];
		foreach (['http', 'jobs'] as $scope) {
			try { $result[$scope] = $this->logger->getLogs('activitypub.' . $scope, 100); }
			catch (Throwable $e) {
				$result[$scope] = null;
				$result[$scope . '_error'] = self::failure($e);
			}
		}
		return $result;
	}
}
