#!/bin/sh
set -eu
# Execute from BASE3 document root after extracting the patch.
test -f plugin/ActivityPub/src/Endpoint/ActivityPubEndpoint.php
test -f plugin/ActivityPub/src/Migration/ActivityPubMigrationProvider.php
test -f plugin/ActivityPubDemo/base3.json
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubWebfinger.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubObject.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubCollectionsmedia.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubInbox.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubCollectionsfavorites.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubActor.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubFollowing.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubCollectionsfeatured.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubFeed.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubLiked.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubNodeinfo.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubOutbox.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubFollowers.php
rm -f -- plugin/ActivityPub/src/Endpoint/ActivityPubNodeinfowellknown.php
rm -f -- plugin/ActivityPub/src/Debug/ActivityPubCreateAccount.php
rm -f -- plugin/ActivityPub/db/create.sql
rmdir plugin/ActivityPub/src/Debug plugin/ActivityPub/db 2>/dev/null || true
