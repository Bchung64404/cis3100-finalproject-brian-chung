#!/bin/sh
set -eu
mkdir -p /tmp/apache2
php /var/www/scripts/migrate.php --check
exec apache2-foreground
