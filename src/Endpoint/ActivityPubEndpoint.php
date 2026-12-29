<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Endpoint;

use Base3\ActivityPub\Api\IActivityPubAccountService;
use Base3\ActivityPub\Api\IActivityPubEndpoint;
use Base3\ActivityPub\Federation\ActivityPubInboxService;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Throwable;

final class ActivityPubEndpoint implements IActivityPubEndpoint {

	private const PAGE_SIZE = 20;

	public function __construct(
		private readonly IRequest $request,
		private readonly IActivityPubAccountService $accounts,
		private readonly ActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubDocuments $documents,
		private readonly ActivityPubInboxService $inbox,
		private readonly ILogger $logger
	) {}

	public static function getName(): string { return 'activitypubendpoint'; }

	public function getOutput(array $match): string {
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		try {
			$kind = $match['ap'];
			$method = $this->request->server('REQUEST_METHOD', 'GET');
			if ($kind === 'inbox') {
				if ($method !== 'POST') throw new ProtocolException(405, 'method_not_allowed');
				$contentType = strtolower((string)$this->request->server('CONTENT_TYPE', ''));
				if (!preg_match('#^application/(activity\+json|ld\+json|json)(?:\s*;|$)#D', $contentType)) throw new ProtocolException(415, 'unsupported_content_type');
				$this->account($match['user']);
				$body = file_get_contents('php://input', false, null, 0, 262145);
				if ($body === false) throw new ProtocolException(400, 'invalid_body');
				$this->inbox->receive($match['user'], (string)$this->request->server('REQUEST_URI', ''), $this->request->allServer(), $body);
				http_response_code(202);
				return '';
			}
			if ($method !== 'GET' && $method !== 'HEAD') throw new ProtocolException(405, 'method_not_allowed');
			$type = match($kind) {
				'webfinger' => 'application/jrd+json',
				'nodeinfo', 'nodeinfowellknown' => 'application/json',
				'feed' => 'application/atom+xml',
				default => 'application/activity+json'
			};
			$body = $this->read($match);
			http_response_code(200);
			header('Content-Type: ' . $type . '; charset=utf-8');
			return $method === 'HEAD' ? '' : (is_array($body) ? ActivityPubDocuments::json($body) : $body);
		} catch (ProtocolException $e) {
			return $this->error($e->status, $e->getMessage());
		} catch (Throwable $e) {
			$this->logger->error('ActivityPub protocol request failed.', ['exception_type' => get_class($e)]);
			return $this->error(503, 'service_unavailable');
		}
	}

	private function error(int $status, string $code): string {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		if ($status === 503) header('Retry-After: 30');
		return ActivityPubDocuments::json(['error' => $code]);
	}

	private function account(string $id): ICommunicationAccount {
		$row = $this->repository->publication($id);
		if ($row !== null && !(bool)$row['active']) throw new ProtocolException(410, 'actor_withdrawn');
		$account = $this->accounts->getAccount($id);
		if ($account === null) throw new ProtocolException(404, 'actor_not_found');
		if ($row === null) throw new ProtocolException(503, 'actor_not_prepared');
		return $account;
	}

	private function notes(string $local, bool $featured = false, bool $media = false): array {
		$rows = $this->repository->publications();
		$result = [];
		foreach ($this->accounts->getPosts($local) as $post) {
			if (!(bool)($rows[$local . '.' . $post->getId()]['active'] ?? false)) continue;
			if ($featured && !$post->isFeatured()) continue;
			$note = $this->documents->note($post);
			if ($media && !$note['attachment']) continue;
			$result[] = $note;
		}
		return $result;
	}

