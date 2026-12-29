<?php declare(strict_types=1);

/***************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 ***************************************************************/

namespace Base3\ActivityPub\Api;

use Base3\CoreFoundation\Api\IBase;

/**
 * Marker interface for ActivityPub endpoints.
 * Prevents them from being treated as generic IOutput.
 */
interface IActivityPubEndpoint extends IBase {

	/**
	 * Generate output for the matched ActivityPub route (JSON or Atom).
	 * @return string Serialized response body.
	 * Endpoint implementations may set the HTTP status.
	 */
	public function getOutput(): string;
}

