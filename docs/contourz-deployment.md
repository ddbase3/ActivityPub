# Contourz deployment of XrmCommunication and ActivityPub 5.2

From the Contourz document root, as the site user. This patch is specific to
the inspected Contourz 5.0.6 installation. Preserve the existing migration
ledger, database, private signing key directories and local photo files.

## 1. Install

Back up the site/database and inspect the four working trees before applying.
ActivityPub and CommunicationFoundation are already cloned. Create the
XrmCommunication repository in GitHub and clone the empty repository if
desired; otherwise the patch creates the plugin folder. Do not install
ActivityPubDemo at Contourz (if present, remove that test provider from the
installation before the first prepare). Do not apply Contourz's root
.htaccess or project plugin changes to base3.de.

```sh
cd ~/pages/html/contourz.photo/httpdocs
unzip -o ~/base3-contourz-activitypub-5.2.0-patch.zip
sh plugin/ActivityPub/install/remove-obsolete-tests.sh
find plugin/CommunicationFoundation/src plugin/ActivityPub/src plugin/XrmCommunication/src plugin/ContourzWebsite/src -name '*.php' -print0 | xargs -0 -n1 php -l
phpunit -c plugin/ActivityPub/phpunit.xml
phpunit -c plugin/XrmCommunication/phpunit.xml
phpunit -c plugin/ContourzWebsite/test/ActivityPub/phpunit.xml
php plugin/ContourzWebsite/test/ContourzLocalServingSmoke.php
php plugin/ContourzWebsite/test/ContourzSyncRegressionSmoke.php
php plugin/ContourzWebsite/test/BackendCompositionSmoke.php
```

No second test database or manual SQL seed is required. Check PHP >= 8.2,
mysqli, openssl and curl, canonical [base] url and private [directories] data.
Normal BASE3 bootstrap applies migrations 001-007 on the configured database.
No change to the XRM token, native grants or private file access is needed.
The project owns the source binding and route registration; the standalone
framework owns the generic front-controller configuration (see stability-deployment.md).
No protocol-specific webserver rewrite is required.

```sh
php index.php --name=activitypubmaintenance --out=json --action=preview
```

If no source record has the new release tag, accounts should be an empty
object, not a 503 or exception. Do not proceed if lint, tests or preview fail.
If the PHP runtime uses stale generated maps after patching, follow the
existing framework cache regeneration procedure; do not make manual
classmap entries.

## 2. Controlled pilot in XRM

Create/use the ordinary native XRM tag `communication_publish` (it appears as
`xxtacommunication_publish` in local JSON alloc). Tag exactly one public
dancer, one public shooting or location, and one or two of their directly
related public photos. Choose a photo approved for distribution to both
galleries. The account and photo must independently have the tag. A gallery
tag never implicitly publishes all its records. Existing no-publication
and photo noindex rules always win. Use the existing XRM tag editor; never
edit generated local JSON to release a photo.

Let the existing contourzpubjob complete the corresponding dancers, shoots,
locations and photos tasks and, if relevant, noindex. The local photo list
and binary must be available; the existing contourzphotosyncjob downloads
new images. The normal worker already owns this export and synchronization.
Do not configure a second job or bypass publication filters.

For deliberate operator-only runs the existing Core testjob dispatches
IJob. ContourzPubJob reads its task from the PHP request superglobal, while
Core Request parses CLI arguments separately. Thus, to request an explicit
existing task from CLI (no new runner):

```sh
for task in dancers shoots locations photos noindex; do
	php -r '$_REQUEST["task"]=$argv[1]; unset($argv[1]); $_SERVER["argv"]=array_values($argv); require "index.php";' -- "$task" --name=testjob --job=contourzpubjob --out=json
done
```

Stop if a task reports ERROR. The command is optional where the existing
worker already completes those tasks. To verify the photo's current tag and
website JSON use its actual UUID with the existing local file; do not print
private XRM records.

## 3. Prepare and verify

```sh
php index.php --name=activitypubmaintenance --out=json --action=preview
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=status
```

Repeat prepare until remaining:false. Review address, profile, posts,
key_ready and prepared. With only two published galleries expect only two
accounts; each has its individually released related photos. The first
prepared handle is reserved, later pretty-name changes do not rename the
federation identity. An account's technical actor ID is xrm_<entity UUID>.
The photo UUID is also its shared content identity. The public website's
canonical URL, image URL, caption and alt text are taken from its existing
projection. The existing website gallery order stays unchanged. Published
order uses outer export created dates (PHP server timezone), then the
stable photo ID. The nested zero file dates are not used.

For each actual handle reported in status:

```sh
php plugin/ActivityPub/test/verify-http.php https://contourz.photo HANDLE
```

Use the origin shown by status if different. The smoke checks WebFinger,
keys, Note, outbox first/last page, existing JPEG, explicit HTML redirect,
unsigned inbox denial and public maintenance denial. Open the reported
actor and Note URL in a normal browser; verify the existing canonical page
and absence of duplicate content. Check unrelated website routes, search
and gallery images too. A successful smoke is the prerequisite, not proof
of interoperability or load capacity.

## 4. Federation

Search each actual address shown by status from an external Mastodon and
Pixelfed account. Follow, then:

```sh
php index.php --name=activitypubmaintenance --out=json --action=deliver
php index.php --name=activitypubmaintenance --out=json --action=status
```

Repeat deliver until due work completes. Accept is enqueued first; historical
posts are backfilled in pages of 20, with up to 8 actual deliveries per pass.
Use the normal existing worker for activitypubpublicationjob and
activitypubdeliveryjob after the pilot; no additional cron pipeline.
Test image display, Like/Undo, public reply and private addressed message.
Read the shared photo's aggregated interactions (not private messages):

```sh
php index.php --name=activitypubmaintenance --out=json --action=interactions --content_id=xrm:1d9653cb4fcf488efbc554d063982707
```

Use the released photo's real UUID. This is local CLI aggregation; the
Pixelfed/Mastodon native counters remain per occurrence. Review incoming
messages only with protected local CLI and do not share their contents.

## 5. Withdrawal and scale

Remove the photo release tag in XRM, complete the same existing public export task, prepare until remaining:false, deliver. Verify every
previous occurrence becomes inaccessible with AP Accept and remote Delete
is attempted. The site may continue serving the photo independently.
Restore the tag and repeat export/prepare: new Note ID, same shared photo
identity. Remove a gallery tag to pause the account and withdraw that
gallery's notes (other gallery remains active). Resume preserves actor
identity/key/handle/follows. Do not use permanent retire for this check.
Remote servers may retain copies or require a new follow after a pause.

Check failures: unavailable source, incomplete export, held publication lock,
DB error, missing synchronized binary. Do not simulate destructive failures
on the production dataset. Unit tests use isolated temporary files. If a
publication task is interrupted after writes, rerun that owning task until
success; its .incomplete marker blocks federation reads. Do not remove the
marker to bypass an invalid source.

Before tagging hundreds of galleries, measure prepare, outbox and delivery
latency under representative concurrent web/worker requests. The patch
removes hard catalog caps, but neither synthetic tests nor the original demo
prove throughput for the full archive. If checks fail, keep release tags
restricted and diagnose at the owning boundary. Do not restore an old
publication ledger after new objects have federated or delete signing keys.
