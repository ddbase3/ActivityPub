# ActivityPub 5.1

BASE3's provider-backed ActivityPub server. Local identities and publications are data supplied by CommunicationFoundation account/post providers discovered through IClassMap. No local AP login/user/post database exists.

## Installation

See [docs/deployment.md](docs/deployment.md). Requires PHP 8.2+, OpenSSL, cURL, mysqli and CoreFoundation 5.1.16+, CommunicationFoundation 5.1+. Project composition binds IDatabase, IMigrationRunner (DatabaseMigrationRunner), IStateStore, IRequest, ILogger and the existing ActivityPubRoute. Use a canonical HTTPS origin in [base] url and an absolute private [directories] data path. [activitypub] keydir defaults to activitypub/keys beneath data. The key directory and account key files must be owned by the web/worker user, outside the document root.

The ActivityPub migration provider owns five versioned tables. It is discovered by the normal bootstrap runner; Demo needs no schema and no seed SQL. The publication job prepares signing keys and the publication ledger. Reads do not mutate local data.

## Public protocol

WebFinger, NodeInfo, actor, Atom, inbox, outbox, followers/following, featured/media/favorites/liked collections, and dereferenceable Note/Create objects. The sender signs GET/POST using RSA HTTP Signatures (Cavage draft, SHA-256). On inbox POST the exact digest, request target, date, canonical host and remote actor-owned key are verified. No redirects, public DNS/IP destinations only, bounded response bodies. Follow, Undo, Like, public replies and addressed messages, remote Note Update/Delete are handled. Follow queues a signed Accept followed by up to 20 currently prepared public posts, oldest first. Each remote server decides what to show. The demo has no outbound interactive follows, likes or messages, no shared inbox, OAuth, Mastodon client API, local editor or registration.

## Jobs

The existing BASE3 IJob worker discovers activitypubpublicationjob and activitypubdeliveryjob. Each has priority 1. CLI-only maintenance invokes the same work services:

```sh
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=deliver
php index.php --name=activitypubmaintenance --out=json --action=status
php index.php --name=activitypubmaintenance --out=json --action=messages
```

A state-store lease prevents overlapping publication and delivery jobs. Delivery uses a database lease, stable IDs, bounded batches, eight attempts and backoff. At-least-once delivery is intentional; a receiver should deduplicate. No remote content is rendered by the local site. Incoming messages remain plain text in the DB and CLI-only.

## Public identity and withdrawal

Account IDs and post IDs are stable forever. URLs use /users/{account} and /ap/objects/{account}.{post}. No rename or reuse after withdrawal. The publication ledger contains only IDs, content fingerprints, revisions and active flags; the provider remains authoritative. Provider enumeration must be complete or throw. Removing a post in a complete snapshot makes it unavailable locally; the worker queues Delete to current and known historical delivery recipients. Deleted actor keys must remain available until deletion deliveries finish. Remote caches or copies cannot be forcibly purged. Actor Delete may fail on receivers lacking a cached signing key after actor withdrawal. Before removing a provider, intentionally withdraw its content with the worker while the key storage is still available. Avoid restoring old IDs from backup. Current limits: 500 accounts, 2000 posts/account, 5000 documents/snapshot, 20 historical posts per new follower. An empty successful provider snapshot means withdrawal, not an outage.

## Tests

From the BASE3 root: `phpunit -c plugin/ActivityPub/phpunit.xml` and `phpunit -c plugin/ActivityPubDemo/phpunit.xml`. The database integration test requires an empty dedicated schema whose name begins activitypub_test_ and ACTIVITYPUB_TEST_HOST, ACTIVITYPUB_TEST_USER, ACTIVITYPUB_TEST_PASSWORD and ACTIVITYPUB_TEST_DB environment variables. Never use the production schema. The test removes only its own five tables on completion. Run `php plugin/ActivityPub/test/verify-http.php https://base3.de` after preparation. These commands exercise code; live Mastodon and Pixelfed tests remain required.

See PRIVACY.md for data and current limitations.
