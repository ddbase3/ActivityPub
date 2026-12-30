# Contourz editorial federation upgrade

This is an overlay on the verified Contourz 5.2 federation installation.
Preserve existing data and signing keys. No SQL cleanup or new database
is needed. This describes the historical editorial upgrade. Its root .htaccess
configuration has been superseded by the generic front-controller rules in
[stability-deployment.md](stability-deployment.md).

1. Pause the existing activitypubpublicationjob and activitypubdeliveryjob
   temporarily; wait for any active run to complete. Back up the current
   repositories, federation data, settings and private keys.
2. Extract the single ZIP in the Contourz httpdocs root. No removals.
3. Before reconciling, run:

```sh
find plugin/CommunicationFoundation/src plugin/ActivityPub/src plugin/XrmCommunication/src plugin/ContourzWebsite/src/SettingsTab plugin/ContourzWebsite/src/Display plugin/ContourzWebsite/src/Service plugin/ContourzWebsite/tpl/Display -name '*.php' -print0 | xargs -0 -n1 php -l
phpunit -c plugin/ActivityPub/phpunit.xml
phpunit -c plugin/XrmCommunication/phpunit.xml
phpunit -c plugin/ContourzWebsite/test/ActivityPub/phpunit.xml
php plugin/ContourzWebsite/test/BackendCompositionSmoke.php
```

4. Preview. BASE3 bootstrap applies additive migration 008. With the
   current two-photo, one-gallery pilot, preview must show contourz and
   vyaranedyalkova, each with two posts and the same underlying source
   identities. The master ID/handle is contourz, URL is the existing
   home page. If a name conflicts with an already reserved handle,
   stop and inspect before publishing. The gallery's existing actor and
   note IDs, keys and follows remain unchanged.
5. Reconcile until remaining=false, then run one further complete pass
   until changed=0. This permits reciprocal mentions of newly prepared
   actors to converge. Check status and the HTTP smoke test.

```sh
php index.php --name=activitypubmaintenance --out=json --action=preview
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=status
php plugin/ActivityPub/test/verify-http.php https://contourz.photo --editorial contourz vyaranedyalkova
php index.php --name=activitypubmaintenance --out=json --action=deliver
```

6. In Pixelfed and Mastodon, look for @contourz@contourz.photo, follow it,
   allow the next delivery run, inspect its photos and the Hashtag/Mention
   rendering. Check the existing gallery follower's edited post as well,
   using the same Note identity; remote servers may cache old edits or
   handle hashtag rendering differently. After enabling a related shooting
   or location and its photo, verify the reciprocal Mention links on
   every matching account. The same photo appears once per actor, not
   once globally. The existing shared-content interaction aggregate
   remains the common source-level view.
7. Settings > ActivityPub > Master account / Hashtags. Verify the form
   as a permitted administrator and absence of access for an ordinary
   user. Edit a non-sensitive setting, reconcile, verify a single Update
   and then no repeating changes. Disable and re-enable on a pilot if
   desired; the master actor identity is preserved while withdrawn Note
   occurrences receive fresh IDs on re-publication. Other gallery posts
   remain released; their mention metadata is reconciled.
8. Re-enable the existing two jobs when the checks pass. No second
   scheduler. Increase the release set gradually; the master portfolio
   has not been measured at full production scale.

If pre-federation verification fails, stop these jobs and restore the
accepted source revision. Migration 008 is additive. Do not remove
publication rows, keys or receipt history. After new content has been
federated, use the normal source withdrawal and delivery path to revoke
that content before any rollback; remote copies cannot be guaranteed to
disappear. Do not replace the live database with an old backup after
new external interactions.

## Hashtag interoperability update (5.3.1)

Pause the two existing jobs and wait for active runs to finish. Back up the
current code, federation database and private keys. Overlay the 5.3.1 patch
on the accepted 5.3.0 source. The patch changes only ActivityPub; migration
009 creates a derived public hashtag index during normal BASE3 bootstrap.
No manual SQL, reset, additional scheduler or provider changes are required.

```sh
phpunit -c plugin/ActivityPub/phpunit.xml
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=status
php plugin/ActivityPub/test/verify-http.php https://contourz.photo --editorial contourz vyaranedyalkova
curl -fsS -H 'Accept: application/activity+json' 'https://contourz.photo/ap/tags/ballerina?page=1'
```

Repeat `prepare` through complete sweeps until `remaining=false` and
`changed=0` on a complete sweep. The first sweep normally queues Updates
for existing tagged Notes, not Delete or new occurrence IDs. No manual
unpublication is necessary. A nonempty pilot with both accounts and related
mentions is required for the editorial smoke test. Verify concurrent reads
of the Note and tag endpoints before delivery, e.g.:

