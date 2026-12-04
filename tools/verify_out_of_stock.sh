#!/usr/bin/env bash
#
# End-to-end verification for the out-of-stock + legacy-view cleanup task.
#
# It proves, with real HTTP responses and a real stock fixture:
#   * both templates show out of stock and hide order actions on home,
#     category and product-details pages when the product has zero stock;
#   * the same pages offer an active order action when stock is restored;
#   * the fixture is restored and the project test suite passes;
#   * the legacy views are quarantined with a reversible, hash-checked manifest;
#   * the FM UI proposal report exists with file:line evidence;
#   * the commit is on origin/main and the answer MP3 is valid.
#
# Prints one marker per verified section and OUT_OF_STOCK_AND_CLEANUP_VERIFIED
# only when every section passed. Any failure prints FAIL: <reason> and exits 1.

set -u
cd "$(dirname "$0")/.."

FAIL=0
OUT=work/tmp/verify-out-of-stock
rm -rf "$OUT"
mkdir -p "$OUT"

say() { printf '%s\n' "$*"; }
bad() { printf 'FAIL: %s\n' "$*"; FAIL=1; }

SERVER_PID=""
RESTORE_NEEDED=0
PRODUCT_ID=""
SNAPSHOT="$OUT/stock-snapshot.json"

restore_fixture() {
    if [ "${RESTORE_NEEDED:-0}" = "1" ] && [ -n "${PRODUCT_ID:-}" ]; then
        if php tools/stock_fixture.php restore "$PRODUCT_ID" "$SNAPSHOT"; then
            RESTORE_NEEDED=0
        else
            bad "could not restore the stock fixture for product $PRODUCT_ID"
        fi
    fi
}

cleanup() {
    restore_fixture
    if [ -n "${SERVER_PID:-}" ]; then
        kill "$SERVER_PID" 2>/dev/null || true
    fi
}
trap cleanup EXIT

# ---------------------------------------------------------------------------
# Prerequisites
# ---------------------------------------------------------------------------
for file in \
    tools/stock_fixture.php \
    tools/assert_stock_markup.py \
    tools/verify_view_quarantine.py \
    work/2026/FM-UI-POLISH-PROPOSALS.md
do
    [ -e "$file" ] || bad "missing prerequisite: $file"
done

if [ "$FAIL" -ne 0 ]; then
    say VERIFY_FAILED
    exit 1
fi

# ---------------------------------------------------------------------------
# Blade compile
# ---------------------------------------------------------------------------
php artisan view:clear >/dev/null 2>&1
if php artisan view:cache >"$OUT/view-cache.log" 2>&1; then
    say BLADE_COMPILE_OK
else
    bad "Blade compile failed"
    tail -30 "$OUT/view-cache.log"
fi

# ---------------------------------------------------------------------------
# Dedicated HTTP server on a free port
# ---------------------------------------------------------------------------
PORT=$(python3 - <<'PY'
import socket
sock = socket.socket()
sock.bind(("127.0.0.1", 0))
print(sock.getsockname()[1])
sock.close()
PY
)

BASE="http://127.0.0.1:$PORT"
php artisan serve --host=127.0.0.1 --port="$PORT" >"$OUT/serve.log" 2>&1 &
SERVER_PID=$!

READY=0
for _ in $(seq 1 60); do
    CODE=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/" 2>/dev/null || true)
    if [ "$CODE" = "200" ]; then
        READY=1
        break
    fi
    sleep 0.5
done

if [ "$READY" -ne 1 ]; then
    bad "the test server did not answer on $BASE"
    tail -30 "$OUT/serve.log"
    say VERIFY_FAILED
    exit 1
fi

# ---------------------------------------------------------------------------
# Fixture product (product 1 is the stable storefront seed)
# ---------------------------------------------------------------------------
PICK=$(php tools/stock_fixture.php pick 2>"$OUT/pick.err" || true)
PRODUCT_ID=$(printf '%s\n' "$PICK" | sed -n 's/.*id=\([0-9][0-9]*\).*/\1/p')
SLUG=$(printf '%s\n' "$PICK" | sed -n 's/.*slug=\([^ ]*\).*/\1/p')
CATEGORY=$(printf '%s\n' "$PICK" | sed -n 's/.*category=\([^ ]*\).*/\1/p')

