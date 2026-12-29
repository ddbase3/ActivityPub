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

use Base3\CoreFoundation\Api\IBase;

/** Protocol response owner, not a generic web output. */
interface IActivityPubEndpoint extends IBase {

	/**
	 * Dispatch an ActivityPub route match and set the HTTP response status and content type.
	 * @param array $match Route parameters produced by ActivityPubRoute.
	 * @return string Serialized response (including protocol errors).
	 */
	public function getOutput(array $match): string;
}
