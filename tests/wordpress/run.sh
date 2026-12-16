#!/usr/bin/env bash
# WordPress plugin end to end: shortcode render, REST stamp, signed relay to the gateway,
# inline delivery, idempotent replay, honeypot, token reuse, wrong secret, gateway down.
# Needs Docker. Run from anywhere: tests/wordpress/run.sh
set -euo pipefail
cd "$(dirname "$0")"

WP=http://127.0.0.1:10920
SECRET=wp-ci-shared-secret-0123456789
dc() { docker compose "$@"; }
wp() { dc run --rm -T cli wp "$@"; }
fail=0
ok() { echo "ok   $*"; }
bad() { echo "FAIL $*"; fail=1; }

dc up -d --wait db
dc up -d gateway wordpress
for _ in $(seq 1 90); do
  code=$(curl -s -o /dev/null -w '%{http_code}' "$WP/wp-admin/install.php" || true)
  [[ "$code" == 200 ]] && break
  sleep 2
done
[[ "${code:-}" == 200 ]] || { dc logs wordpress | tail -40; echo "WordPress did not come up"; exit 1; }

admin_pass=$(openssl rand -hex 16)
wp core install --url="$WP" --title="CG CI" --admin_user=ci-admin --admin_password="$admin_pass" --admin_email=ci-admin@example.com --skip-email >/dev/null
wp plugin activate contact-gateway
wp --version
echo "wordpress_version=$(wp core version | tr -d '\r')"
page=$(wp post create --post_type=page --post_status=publish --post_title=Contact --post_content='[contact_gateway]' --porcelain | tr -d '\r')

html=$(curl -s "$WP/?page_id=$page")
grep -q 'data-cg-form' <<<"$html" && bad "form rendered before configuration" || ok "unconfigured shortcode renders nothing for visitors"

wp option update contact_gateway_settings "{\"gateway_url\":\"http://gateway:10910\",\"secret\":\"$SECRET\",\"sitekey\":\"1x00000000000000000000AA\"}" --format=json >/dev/null
html=$(curl -s "$WP/?page_id=$page")
for needle in 'data-cg-form' 'data-sitekey="1x00000000000000000000AA"' 'name="website"' 'challenges.cloudflare.com/turnstile/v0/api.js' 'assets/form.js'; do
  grep -qF "$needle" <<<"$html" && ok "page contains $needle" || bad "page lacks $needle"
done

headers=$(mktemp)
stamp=$(curl -s -D "$headers" "$WP/?rest_route=/contact-gateway/v1/stamp" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["stamp"] ?? "";')
[[ "$stamp" =~ ^v1\.[0-9]+\.[A-Za-z0-9_-]{43}$ ]] && ok "REST stamp $stamp" || bad "stamp: '$stamp'"
grep -qi '^cache-control: no-store' "$headers" && ok "stamp is not cacheable" || bad "stamp cache headers"

# submit MESSAGE TOKEN [EXTRA_JSON] [CURL ARGS...] -> prints "status error|status submission_id"
submit() {
  local msg=$1 token=$2 extra=${3:-}; shift 3 || shift $#
  curl -s -o /tmp/cg-body.json -w '%{http_code}' -H 'Content-Type: application/json' "$@" \
    --data "{\"name\":\"Ada Example\",\"email\":\"ada@example.com\",\"message\":\"$msg\",\"token\":\"$token\",\"form_stamp\":\"$stamp\"$extra}" \
    "$WP/?rest_route=/contact-gateway/v1/submit"
  printf ' %s\n' "$(php -r '$b = json_decode((string) file_get_contents("/tmp/cg-body.json"), true); echo ($b["error"] ?? $b["status"] ?? "?"), " ", ($b["submission_id"] ?? "");')"
}
expect() { # name expected-prefix actual
  [[ "$3" == "$2"* ]] && ok "$1: $3" || { bad "$1: expected '$2', got '$3' $(cat /tmp/cg-body.json)"; }
}

expect "too fast is enforced through the relay" "400 form_too_fast" "$(submit 'Hello from the WordPress CI job.' tok-wp-1 '')"
sleep 2.2
first=$(submit 'Hello from the WordPress CI job.' tok-wp-2 '' -H 'Idempotency-Key: wp-ci-key-0123456789')
expect "signed relay accepted" "202 accepted sub_" "$first"
again=$(submit 'Hello from the WordPress CI job.' tok-wp-2 '' -H 'Idempotency-Key: wp-ci-key-0123456789')
[[ "$again" == "$first" ]] && ok "Idempotency-Key replay returns the same submission ($again)" || bad "replay: $again vs $first"
expect "honeypot looks like success" "202 accepted" "$(submit 'Bot filled the hidden field.' tok-wp-3 ',"website":"http://spam.example"')"
expect "token reuse caught by the gateway" "409 token_reused" "$(submit 'Same token, new message body.' tok-wp-2 '')"

stats=$(dc exec -T gateway php bin/gateway queue:stats --json)
delivered=$(php -r 'echo json_decode($argv[1], true)["delivered"];' "$stats")
[[ "$delivered" == 1 ]] && ok "gateway delivered exactly 1 message inline" || bad "delivered=$delivered $stats"
eml=$(dc exec -T gateway sh -c 'cat /tmp/gw/sink/*.eml')
grep -q 'Hello from the WordPress CI job.' <<<"$eml" && ok ".eml in the gateway sink has the message" || bad "sink content"
grep -q '"trace":"size:pass honeypot:pass stamp:pass' <(dc logs gateway 2>&1) && ok "gateway log shows the signed request passed the stamp stage" || bad "gateway trace log"

wp option update contact_gateway_settings '{"gateway_url":"http://gateway:10910","secret":"a-wrong-secret-for-this-test-000","sitekey":"1x00000000000000000000AA"}' --format=json >/dev/null
expect "wrong shared secret is refused" "401 bad_signature" "$(submit 'Signed with the wrong key.' tok-wp-4 '')"

wp option update contact_gateway_settings "{\"gateway_url\":\"http://gateway:10910\",\"secret\":\"$SECRET\",\"sitekey\":\"1x00000000000000000000AA\"}" --format=json >/dev/null
echo "page_id=$page" > /tmp/cg-wp-page
if [[ "${CG_BROWSER:-0}" == 1 ]]; then
  ( cd ../.. && WP_URL="$WP/?page_id=$page" node tests/wordpress/browser.mjs ) && ok "browser: real Turnstile test widget, form submitted" || bad "browser flow"
fi

dc stop gateway >/dev/null
expect "gateway down gives a clean 502" "502 gateway_unreachable" "$(submit 'Gateway is stopped now.' tok-wp-5 '')"

echo "fail=$fail"
exit $fail
