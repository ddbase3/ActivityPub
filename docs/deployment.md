# First milestone deployment (demo)

For existing 5.1 installations upgrading to 5.2, preserve all keys and data.
Apply the additive identity/backfill migration through normal bootstrap and
remove the obsolete database test with install/remove-obsolete-tests.sh.
For Contourz use [contourz-deployment.md](contourz-deployment.md).

Run in the BASE3 document root, as the same site user as PHP-FPM (not root for PHP commands). Make a file/database backup in a private location before changes. Confirm working tree status. Do not copy this patch to unrelated BASE3 installations.

## 1. Install repositories and patch

```sh
cd ~/pages/html/base3.de/httpdocs
git clone https://github.com/ddbase3/CommunicationFoundation.git plugin/CommunicationFoundation
git clone https://github.com/ddbase3/ActivityPubDemo.git plugin/ActivityPubDemo
unzip -o /path/to/base3-activitypub-milestone1.zip
sh plugin/ActivityPub/install/remove-legacy.sh
```

If a repository is already present, inspect its branch/status and update it rather than cloning over it. Never overwrite unrelated uncommitted changes. The ZIP does not contain .git directories. The removed endpoint classes, debug account creator and old db/create.sql are precisely those in the supplied legacy ActivityPub 5.0.0 ZIP. Base3Website already binds ActivityPubRoute first and the database migration runner. Do not edit Core routes or replace .htaccess. Clear only the generated classmap/constructor caches if required (tmp/classmap.php and tmp/ctorcache.php); the current Core automatically invalidates them on changed manifests. Recycle the PHP opcode cache only if the host does not revalidate files.

## 2. Legacy database cleanup (one-time, optional before bootstrap)

The old plugin used generic names. Check their actual SHOW CREATE TABLE results against the previous db/create.sql or the characteristic names below. Ensure none belong to another application, and there are no external foreign keys referencing them. Back up first.

```sql
SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
AND TABLE_NAME IN ('users','actors','objects','activities','followers','delivery_queue')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
AND REFERENCED_TABLE_NAME IN ('users','actors','objects','activities','followers','delivery_queue');
```

Old users has username, passwordHash, email, isPrivate; actors has userId, uri, publicKey; objects has actorId, mediaUrl, visibility; activities has actorId, objectId, targetId, raw; followers has actorId, targetId, accepted; delivery_queue has activityId, targetInbox, lastAttempt. Only when confirmed these six tables are the discarded ActivityPub test schema, remove dependent tables first:

```sql
DROP TABLE IF EXISTS delivery_queue;
DROP TABLE IF EXISTS followers;
DROP TABLE IF EXISTS activities;
DROP TABLE IF EXISTS objects;
DROP TABLE IF EXISTS actors;
DROP TABLE IF EXISTS users;
```

Do not disable foreign key checks. Do not delete the BASE3 migration ledger or any other plugin tables. New prefixed tables are installed automatically through migrations. Old actor keys are not used; if their private configured directory contains discarded identities, move specific legacy actor directories to a private backup, never delete the whole BASE3 data tree.

## 3. Verify and prepare

Check `php -v` and extensions: `php -m`. Configure canonical [base] url = "https://base3.de" (usually already set in included BASE3 config). [directories] data must point to a private absolute directory. Optional [activitypub] keydir = "activitypub/keys". Do not run prepare as root.

```sh
find plugin/CommunicationFoundation/src plugin/ActivityPub/src plugin/ActivityPubDemo/src -name '*.php' -print0 | xargs -0 -n1 php -l
phpunit -c plugin/ActivityPub/phpunit.xml
phpunit -c plugin/ActivityPubDemo/phpunit.xml
php index.php --name=activitypubmaintenance --out=json --action=prepare
php index.php --name=activitypubmaintenance --out=json --action=status
php plugin/ActivityPub/test/verify-http.php https://base3.de
```

First prepare should show active:12, changed:12, withdrawn:0 for a fresh demo federation schema (5.2 additionally reports processed_accounts and remaining). Subsequent prepare should show changed:0. Status should show landscapes, ballet, demonews, each with 3 posts, key_ready:true, prepared:true.

```sql
SHOW TABLES LIKE 'base3_activitypub_%';
SELECT local_id, active, COUNT(*) AS n FROM base3_activitypub_publication GROUP BY local_id, active;
```

Expect five tables and 4 active rows/actor (actor + 3 publications). No manual CREATE or seed database operation is needed.

## 4. Federation

If the existing BASE3 masterworker already runs on this website, use that existing schedule; it discovers both jobs. Otherwise, add a site-user cron entry every minute (adjust the absolute document root to your actual path), using the CLI maintenance calls. Do not add a second publication pipeline or schedule both independently.

```cron
* * * * * cd /usr/home/dahmet/pages/html/base3.de/httpdocs && php index.php --name=activitypubmaintenance --out=json --action=prepare && php index.php --name=activitypubmaintenance --out=json --action=deliver
```

For the first external test, search from Mastodon and Pixelfed: @landscapes@base3.de, @ballet@base3.de, @demonews@base3.de. Try a direct Note URL too: https://base3.de/ap/objects/ballet.02. Follow one account, then run deliver and status. Repeat deliver if required to drain due queue. Expect Accept first, then 3 Create activities, with bounded backfill in the delivery job. Try Like/Undo, an addressed private mention, a reply, and Unfollow. Inspect CLI messages locally, not in public logs. Check each test separately and send actual HTTP statuses, redacted job status and remote UI observations. A remote server's UI can show only posts it has fetched/accepted; this cannot be promised by server-side tests.

The first live interop run is the final acceptance gate. Do not tag or publish releases before verifying.
