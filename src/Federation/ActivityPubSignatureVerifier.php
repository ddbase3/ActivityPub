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

use Base3\ActivityPub\Service\ActivityPubUrl;
use Base3\ActivityPub\Api\IActivityPubTransport;
use Base3\ActivityPub\Service\ProtocolException;
use Throwable;

/** Verifies the deployed Fediverse draft HTTP Signature protocol (RSA SHA-256). */
final class ActivityPubSignatureVerifier {

	public function __construct(private readonly IActivityPubTransport $transport, private readonly ActivityPubUrl $url) {}

	/** Verifies raw request bytes and binding to the exact remote actor. No inbound activity is trusted before this returns.
	 * @param int|null $signedAt Receives the verified absolute HTTP Date in epoch seconds; null on failure.
	 * @return array Verified actor document.
	 * @throws ProtocolException Invalid signatures or unavailable remote keys.
	 */
	public function verify(string $local, string $actor, string $target, array $server, string $body, ?int &$signedAt = null): array {
		$signedAt = null;
		$this->checkActorUri($actor);
		$header = $server['HTTP_SIGNATURE'] ?? '';
		if (!is_string($header) || strlen($header) > 16384) throw new ProtocolException(401, 'invalid_signature');
		$params = $this->parameters($header);
		if (!isset($params['keyId'], $params['headers'], $params['signature'])) throw new ProtocolException(401, 'signature_required');
		if (isset($params['algorithm']) && !in_array(strtolower($params['algorithm']), ['rsa-sha256', 'hs2019'], true)) throw new ProtocolException(401, 'unsupported_signature_algorithm');
		$names = preg_split('/ +/', strtolower(trim($params['headers'])));
		if (!$names || count($names) !== count(array_unique($names)) || count($names) > 16 || array_diff(['(request-target)', 'host', 'date', 'digest'], $names)) throw new ProtocolException(401, 'insufficient_signed_headers');
		$host = $server['HTTP_HOST'] ?? '';
		$date = $server['HTTP_DATE'] ?? '';
		$digest = $server['HTTP_DIGEST'] ?? '';
		if (!is_string($host) || strtolower($host) !== strtolower($this->url->host()) || !is_string($date) || !is_string($digest)) throw new ProtocolException(401, 'invalid_signed_headers');
		// A signed relative Date ("now" or "today") would be replayable indefinitely.
		if (!preg_match('/^[A-Za-z]{3}, [0-9]{2} [A-Za-z]{3} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D', $date)) throw new ProtocolException(401, 'invalid_signed_headers');
		$when = strtotime($date);
		if ($when === false || gmdate('D, d M Y H:i:s', $when) . ' GMT' !== $date) throw new ProtocolException(401, 'invalid_signed_headers');
		if (abs(time() - $when) > 300) throw new ProtocolException(401, 'signature_expired');
		if (!preg_match('/^SHA-256=([A-Za-z0-9+\/=]+)$/iD', $digest, $d)
			|| !hash_equals(hash('sha256', $body, true), (string)base64_decode($d[1], true))) throw new ProtocolException(401, 'digest_mismatch');
		$lines = [];
		foreach ($names as $name) {
			if ($name === '(request-target)') $value = 'post ' . $target;
			elseif ($name === 'content-type') $value = $server['CONTENT_TYPE'] ?? '';
			elseif ($name === 'content-length') $value = $server['CONTENT_LENGTH'] ?? '';
			elseif (preg_match('/^[a-z0-9-]+$/D', $name)) $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '';
			else throw new ProtocolException(401, 'unsupported_signed_header');
			if (!is_string($value) || $value === '' || preg_match('/[\r\n]/', $value)) throw new ProtocolException(401, 'invalid_signed_header');
			$lines[] = $name . ': ' . $value;
		}
		$signature = base64_decode($params['signature'], true);
		if ($signature === false || strlen($signature) > 1024) throw new ProtocolException(401, 'invalid_signature');
		// Key ID must be an HTTPS identifier on the actor's origin. Never fetch an arbitrary keyId URL.
		$keyId = $params['keyId'];
		$keyUri = explode('#', $keyId, 2)[0];
		$this->checkActorUri($keyUri);
		if (strtolower((string)parse_url($keyUri, PHP_URL_HOST)) !== strtolower((string)parse_url($actor, PHP_URL_HOST))) throw new ProtocolException(401, 'key_actor_mismatch');
		try {
			$document = $this->transport->getActor($actor, $local);
		} catch (Throwable) { throw new ProtocolException(503, 'remote_key_unavailable'); }
		$key = $document['publicKey'] ?? null;
		$keys = is_array($key) && array_is_list($key) ? $key : [$key];
		foreach ($keys as $candidate) {
			if (!is_array($candidate) || ($candidate['id'] ?? null) !== $keyId || ($candidate['owner'] ?? null) !== $actor) continue;
			$pem = $candidate['publicKeyPem'] ?? null;
			if (!is_string($pem) || strlen($pem) > 8192) continue;
			$public = @openssl_pkey_get_public($pem);
			if ($public === false) continue;
			$details = openssl_pkey_get_details($public);
			if (!$details || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048 || $details['bits'] > 8192) continue;
			if (openssl_verify(implode("\n", $lines), $signature, $public, OPENSSL_ALGO_SHA256) === 1) {
				$signedAt = $when;
				return $document;
			}
		}
		throw new ProtocolException(401, 'signature_verification_failed');
	}

	private function parameters(string $value): array {
		$result = [];
		$rest = trim($value);
		while ($rest !== '') {
			if (!preg_match('/^([A-Za-z][A-Za-z0-9_-]*)="([^"\\\\\r\n]*)"(?:\s*,\s*|$)/D', $rest, $m)) throw new ProtocolException(401, 'invalid_signature');
			if (isset($result[$m[1]])) throw new ProtocolException(401, 'invalid_signature');
			$result[$m[1]] = $m[2];
			$rest = substr($rest, strlen($m[0]));
		}
		return $result;
	}

	private function checkActorUri(string $actor): void {
		try { ActivityPubTransport::target($actor); }
		catch (Throwable) { throw new ProtocolException(400, 'invalid_remote_identity'); }
	}
}
