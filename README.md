# ActivityPub 5.0.0

BASE3 module for Fediverse discovery, existing actor records, public
collections and public Atom/object representations. Module ID
`ActivityPub`, namespace `Base3\ActivityPub`, version 5.0.0.
Requires CoreFoundation and project-provided database, configuration
and logger implementations. The project selects the existing
`ActivityPubRoute` in its normal routing selector.

## Upgrade

Preserve the existing ActivityPub schema (`db/create.sql`), data,
actor identifiers, local account credentials and key directory.
There is no schema change in this release. Do not rerun this historical
installation SQL on an existing database; it is not an upgrade script.
A new deployment must install that schema before using database-backed
ActivityPub endpoints. In the site's private config, retain the
`[activitypub] keydir` setting and an HTTPS `[base] url`; relative
key directories are resolved below `[directories] data`.

NodeInfo and WebFinger remain routed via the existing `.well-known`
rewrite. The actor, feed, followers, following, outbox, collections,
liked and object paths retain their existing route names and media types.
Public reads do not release non-public posts or posts of private local
accounts. An actor without a stored public key returns 503 rather than
generating keys in the public read request. The old self-HTTP request
to discover a nonexistent shared inbox has been removed.

## Security boundary

The historical inbox accepted unverified remote Follow messages and
fetched remote actor/inbox URLs without a trustworthy inbound signature
or network-target validation. The supplied BASE3 modules have no
compatible federation verifier. Therefore the inbox continues to
return its GET collection but rejects POST with 501, without writing or
sending network requests. This release restores discovery and public
read routes, not full incoming federation. No separate route, fallback
authentication or implicit grant is provided.

The account-creation demonstration is local CLI maintenance only;
it is not public account registration. Private key material must remain
outside the served web root. The debug output does not return database
exception details.

## Tests

`test/ActivityPubRouteTest.php` covers route separation and denied
incoming activities. A real deployment must verify actor lookup, private
post exclusion, key paths and public responses with its existing data.
NodeInfo usage statistics and several collections are still legacy demo
metadata, not a complete federation implementation.

See [PRIVACY.md](PRIVACY.md). Licensed under GPL-3.0.
