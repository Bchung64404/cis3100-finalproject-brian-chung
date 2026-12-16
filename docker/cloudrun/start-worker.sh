#!/bin/sh
set -eu
mkdir -p /tmp/apache2
php /var/www/scripts/check-cloudsql.php >/dev/null
exec apache2-foreground
