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
use Base3\ActivityPub\Service\ActivityPubHashtags;
use Base3\ActivityPub\Api\IActivityPubRepository;
use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Service\ProtocolException;
use Base3\CommunicationFoundation\Api\ICommunicationAccount;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Throwable;

final class ActivityPubEndpoint implements IActivityPubEndpoint {

	private const PAGE_SIZE = 20;

	public function __construct(
		private readonly IRequest $request,
		private readonly IActivityPubAccountService $accounts,
		private readonly IActivityPubRepository $repository,
		private readonly ActivityPubUrl $url,
		private readonly ActivityPubDocuments $documents,
		private readonly ActivityPubInboxService $inbox,
		private readonly ILogger $logger,
		private readonly IMvcView $view,
		private readonly ITranslation $translation
	) {}

	public static function getName(): string { return 'activitypubendpoint'; }

	public function getOutput(array $match): string {
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		$outcome = null;
		try {
			$kind = $match['ap'];
			$method = $this->request->server('REQUEST_METHOD', 'GET');
			if ($kind === 'inbox') {
				if ($method !== 'POST') throw new ProtocolException(405, 'method_not_allowed');
				$contentType = strtolower((string)$this->request->server('CONTENT_TYPE', ''));
				if (!preg_match('#^application/(activity\+json|ld\+json|json)(?:\s*;|$)#D', $contentType)) throw new ProtocolException(415, 'unsupported_content_type');
				$body = file_get_contents('php://input', false, null, 0, 262145);
				if ($body === false) throw new ProtocolException(400, 'invalid_body');
				$this->inbox->receive($match['user'], (string)$this->request->server('REQUEST_URI', ''), $this->request->allServer(), $body);
				http_response_code(202);
				return '';
			}
			if ($method !== 'GET' && $method !== 'HEAD') throw new ProtocolException(405, 'method_not_allowed');
			if ($kind === 'hashtag') {
				header('Vary: Accept');
				header('X-Robots-Tag: noindex, follow');
				$html = self::wantsHtml((string)$this->request->server('HTTP_ACCEPT', ''));
				$body = $this->hashtag($match['tag'] ?? null, $html);
				http_response_code(200);
				header('Content-Type: ' . ($html ? 'text/html' : 'application/activity+json') . '; charset=utf-8');
				return $method === 'HEAD' ? '' : (is_array($body) ? ActivityPubDocuments::json($body) : $body);
			}
			$type = match($kind) {
				'webfinger' => 'application/jrd+json',
				'nodeinfo', 'nodeinfowellknown' => 'application/json',
				'feed' => 'application/atom+xml',
				default => 'application/activity+json'
			};
			if (in_array($kind, ['actor','object'], true)) header('Vary: Accept');
			$browserPage = null;
			$body = $this->read($match, $browserPage);
			if ($kind === 'actor' && is_array($body) && isset($body['url'], $body['id']) && $body['url'] !== $body['id']) {
				$browserPage = $body['url'];
			}
			if ($browserPage !== null && self::wantsHtml((string)$this->request->server('HTTP_ACCEPT', ''))) {
				http_response_code(303);
				header('Location: ' . $browserPage);
				return '';
			}
			http_response_code(200);
			header('Content-Type: ' . $type . '; charset=utf-8');
			return $method === 'HEAD' ? '' : (is_array($body) ? ActivityPubDocuments::json($body) : $body);
		} catch (ProtocolException $e) {
			$outcome = ['reason'=>$e->getMessage()];
			return $this->error($e->status, $e->getMessage());
		} catch (Throwable $e) {
			$outcome = ['reason'=>'service_unavailable','exception'=>$e::class,'location'=>basename($e->getFile()) . ':' . $e->getLine()];
			return $this->error(503, 'service_unavailable');
		} finally {
			try {
				$kind = $match['ap'] ?? '';
				if ($outcome !== null || in_array($kind, ['webfinger','actor','inbox','outbox'], true)) {
					$event = ['route'=>$kind, 'http_status'=>http_response_code(), 'method'=>$this->request->server('REQUEST_METHOD', 'GET'), 'local_id'=>$match['user'] ?? null];
					if ($kind === 'webfinger') {
						$resource = $this->request->get('resource');
						if (is_string($resource) && preg_match('/^acct:([a-z0-9_]{1,64})@([^@]+)$/D', $resource, $m) &&
							strcasecmp($m[2], $this->url->host()) === 0) $event['handle'] = $m[1];
					}
					$this->logger->logLevel($outcome === null ? 'info' : 'warning', ActivityPubDocuments::json($event + ($outcome ?? [])), ['scope'=>'activitypub.http']);
				}
			} catch (Throwable) { /* Logging must never change the protocol response. */ }
		}
	}

