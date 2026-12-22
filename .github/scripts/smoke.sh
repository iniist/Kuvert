#!/usr/bin/env bash
# Kurzer Funktionstest nach dem Deployment: Seiten erreichbar, Privates gesperrt, Altes weg.
set -uo pipefail
BASE=${1:-https://kuvert.net}
fail=0
code() { curl -sS -m 20 -o /dev/null -w '%{http_code}' "$1"; }
expect() {   # expect <Status> <Pfad>
  local got; got=$(code "$BASE$2")
  if [ "$got" = "$1" ]; then echo "ok   $2 → $got"; else echo "::error::$2 → $got (erwartet $1)"; fail=1; fi
}
for p in / /app /pro.html /ratgeber.html /impressum.html /datenschutz.html /nutzungsbedingungen.html /sw.js '/api/index.php?a=config'; do expect 200 "$p"; done
for p in /api/config.php /api/_lib/bootstrap.php /api/_data/.htaccess /api/_cli/cleanup.php; do expect 403 "$p"; done
expect 301 /teams.html
expect 404 /teams.js
got=$(curl -sS -m 20 -o /dev/null -w '%{redirect_url}' "${BASE/https:/http:}/pro.html")
if [ "$got" = "$BASE/pro.html" ]; then echo "ok   http → https"; else echo "::error::http leitet nicht auf https um ($got)"; fail=1; fi
headers=$(curl -sS -m 20 -o /dev/null -D - "$BASE/app")
for h in "content-security-policy: default-src 'none'" 'strict-transport-security:' 'x-content-type-options: nosniff'; do
  if grep -qi "^$h" <<< "$headers"; then echo "ok   Header $h"; else echo "::error::Header fehlt: $h"; fail=1; fi
done
exit $fail
