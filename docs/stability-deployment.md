# Stable publication and diagnostics

## Scope and evidence

This candidate is based on the preceding ActivityPub 5.4.1 and ContourzWebsite
5.3.0 sources. It preserves actor IDs, signing keys, occurrence IDs, existing
follows, interactions, and storage. No database reset, external delivery
replay, new source or new router is introduced. No PHP runtime or live host
is available in the preparation workspace; the included runtime regressions
and real Apache/nginx and federation acceptance tests are NOT yet executed.
Do not treat this candidate as an accepted production release.

## Front controller

The root .htaccess is a generic standalone configuration. Static resources
and the server-managed ACME file path bypass the front controller. Every
other request, including standardized discovery URLs, reaches index.php
with the original request URI and query. Existing BASE3 route registration
decides which plugin handles it. An nginx deployment must implement the
same static/private/front-controller boundary in its server configuration,
not hardcode federation paths. The old plugin installation .htaccess
copies must not be reinstalled. The old SSE response-header hacks are
not a supported protocol negotiation mechanism; transport configuration
belongs to the webserver. Actual SSE behavior must be checked on the host.

## Preflight and reversible deployment

First apply and verify the candidate in a non-production copy of the
document root using the existing PHP and PHPUnit configuration. No second
database is required for the included unit tests. Do not execute live
maintenance in a copy wired to production. Before an approved production
deployment, stop the existing publication, photo sync and delivery jobs and
wait for all runs to finish. Back up the root .htaccess, affected plugin
directories (including install copies), existing database and private keys
using the site's normal backup procedure. Extract the single ZIP and run:

```sh
sh plugin/ActivityPub/install/remove-obsolete-routing.sh
find plugin/ActivityPub/src plugin/ActivityPub/test plugin/ContourzWebsite/src plugin/ContourzWebsite/test -name '*.php' -print0 | xargs -0 -n1 php -l
phpunit -c plugin/ActivityPub/phpunit.xml
phpunit -c plugin/XrmCommunication/phpunit.xml
phpunit -c plugin/ContourzWebsite/test/ActivityPub/phpunit.xml
php plugin/ContourzWebsite/test/ContourzSyncRegressionSmoke.php
php plugin/ContourzWebsite/test/ContourzDataComparisonSmoke.php
php plugin/ContourzWebsite/test/BackendCompositionSmoke.php
```

Bootstrap applies additive migration 011. Historical outcome details stay
NULL rather than being inferred. Existing migration versions are unchanged.
If regression/host checks fail, restore the previous source and .htaccess
including deleted installation copies, before resuming the old jobs.
Migration 011 only adds four nullable columns; the previous application
can ignore them. Do not drop columns or erase delivery history to roll back.
A rollback following actual external federation cannot undo what the remote
server already accepted. Test first, before enabling work.

## Discovery and publication

```sh
php index.php --name=contourzdatacomparisonoutput --out=json --data=status
php index.php --name=activitypubmaintenance --out=json --action=status
php index.php --name=activitypubmaintenance --out=json --action=diagnose --account=svetlinaiskrenova
php plugin/ActivityPub/test/verify-http.php https://contourz.photo --discovery svetlinaiskrenova
```

Read source release, prepared ledger, key availability and actor generation
separately. A reserved actor works without a follower. Prepared posts are
not a prerequisite for discovery; posting failures must not erase a valid
actor. No actor is generated during an HTTP GET. Unknown WebFinger handles
are not resolved by enumerating the entire provider catalog on public
requests. The CLI diagnosis checks the source for an unreserved handle.
It therefore distinguishes not_found from not_prepared. A known source
actor URI without a ledger row returns temporary unavailability.

The source job cycles through its existing tasks, with a durable cursor
and independent last outcomes. The actual freshness depends on the worker
schedule, duration of a complete cycle, and photo sync. The ActivityPub
publication sweep advances through accounts, including paused ones; failures
are recorded, not silently confused with absence. A large partial account
continues on its next sweep. The live release checks still deny withdrawn
source content before remote deletion finishes. A source scan failure
does not authorize withdrawals. Existing actor signing keys are never
silently regenerated when missing.

For a targeted reconciliation (not a forced repost or an XRM import):

```sh
php index.php --name=activitypubmaintenance --out=json --action=prepare --account=svetlinaiskrenova
php index.php --name=activitypubmaintenance --out=json --action=diagnose --account=svetlinaiskrenova
php index.php --name=activitypubmaintenance --out=json --action=deliver
```

Check remaining, partial_accounts, account_errors, busy and error fields.
A changed=0 result normally means the source and federation ledger already
agree. Targeted reconcile does not change the automatic sweep cursor.
Other accounts' reciprocal metadata is updated by the normal job.

An unavailable local source postpones a queued activity without consuming
its remote attempt budget. Remote HTTP failures retain the status and
technical reason; unsuccessful deliveries are not automatically erased or
blindly forced to repeat. The ledger reports the latest attempt, its result,
and existing scheduling times. next_at is relevant for unresolved rows.
A remote 2xx indicates acceptance of the HTTP request, not that a remote
client imported, indexed or displayed the associated post.

## Diagnostics and export

```sh
php index.php --name=activitypubmaintenance --out=json --action=diagnose --account=svetlinaiskrenova > activitypub-svetlina.json
php index.php --name=activitypubmaintenance --out=json --action=logs
```

Account diagnostics include aggregate counts and the first 100 publication
rows and latest 100 delivery rows, plus matching events from the latest 100
HTTP logs. The latter is a bounded window, not proof that no remote request
ever occurred. CLI-only JSON can be copied/exported; protect it like
administrative data. Status reports source exceptions and the last publish
and delivery job outcomes. Job error location is a source file basename and
line, with exception class, not arbitrary remote response text. The existing
BASE3 logger scopes are activitypub.http, activitypub.jobs, contourzpubjob,
and contourzphotosyncjob. No remote response or private messages are logged
by the new diagnostics.

## Acceptance checks still required

1. Generic discovery on Apache: valid WebFinger and actor 200, unknown
   handle 404, actor HTML redirect, outbox, tag/public image and normal website,
   settings, CLI, and ACME behavior. Private files and unsigned inbox denied.
2. Repeat discovery while source and federation jobs run; verify response
   codes and logs, no false permanent denial during local lock contention.
3. New released account with no followers, release/withdrawal and key
   preservation. Try one independent Mastodon and one Pixelfed instance.
4. Publish multiple source accounts without manual pauses, with varied
   scheduling and failures. Observe all task cursors and queue outcomes.
5. The requested administration list must use the existing ModularGrid
   standard, its real Settings tab lifecycle and server-side authorized
   paging/export. This candidate intentionally contains no alternate UI
   because the mandatory real PHP/TabControl rendering and acceptance
   matrix could not be executed in the available environment.
