#!/usr/bin/env bash
#
# Contract check for the shared media picker across every primary image form.
#
# 1. Static rules: each target Blade form uses the shared picker, posts no
#    direct image file input, and the component/JS defaults are the newest 15.
# 2. Live browser: real admin login, product modal shows 15 library rows,
#    selection reaches the hidden field, upload tab + watermark toggle exist,
#    every target form page renders its picker, screenshots are written.
# 3. Feature tests: media library, watermark preview, media pages, product
#    variant image store.
# 4. Documentation evidence: current-state sections and screenshot references.
#
# Prints PRODUCT-PICKER-LAST15-ALL-FORMS-OK only when all four stages pass.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

echo "[1/4] static form rules"
node verify/media-library/check-picker-forms.mjs || { echo "MEDIA-PICKER-FAIL: static rules"; exit 1; }

echo "[2/4] live browser"
PICKER_TARGET_IDS="$(php artisan tinker --execute="echo json_encode(['product'=>App\\Models\\Product::value('id'),'variant'=>DB::table('product_variants')->value('id'),'banner'=>App\\Models\\Banner::value('id'),'brand'=>App\\Models\\Brand::value('id'),'campaign'=>App\\Models\\Campaign::value('id'),'category'=>App\\Models\\Category::value('id'),'flash'=>App\\Models\\FlashSale::value('id'),'collection'=>App\\Models\\HomepageCollection::value('id'),'landing'=>App\\Models\\LandingPage::value('id'),'promo'=>App\\Models\\PromoBanner::value('id')]);" 2>/dev/null | tail -1)"
export PICKER_TARGET_IDS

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

curl -sf -o /dev/null "$BASE/admin/login" || { echo "MEDIA-PICKER-FAIL: dev server did not start"; exit 1; }

ADMIN_BASE_URL="$BASE" node verify/media-library/check-picker-live.mjs || { echo "MEDIA-PICKER-FAIL: live browser"; exit 1; }

for shot in product-picker-modal.png product-picker-selected.png product-picker-upload.png media-library-live.png watermark-live.png; do
  if [ ! -s "verify/media-library/$shot" ]; then
    echo "MEDIA-PICKER-FAIL: missing screenshot verify/media-library/$shot"
    exit 1
  fi
done

echo "[3/4] feature tests"
php artisan test --filter='AdminMediaLibraryTest|AdminWatermarkPreviewTest|AdminMediaPageTest|ProductVariantImageStoreTest' || { echo "MEDIA-PICKER-FAIL: feature tests"; exit 1; }

echo "[4/4] documentation evidence"
DOC='work/Evo Docs/MEDIA-PICKER-CURRENT-STATE.md'
for token in 'Current state (2026-12-02)' 'reference images' 'Product upload scenarios' 'product-picker-modal.png' 'watermark-live.png'; do
  if ! grep -q "$token" "$DOC"; then
    echo "MEDIA-PICKER-FAIL: documentation is missing \"$token\""
    exit 1
  fi
done

echo PRODUCT-PICKER-LAST15-ALL-FORMS-OK
