#!/usr/bin/env bash
# Startet einen lokalen PHP-Server mit Test-Konfiguration und führt API- und Browser-Tests aus.
#   bash tests/run.sh            # alles
#   bash tests/run.sh api        # nur API
#   bash tests/run.sh e2e        # nur Browser
# Gegen MySQL/MariaDB statt SQLite:
#   KUVERT_TEST_DSN='mysql:host=127.0.0.1;dbname=kuvert_test;charset=utf8mb4' KUVERT_TEST_USER=kv KUVERT_TEST_PASS=… bash tests/run.sh
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD
TMP=$ROOT/tests/.tmp
PORT=${PORT:-8099}
mkdir -p "$TMP"
rm -f "$TMP"/test.sqlite* "$ROOT/api/_data/mail.log"

cat > "$TMP/config.php" <<PHP
<?php
return [
  'secret'   => str_repeat('t', 40),
  'site_url' => 'http://127.0.0.1:$PORT',
  'db'       => getenv('KUVERT_TEST_DSN')
                  ? ['dsn' => getenv('KUVERT_TEST_DSN'), 'user' => getenv('KUVERT_TEST_USER'), 'pass' => getenv('KUVERT_TEST_PASS')]
                  : ['dsn' => 'sqlite:' . __DIR__ . '/test.sqlite'],
  'mail'     => ['enabled' => true, 'transport' => 'log', 'from' => 'kuvert@example.test'],
  'limits'   => ['daily_creates_per_ip' => 100000],
  'rate'     => ['create' => 1000, 'peek' => 1000, 'read' => 1000, 'status' => 1000, 'revoke' => 1000, 'mailcode' => 1000, 'mailverify' => 1000],
];
PHP
export KUVERT_CONFIG="$TMP/config.php"

php tests/server.php
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$PORT -t "$ROOT" "$ROOT/tests/router.php" > "$TMP/server.log" 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
for i in $(seq 1 30); do curl -sf "http://127.0.0.1:$PORT/api/index.php?a=config" >/dev/null && break; sleep 0.2; done

export KUVERT_BASE="http://127.0.0.1:$PORT"
if [ "${1:-all}" != "e2e" ]; then
  node --test tests/api.test.mjs tests/seo.test.mjs
fi
if [ "${1:-all}" != "api" ]; then
  node tests/e2e.mjs
fi
