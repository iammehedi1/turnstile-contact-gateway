#!/usr/bin/env bash
# End-to-end smoke test of the real HTTP API on PHP's built-in server (127.0.0.1 only),
# with the fixture verifier, inline delivery into a throwaway file sink, and the operator CLI.
# No network beyond loopback, no real email. Writes a transcript to $SMOKE_LOG if set.
set -euo pipefail
cd "$(dirname "$0")/.."

PORT="${PORT:-10900}"
BASE="http://127.0.0.1:$PORT"
WORK="$(pwd)/.tmp/smoke"
rm -rf "$WORK" && mkdir -p "$WORK"
cat > "$WORK/config.php" <<PHP
<?php
\$c = require '$(pwd)/config.example.php';
\$c['database'] = '$WORK/gateway.sqlite';
\$c['mail_sink'] = '$WORK/sink';
\$c['min_fill_seconds'] = 3; // whole seconds: 1 let a stamp issued at x.99 pass at x+1.01
\$c['allowed_origins'] = ['https://www.example.com'];
\$c['ops_token'] = 'smoke-ops-token';
// Every request past validation counts, replays included: 5 from ada@, 7 from this IP.
\$c['email_limit'] = 5;
\$c['ip_limit'] = 7;
return \$c;
PHP
export CONTACT_GATEWAY_CONFIG="$WORK/config.php"

php -S "127.0.0.1:$PORT" -t public public/router.php >"$WORK/server.log" 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/api/health" && break; sleep 0.1; done

