/*
 * Live browser contract check for the shared media picker.
 *
 * Signs in to the real admin on ADMIN_BASE_URL, opens the product create
 * screen and proves the picker shows the newest 15 library images, writes the
 * picked id into the hidden field, and exposes the local-upload tab with the
 * watermark toggle. Then it opens every target form page and asserts the
 * shared picker is rendered there too. Screenshots are written under
 * verify/media-library/.
 *
 * Prints PICKER-LIVE-OK only when every assertion holds.
 */
import { chromium } from '@playwright/test';

const BASE = process.env.ADMIN_BASE_URL || 'http://127.0.0.1:8123';
const EMAIL = process.env.ADMIN_EMAIL || 'admin@gmail.com';
const PASSWORD = process.env.ADMIN_PASSWORD || '105585';

const ids = process.env.PICKER_TARGET_IDS
  ? JSON.parse(process.env.PICKER_TARGET_IDS)
  : { product: 1, variant: 1, banner: 4, brand: 1, campaign: 1, category: 1, flash: 1, collection: 1, landing: 1, promo: 3 };

const shots = 'verify/media-library/';
const failures = [];

function check(condition, message) {
  if (!condition) {
    failures.push(message);
  }
}

const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome',
  args: ['--no-sandbox'],
});

try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => {
    document.addEventListener('DOMContentLoaded', () => {
      document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((node) => node.removeAttribute('data-bs-toggle'));
    });
  });

  const page = await context.newPage();

  await page.goto(`${BASE}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="email"]', EMAIL);
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30000 }),
    page.click('button[type="submit"]'),
  ]);

  // 1. Product create: the modal shows exactly the newest 15 library rows.
  await page.goto(`${BASE}/admin/products/create`, { waitUntil: 'domcontentloaded' });
  const mainPicker = page.locator('[data-media-picker]').first();
  await mainPicker.locator('[data-media-picker-open]').click();
  await page.waitForSelector('#mediaPickerModal.show', { timeout: 15000 });
  await page.waitForFunction(
    () => document.querySelectorAll('#mediaPickerModal .media-picker-item').length === 15,
    { timeout: 15000 },
  );

  const gridCount = await page.locator('#mediaPickerModal .media-picker-item').count();
  check(gridCount === 15, `product modal shows ${gridCount} library items, expected 15`);
  await page.screenshot({ path: shots + 'product-picker-modal.png', fullPage: true });

  // 2. Select the first row and confirm; the hidden field must get the id.
  await page.locator('#mediaPickerModal .media-picker-item').first().click();
  await page.locator('#mediaPickerModal [data-media-confirm]').click();
  await page.waitForTimeout(700);

  const selectedValue = await page.locator('input[name="main_media_id"]').inputValue();
  check(/^\d+$/.test(selectedValue), `main_media_id is "${selectedValue}", expected one numeric id`);
  const previewCount = await page.locator('[data-media-picker]').first().locator('[data-media-picker-selected] img').count();
  check(previewCount === 1, `main picker shows ${previewCount} preview thumb(s), expected 1`);
  await page.screenshot({ path: shots + 'product-picker-selected.png', fullPage: true });

  // 3. Upload tab: local file input and the watermark choice are present.
  await mainPicker.locator('[data-media-picker-open]').click();
  await page.waitForSelector('#mediaPickerModal.show', { timeout: 15000 });
  await page.locator('#mediaPickerModal [data-media-tab="upload"]').click();
  const uploadInput = page.locator('#mediaPickerModal [data-media-upload-input]');
  const watermarkToggle = page.locator('#mediaPickerModal [data-media-upload-watermark]');
  check(await uploadInput.count() === 1, 'upload tab has no local file input');
  check(await watermarkToggle.count() === 1, 'upload tab has no watermark toggle');
  check(await watermarkToggle.isVisible(), 'watermark toggle is hidden');
  await page.screenshot({ path: shots + 'product-picker-upload.png', fullPage: true });
  await page.locator('#mediaPickerModal [data-bs-dismiss="modal"]').first().click();
  await page.waitForTimeout(400);

  // 4. The endpoint itself defaults to 15 and returns newest first.
  const payload = await page.evaluate(async () => {
    const response = await fetch('/admin/media/picker', {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    return response.json();
  });

  const items = payload.items || [];
  check(items.length === 15, `picker endpoint returned ${items.length} rows without a limit, expected 15`);
  const idList = items.map((item) => Number(item.id));
  const newestFirst = idList.every((id, index) => index === 0 || idList[index - 1] >= id);
  check(newestFirst, 'picker endpoint is not newest first');
  check(items.every((item) => item.url && item.name), 'picker rows are missing url/name');

  // 5. Every target form page renders the shared picker.
  const forms = [
    ['product create', '/admin/products/create', 2],
    ['product edit', `/admin/products/${ids.product}/edit`, 2],
    ['variant create', '/admin/variants/create', 1],
    ['variant edit', `/admin/variants/${ids.variant}/edit`, 1],
    ['banner create', '/admin/banner/create', 1],
    ['banner edit', `/admin/banner/${ids.banner}/edit`, 1],
    ['brand create', '/admin/brands/create', 1],
    ['brand edit', `/admin/brands/${ids.brand}/edit`, 1],
    ['campaign create', '/admin/campaign/create', 4],
    ['campaign edit', `/admin/campaign/${ids.campaign}/edit`, 4],
    ['category create', '/admin/categories/create', 1],
    ['category edit', `/admin/categories/${ids.category}/edit`, 1],
    ['flash sale create', '/admin/flash-sale/create', 1],
    ['flash sale edit', `/admin/flash-sale/${ids.flash}/edit`, 1],
    ['collection create', '/admin/homepage/collections/create', 1],
    ['collection edit', `/admin/homepage/collections/${ids.collection}/edit`, 1],
    ['landing page create', '/admin/landing-pages/create', 1],
    ['landing page edit', `/admin/landing-pages/${ids.landing}/edit`, 1],
    ['promo banner create', '/admin/promo-banner/create', 1],
    ['promo banner edit', `/admin/promo-banner/${ids.promo}/edit`, 1],
  ];

  for (const [name, path, minimum] of forms) {
    const response = await page.goto(BASE + path, { waitUntil: 'domcontentloaded' });
    const status = response ? response.status() : 0;
    check(status >= 200 && status < 400, `${name}: HTTP ${status}`);

    const count = await page.locator('[data-media-picker]').count();
    check(count >= minimum, `${name}: ${count} picker(s), expected at least ${minimum}`);
  }

  // 6. Evidence screenshots for the library and the watermark screen.
  await page.goto(`${BASE}/admin/media?view=grid`, { waitUntil: 'networkidle' });
  await page.waitForSelector('.media-library-card', { timeout: 15000 });
  await page.screenshot({ path: shots + 'media-library-live.png', fullPage: true });

  await page.goto(`${BASE}/admin/watermark`, { waitUntil: 'networkidle' });
  await page.screenshot({ path: shots + 'watermark-live.png', fullPage: true });
} catch (error) {
  failures.push('browser error: ' + (error && error.message ? error.message : String(error)));
} finally {
  await browser.close();
}

if (failures.length > 0) {
  console.error('PICKER-LIVE-FAIL');
  for (const failure of failures) {
    console.error(' - ' + failure);
  }
  process.exit(1);
}

console.log('PICKER-LIVE-OK');