```sh
seq 1 12 | xargs -P 4 -I{} curl -fsS -o /dev/null -w '{} HTTP %{http_code} | %{time_total}s\n' -H 'Accept: application/activity+json' 'https://contourz.photo/ap/tags/ballerina?page=1'
php index.php --name=activitypubmaintenance --out=json --action=deliver
```

Re-enable the existing two jobs when local checks pass. On Pixelfed, inspect
an updated post and its clickable #ballerina tag. Check
https://pixelfed.social/tags/ballerina while logged in. To establish remote
indexing independently of Update/cache behavior, release one new public
photo from an account followed by a pixelfed.social user, then run normal
prepare/delivery and inspect the received post and tag timeline. Existing
older Notes may not be reindexed by the remote server and may sort below
newer content. A 2xx delivery response alone does not establish remote
indexing. Do not remove and re-release the existing photos as a workaround.
If the new Note is still missing, investigate its received tag, visibility,
and remote timeline index; do not make a Pixelfed-specific publication path.

Stop before delivery if local checks fail. Preserve the existing ledger,
keys and receipt history; restore the accepted source revision rather than
adding a parallel route or publisher. Migration 009 is additive, but actual
rollback of the installed migration runner and live remote behavior have not
been tested here. Do not drop index data or revert the new tag endpoint
blindly after its URLs have been federated.

## Unique Note URLs (5.3.2)

