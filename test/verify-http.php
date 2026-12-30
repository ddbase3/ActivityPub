<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$base = rtrim($argv[1] ?? '', '/');
if (!preg_match('#^https://[a-zA-Z0-9.-]+$#D', $base)) { fwrite(STDERR, "Usage: php verify-http.php https://host [--editorial|--discovery] [handle ...]\n"); exit(2); }

function http(string $uri, ?string $post = null, string $accept = 'application/activity+json, application/jrd+json'): array {
	$ch = curl_init($uri);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15,
		CURLOPT_HTTPHEADER => ['Accept: ' . $accept, 'Content-Type: application/activity+json']]);
	if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
	try {
		$body = curl_exec($ch);
		if ($body === false) throw new RuntimeException('HTTP failed: ' . $uri);
		return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), $body, (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
	} finally { curl_close($ch); }
}
function check(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}
function document(string $uri, string $mime = 'application/activity+json'): array {
	[$status, $type, $body] = http($uri);
	check($status === 200 && str_starts_with($type, $mime), $uri . ': HTTP ' . $status . ', ' . $type);
	return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
}

try {
	$host = parse_url($base, PHP_URL_HOST);
	$editorial = in_array('--editorial',$argv,true);
	$discovery = in_array('--discovery',$argv,true);
	$handles = array_values(array_filter(array_slice($argv,2),static fn($arg) => !in_array($arg,['--editorial','--discovery'],true)));
	$verifiedTagPages = [];
	$noteUrls = [];
	$demo = !$handles && !$editorial;
	check($demo || $handles !== [], 'Specify gallery handles for editorial verification');
	foreach ($demo ? ['landscapes','ballet','demonews'] : $handles as $name) {
		check(preg_match('/^[a-z0-9_]{1,64}$/D', $name) === 1, 'Invalid handle');
		$wf = document($base . '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $name . '@' . $host), 'application/jrd+json');
		$actorUri = $wf['links'][0]['href'];
		check($wf['subject'] === 'acct:' . $name . '@' . $host && str_starts_with($actorUri, $base . '/users/'), 'WebFinger actor URI mismatch');
		$actor = document($actorUri);
		check($actor['id'] === $actorUri && $actor['type'] === 'Person' && $actor['preferredUsername'] === $name, 'Actor mismatch');
		check($actor['publicKey']['owner'] === $actorUri && openssl_pkey_get_public($actor['publicKey']['publicKeyPem']) !== false, 'Invalid public key');
		if ($discovery) {
			check(($actor['discoverable'] ?? false) === true, 'Actor is not discoverable');
			echo "OK $name: discovery, actor identity and key (independent of posts and followers)\n";
			continue;
		}
		$collection = document($actor['outbox']);
		if ($demo) check($collection['totalItems'] === 3, 'Expected exactly 3 demo posts');
		else if (!$editorial) check($collection['totalItems'] > 0, 'Pilot gallery has no prepared posts');
		$page = document($collection['first']);
		check(count($page['orderedItems']) === min(20,$collection['totalItems']), 'Missing outbox items');
		$featured = document($actor['featured']);
		if ($demo) check(count($featured['orderedItems']) === 3, 'Featured collection missing posts');
		if ($collection['totalItems'] > 20) {
			$last = document($collection['last']);
			check(count($last['orderedItems']) === (($collection['totalItems']-1)%20)+1, 'Incorrect last page');
		}
		if ($actor['url'] !== $actorUri) {
			[$status,,,$location] = http($actorUri,null,'text/html');
			check($status === 303 && $location === $actor['url'], 'Actor browser redirect mismatch');
		}
		if ($editorial) {
			$tags = array_values(array_filter($actor['tag'] ?? [],static fn($tag) => ($tag['type'] ?? '') === 'Hashtag'));
			check(array_column($tags,'name') === ['#balletphotography','#ballerina','#ballet'],'Missing profile hashtags');
			check(str_starts_with(strip_tags($actor['summary']),'#balletphotography #ballerina #ballet '),'Missing separator after profile hashtags');
			foreach ($tags as $tag) {
				check($tag['href'] === $base.'/ap/tags/'.substr($tag['name'],1),'Invalid profile hashtag URI');
				check(str_contains($actor['summary'],'<a href="'.$tag['href'].'" class="mention hashtag"'),'Profile hashtag not linked');
			}
			$website = array_values(array_filter($actor['attachment'] ?? [],static fn($field) => ($field['type'] ?? '') === 'PropertyValue' && ($field['name'] ?? '') === 'Website'));
			check(count($website) === 1 && $actor['url'] !== $actorUri && str_contains($website[0]['value'],'href="'.htmlspecialchars($actor['url'],ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8').'"'),'Missing canonical Website profile field');
			foreach (array_filter($actor['tag'],static fn($tag) => ($tag['type'] ?? '') === 'Mention') as $mention) {
				check($mention['href'] !== $actorUri && str_starts_with($mention['href'],$base.'/users/'),'Invalid profile mention');
				check(!str_contains($actor['summary'],'href="'.$mention['href'].'"'),'Generated account link must not appear in the profile summary');
				$target = document($mention['href']);
				check($target['id'] === $mention['href'] && ($target['discoverable'] ?? false) && $mention['name'] === '@'.$target['preferredUsername'].'@'.$host,'Related profile mismatch');
				// The site-owned master is intentionally not an unbounded directory of every gallery.
				if ($target['url'] !== $base.'/') {
					$links = array_filter($target['tag'] ?? [],static fn($tag) => ($tag['type'] ?? '') === 'Mention');
					check(in_array($actorUri,array_column($links,'href'),true),'Missing reciprocal profile link: '.$mention['href']);
				}
			}
		}
		foreach ($page['orderedItems'] as $create) {
			check($create['type'] === 'Create', 'Outbox activity must be Create');
			$note = document($create['object']['id']);
			check($note['id'] === $create['object']['id'] && $note['attributedTo'] === $actorUri, 'Note identity mismatch');
			$activity = document($create['id']);
			check($activity['object']['id'] === $note['id'] && $activity['object']['url'] === $note['id'], 'Activity dereference mismatch');
			check($note['url'] === $note['id'] && $create['object']['url'] === $note['id'], 'Note URL is not the unique publication occurrence URL');
			check(!isset($noteUrls[$note['url']]), 'Duplicate Note URL across the checked outboxes');
			$noteUrls[$note['url']] = true;
			if ($editorial) {
				// The XRM provider places the canonical photo detail URL in the caption.
				check(preg_match('/<a href="([^"]+)" rel="nofollow noopener noreferrer">/', $note['content'], $link) === 1, 'Missing canonical photo link');
				$canonical = html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
				[$status,,,$location] = http($note['id'],null,'text/html');
				check($status === 303 && $location === $canonical && $canonical !== $note['url'], 'Note browser redirect mismatch');
			}

			if ($editorial) {
				$tags = array_values(array_filter($note['tag'] ?? [],static fn($tag) => ($tag['type'] ?? '') === 'Hashtag'));
				$names = array_column($tags,'name');
				check(count($names) >= 15 && count($names) <= 20 && count($names) === count(array_unique($names)), 'Invalid hashtag count or duplicates');
				check(array_slice($names,0,3) === ['#balletphotography','#ballerina','#ballet'], 'Missing mandatory hashtag prefix');
				foreach ($tags as $tag) {
					$nameTag = $tag['name'];
					$href = $base . '/ap/tags/' . rawurlencode(substr($nameTag,1));
					check(preg_match('/^#[a-z][a-z0-9]{1,39}$/D',$nameTag) === 1 && ($tag['href'] ?? null) === $href, 'Invalid hashtag URI');
					check(str_contains($note['content'],'<a href="'.$href.'" class="mention hashtag" rel="tag">#<span>'.substr($nameTag,1).'</span></a>'), 'Hashtag not linked in caption');
					check(str_contains(strip_tags($note['content']),$nameTag),'Missing hashtag text');
				}
				// Verify the two priority tags, including the ballerina timeline acceptance target.
				foreach (array_slice($tags,0,2) as $primaryTag) {
					$primary = $primaryTag['href'];
					$primaryName = $primaryTag['name'];
					if (!isset($verifiedTagPages[$primary])) {
						$archive = document($primary);
						check($archive['id'] === $primary && $archive['type'] === 'OrderedCollection' && $archive['name'] === $primaryName,'Hashtag collection mismatch');
						$archivePage = document($archive['first']);
						check($archivePage['partOf'] === $primary && $archivePage['orderedItems'] !== [] && count($archivePage['orderedItems']) <= 20,'Empty or invalid hashtag collection page');
						// The collection returns Note URIs, not an independent set of content IDs.
						foreach ($archivePage['orderedItems'] as $objectUri) {
							check(str_starts_with($objectUri,$base.'/ap/objects/'),'Foreign item in local hashtag collection');
							$item = document($objectUri);
							check(in_array($primaryName,array_column($item['tag'],'name'),true),'Unrelated item in local hashtag collection');
						}
						[$status,$mime,$body] = http($primary,null,'text/html');
						check($status === 200 && str_starts_with($mime,'text/html') && str_contains($body,$primaryName),'Hashtag browser endpoint failed');
						$verifiedTagPages[$primary] = $archivePage;
					}
					if (!isset($verifiedTagPages[$primary]['next'])) {
						check(in_array($note['id'],$verifiedTagPages[$primary]['orderedItems'],true),'Prepared Note missing from complete hashtag collection');
					}
				}
				$mentions = array_values(array_filter($note['tag'],static fn($tag) => ($tag['type'] ?? '') === 'Mention'));
				check($mentions !== [], 'Expected at least one related public account in editorial pilot');
				foreach ($mentions as $mention) {
					check($mention['href'] !== $actorUri && str_starts_with($mention['href'],$base.'/users/'), 'Invalid related actor URI');
					$target = document($mention['href']);
					check($target['id'] === $mention['href'] && $mention['name'] === '@'.$target['preferredUsername'].'@'.$host,'Related actor mismatch');
				}
			}
			foreach ($note['attachment'] as $media) {
				[$status, $mime, $body] = http($media['url']);
				check($status === 200 && str_starts_with($mime, 'image/jpeg') && str_starts_with($body, "\xff\xd8"), 'Missing JPEG: ' . $media['url']);
			}
		}
		[$status] = http($actor['inbox'], '{"id":"https://remote.example/users/test#follows/1","actor":"https://remote.example/users/test","type":"Follow","object":"' . $actorUri . '"}');
		check($status === 401, 'Unsigned Follow did not return 401: ' . $status);
		echo "OK $name: discovery, key, outbox, featured, media, browser negotiation, unique Note URLs, unsigned denial" . ($editorial ? ", hashtags, related accounts, profile fields, reciprocal profile metadata" : "") . "\n";
	}
	[$status] = http($base . '/.well-known/webfinger?resource=' . rawurlencode('acct:missing_activitypub_demo@' . $host));
	check($status === 404, 'Unknown actor did not return 404');
	[$status] = http($base . '/activitypubmaintenance.json?action=messages');
	check($status === 403, 'Public maintenance endpoint was not blocked');
	echo "OK unknown actor and public maintenance denial\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
