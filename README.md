# ActivityPub 5.3.4

Provider-backed ActivityPub server for BASE3. Source account and post providers
are discovered through CommunicationFoundation and IClassMap. No local AP login,
user or post database is introduced.

## Installation

PHP 8.2+, OpenSSL, cURL, mysqli, CoreFoundation 5.1.16+ and
CommunicationFoundation 5.3+. The project binds IDatabase, the existing
DatabaseMigrationRunner, IStateStore, IRequest, ILogger and ActivityPubRoute.
See [demo deployment](docs/deployment.md) and
[Contourz deployment](docs/contourz-deployment.md) and
[editorial upgrade](docs/contourz-editorial-deployment.md).

Use the canonical HTTPS origin configured in [base] url and an absolute,
private [directories] data path. [activitypub] keydir defaults to
activitypub/keys below data. The PHP/worker user must own the signing keys.
Migrations 001-010 own six federation tables. Migrations 006-010 add
identity, backfill, revision-time metadata, a derived hashtag index and
verified Follow transition times
without replacing existing IDs, keys, follower records or delivered
publication history.

## Federation

WebFinger, NodeInfo, actor, Atom, inbox, paged outbox, followers/following,
featured/media/favorites/liked collections, dereferenceable Note/Create.
Cavage RSA HTTP Signatures with SHA-256, verified actor-owned key, digest,
request target, canonical host and date; no redirects, public DNS/IP only.
Follow, Undo, Like, public replies, addressed messages and remote Note
Update/Delete are received. A verified Follow queues Accept immediately;
the existing delivery worker schedules historical posts in pages of 20.
It processes at most eight due deliveries per call. No remote gallery
enumeration in the inbox. Remote UI behavior depends on its server.

Remote servers may reuse the same Follow and Undo activity IDs after a
relationship changes. Their immutable receipt fingerprints remain checked.
A strictly newer verified absolute HTTP Date may change the relationship;
duplicates of the active Follow and stale/equal transitions cannot.
After a new accepted Follow the existing worker queues a new Accept and
one Create delivery per current Note, without changing Note/Create IDs.
A legacy receipt with unknown signed Date cannot be reused until five
minutes after the latest pre-upgrade receipt for that actor pair. The
sender must issue a newly signed request; an already captured signed
request cannot be replayed after a later transition. A remote server
signing an old payload anew cannot be distinguished from intent to repeat
that action. Source visibility checks, other activity deduplication and
withdrawal provenance are preserved. The receipt-key join explicitly converts its
computed digest to the stored ASCII binary collation, independent of the
MySQL connection collation (5.3.4).

No outbound interactive follow/like/message, OAuth, Mastodon client API,
registration, moderation UI or shared inbox is implemented here.

## Identity and release

Actor ID and signing key are immutable. The preferred username is reserved
at first preparation and independent of the source ID and later website
slug changes. An actor may advertise its canonical profile page. Each Note
has `url` equal to its own unique occurrence `id`, including when distinct
actors share a source photo. Remote servers may use both URL and ID as
unique post keys. Explicit HTML Accept on the existing Note endpoint gets
a 303 to the provider's separate same-origin canonical public page, when
provided. AP/wildcard requests retain protocol JSON. Caption links still
refer to the associated source page. No duplicate HTML gallery is generated.

The source publication key remains stable. First occurrence IDs use the
source key; after withdrawal a new occurrence ID is derived from its
monotonic generation. Previous IDs return a denial/tombstone status and
are never reused. Each occurrence may carry a shared content identity for
the CLI aggregation of distinct public Likes and replies across galleries.
Private addressed messages are excluded. This does not merge remote
Pixelfed/Mastodon counters or publish incoming text to the website.

Source absence is authoritative only on a successful complete read. Failures
are unavailable, not empty. A missing account is paused: no discovery,
public source profile, public collection or new interaction; previously
distributed notes are withdrawn. A minimal technical actor document and
public signing key remain resolvable for signed withdrawal and Undo/Delete.
The reserved handle and followers survive a pause. Resume with the same
source releases fresh Note occurrences. The explicit CLI retirement is
irreversible and requires an already reconciled, paused account with no
active source; it clears its follower and interaction records. Preserve
private signing keys until delivery work is complete. Remote copies and
remote deletion acceptance cannot be guaranteed.

## Operation

The existing BASE3 jobs are activitypubpublicationjob and
activitypubdeliveryjob. Do not configure a second scheduler or pipeline.
The publication job uses the shared state-store lease and a sweep cursor,
at most 25 accounts and 200 changed/withdrawn records per pass, with a
25-second work budget checked between account/record operations. Complete
source enumeration and an individual slow operation can exceed that target.
Each outbox response contains at most 20 serialized notes; the current
implementation reads the scoped gallery's full local metadata, not all
site posts, except an explicitly curated master portfolio may span galleries. No fixed 500 account / 2000 post cap remains.

CLI only:

```sh
php index.php --name=activitypubmaintenance --out=json --action=preview
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=status
php index.php --name=activitypubmaintenance --out=json --action=deliver
php index.php --name=activitypubmaintenance --out=json --action=messages
php index.php --name=activitypubmaintenance --out=json --action=interactions --content_id=xrm:<photo-uuid>
```

Preview does not create keys/publications; normal bootstrap still applies
pending migrations. Repeat prepare until remaining is false. Repeat deliver
to drain due work. Queue retries are leased and bounded to eight attempts.
Do not abruptly remove the content provider, database or key directory.
Permanent retirement: --action=retire --account=<reserved-handle> only after
intentional withdrawal and successful delivery; never use for ordinary
temporary unpublication.

