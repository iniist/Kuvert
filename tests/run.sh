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
MOCK_PORT=${MOCK_PORT:-8096}
mkdir -p "$TMP"
rm -f "$TMP"/test.sqlite* "$TMP"/polar-state.json "$ROOT/api/_data/mail.log"

cat > "$TMP/config.php" <<PHP
<?php
return [
  'secret'   => str_repeat('t', 40),
  'site_url' => 'http://127.0.0.1:$PORT',
  'db'       => getenv('KUVERT_TEST_DSN')
                  ? ['dsn' => getenv('KUVERT_TEST_DSN'), 'user' => getenv('KUVERT_TEST_USER'), 'pass' => getenv('KUVERT_TEST_PASS')]
                  : ['dsn' => 'sqlite:' . __DIR__ . '/test.sqlite'],
  'mail'     => ['enabled' => true, 'transport' => 'log', 'from' => 'kuvert@example.test'],
  'buy_url'  => 'https://example.test/kaufen',
  'price_label' => '19 € einmalig',
  'manage_url'  => 'https://example.test/portal',
  'pro_launched' => true,
  'license'  => ['provider' => 'polar', 'polar' => [
      'organization_id' => '11111111-1111-4111-8111-111111111111',
      'benefit_id'      => '22222222-2222-4222-8222-222222222222',
      'api_base'        => 'http://127.0.0.1:$MOCK_PORT',
  ]],
  'limits'   => ['daily_creates_per_ip' => 100000],
  'rate'     => ['license' => 1000, 'create' => 1000, 'peek' => 1000, 'read' => 1000, 'status' => 1000, 'inquiry' => 1000],
];
PHP
export KUVERT_CONFIG="$TMP/config.php"

php tests/server.php
KEY=$(php api/_cli/license.php create --label=test 2>/dev/null)
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$PORT -t "$ROOT" "$ROOT/tests/router.php" > "$TMP/server.log" 2>&1 &
SERVER=$!
php -S 127.0.0.1:$MOCK_PORT "$ROOT/tests/polar-mock.php" > "$TMP/polar-mock.log" 2>&1 &
MOCK=$!
trap 'kill $SERVER $MOCK 2>/dev/null || true' EXIT
for i in $(seq 1 30); do curl -sf "http://127.0.0.1:$PORT/api/index.php?a=config" >/dev/null && break; sleep 0.2; done

export KUVERT_BASE="http://127.0.0.1:$PORT" KUVERT_LICENSE="$KEY"
if [ "${1:-all}" != "e2e" ]; then
  node --test tests/api.test.mjs tests/seo.test.mjs
fi
if [ "${1:-all}" != "api" ]; then
  node tests/e2e.mjs
fi
