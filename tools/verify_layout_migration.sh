#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

fail() {
    echo "FAIL: $1"
    exit 1
}

TARGETS=(
    resources/views/frontend/layouts/customer/forgot_password.blade.php
    resources/views/frontend/layouts/customer/forgot_reset.blade.php
    resources/views/frontend/layouts/customer/login.blade.php
    resources/views/frontend/layouts/customer/register.blade.php
    resources/views/frontend/layouts/customer/verify.blade.php
    resources/views/frontend/layouts/pages/hotdeals.blade.php
    resources/views/frontend/layouts/pages/index_backup.blade.php
    resources/views/frontend/layouts/pages/index.blade.php
    resources/views/frontend/layouts/pages/index_new.blade.php
    resources/views/frontend/layouts/pages/landingpages/index.blade.php
    resources/views/frontend/layouts/pages/page.blade.php
    resources/views/frontend/pages/hotdeals.blade.php
    resources/views/frontend/pages/index.blade.php
    resources/views/frontend/pages/page.blade.php
)

# 1. No view extends the legacy layout any more.
if grep -rn "@extends('frontend.layouts.master')" resources/views >/dev/null 2>&1; then
    fail "a view still extends frontend.layouts.master"
fi
echo "LEGACY_VIEWS_MIGRATED"

# 2. Every target view is on the live app layout.
for f in "${TARGETS[@]}"; do
    [ -f "$f" ] || fail "missing target view: $f"
    grep -q "@extends('frontend.layouts.app')" "$f" \
        || fail "$f does not extend frontend.layouts.app"
done
APP_COUNT="$(grep -rl "@extends('frontend.layouts.app')" resources/views | wc -l)"
[ "$APP_COUNT" -ge 48 ] || fail "app layout usage dropped to $APP_COUNT views"
echo "APP_LAYOUT_TARGET_OK"

# 3. Blade compiles.
php artisan view:clear >/dev/null 2>&1 || fail "view:clear failed"
if ! php artisan view:cache >/tmp/zc_layout_view_cache.log 2>&1; then
    cat /tmp/zc_layout_view_cache.log
    fail "view:cache failed"
fi
echo "LAYOUT_COMPILE_OK"

# 4. Regression: auth logo and storefront search.
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/login.blade.php \
    || fail "login auth view lost the dynamic logo"
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/register.blade.php \
    || fail "register auth view lost the dynamic logo"
grep -q "route('search')" resources/views/frontend/layouts/partials/header.blade.php \
    || fail "classic header search lost route('search')"
grep -q "frontend.layouts.app" resources/views/frontend/pages/search.blade.php \
    || fail "search view left the app layout"
echo "REGRESSION_OK"

# 5. Audio answer.
AUDIO="${AUDIO_FILE:-work/mp3/answer-layout-migration-2026-11-30.mp3}"
[ -s "$AUDIO" ] || fail "missing audio answer: $AUDIO"
SIZE="$(stat -c '%s' "$AUDIO")"
[ "$SIZE" -gt 10000 ] || fail "audio answer too small: $SIZE bytes"
if command -v ffprobe >/dev/null 2>&1; then
    FORMAT="$(ffprobe -v error -show_entries format=format_name -of default=nw=1:nk=1 "$AUDIO" 2>/dev/null || echo unknown)"
    DURATION="$(ffprobe -v error -show_entries format=duration -of default=nw=1:nk=1 "$AUDIO" 2>/dev/null || echo 0)"
    case "$FORMAT" in
        *mp3*) ;;
        *) fail "audio format is not mp3: $FORMAT" ;;
    esac
    awk -v d="$DURATION" 'BEGIN { exit !(d > 5) }' || fail "audio too short: $DURATION"
fi
echo "AUDIO_OK"

# 6. Live pages render on the app layout.
BASE_URL="${ZC_VERIFY_URL:-http://127.0.0.1:8000}"
SERVER_PID=""
if ! curl -s -o /dev/null --max-time 2 "$BASE_URL/"; then
    PORT="${ZC_VERIFY_PORT:-$((8800 + RANDOM % 100))}"
    php artisan serve --host=127.0.0.1 --port="$PORT" >/tmp/zc_verify_layout_serve.log 2>&1 &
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
    [ "$READY" -eq 1 ] || fail "temporary server did not start"
fi

for path in "/" "/customer/login" "/customer/register" "/search?search=test" \
            "/admin/login" "/page/terms-and-conditions" "/hot-deals"; do
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$BASE_URL$path")"
    [ "$code" = "200" ] || fail "$path returned HTTP $code"
done

HOME_HTML="$(curl -s --max-time 15 "$BASE_URL/")"
PAGE_HTML="$(curl -s --max-time 15 "$BASE_URL/page/terms-and-conditions")"
LOGIN_HTML="$(curl -s --max-time 15 "$BASE_URL/customer/login")"
SEARCH_HTML="$(curl -s --max-time 15 "$BASE_URL/search?search=test")"

grep -q 'assets/templates/basic/css/main.css' <<< "$HOME_HTML" \
    || fail "home is not rendering the classic app layout"
grep -q 'assets/templates/basic/css/main.css' <<< "$PAGE_HTML" \
    || fail "CMS page is not rendering the classic app layout"
if grep -q 'frontEnd/' <<< "$HOME_HTML"; then
    fail "home still references the missing frontEnd assets"
fi
if grep -q 'frontEnd/' <<< "$PAGE_HTML"; then
    fail "CMS page still references the missing frontEnd assets"
fi
grep -q 'uploads/zevo/logo.png' <<< "$LOGIN_HTML" \
    || fail "login does not render the DB logo"
grep -q 'Search results' <<< "$SEARCH_HTML" \
    || fail "search page did not render results"
if grep -qi 'admin/products/manage' <<< "$SEARCH_HTML"; then
    fail "search page still links to the admin product manager"
fi
echo "LIVE_LAYOUT_OK"

echo "LAYOUT_MIGRATION_VERIFIED"