Pixelfed's ActivityPub importer maps `Note.url` to its unique status URI
and `Note.id` to its unique object URL. For a photo shared across actors,
using its common website detail URL as `Note.url` creates a collision.
See `getStatusUrl()` and `createOrUpdateStatus()` in
[Pixelfed Helpers.php](https://github.com/pixelfed/pixelfed/blob/281a13a8984a73f6ab912793d2178ca889770329/app/Util/ActivityPub/Helpers.php).
The observed source does not establish which exact version a particular
remote instance runs.

Pause the existing publication and delivery jobs and wait for active runs
to finish. Complete outstanding deliveries before the upgrade and back up
the accepted source revision. Overlay the 5.3.2 patch. No new migration,
SQL cleanup, new route or provider change is required. Existing account
IDs, Note IDs, generations, follows and interactions remain unchanged.

```sh
phpunit -c plugin/ActivityPub/phpunit.xml
php index.php --name=activitypubmaintenance --out=json --action=prepare
php plugin/ActivityPub/test/verify-http.php https://contourz.photo --editorial contourz alanagonzales
php index.php --name=activitypubmaintenance --out=json --action=deliver
```

Repeat prepare to convergence and drain due deliveries with the same job.
Existing Notes with a changed URL produce Updates, not Delete or new
occurrences. The HTTP check verifies distinct Note URLs across the two
accounts and preservation of the canonical browser redirect. Re-enable
the existing jobs after successful local checks.

For a previously missing Note, obtain the existing object IDs from the
account's outbox. Paste one exact Note URL into the logged-in Pixelfed
search to request import. An Update need not create a missing remote row.
Check the remote account's gallery and, if necessary, a newly tagged photo
through the normal publication workflow. A successful local test and a 2xx
delivery alone do not prove the remote import. Do not delete the database,
withdraw the shared photos or regenerate their identities for this repair.
If local checks fail before reconciliation, restore the previous source
revision and leave the ledger and keys intact. No data migration is needed.


## Repeated Follow/Undo IDs (5.3.3)

Pixelfed may reuse a relationship's Follow ID and corresponding Undo ID.
The receipt ledger formerly treated any reuse as an immutable replay even
after the relationship was removed. Its delivery deduplication also
prevented a fresh Accept and historical Create delivery. Migration 010
adds one nullable transition timestamp and one index to the existing
receipt table; no rows are deleted and no existing migration is modified.
The normal BASE3 migration runner applies it. The verified signed absolute
HTTP Date orders the transitions, the original receipt fingerprint is
still mandatory, and each accepted new relationship scopes the existing
queue's backfill deduplication. No other activity gains replay permission.

Pause the two ActivityPub jobs and wait until active runs finish. Back up
the accepted source revision and existing federation database, then
overlay the 5.3.3 patch and run:

```sh
phpunit -c plugin/ActivityPub/phpunit.xml
php index.php --name=activitypubmaintenance --out=json --action=status
php plugin/ActivityPub/test/verify-http.php https://contourz.photo --editorial alanagonzales
```

If Pixelfed considers the profile followed, unfollow it and wait until
the action settles. Re-follow from the same user after a few seconds
(the signed Date has second resolution). Legacy receipts require a date
more than five minutes after the latest pre-upgrade receipt between that
actor pair. A delayed or failed delivery cannot be inferred solely from
the remote Follow button. Use the existing maintenance commands:

```sh
php index.php --name=activitypubmaintenance --out=json --action=deliver
php index.php --name=activitypubmaintenance --out=json --action=status
```

For the Alana pilot with three published photos and one new follower,
expect one new Accept and three Create deliveries when no other work is
due. The follower must appear in status. Verify the gallery remotely and
test another unfollow/follow cycle without changing the source tags.
Re-enable the existing two jobs when local tests pass. The original Note
and Create IDs are deliberately stable; a remote server may still
deduplicate an already seen Create, so HTTP success is not proof of
gallery indexing. Do not delete receipt rows, reset the database or
withdraw and re-release public photos to defeat deduplication.

Before remote testing, a failed local check requires restoring the
accepted source revision. Migration 010 is additive; leave its columns
and data intact. The old source ignores the new field and index, but
would restore the previous replay limitation. Do not drop the receipt
field after newer transitions are accepted, and do not roll back live
federation state without reconciling its effects.


## Follow receipt SQL collation (5.3.4)

An installed 010 migration does not guarantee that the server permits the
receipt join: MySQL/MariaDB SHA2 returns a value in the connection character
set and collation, which can differ from receipt_key (ascii_bin).
On the Contourz database this caused an illegal mix of collations error
in both the Follow transaction and the delivery worker's backfill query.
The shared repository join now converts the computed hexadecimal digest
to ASCII with explicit ascii_bin collation. No schema or history changes
are needed. The stored indexed key and hash input are unchanged.

With the jobs paused, apply the 5.3.4 patch over 5.3.3 and run the existing
PHPUnit suite. Verify the corrected join on the same database using this
read-only query:

```sql
SELECT f.local_id, r.follow_signed_at
FROM base3_activitypub_follow f
LEFT JOIN base3_activitypub_receipt r
    ON r.receipt_key = CONVERT(SHA2(
        CONCAT(f.remote_uri, CHAR(10), f.follow_id,
               CHAR(10), f.local_id), 256
    ) USING ascii) COLLATE ascii_bin
JOIN base3_activitypub_publication p
    ON p.object_key = f.local_id;
```

A NULL signed timestamp for existing legacy receipts is expected.
Run the normal deliver command; backfill_error must be absent. Cancel
any pending remote Follow request for the Alana pilot, wait a few
seconds, then follow again and run deliver and status. Expect a verified
Follower row and a new Accept and three Create deliveries for the pilot.
Check the remote gallery independently. Resume the jobs only after the
local checks pass. No receipt reset or source-photo republishing is
needed. The unit test covers the shared SQL expression in four repository
operations; the read-only live query verifies actual server collation.

## Profile metadata and automatic Updates (5.4)

Apply the overlay for CommunicationFoundation 5.4, XrmCommunication 5.2,
ContourzWebsite 5.3 and ActivityPub 5.4 together. No schema migration is
required for these changes. Keep signing keys, ledger, source files and
follow records. Temporarily stop the existing publication/delivery jobs
during deployment and allow current tasks to finish. Run the existing
three PHPUnit suites and ContourzSyncRegressionSmoke. Run prepare until
remaining is false, then complete a second sweep so earlier actors can
incorporate newly prepared related actors. Run deliver to drain due work
or resume both existing jobs.

The updated verify-http.php --editorial verifies three linked Actor hashtags,
the canonical Website attachment, target identities and reciprocal gallery
mentions as structured tags (the master is intentionally excluded from the
reciprocal directory requirement). Since 5.4.1 generated account links are
not included in the summary; the existing hashtags, bio and website remain. It also accepts a deliberately empty released gallery, while
retaining all checks on available Notes. When testing a newly released
shooting, leave its already-followed dancer published, release the shooting
and wait through complete publication sweeps. Verify both Actor documents;
check the existing follower received an Update and inspect the profile in
Pixelfed. Then change a public bio and a photo caption. Both should produce
Updates, keep original IDs, and preserve the existing Follow. Remove the
shooting release and check its removal from the dancer's profile and
the redacted unavailable Actor. The next unchanged sweep must not produce
new updates. A remote 2xx proves HTTP acceptance, not remote rendering.

Also test the existing actor endpoints and tag pages under normal concurrent
Contourz export activity, including a representative large gallery. The
additional metadata read uses the same public source lock and does not
rewrite JSON. If the deployment fails regression or timing checks, stop
the jobs and restore all four accepted plugin revisions together.
Do not reset the database or keys. Resume the last accepted code; normal
reconciliation will restore its serialized public metadata.
