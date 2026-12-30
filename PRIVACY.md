# Privacy and data processing

ActivityPub exposes provider-authorized public profiles, descriptions,
posts, media, URLs, source identifiers, handles and protocol identities.
Remote servers may copy, cache, index or redistribute that data. Providers
must expose only content intended for unrestricted public distribution.

The six owned federation tables contain remote actor and inbox URLs,
follows, replay fingerprints, likes, reply/message plain text, stable
source IDs, shared content IDs, reserved handles, occurrence generation,
publication fingerprints/revisions/flags, delivery provenance and queue
payloads, and follower backfill cursors. No separate source content database
exists. RSA keys are stored in the private configured data directory outside
the web root (0600, actor directories 0700). HTTP uses HTTPS, verified
signatures, and public DNS/IP restrictions. Successful/cancelled deliveries
clear bodies; failed delivery bodies expire after 30 days. Reply and message
content expires after 30 days. Receipt hashes remain for replay protection;
delivery recipient metadata for public objects is retained for Delete.
Follow/Like state remains until verified Undo or deletion. Signed remote
actor deletion removes the targeted actor's data within the addressed
local account.

Removing a source photo withdraws its occurrences; removing a source
account pauses it and withdraws its notes. The account's reserved handle,
technical actor document and public key remain minimally resolvable to
support signed withdrawal; follows and interaction history remain for
resume. Explicit irreversible retirement clears follows and interactions
but retains stable IDs, keys and delivery evidence for protocol integrity.
Deleting remote copies cannot be guaranteed. A shared-photo CLI aggregate
contains public Likes and replies only, deduplicated by remote actor and
reply identity. No remote message or reply is rendered on the local site.

Private addressed messages are not encrypted end to end. Only addressed
messages are accepted and no public route returns them. CLI maintenance
may expose private contents to authorized site operators. Restrict shell,
DB, signing-key and backup access and prohibit SQL/debug body logging.
Remote servers receive publicly released posts and protocol signature
headers, without third-party API credentials. No remote media download
in inbox handling. The normal operator must establish retention of
long-lived provenance, keys and backups, handle erasure, review potential
international transfers, manage moderation and monitor transport failure
and abuse. Rate limiting at the web server remains necessary; no automated
operator moderation/erasure UI or compliance guarantee is provided.

## Editorial metadata (5.3)

Public hashtag strings and local public actor mentions are included in Note
captions, tag metadata and delivery payloads. Mention targets must already
be active and not retired. The publication ledger stores a revision instant
for edited Notes; existing retention rules apply. Mentions do not authorize
or create follow relationships, disclose unreleased relations, or address
private messages. Withdrawal of an actor or source relation removes affected
mentions during reconciliation, but remote caches may retain earlier copies.

## Public hashtag index (5.3.1)

The derived tag index stores only normalized public hashtag keys, existing
publication occurrence keys and their public publication timestamp. No
private interactions, source file copies or additional personal identifiers
are added. Association rows are replaced atomically with a changed Note and
removed during normal withdrawal. Tag collections exclude inactive or
retired accounts and recheck current source visibility and tags before
returning each Note URI or canonical page link. The HTML representation
contains only links and public titles and requests no search-engine indexing.
Database access and backups remain subject to the same controls as the
publication ledger. The local index cannot remove previously delivered
metadata from independent remote servers.

## Unique publication URLs (5.3.2)

Every Note advertises its existing occurrence identity as its URL, even
when several accounts share a single source photo. Canonical browser
redirects continue to resolve only a currently released source page. No
new identifiers, storage, permissions, recipients or data retention are
introduced. Reconciliation updates already distributed active Notes without
changing their object IDs, source identity or signing keys. Previously
ignored remote Notes may need to be fetched again by the remote server;
its indexing and cache state remain outside this plugin's control.


## Follow transitions (5.3.3)

The existing receipt table additionally retains the verified absolute HTTP
Date of the latest accepted Follow/Undo transition for each activity ID.
The existing local/remote receipt scope, signature verification, access
controls and retention apply. No new table, source data, public field or
recipient is introduced. Previously verified receipts and historical
delivery provenance are preserved. A new accepted Follow may retransmit
currently public Notes to that explicitly following actor, using the
existing delivery queue and occurrence IDs. Superseded queued Follow
deliveries are cancelled; private message and Like deduplication remains
unchanged. Remote caches can retain previously imported data or decline to
import a repeated activity.


## Follow receipt comparison (5.3.4)

The existing receipt-key comparison explicitly uses its stored ASCII binary
collation. No changes to data categories, identifiers, recipients, access,
storage, retention or deletion are introduced. Receipt fingerprints and
Follow transition ordering remain unchanged.

## Actor metadata (5.4)

Public profile hashtags, independently released reciprocal relationship
links and canonical website fields are included in active Actor documents.
Since 5.4.1 relationship tags remain structured actor metadata only, without
additional generated account references in the summary. Note mentions remain
unchanged. Targets must have active, non-retired actor identities. The source remains
the authority for released relations. Pause clears the summary, tags and
website fields; normal reconciliation updates surviving related profiles.
The existing revision timestamp and delivery queue carry changes to existing
followers under the same retention/access rules. No new tables, credential
copies or notification recipients are added. Remote servers may retain
prior documents, limit profile fields, or decline to apply an Update.

## Operational diagnostics (5.4.2)

Migration 011 adds technical attempt/result timestamps, numeric HTTP status and
a bounded technical error code to the existing delivery rows. Historical
delivery rows have null values for metadata not recorded at that time. The
metadata follows the existing delivery retention and withdrawal provenance
rules. It does not contain remote response bodies, signatures or keys.
The existing BASE3 logger receives scope `activitypub.http` with request
route, method, response code, validated local handle/identity where applicable,
and technical failure classification; scope `activitypub.jobs` receives
job outcomes and technical errors. No request bodies, remote recipient
identities, source text, remote responses or IP addresses are included by
these new logs. Existing logging retention and access controls apply;
the operator must verify suitable retention and restrict exports.
Latest job outcomes and times reside in the existing StateStore. The CLI
diagnostic output includes public source identifiers and bounded ledger rows,
without remote addresses or message contents. No public admin endpoint is added.

The authorized administration reuses existing technical metadata and
maintenance operations; no additional publication or private-message
store exists. Its account inventory/export includes public account IDs,
release status, aggregate ledger counters and revision timestamps, not
private keys, individual recipient lists or message bodies. The explicit
messages maintenance action still exposes the same bounded recent incoming
message content to authorized administrators. Retention and deletion stay
with the existing repository. The diagnostic logger failure is explicitly
reported without remote response bodies or credentials.
