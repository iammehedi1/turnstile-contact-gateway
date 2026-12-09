#!/usr/bin/env bash
# End-to-end smoke test: runs the real API on PHP's built-in server (127.0.0.1 only)
# with the fixture verifier and a throwaway file mail sink. No network, no real email.
set -euo pipefail
cd "$(dirname "$0")/.."

PORT="${PORT:-10900}"
WORK="$(pwd)/.tmp/smoke"
rm -rf "$WORK" && mkdir -p "$WORK"
cat > "$WORK/config.php" <<PHP
<?php
\$c = require '$(pwd)/config.example.php';
\$c['database'] = '$WORK/gateway.sqlite';
\$c['mail_sink'] = '$WORK/sink';
\$c['transport'] = getenv('SMOKE_TRANSPORT') ?: 'file';
return \$c;
PHP

CONTACT_GATEWAY_CONFIG="$WORK/config.php" php -S "127.0.0.1:$PORT" -t web public/router.php >"$WORK/server.log" 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done

fail=0
check() { # name, expected status, json body
  local got
  got=$(curl -s -o "$WORK/body.json" -w '%{http_code}' -H 'Content-Type: application/json' --data "$3" "http://127.0.0.1:$PORT/api/contact")
  if [[ "$got" == "$2" ]]; then echo "ok   $1 ($got) $(cat "$WORK/body.json")"; else echo "FAIL $1: expected $2, got $got $(cat "$WORK/body.json")"; fail=1; fi
}
msg() { printf '{"name":"Ada Example","email":"ada@example.com","subject":"Smoke","message":"%s","token":"%s"%s}' "$1" "$2" "${3:-}"; }

check "success"            200 "$(msg 'Hello from the smoke test.' tok-1)"
check "duplicate token"    409 "$(msg 'A different smoke message.' tok-1)"
check "duplicate content"  409 "$(msg 'Hello from the smoke test.' tok-2)"
check "validation"         422 '{"name":"","email":"nope","message":"hi","token":""}'
check "bad json"           400 '{not json'
check "oversized payload"  413 "$(msg "$(head -c 20000 /dev/zero | tr '\0' a)" tok-x)"
check "second message"     200 "$(msg 'Second smoke message body.' tok-3)"
check "third message"      200 "$(msg 'Third smoke message body.' tok-4)"
check "rate limited"       429 "$(msg 'Fourth smoke message body.' tok-5)"

code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/api/contact")
[[ "$code" == 405 ]] && echo "ok   GET is refused (405)" || { echo "FAIL GET returned $code"; fail=1; }
curl -s "http://127.0.0.1:$PORT/" | grep -q 'data-mode="live"' && echo "ok   form page served in live mode" || { echo "FAIL form page"; fail=1; }

sent=$(ls "$WORK/sink"/*.eml 2>/dev/null | wc -l | tr -d ' ')
[[ "$sent" == 3 ]] && echo "ok   mail sink holds 3 messages" || { echo "FAIL mail sink holds $sent messages, expected 3"; fail=1; }
exit $fail
