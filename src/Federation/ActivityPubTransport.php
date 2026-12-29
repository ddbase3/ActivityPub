<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Federation;

use Base3\ActivityPub\Api\IActivityPubKeyService;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubUrl;
use RuntimeException;

/** Bounded, TLS-verified signed federation HTTP. Redirects and non-public destinations are disallowed. */
final class ActivityPubTransport implements IActivityPubTransport {

	public function __construct(private readonly ActivityPubUrl $url, private readonly IActivityPubKeyService $keys) {}

	/** @return array{host:string,target:string} @throws RuntimeException For non-HTTPS/ambiguous targets. */
	public static function target(string $uri): array {
		if (strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $uri) || !filter_var($uri, FILTER_VALIDATE_URL)) throw new RuntimeException('Invalid federation URL.');
		$p = parse_url($uri);
		if (!$p || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
			|| (isset($p['port']) && $p['port'] !== 443)) throw new RuntimeException('Unsupported federation URL.');
		$host = strtolower($p['host'] ?? '');
		if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/D', $host)
			|| $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
			throw new RuntimeException('Federation requires a public DNS host.');
		}
		return ['host' => $host, 'target' => ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '')];
	}

	public static function isPublicIp(string $ip): bool {
		// PHP 8.2+ FILTER_FLAG_GLOBAL_RANGE excludes IANA special-purpose, private and reserved networks.
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) return false;
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return true;
		$packed = inet_pton($ip);
		if ($packed === false || strlen($packed) !== 16 || (ord($packed[0]) & 0xe0) !== 0x20) return false;
		// Avoid mapped, translation and tunneled address ranges.
		return !str_starts_with($packed, "\x20\x02") && !str_starts_with($packed, "\x20\x01\x00\x00");
	}

	private function resolve(string $host): string {
		$records = dns_get_record($host, DNS_A | DNS_AAAA);
		if ($records === false) throw new RuntimeException('Federation DNS lookup failed.');
		$addresses = [];
		foreach ($records as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if ($ip === null) continue;
			if (!self::isPublicIp($ip)) throw new RuntimeException('Federation DNS target is not public.');
			$addresses[] = $ip;
		}
		if (!$addresses) throw new RuntimeException('Federation host has no public address.');
		// Prefer IPv4 where available, but never perform an unpinned DNS lookup in cURL.
		foreach ($addresses as $ip) if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $ip;
		return '[' . $addresses[0] . ']';
	}

	/** @return array<string,string> Signed header values for the exact URI and body. */
	public function headers(string $method, string $uri, string $actor, ?string $body): array {
		$target = self::target($uri);
		$date = gmdate('D, d M Y H:i:s') . ' GMT';
		$names = '(request-target) host date';
		$signing = '(request-target): ' . strtolower($method) . ' ' . $target['target'] . "\nhost: " . $target['host'] . "\ndate: " . $date;
		$headers = ['Host' => $target['host'], 'Date' => $date, 'Accept' => 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"'];
		if ($body !== null) {
			$digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
			$headers['Digest'] = $digest;
			$headers['Content-Type'] = 'application/activity+json';
			$names .= ' digest';
			$signing .= "\ndigest: " . $digest;
		}
		$key = $this->keys->getPrivateKeyPem($actor);
		if (!openssl_sign($signing, $signature, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Cannot sign federation request.');
		$headers['Signature'] = 'keyId="' . $this->url->actor($actor) . '#main-key",algorithm="rsa-sha256",headers="' . $names . '",signature="' . base64_encode($signature) . '"';
		return $headers;
	}

	/** Fetch one verified HTTPS actor document; remote JSON is data, never a fetched JSON-LD context. */
	public function getActor(string $uri, string $local): array {
		$result = $this->request('GET', $uri, $local, null);
		if ($result['status'] !== 200) throw new RuntimeException('Remote actor is unavailable.');
		$actor = json_decode($result['body'], true, 64, JSON_THROW_ON_ERROR);
		if (!is_array($actor) || ($actor['id'] ?? null) !== $uri) throw new RuntimeException('Remote actor identity mismatch.');
		return $actor;
	}

	public function deliver(string $inbox, string $local, string $body): int {
		return $this->request('POST', $inbox, $local, $body)['status'];
	}

	private function request(string $method, string $uri, string $actor, ?string $body): array {
		$target = self::target($uri);
		$ip = $this->resolve($target['host']);
		$headers = [];
		foreach ($this->headers($method, $uri, $actor, $body) as $name => $value) $headers[] = $name . ': ' . $value;
		$handle = curl_init($uri);
		if (!$handle) throw new RuntimeException('Cannot initialize federation HTTP.');
		$response = '';
		$headerBytes = 0;
		try {
			$options = [
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_CUSTOMREQUEST => $method,
				CURLOPT_FOLLOWLOCATION => false,
				
				CURLOPT_PROXY => '',
				CURLOPT_RESOLVE => [$target['host'] . ':443:' . $ip],
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_TIMEOUT => 8,
				CURLOPT_USERAGENT => 'BASE3-ActivityPub/5.1',
				CURLOPT_PATH_AS_IS => true,
				CURLOPT_HEADERFUNCTION => static function($ch, string $line) use (&$headerBytes): int {
					$headerBytes += strlen($line);
					return $headerBytes <= 65536 ? strlen($line) : 0;
				},
				CURLOPT_WRITEFUNCTION => static function($ch, string $chunk) use (&$response): int {
					if (strlen($response) + strlen($chunk) > 1048576) return 0;
					$response .= $chunk;
					return strlen($chunk);
				}
			];
			if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR] = 'HTTPS';
			else $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
			if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
			if (!curl_setopt_array($handle, $options) || curl_exec($handle) === false) throw new RuntimeException('Federation HTTP request failed.');
			return ['status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $response];
		} finally { curl_close($handle); }
	}
}
