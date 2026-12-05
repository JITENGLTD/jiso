#!/bin/sh
# Start the JiSo dev server on 127.0.0.1:8107 and keep it alive.
# (Other teams working in the same container sometimes stop every php -S.)
set -e
export DB_DRIVER=sqlite
export DB_PATH=/tmp/nexa_fe.db
export APP_KEY=devkey000000000000000000000000
export APP_URL=http://127.0.0.1:8107
export MAIL_TRANSPORT=log
export APP_ENV=local
export FORCE_HTTPS=0

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
cd "$ROOT"
while true; do
  php -S 127.0.0.1:8107 -t "$ROOT/public" "$ROOT/public/router.php" >> /tmp/nexa_frontend_server.log 2>&1
  sleep 1
done