	private function read(array $match): array|string {
		$base = $this->url->base();
		$kind = $match['ap'];
		if ($kind === 'webfinger') {
			$resource = $this->request->get('resource');
			if (!is_string($resource) || strlen($resource) > 1024) throw new ProtocolException(400, 'invalid_resource');
			if (preg_match('/^acct:([a-z0-9_]{1,64})@([^@]+)$/D', $resource, $m) && strtolower($m[2]) === strtolower($this->url->host())) {
				$local = $m[1];
			} elseif (str_starts_with($resource, $base . '/users/') && preg_match('/^[a-z0-9_]{1,64}$/D', $local = substr($resource, strlen($base . '/users/')))) {
				// Canonical actor URL lookups are also supported.
			} else throw new ProtocolException(404, 'resource_not_found');
			$this->account($local);
			$actor = $this->url->actor($local);
			return ['subject' => 'acct:' . $local . '@' . $this->url->host(), 'aliases' => [$actor],
				'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => $actor]]];
		}
		if ($kind === 'nodeinfowellknown') return ['links' => [
			['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0', 'href' => $base . '/nodeinfo/2.0'],
			['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.1', 'href' => $base . '/nodeinfo/2.1']
		]];
		if ($kind === 'nodeinfo') {
			$rows = $this->repository->publications();
			$users = 0;
			$posts = 0;
			foreach ($this->accounts->getAccounts() as $a) {
				$local = $a->getId();
				if (!(bool)($rows[$local]['active'] ?? false)) continue;
				$users++;
				foreach ($this->accounts->getPosts($local) as $post) if ((bool)($rows[$local . '.' . $post->getId()]['active'] ?? false)) $posts++;
			}
			return ['version' => $match['version'], 'software' => ['name' => 'base3-activitypub', 'version' => '5.1.0'],
				'protocols' => ['activitypub'], 'services' => ['inbound' => [], 'outbound' => []],
				'openRegistrations' => false, 'usage' => ['users' => ['total' => $users], 'localPosts' => $posts], 'metadata' => (object)[]];
		}
		$local = $match['user'];
		$account = $this->account($local);
		$actor = $this->url->actor($local);
		if ($kind === 'actor') return $this->documents->actor($account);
		if ($kind === 'object' || $kind === 'activity') {
			$key = $local . '.' . $match['id'];
			$row = $this->repository->publication($key);
			if ($row !== null && !(bool)$row['active']) throw new ProtocolException(410, 'post_withdrawn');
			$post = $this->accounts->getPosts($local)[$match['id']] ?? null;
			if (!$post || $row === null) throw new ProtocolException(404, 'post_not_found');
			$note = $this->documents->note($post);
			return $kind === 'activity' ? $this->documents->create($note) : $note;
		}
		if ($kind === 'feed') return $this->feed($account, $this->notes($local));
		$uri = $actor . '/' . $kind;
		if ($kind === 'collections/featured') {
			$notes = $this->notes($local, true);
			return ['@context' => ActivityPubDocuments::AS, 'id' => $uri, 'type' => 'OrderedCollection', 'totalItems' => count($notes), 'orderedItems' => $notes];
		}
		$items = match($kind) {
			'outbox' => array_map(fn($note) => $this->documents->create($note), $this->notes($local)),
			'collections/media' => $this->notes($local, false, true),
			'followers' => array_column($this->repository->followers($local), 'remote_uri'),
			'following', 'collections/favorites', 'liked' => [],
			default => throw new ProtocolException(404, 'route_not_found')
		};
		return $this->collection($uri, $items);
	}

	private function collection(string $uri, array $items): array {
		$count = count($items);
		$last = max(1, (int)ceil($count / self::PAGE_SIZE));
		$page = $this->request->get('page');
		if ($page === null) return ['@context' => ActivityPubDocuments::AS, 'id' => $uri, 'type' => 'OrderedCollection', 'totalItems' => $count,
			'first' => $uri . '?page=1', 'last' => $uri . '?page=' . $last];
		if (!is_scalar($page) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$page) || (int)$page > $last) throw new ProtocolException(404, 'collection_page_not_found');
		$page = (int)$page;
		$result = ['@context' => ActivityPubDocuments::AS, 'id' => $uri . '?page=' . $page, 'type' => 'OrderedCollectionPage', 'partOf' => $uri,
			'orderedItems' => array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)];
		if ($page < $last) $result['next'] = $uri . '?page=' . ($page + 1);
		if ($page > 1) $result['prev'] = $uri . '?page=' . ($page - 1);
		return $result;
	}

	private function feed(ICommunicationAccount $account, array $notes): string {
		$esc = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
		$actor = $this->url->actor($account->getId());
		$updated = $notes[0]['updated'] ?? $notes[0]['published'] ?? gmdate('c', $account->getPublishedAt()->getTimestamp());
		$result = '<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom"><id>' . $esc($actor) . '</id><title>' . $esc($account->getName()) .
			'</title><updated>' . $esc($updated) . '</updated><author><name>' . $esc($account->getName()) . '</name></author><link rel="self" href="' . $esc($actor . '.atom') . '"/>';
		foreach ($notes as $note) $result .= '<entry><id>' . $esc($note['id']) . '</id><title>' . $esc($account->getName()) . '</title><updated>' .
			$esc($note['updated'] ?? $note['published']) . '</updated><link href="' . $esc($note['id']) . '"/><content type="html">' . $esc($note['content']) . '</content></entry>';
		return $result . '</feed>';
	}
}