	private function error(int $status, string $code): string {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		if ($status === 503) header('Retry-After: 30');
		return ActivityPubDocuments::json(['error' => $code]);
	}

	/** Explicit HTML requests redirect; absent/wildcard/AP Accept keeps protocol JSON. */
	public static function wantsHtml(string $accept): bool {
		$html = 0.0;
		$protocol = 0.0;
		foreach (explode(',', strtolower($accept)) as $part) {
			$sections = array_map('trim', explode(';', $part));
			$media = array_shift($sections);
			$q = 1.0;
			foreach ($sections as $section) {
				if (str_starts_with($section, 'q=')) $q = is_numeric(substr($section, 2)) ? (float)substr($section, 2) : 0.0;
			}
			$q = max(0.0, min(1.0, $q));
			if (in_array($media, ['text/html','application/xhtml+xml'], true)) $html = max($html, $q);
			if (in_array($media, ['application/activity+json','application/ld+json','application/json'], true)) $protocol = max($protocol, $q);
		}
		return $html > 0.0 && $html > $protocol;
	}

	private function account(string $id): ICommunicationAccount {
		$row = $this->repository->publication($id);
		if ($row !== null && (!(bool)$row['active'] || (bool)$row['retired'])) throw new ProtocolException(410, 'actor_unavailable');
		$account = $this->accounts->getAccount($id);
		if ($account === null) throw new ProtocolException(404, 'actor_not_found');
		if ($row === null) throw new ProtocolException(503, 'actor_not_prepared');
		return $account;
	}

	/** Complete local metadata for just one account; JSON serialization is page-bounded. */
	private function notes(string $local, bool $featured = false, bool $media = false): array {
		$rows = [];
		foreach ($this->repository->publications($local, true) as $row) {
			if ($row['source_id'] === null) continue;
			if (isset($rows[$row['source_id']])) throw new ProtocolException(503, 'inconsistent_publication');
			$rows[$row['source_id']] = $row;
		}
		$result = [];
		foreach ($this->accounts->getPosts($local) as $post) {
			$row = $rows[$post->getId()] ?? null;
			if ($row === null || ($featured && !$post->isFeatured()) || ($media && !$post->getPost()->getMedia())) continue;
			$result[] = [$post, explode('.', $row['object_key'], 2)[1], $row];
		}
		return $result;
	}

