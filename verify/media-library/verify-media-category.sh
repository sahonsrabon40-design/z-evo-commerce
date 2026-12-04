#!/usr/bin/env bash
#
# Contract check for category matching in the media picker.
#
# 1. Migration applied: media_items.category_id exists and existing product
#    media is backfilled (only single-category paths are tagged).
# 2. Static wiring: component/JS/controller/product forms/Add Media page.
# 3. Feature tests: MediaCategoryTest.
# 4. Live browser: product picker sends the chosen category, returns matched
#    rows first, excludes other categories, and writes a screenshot.
# 5. Documentation: solved-category section, screenshot and marker.
#
# Prints MEDIA-CATEGORY-MATCH-OK only when all five stages pass.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

fail() {
  echo "MEDIA-CATEGORY-FAIL: $1"
  exit 1
}

echo "[1/5] migration and backfill"
php artisan migrate --force > /dev/null 2>&1 || fail "php artisan migrate failed"

COLUMN="$(php artisan tinker --execute="echo \Illuminate\Support\Facades\Schema::hasColumn('media_items','category_id') ? 'yes' : 'no';" 2>/dev/null | tail -1)"
[ "$COLUMN" = "yes" ] || fail "media_items.category_id column is missing"

TAGGED="$(php artisan tinker --execute="echo \App\Models\MediaItem::whereNotNull('category_id')->count();" 2>/dev/null | tail -1)"
case "$TAGGED" in
  ''|*[!0-9]*) fail "could not count categorized media rows" ;;
esac
[ "$TAGGED" -gt 0 ] || fail "no media row was backfilled with a category"

echo "[2/5] static wiring"
COMPONENT='resources/views/backEnd/components/media-picker.blade.php'
PICKER_JS='public/admin/assets/js/admin-media-picker.js'
CONTROLLER='app/Http/Controllers/Admin/MediaController.php'
MEDIA_FORM='resources/views/backEnd/media/create.blade.php'

grep -q 'data-category-field' "$COMPONENT" || fail "picker component does not expose data-category-field"
grep -q 'category-field="#category_id"' resources/views/backEnd/product/create.blade.php || fail "product create picker is not wired to #category_id"
grep -q 'category-field="#category_id"' resources/views/backEnd/product/edit.blade.php || fail "product edit picker is not wired to #category_id"
grep -q "input('category_id'" "$CONTROLLER" || fail "controller does not read category_id"
grep -q 'whereNull' "$CONTROLLER" || fail "controller has no uncategorised fallback"
grep -q 'orderByRaw' "$CONTROLLER" || fail "controller does not order matched rows first"
grep -q "form.append('category_id'" "$PICKER_JS" || fail "picker upload does not send category_id"
grep -q 'name="category_id"' "$MEDIA_FORM" || fail "Add Media page has no category select"
grep -q 'mediaCategory' "$MEDIA_FORM" || fail "Add Media page does not keep the selected category"
grep -q 'productimages' database/migrations/2026_12_02_000020_add_category_id_to_media_items_table.php || fail "migration does not backfill from productimages"

echo "[3/5] feature tests"
php artisan test --filter='MediaCategoryTest' || fail "MediaCategoryTest failed"

echo "[4/5] live browser"
BASE="${ADMIN_BASE_URL:-http://127.0.0.1:8123}"
SERVER_PID=""
cleanup() {
  if [ -n "$SERVER_PID" ]; then
    kill "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

if ! curl -sf -o /dev/null "$BASE/admin/login"; then
  php artisan serve --host=127.0.0.1 --port=8123 > /dev/null 2>&1 &
  SERVER_PID=$!
  for _ in $(seq 1 60); do
    if curl -sf -o /dev/null "$BASE/admin/login"; then
      break
    fi
    sleep 0.5
  done
fi

curl -sf -o /dev/null "$BASE/admin/login" || fail "dev server did not start"

CATEGORY_ID="$(php artisan tinker --execute="\$row = \App\Models\MediaItem::query()->whereNotNull('category_id')->selectRaw('category_id, count(*) as c')->groupBy('category_id')->orderByDesc('c')->first(); echo \$row ? \$row->category_id : '';" 2>/dev/null | tail -1)"
case "$CATEGORY_ID" in
  ''|*[!0-9]*) fail "could not find a category that owns library images" ;;
esac

ADMIN_BASE_URL="$BASE" PICKER_CATEGORY_ID="$CATEGORY_ID" node verify/media-library/check-picker-category.mjs \
  || fail "live category picker check failed"

[ -s verify/media-library/product-picker-category.png ] || fail "missing verify/media-library/product-picker-category.png"

echo "[5/5] documentation"
DOC='work/Evo Docs/MEDIA-PICKER-CURRENT-STATE.md'
grep -q 'Category matching (solved)' "$DOC" || fail "documentation has no solved-category section"
grep -q 'product-picker-category.png' "$DOC" || fail "documentation does not reference the category screenshot"
grep -q 'MEDIA-CATEGORY-MATCH-OK' "$DOC" || fail "documentation does not record the marker"

echo MEDIA-CATEGORY-MATCH-OK