fail=0
pass=0
# check NAME EXPECTED_STATUS [curl args...]: prints status and the JSON error/status field.
check() {
  local name=$1 want=$2; shift 2
  local got
  got=$(curl -s -D "$WORK/headers" -o "$WORK/body.json" -w '%{http_code}' "$@")
  local summary
  summary=$(php -r '$b = json_decode((string) file_get_contents($argv[1]), true); echo is_array($b) ? ($b["error"] ?? $b["status"] ?? "ok") : "-";' "$WORK/body.json")
  if [[ "$got" == "$want" ]]; then printf 'ok   %-34s %s %s\n' "$name" "$got" "$summary"; pass=$((pass+1));
  else printf 'FAIL %-34s expected %s, got %s %s\n' "$name" "$want" "$got" "$(cat "$WORK/body.json")"; fail=1; fi
}
post() { curl_args=(-H 'Content-Type: application/json' --data "$1" "$BASE/api/contact"); }
stamp() { curl -s "$BASE/api/form-stamp" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["stamp"];'; }
msg() { # message token [extra json]
  printf '{"name":"Ada Example","email":"%s","subject":"Smoke","message":"%s","token":"%s","form_stamp":"%s"%s}' \
    "${EMAIL:-ada@example.com}" "$1" "$2" "$STAMP" "${3:-}"
}
sinkcount() { find "$WORK/sink" -name '*.eml' 2>/dev/null | wc -l | tr -d ' '; }

check "health"                          200 "$BASE/api/health"
check "form stamp"                      200 "$BASE/api/form-stamp"
STAMP=$(stamp)
check "too fast (stamp just issued)"    400 -H 'Content-Type: application/json' --data "$(msg 'Hello from the smoke test.' tok-0)" "$BASE/api/contact"
sleep 3.2
KEY=smoke-key-0123456789
check "accepted (202)"                  202 -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" --data "$(msg 'Hello from the smoke test.' tok-1)" "$BASE/api/contact"
sleep 0.3
[[ $(sinkcount) == 1 ]] && { echo "ok   inline delivery wrote 1 .eml"; pass=$((pass+1)); } || { echo "FAIL sink holds $(sinkcount) after inline delivery"; fail=1; }
check "replay same key, same token"     202 -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" --data "$(msg 'Hello from the smoke test.' tok-1)" "$BASE/api/contact"
grep -qi '^idempotent-replayed: true' "$WORK/headers" && { echo "ok   Idempotent-Replayed header"; pass=$((pass+1)); } || { echo "FAIL replay header missing"; fail=1; }
check "same key, other content"         422 -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" --data "$(msg 'Changed message body here.' tok-2)" "$BASE/api/contact"
check "reused token"                    409 -H 'Content-Type: application/json' --data "$(msg 'A different smoke message.' tok-1)" "$BASE/api/contact"
check "duplicate content"               409 -H 'Content-Type: application/json' --data "$(msg 'Hello from the smoke test.' tok-3)" "$BASE/api/contact"
check "honeypot (fake 202)"             202 -H 'Content-Type: application/json' --data "$(msg 'Bot message filled the trap.' tok-4 ',"website":"http://spam.example"')" "$BASE/api/contact"
check "validation"                      422 -H 'Content-Type: application/json' --data "{\"name\":\"\",\"email\":\"nope\",\"message\":\"hi\",\"token\":\"\",\"form_stamp\":\"$STAMP\"}" "$BASE/api/contact"
check "bad json"                        400 -H 'Content-Type: application/json' --data '{not json' "$BASE/api/contact"
check "text/plain refused"              415 -H 'Content-Type: text/plain' --data 'hello' "$BASE/api/contact"
check "oversized payload"               413 -H 'Content-Type: application/json' --data "$(msg "$(head -c 20000 /dev/zero | tr '\0' a)" tok-x)" "$BASE/api/contact"
check "foreign origin"                  403 -H 'Origin: https://evil.example' -H 'Content-Type: application/json' --data "$(msg 'Cross-site attempt here.' tok-5)" "$BASE/api/contact"
check "CORS preflight"                  204 -X OPTIONS -H 'Origin: https://www.example.com' "$BASE/api/contact"
grep -qi '^access-control-allow-origin: https://www.example.com' "$WORK/headers" && { echo "ok   preflight allows the configured origin"; pass=$((pass+1)); } || { echo "FAIL preflight header"; fail=1; }
check "GET contact"                     405 "$BASE/api/contact"
check "unknown route"                   404 "$BASE/api/nope"
EMAIL=grace@example.org check "second message"   202 -H 'Content-Type: application/json' --data "$(EMAIL=grace@example.org msg 'Second smoke message body.' tok-6)" "$BASE/api/contact"
EMAIL=alan@example.net  check "third message"    202 -H 'Content-Type: application/json' --data "$(EMAIL=alan@example.net msg 'Third smoke message body.' tok-7)" "$BASE/api/contact"
EMAIL=ada+x@example.com check "email limit (5/h, +tag shared)" 429 -H 'Content-Type: application/json' --data "$(EMAIL=ada+x@example.com msg 'Fourth from the same mailbox.' tok-8)" "$BASE/api/contact"
EMAIL=lin@example.com   check "ip limit (7/10 min)" 429 -H 'Content-Type: application/json' --data "$(EMAIL=lin@example.com msg 'Other mailbox, same IP.' tok-9)" "$BASE/api/contact"
grep -qi '^retry-after: [0-9]' "$WORK/headers" && { echo "ok   Retry-After on 429"; pass=$((pass+1)); } || { echo "FAIL Retry-After missing"; fail=1; }
check "health with ops token"           200 -H 'Authorization: Bearer smoke-ops-token' "$BASE/api/health"

sleep 0.3
[[ $(sinkcount) == 3 ]] && { echo "ok   mail sink holds exactly 3 messages"; pass=$((pass+1)); } || { echo "FAIL mail sink holds $(sinkcount), expected 3"; fail=1; }
stats=$(bin/gateway queue:stats --json --fail-on-dead) && { echo "ok   bin/gateway queue:stats: $(echo "$stats" | tr -d ' \n')"; pass=$((pass+1)); } || { echo "FAIL queue:stats"; fail=1; }
grep -q '"event":"contact-gateway"' "$WORK/server.log" && { echo "ok   structured log lines written"; pass=$((pass+1)); } || { echo "FAIL no structured log"; fail=1; }
echo "$pass passed, fail=$fail"
exit $fail
