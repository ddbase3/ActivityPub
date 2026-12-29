<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Api;

/** Federation network boundary. Production implementation verifies TLS and signs requests. */
interface IActivityPubTransport {
	/**
	 * Fetch the exact requested remote actor via a signed HTTPS GET.
	 * @param string $uri Remote actor URI.
	 * @param string $local Local signing account ID.
	 * @return array Actor document whose id equals $uri.
	 * @throws \RuntimeException On identity, transport or response failure.
	 */
	public function getActor(string $uri, string $local): array;

	/**
	 * Deliver an already serialized activity via a signed HTTPS POST.
	 * @param string $inbox Valid remote inbox URI.
	 * @param string $local Local signing account ID.
	 * @param string $body Exact JSON bytes to sign.
	 * @return int HTTP response status.
	 * @throws \RuntimeException On transport failure.
	 */
	public function deliver(string $inbox, string $local, string $body): int;
}