if [ -z "$PRODUCT_ID" ] || [ -z "$SLUG" ] || [ -z "$CATEGORY" ]; then
    bad "could not pick a fixture product: $PICK"
    cat "$OUT/pick.err" 2>/dev/null || true
    say VERIFY_FAILED
    exit 1
fi

say "FIXTURE_PRODUCT id=$PRODUCT_ID slug=$SLUG category=$CATEGORY"

# ---------------------------------------------------------------------------
# Theme preview sessions (cookie scoped, same public preview route a human uses)
# ---------------------------------------------------------------------------
CLASSIC_JAR="$OUT/cj_classic.txt"
MODERN_JAR="$OUT/cj_modern.txt"

for theme in classic modern; do
    JAR="$OUT/cj_${theme}.txt"
    CODE=$(curl -s -c "$JAR" -o /dev/null -w '%{http_code}' "$BASE/site/theme/${theme}/preview?back=/" || true)
    if [ "$CODE" != "302" ]; then
        bad "theme preview $theme returned HTTP $CODE (expected 302)"
    fi
done

capture() {
    local prefix="$1" jar="$2" name="$3" path="$4" code
    code=$(curl -s -b "$jar" -o "$OUT/${prefix}_${name}.html" -w '%{http_code}' "$BASE$path" || true)
    if [ "$code" != "200" ]; then
        bad "$prefix $name returned HTTP $code"
    fi
}

capture_theme() {
    local prefix="$1"
    capture "$prefix" "$CLASSIC_JAR" classic_home "/"
    capture "$prefix" "$CLASSIC_JAR" classic_cat "/category/$CATEGORY"
    capture "$prefix" "$CLASSIC_JAR" classic_details "/products/show/$SLUG"
    capture "$prefix" "$MODERN_JAR" modern_home "/"
    capture "$prefix" "$MODERN_JAR" modern_cat "/category/$CATEGORY"
    capture "$prefix" "$MODERN_JAR" modern_details "/products/show/$SLUG"
}

# ---------------------------------------------------------------------------
# In-stock control: the same pages must offer an active order action
# ---------------------------------------------------------------------------
STATUS=$(php tools/stock_fixture.php status "$PRODUCT_ID" 2>/dev/null || true)
case "$STATUS" in
    *in_stock=1*) ;;
    *) bad "fixture is not in stock before the control capture: $STATUS" ;;
esac

capture_theme instock

CLASSIC_INSTOCK=0
MODERN_INSTOCK=0

if python3 tools/assert_stock_markup.py --dir "$OUT" --product-id "$PRODUCT_ID" --prefix instock --theme classic >"$OUT/assert-instock-classic.log" 2>&1; then
    CLASSIC_INSTOCK=1
else
    bad "classic in-stock control failed"
    cat "$OUT/assert-instock-classic.log"
fi

if python3 tools/assert_stock_markup.py --dir "$OUT" --product-id "$PRODUCT_ID" --prefix instock --theme modern >"$OUT/assert-instock-modern.log" 2>&1; then
    MODERN_INSTOCK=1
else
    bad "FM in-stock control failed"
    cat "$OUT/assert-instock-modern.log"
fi

# ---------------------------------------------------------------------------
# Zero stock: capture the six pages, then restore immediately
# ---------------------------------------------------------------------------
ZERO=$(php tools/stock_fixture.php zero "$PRODUCT_ID" "$SNAPSHOT" 2>"$OUT/zero.err" || true)
case "$ZERO" in
    *in_stock=0*) RESTORE_NEEDED=1 ;;
    *) bad "could not zero the fixture: $ZERO" ;;
esac

capture_theme zero
restore_fixture

STATUS=$(php tools/stock_fixture.php status "$PRODUCT_ID" 2>/dev/null || true)
case "$STATUS" in
    *in_stock=1*) ;;
    *) bad "fixture was not restored after the zero-stock capture: $STATUS" ;;
esac

if [ "$CLASSIC_INSTOCK" = "1" ] && python3 tools/assert_stock_markup.py --dir "$OUT" --product-id "$PRODUCT_ID" --prefix zero --theme classic >"$OUT/assert-zero-classic.log" 2>&1; then
    say CLASSIC_OUT_OF_STOCK_OK
else
    bad "classic out-of-stock assertion failed"
    cat "$OUT/assert-zero-classic.log" 2>/dev/null || true
fi