	/**
	 * Public tag resource. One bounded index page, then exact live source reads.
	 * Do not enumerate the entire provider catalog or expose withdrawn/stale tags.
	 */
	private function hashtag(?string $key, bool $html): array|string {
		if ($key === null || ActivityPubHashtags::key($key) !== $key) throw new ProtocolException(404,'hashtag_not_found');
		$uri = $this->url->hashtag($key);
		$page = $this->request->get('page');
		$cursor = $this->request->get('before');
		if ($page !== null && $page !== '1' && $page !== 1) throw new ProtocolException(404,'collection_page_not_found');
		$beforeTime = null;
		$beforeKey = '';
		if ($cursor !== null) {
			if ($page === null || !is_string($cursor) || !preg_match('/^(-?[0-9]{1,12}):([a-z0-9_]{1,64}\.[a-z0-9_]{1,64})$/D',$cursor,$m)) {
				throw new ProtocolException(400,'invalid_hashtag_cursor');
			}
			$beforeTime = (int)$m[1];
			$beforeKey = $m[2];
		}
		if (!$html && $page === null) {
			return ['@context'=>ActivityPubDocuments::AS,'id'=>$uri,'type'=>'OrderedCollection','name'=>'#'.$key,'first'=>$uri.'?page=1'];
		}
		$pageUri = $uri . '?page=1' . ($cursor === null ? '' : '&before=' . rawurlencode($cursor));
		$rows = $this->repository->hashtagRows($key,$beforeTime,$beforeKey,self::PAGE_SIZE+1);
		$more = count($rows) > self::PAGE_SIZE;
		$rows = array_slice($rows,0,self::PAGE_SIZE);
		$items = [];
		foreach ($rows as $row) {
			$post = $this->accounts->getPost($row['local_id'],$row['source_id']);
			if ($post === null || !in_array($key,ActivityPubHashtags::keys($post->getPost()->getTags()),true)) continue;
			// A second ledger read rules out a concurrent withdrawal after the candidate query.
			$current = $this->repository->publication($row['object_key']);
			$actor = $this->repository->publication($row['local_id']);
			if ($current === null || !(bool)$current['active'] || $current['source_id'] !== $row['source_id'] ||
				$actor === null || !(bool)$actor['active'] || (bool)$actor['retired']) continue;
			$id = $this->url->object($row['local_id'],explode('.',$row['object_key'],2)[1]);
			$url = $post->getPublicUrl() === null ? $id : $this->url->publicPage($post->getPublicUrl(),$id);
			$title = $post->getPost()->getTitle();
			$items[] = ['id'=>$id,'url'=>$url,'title'=>$title !== null && $title !== '' ? $title : $url];
		}
		$next = null;
		if ($more) {
			$last = $rows[count($rows)-1];
			$next = $uri . '?page=1&before=' . rawurlencode($last['published_at'] . ':' . $last['object_key']);
		}
		if (!$html) {
			$result = ['@context'=>ActivityPubDocuments::AS,'id'=>$pageUri,'type'=>'OrderedCollectionPage','partOf'=>$uri,'orderedItems'=>array_column($items,'id')];
			if ($next !== null) $result['next'] = $next;
			return $result;
		}
		$this->view->setPath(dirname(__DIR__,2));
		$this->view->setTemplate('Display/ActivityPubHashtag.php');
		foreach (['language','next','empty'] as $name) {
			$this->view->assign($name,$this->translation->translate('ActivityPub','hashtag',$name));
		}
		foreach (['tag'=>'#'.$key,'items'=>$items,'nextUrl'=>$next] as $name=>$value) $this->view->assign($name,$value);
		return $this->view->loadTemplate();
	}