## Tests

`phpunit -c plugin/ActivityPub/phpunit.xml` works without a second database:
signed protocol behavior, source identity, withdrawal/resume, queued
revocation, additive migration SQL using database doubles. The former
optional isolated database integration test is removed. PHPUnit doubles
do not establish real MySQL behavior. Apply migrations on the backed-up
installation through bootstrap and test there. For the demo run
`phpunit -c plugin/ActivityPubDemo/phpunit.xml` and
`php plugin/ActivityPub/test/verify-http.php https://base3.de`.
For a provider deployment pass handles to verify-http.php after the origin.
Live interop and production-scale timing are separate acceptance checks.

See PRIVACY.md.

## Editorial updates (5.3)

The existing CommunicationFoundation post tags become ordered Hashtag entries
and linked caption text. Related account IDs become Mention entries with
the reserved public handle and resolvable local actor URI, only when the
target has an active, non-retired actor record. They are links, not implicit
Follow actions or additional notification recipients. No third-party hashtag URL is hardwired.

A settings or relationship change modifies the existing publication
fingerprint, producing a signed Update of the same active Note. Migration
008 persists its revision instant. The outgoing Update, object, activity
and outbox use that instant, without incorporating it into the source
fingerprint. A previously unknown revision timestamp remains zero until a
change is reconciled. A new related actor may need the next regular sweep
before previously prepared posts contain reciprocal mentions. Remote indexing
and presentation (including applying edits to cached posts) depend on the
receiving server and must be checked with the actual client.

## Federated hashtags (5.3.1)

Each supported provider tag has a canonical same-origin `/ap/tags/<key>`
URI. The Note contains a Hashtag entry with name and href, and a matching
HTML anchor with `class="mention hashtag"` and `rel="tag"`. Create and
Update carry the same context and Note metadata. ASCII letters are
lowercased; other Unicode letters/numbers are preserved. Unsupported
characters and duplicate tags are excluded.

The tag URI serves an ActivityStreams OrderedCollection with keyset pages
of up to 20 existing Note URIs, or an HTML list of links to their canonical
public pages. HTML is marked noindex, follow, and does not duplicate photos
or captions. Migration 009 indexes occurrence/tag associations in the
existing publication repository. Each changed Note and its tag associations
are committed together; withdrawal removes its index entries. Each page
rechecks current source visibility, tag membership and the active ledger.
No additional provider, publication job, settings or source database is
introduced. A complete preparation sweep upgrades previous tagged Notes
with normal Update activities, preserving occurrence IDs.

This collection is local, not a global Fediverse search index. Pixelfed and
Mastodon maintain their own indexes of received public Notes; remote delivery,
indexing of updates and timeline inclusion must be tested separately. See
the editorial deployment guide for the ballerina tag acceptance check.

## Actor profile metadata and revisions (5.4)

The existing account catalog reads optional CommunicationFoundation account
metadata. Actor tag entries reuse the Note hashtag and mention serializer.
As of 5.4.1 only linked hashtags are prefixed to the full source summary,
with a literal space before the bio. Related accounts remain structured
Mention tags but are not rendered in the summary, since remote profile
renderers may flatten them into unlinked text. Notes retain their linked
mentions unchanged. The canonical
profile URL is also exposed as the interoperable Website PropertyValue
attachment (schema.org mapping used by Mastodon). Empty metadata is explicit
in actor documents, including redacted paused actors. The deployed remote
software decides whether to render those fields and limit names or bios.

The regular bounded publication sweep already rechecks all existing actors
and Notes. Any serialized change, including newly prepared related actors,
withdrawn links, website URLs, bio and caption edits, changes the existing
fingerprint and queues an Update for current followers. Actor IDs, handles,
photo occurrence IDs, signing keys and the existing queue stay unchanged.
A target prepared after a related actor has been processed is included in
the next completed sweep. Active Actor Updates share the persisted revision
instant with GET, as Notes already do. No new schema or job is required.

## Operational diagnostics and bounded reconciliation (5.4.2)

The existing maintenance output remains CLI only. See
[stability-deployment.md](docs/stability-deployment.md) for the diagnostic commands,
selected-account reconciliation, delivery outcomes and generic front-controller
rules. Discovery does not require followers or posts. HTTP acceptance of an outbound
activity is not confirmation of display or indexing on the remote instance.

## Shared maintenance operations (5.4.3)

The CLI output and the Contourz administration use
`ActivityPubMaintenanceActions` and the established `ActivityPubWorkService`.
All existing CLI action names remain: status, preview, diagnose, logs,
prepare, deliver, messages, interactions, retire. The UI can also address
stable local IDs and explicit selections without ambiguity. A selected
reconciliation uses the same bounded publication implementation and lock,
does not alter the automatic cursor, and reports remaining IDs. CLI selection
operations use --action=prepare_selected or --action=retire_selected with
--ids=local_id_1,local_id_2, and --action=diagnose_id --id=local_id. Retirement
remains explicit, irreversible and forbidden for released or active actors.

The administrative inventory joins the authoritative communication provider
snapshot and reserved actor records with aggregate ledger counts. It includes
not-yet-prepared accounts, withdrawn and retired actors. Locally published
means an active prepared actor and available signing key, not confirmation
that a server or client imported an activity. Accepted counts reflect the
currently retained HTTP-accepted delivery records.

An unavailable logging service is reported separately as recent_http_error,
http_error or jobs_error with a null corresponding log result. This does
not turn unavailable logging into an empty successful result. CLI callers
continue receiving the independent source and ledger diagnostics.

See the ContourzWebsite deployment guide for the operator UI and acceptance.
