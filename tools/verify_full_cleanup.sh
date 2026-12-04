#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

fail() {
    echo "FAIL: $1"
    exit 1
}

# 1. Auth logo and storefront search fixes.
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/login.blade.php \
    || fail "login auth view does not resolve the dynamic logo"
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/register.blade.php \
    || fail "register auth view does not resolve the dynamic logo"
if grep -q "asset('assets/images/logo_icon/logo_dark.png')" resources/views/frontend/pages/auth/login.blade.php; then
    fail "login auth view still hardcodes the legacy logo"
fi
if grep -q "asset('assets/images/logo_icon/logo_dark.png')" resources/views/frontend/pages/auth/register.blade.php; then
    fail "register auth view still hardcodes the legacy logo"
fi
grep -q "route('search')" resources/views/frontend/layouts/partials/header.blade.php \
    || fail "classic header search action is not route('search')"
if grep -q "route('products.index')" resources/views/frontend/layouts/partials/header.blade.php; then
    fail "classic header search still points at the admin products.index route"
fi
head -1 resources/views/frontend/pages/search.blade.php | grep -q "frontend.layouts.app" \
    || fail "search result view is not on the live app layout"
grep -q "customer.forgot.password" resources/views/frontend/pages/auth/login.blade.php \
    || fail "login forgot-password link is not the customer route"
echo "RETRY_SCOPE_OK"

# 2. Asset quarantine manifest and report.
MANIFEST=""
for candidate in work/2026/public-asset-quarantine-*.json; do
    [ -f "$candidate" ] || continue
    if jq -e '.count > 0' "$candidate" >/dev/null 2>&1; then
        MANIFEST="$candidate"
    fi
done
[ -n "$MANIFEST" ] || fail "no non-empty quarantine manifest found"
jq -e '.count == (.items | length)' "$MANIFEST" >/dev/null \
    || fail "manifest count does not match items"
jq -e '.items | all(.references | length == 0)' "$MANIFEST" >/dev/null \
    || fail "a moved asset has a static reference"

while IFS=$'\t' read -r rel qrel expected_hash; do
    [ -n "$rel" ] || continue
    [ -f "$qrel" ] || fail "quarantined file missing: $qrel"
    [ ! -e "public/$rel" ] || fail "original path still exists: public/$rel"
    actual_hash="$(sha256sum "$qrel" | awk '{print $1}')"
    [ "$actual_hash" = "$expected_hash" ] || fail "hash mismatch: $qrel"
done < <(jq -r '.items[] | [.path, .quarantine_path, .sha256] | @tsv' "$MANIFEST")

[ -f work/2026/public-asset-audit.md ] || fail "asset audit report missing"
grep -q 'Quarantined now:' work/2026/public-asset-audit.md \
    || fail "asset audit report has no quarantine summary"
echo "ASSET_CLEANUP_OK"

# 3. Code organization report.
REPORT=work/2026/CODE-ORGANIZATION-REPORT.md
[ -f "$REPORT" ] || fail "code organization report missing"
for heading in '## Controllers' '## Routes' '## Views' '## Findings'; do
    grep -q "^$heading" "$REPORT" || fail "code organization report missing $heading"
done
grep -q '105' "$REPORT" || fail "controller count missing from report"
grep -q '605' "$REPORT" || fail "route count missing from report"
grep -q '516' "$REPORT" || fail "view count missing from report"
echo "CODE_ORG_OK"

# 4. Edge-tts MP3.
AUDIO=work/mp3/answer-2026-11-30.mp3
[ -s "$AUDIO" ] || fail "MP3 missing: $AUDIO"
SIZE="$(stat -c '%s' "$AUDIO")"
[ "$SIZE" -gt 10000 ] || fail "MP3 too small: $SIZE bytes"
if command -v ffprobe >/dev/null 2>&1; then
    DURATION="$(ffprobe -v error -show_entries format=duration -of default=nw=1:nk=1 "$AUDIO" 2>/dev/null || echo 0)"
    FORMAT="$(ffprobe -v error -show_entries format=format_name -of default=nw=1:nk=1 "$AUDIO" 2>/dev/null || echo unknown)"
    case "$FORMAT" in
        *mp3*) ;;
        *) fail "audio format is not MP3: $FORMAT" ;;
    esac
    awk -v d="$DURATION" 'BEGIN { exit !(d > 5) }' || fail "MP3 duration too short: $DURATION"
fi
echo "AUDIO_OK"

# 5. Live pages and the rendered logo/search behaviour.
BASE_URL="${ZC_VERIFY_URL:-http://127.0.0.1:8000}"
SERVER_PID=""
if ! curl -s -o /dev/null --max-time 2 "$BASE_URL/"; then
    PORT="${ZC_VERIFY_PORT:-$((8800 + RANDOM % 100))}"
    php artisan serve --host=127.0.0.1 --port="$PORT" >/tmp/zc_verify_full_serve.log 2>&1 &
    SERVER_PID=$!
    trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT
    BASE_URL="http://127.0.0.1:$PORT"
    READY=0
    for _ in $(seq 1 40); do
        if curl -s -o /dev/null --max-time 2 "$BASE_URL/"; then
            READY=1
            break
        fi
        sleep 0.5
    done
    [ "$READY" -eq 1 ] || fail "temporary server did not become ready"
fi

for path in "/" "/customer/login" "/customer/register" "/search?search=test" "/admin/login"; do
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$BASE_URL$path")"
    [ "$code" = "200" ] || fail "$path returned HTTP $code"
done

LOGIN_HTML="$(curl -s --max-time 15 "$BASE_URL/customer/login")"
REGISTER_HTML="$(curl -s --max-time 15 "$BASE_URL/customer/register")"
SEARCH_HTML="$(curl -s --max-time 15 "$BASE_URL/search?search=test")"

grep -q 'uploads/zevo/logo.png' <<< "$LOGIN_HTML" \
    || fail "login page does not render the DB logo"
grep -q 'uploads/zevo/logo.png' <<< "$REGISTER_HTML" \
    || fail "register page does not render the DB logo"
if grep -q 'assets/images/logo_icon/logo_dark.png' <<< "$LOGIN_HTML"; then
    fail "login page still renders the legacy logo"
fi
if grep -q 'assets/images/logo_icon/logo_dark.png' <<< "$REGISTER_HTML"; then
    fail "register page still renders the legacy logo"
fi
grep -q 'Search results' <<< "$SEARCH_HTML" \
    || fail "search page did not render the storefront result title"
if grep -qi 'admin/products/manage' <<< "$SEARCH_HTML"; then
    fail "search page still links to the admin product manager"
fi
echo "EVIDENCE_OK"

echo "FULL_CLEANUP_VERIFIED"
