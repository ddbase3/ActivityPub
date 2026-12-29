<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/

namespace Base3\ActivityPub\Service;

use RuntimeException;

final class ProtocolException extends RuntimeException {
	public function __construct(public readonly int $status, string $error) { parent::__construct($error); }
}
