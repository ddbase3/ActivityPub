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
if (!preg_match('#^https://[a-zA-Z0-9.-]+$#D', $base)) { fwrite(STDERR, "Usage: php verify-http.php https://host\n"); exit(2); }

function http(string $uri, ?string $post = null): array {
	$ch = curl_init($uri);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15,
		CURLOPT_HTTPHEADER => ['Accept: application/activity+json, application/jrd+json', 'Content-Type: application/activity+json']]);
	if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
	try {
		$body = curl_exec($ch);
		if ($body === false) throw new RuntimeException('HTTP failed: ' . $uri);
		return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), $body];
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
	foreach (['landscapes', 'ballet', 'demonews'] as $name) {
		$actorUri = $base . '/users/' . $name;
		$wf = document($base . '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $name . '@' . $host), 'application/jrd+json');
		check($wf['links'][0]['href'] === $actorUri, 'WebFinger actor URI mismatch');
		$actor = document($actorUri);
		check($actor['id'] === $actorUri && $actor['type'] === 'Person', 'Actor mismatch');
		check($actor['publicKey']['owner'] === $actorUri && openssl_pkey_get_public($actor['publicKey']['publicKeyPem']) !== false, 'Invalid public key');
		$collection = document($actor['outbox']);
		check($collection['totalItems'] === 3, 'Expected exactly 3 demo posts');
		$page = document($collection['first']);
		check(count($page['orderedItems']) === 3, 'Missing outbox items');
		check(count(document($actor['featured'])['orderedItems']) === 3, 'Featured collection missing posts');
		foreach ($page['orderedItems'] as $create) {
			check($create['type'] === 'Create', 'Outbox activity must be Create');
			$note = document($create['object']['id']);
			check($note['id'] === $create['object']['id'] && $note['attributedTo'] === $actorUri, 'Note identity mismatch');
			check(document($create['id'])['object']['id'] === $note['id'], 'Activity dereference mismatch');
			foreach ($note['attachment'] as $media) {
				[$status, $mime, $body] = http($media['url']);
				check($status === 200 && str_starts_with($mime, 'image/jpeg') && str_starts_with($body, "\xff\xd8"), 'Missing JPEG: ' . $media['url']);
			}
		}
		[$status] = http($actor['inbox'], '{"id":"https://remote.example/users/test#follows/1","actor":"https://remote.example/users/test","type":"Follow","object":"' . $actorUri . '"}');
		check($status === 401, 'Unsigned Follow did not return 401: ' . $status);
		echo "OK $name: discovery, key, outbox, featured, media, unsigned denial\n";
	}
	[$status] = http($base . '/.well-known/webfinger?resource=' . rawurlencode('acct:missing_activitypub_demo@' . $host));
	check($status === 404, 'Unknown actor did not return 404');
	[$status] = http($base . '/?name=activitypubmaintenance&out=json&action=messages');
	check($status === 403, 'Public maintenance endpoint was not blocked');
	echo "OK unknown actor and public maintenance denial\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
