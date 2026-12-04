#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

fail() {
    echo "FAIL: $1"
    exit 1
}

# Static contract: the live auth views must resolve the DB logo, not the
# hardcoded legacy file, and the classic header must use the storefront route.
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/login.blade.php \
    || fail "login auth view does not resolve the dynamic logo"
grep -q '\$authLogoPath' resources/views/frontend/pages/auth/register.blade.php \
    || fail "register auth view does not resolve the dynamic logo"
grep -q "asset('assets/images/logo_icon/logo_dark.png')" resources/views/frontend/pages/auth/login.blade.php \
    && fail "login auth view still hardcodes the legacy logo"
grep -q "asset('assets/images/logo_icon/logo_dark.png')" resources/views/frontend/pages/auth/register.blade.php \
    && fail "register auth view still hardcodes the legacy logo"

grep -q "route('search')" resources/views/frontend/layouts/partials/header.blade.php \
    || fail "classic header search action is not route('search')"
grep -q "route('products.index')" resources/views/frontend/layouts/partials/header.blade.php \
    && fail "classic header search still points at the admin products.index route"

head -1 resources/views/frontend/pages/search.blade.php | grep -q "frontend.layouts.app" \
    || fail "search result view is not on the live app layout"
grep -q "customer.forgot.password" resources/views/frontend/pages/auth/login.blade.php \
    || fail "login forgot-password link is not the customer route"

php artisan route:list --name=search --json 2>/dev/null | grep -q 'FrontendController@search' \
    || fail "search route does not resolve to FrontendController@search"

# Live HTTP check: prefer the running dev server, otherwise boot a temporary
# one so the check is repeatable in CI.
BASE_URL="${ZC_VERIFY_URL:-http://127.0.0.1:8000}"
SERVER_PID=""
if ! curl -s -o /dev/null --max-time 2 "$BASE_URL/"; then
    PORT="${ZC_VERIFY_PORT:-$((8800 + RANDOM % 100))}"
    php artisan serve --host=127.0.0.1 --port="$PORT" >/tmp/zc_verify_serve.log 2>&1 &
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

LOGIN_HTML="$(curl -s --max-time 15 "$BASE_URL/customer/login")"
REGISTER_HTML="$(curl -s --max-time 15 "$BASE_URL/customer/register")"
SEARCH_HTML="$(curl -s --max-time 15 "$BASE_URL/search?search=test")"

[ -n "$LOGIN_HTML" ] || fail "login page returned an empty body"
[ -n "$REGISTER_HTML" ] || fail "register page returned an empty body"
[ -n "$SEARCH_HTML" ] || fail "search page returned an empty body"

DB_LOGO="$(php artisan tinker --execute='echo \App\Models\GeneralSetting::first()->dark_logo;' 2>/dev/null | tr -d '\r\n' | tail -c 200)"
[ -n "$DB_LOGO" ] || DB_LOGO="uploads/zevo/logo.png"
DB_LOGO="${DB_LOGO#public/}"

grep -q "$DB_LOGO" <<< "$LOGIN_HTML" \
    || fail "login page does not render the DB logo $DB_LOGO"
grep -q "$DB_LOGO" <<< "$REGISTER_HTML" \
    || fail "register page does not render the DB logo $DB_LOGO"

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

echo "RETRY_SCOPE_OK"
echo "AUTH_LOGO_OK"
echo "SEARCH_ACTION_OK"
echo "AUTH_SEARCH_VERIFIED"