if [ "$MODERN_INSTOCK" = "1" ] && python3 tools/assert_stock_markup.py --dir "$OUT" --product-id "$PRODUCT_ID" --prefix zero --theme modern >"$OUT/assert-zero-modern.log" 2>&1; then
    say FM_OUT_OF_STOCK_OK
else
    bad "FM out-of-stock assertion failed"
    cat "$OUT/assert-zero-modern.log" 2>/dev/null || true
fi

# ---------------------------------------------------------------------------
# Project test suite
# ---------------------------------------------------------------------------
if php artisan test >"$OUT/tests.log" 2>&1; then
    say TEST_SUITE_OK
else
    bad "the project test suite failed"
    tail -50 "$OUT/tests.log"
fi

# ---------------------------------------------------------------------------
# Legacy view quarantine
# ---------------------------------------------------------------------------
MANIFEST=$(ls -1t work/quarantine/legacy-frontend-views-*/manifest.json 2>/dev/null | head -1)
if [ -n "$MANIFEST" ] && python3 tools/verify_view_quarantine.py --manifest "$MANIFEST"; then
    :
else
    bad "legacy view quarantine verification failed"
fi

# ---------------------------------------------------------------------------
# FM UI proposal report
# ---------------------------------------------------------------------------
PROPOSALS=work/2026/FM-UI-POLISH-PROPOSALS.md
if [ -f "$PROPOSALS" ] && grep -q 'FM_UI_PROPOSALS_READY' "$PROPOSALS"; then
    EVIDENCE=$(grep -Eo '(resources/views|public/frontend/css)/[^ `]+:[0-9]+' "$PROPOSALS" | wc -l)
    if [ "$EVIDENCE" -ge 10 ]; then
        say FM_UI_PROPOSALS_OK
    else
        bad "FM proposal report has only $EVIDENCE file:line evidence references (need 10)"
    fi
else
    bad "FM proposal report is missing or has no FM_UI_PROPOSALS_READY marker"
fi

# ---------------------------------------------------------------------------
# Commit and push
# ---------------------------------------------------------------------------
BRANCH=$(git rev-parse --abbrev-ref HEAD 2>/dev/null || true)
HEAD=$(git rev-parse HEAD 2>/dev/null || true)
REMOTE=$(git rev-parse origin/main 2>/dev/null || true)
DIRTY=$(git status --porcelain --untracked-files=no 2>/dev/null || true)

if [ "$BRANCH" != "main" ]; then
    bad "current branch is '$BRANCH', expected main"
fi
if [ -z "$HEAD" ] || [ -z "$REMOTE" ] || [ "$HEAD" != "$REMOTE" ]; then
    bad "HEAD ($HEAD) is not origin/main ($REMOTE)"
fi
if [ -n "$DIRTY" ]; then
    bad "tracked files are not committed:"
    printf '%s\n' "$DIRTY" | head -10
fi
if [ "$FAIL" -eq 0 ]; then
    say PUSH_OK
fi

# ---------------------------------------------------------------------------
# Answer MP3
# ---------------------------------------------------------------------------
AUDIO=$(ls -1t work/mp3/answer-out-of-stock-*.mp3 2>/dev/null | head -1)
if [ -n "$AUDIO" ] && [ -f "$AUDIO" ]; then
    SIZE=$(wc -c < "$AUDIO")
    TYPE=$(file -b "$AUDIO")
    DURATION=$(ffprobe -v error -show_entries format=duration -of default=nw=1:nk=1 "$AUDIO" 2>/dev/null || true)
    case "$DURATION" in
        ""|*[!0-9.]*) DURATION=0 ;;
    esac
    if [ "$SIZE" -gt 50000 ] && printf '%s' "$TYPE" | grep -qi 'mpeg\|audio' && awk "BEGIN{exit !($DURATION > 20)}"; then
        say AUDIO_OK
    else
        bad "MP3 is not valid (size=$SIZE type=$TYPE duration=$DURATION): $AUDIO"
    fi
else
    bad "answer MP3 not found under work/mp3/answer-out-of-stock-*.mp3"
fi

# ---------------------------------------------------------------------------
# Verdict
# ---------------------------------------------------------------------------
if [ "$FAIL" -eq 0 ]; then
    say OUT_OF_STOCK_AND_CLEANUP_VERIFIED
    exit 0
fi

say VERIFY_FAILED
exit 1
