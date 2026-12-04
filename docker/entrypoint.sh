#!/bin/bash
set -euo pipefail

echo "=== DIVINO LANCHES ENTRYPOINT ==="

# pasta de sessões do PHP (no volume persistente)
mkdir -p /var/www/html/storage/sessions
chown www-data:www-data /var/www/html/storage/sessions
chmod 700 /var/www/html/storage/sessions

/usr/local/bin/minio-start.sh
/usr/local/bin/minio-setup.sh

if [ "${APP_ENV:-development}" = "production" ]; then
    exec /bin/bash /usr/local/bin/start-production.sh
fi

exec /bin/bash /usr/local/bin/start.sh
