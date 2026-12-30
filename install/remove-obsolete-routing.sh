#!/bin/sh
set -eu
# Run only from the BASE3 standalone document root, after extracting the patch.
test -f index.php
test -f plugin/ActivityPub/base3.json
test -f .htaccess
rm -f plugin/ActivityPub/install/.htaccess
if [ -f plugin/ContourzWebsite/base3.json ]; then
	rm -f plugin/ContourzWebsite/install/.htaccess
fi
