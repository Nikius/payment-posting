#!/bin/sh
set -eu
composer check-platform-reqs
php tools/migrate.php
composer check
composer test:integration
php examples/legacy.php
