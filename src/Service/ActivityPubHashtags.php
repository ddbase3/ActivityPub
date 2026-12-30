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

/** Canonical tag identifiers shared by Note serialization, tag paths and the publication index. */
final class ActivityPubHashtags {

	/**
	 * Normalize a provider tag (with or without #). Lowercase ASCII letters;
	 * preserve other Unicode letters/numbers as supplied. No URLs or whitespace.
	 * @param string $value Provider tag value.
	 * @return ?string Canonical key, or null for unsupported/invalid input.
	 */
	public static function key(string $value): ?string {
		$value = strtolower(ltrim($value, '#'));
		return preg_match('/^[\pL\pN_]{1,80}$/uD', $value) === 1 ? $value : null;
	}

	/** @param string[] $tags Provider tags. @return string[] Distinct canonical keys, preserving source order. */
	public static function keys(array $tags): array {
		$result = [];
		foreach ($tags as $tag) {
			if (!is_string($tag)) continue;
			$key = self::key($tag);
			if ($key !== null) $result['#' . $key] = $key;
		}
		return array_values($result);
	}
}