	/** Resolve the existing document and, for an active Note, its separate canonical browser page. */
	private function read(array $match, ?string &$browserPage): array|string {
		$base = $this->url->base();
		$kind = $match['ap'];
		if ($kind === 'webfinger') {
			$resource = $this->request->get('resource');
			if (!is_string($resource) || strlen($resource) > 1024) throw new ProtocolException(400, 'invalid_resource');
			if (preg_match('/^acct:([a-z0-9_]{1,64})@([^@]+)$/D', $resource, $m) && strtolower($m[2]) === strtolower($this->url->host())) {
				$row = $this->repository->actorByHandle($m[1]);
			} elseif (str_starts_with($resource, $base . '/users/') && preg_match('/^[a-z0-9_]{1,64}$/D', $local = substr($resource, strlen($base . '/users/')))) {
				$row = $this->repository->publication($local);
				if ($row === null && $this->accounts->getAccount($local) !== null) throw new ProtocolException(503, 'actor_not_prepared');
			} else throw new ProtocolException(404, 'resource_not_found');
			if (!$row || $row['handle'] === null || !(bool)$row['active'] || (bool)$row['retired']) throw new ProtocolException(404, 'resource_not_found');
			$account = $this->account($row['local_id']);
			$actor = $this->url->actor($row['local_id']);
			$aliases = [$actor];
			if ($account->getProfileUrl() !== null) $aliases[] = $this->url->publicPage($account->getProfileUrl(), $actor);
			return ['subject' => 'acct:' . $row['handle'] . '@' . $this->url->host(), 'aliases' => $aliases,
				'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => $actor]]];
		}
		if ($kind === 'nodeinfowellknown') return ['links' => [
			['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0', 'href' => $base . '/nodeinfo/2.0'],
			['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.1', 'href' => $base . '/nodeinfo/2.1']
		]];
		if ($kind === 'nodeinfo') {
			$counts = $this->repository->activeCounts();
			return ['version' => $match['version'], 'software' => ['name' => 'base3-activitypub', 'version' => '5.4.2'],
				'protocols' => ['activitypub'], 'services' => ['inbound' => [], 'outbound' => []],
				'openRegistrations' => false, 'usage' => ['users' => ['total' => $counts['actors']], 'localPosts' => $counts['posts']], 'metadata' => (object)[]];
		}
		$local = $match['user'];
		$actor = $this->url->actor($local);
		if ($kind === 'actor') {
			$row = $this->repository->publication($local);
			if ($row !== null && (bool)$row['retired']) throw new ProtocolException(410, 'actor_retired');
			$account = $this->accounts->getAccount($local);
			if ($row === null) throw new ProtocolException($account === null ? 404 : 503, $account === null ? 'actor_not_found' : 'actor_not_prepared');
			if ($account === null || !(bool)$row['active']) {
				if (self::wantsHtml((string)$this->request->server('HTTP_ACCEPT', ''))) throw new ProtocolException(410, 'actor_unavailable');
				return $this->documents->pausedActor($local, $row['handle']);
			}
			$doc = $this->documents->actor($account, $row['handle']);
			return $this->documents->withRevision($doc, (int)($row['revision'] ?? 0), (int)($row['revision_time'] ?? 0));
		}
		$account = $this->account($local);
		if ($kind === 'object' || $kind === 'activity') {
			$key = $local . '.' . $match['id'];
			$row = $this->repository->publication($key);
			if ($row !== null && !(bool)$row['active']) throw new ProtocolException(410, 'post_withdrawn');
			if ($row === null || $row['source_id'] === null) throw new ProtocolException(404, 'post_not_found');
			$post = $this->accounts->getPost($local, $row['source_id']);
			if (!$post) throw new ProtocolException(404, 'post_not_found');
			$note = $this->documents->note($post, $match['id'], $row);
			if ($kind === 'object' && $post->getPublicUrl() !== null) {
				$browserPage = $this->url->publicPage($post->getPublicUrl(), $note['id']);
			}
			return $kind === 'activity' ? $this->documents->create($note) : $note;
		}
		$note = fn(array $item): array => $this->documents->note($item[0], $item[1], $item[2]);
		if ($kind === 'feed') return $this->feed($account, array_map($note, array_slice($this->notes($local), 0, 50)));
		$uri = $actor . '/' . $kind;
		if ($kind === 'collections/featured') {
			$items = $this->notes($local, true);
			// Small featured collections retain the accepted Mastodon/Pixelfed format.
			if (count($items) <= self::PAGE_SIZE && $this->request->get('page') === null) {
				return ['@context' => ActivityPubDocuments::AS, 'id' => $uri, 'type' => 'OrderedCollection', 'totalItems' => count($items), 'orderedItems' => array_map($note, $items)];
			}
			return $this->collection($uri, $items, $note);
		}
		return match($kind) {
			'outbox' => $this->collection($uri, $this->notes($local), fn(array $item) => $this->documents->create($note($item))),
			'collections/media' => $this->collection($uri, $this->notes($local, false, true), $note),
			'followers' => $this->collection($uri, array_column($this->repository->followers($local), 'remote_uri')),
			'following', 'collections/favorites', 'liked' => $this->collection($uri, []),
			default => throw new ProtocolException(404, 'route_not_found')
		};
	}

	private function collection(string $uri, array $items, ?callable $serialize = null): array {
		$count = count($items);
		$last = max(1, (int)ceil($count / self::PAGE_SIZE));
		$page = $this->request->get('page');
		if ($page === null) return ['@context' => ActivityPubDocuments::AS, 'id' => $uri, 'type' => 'OrderedCollection', 'totalItems' => $count,
			'first' => $uri . '?page=1', 'last' => $uri . '?page=' . $last];
		if (!is_scalar($page) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$page) || (int)$page > $last) throw new ProtocolException(404, 'collection_page_not_found');
		$page = (int)$page;
		$slice = array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
		$result = ['@context' => ActivityPubDocuments::AS, 'id' => $uri . '?page=' . $page, 'type' => 'OrderedCollectionPage', 'partOf' => $uri,
			'orderedItems' => $serialize === null ? $slice : array_map($serialize, $slice)];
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
