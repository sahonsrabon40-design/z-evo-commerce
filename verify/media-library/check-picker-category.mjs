/*
 * Live browser check for category-aware media picking.
 *
 * Signs in to the real admin, opens product create, chooses a category, then
 * opens the main-image picker. It asserts the picker request carried that
 * category, the response contains matched rows and no row from another
 * category, matched rows are listed before the uncategorised fallback, and the
 * modal shows the category hint. Writes product-picker-category.png.
 *
 * Prints PICKER-CATEGORY-LIVE-OK only when every assertion holds.
 */
import { chromium } from '@playwright/test';

const BASE = process.env.ADMIN_BASE_URL || 'http://127.0.0.1:8123';
const EMAIL = process.env.ADMIN_EMAIL || 'admin@gmail.com';
const PASSWORD = process.env.ADMIN_PASSWORD || '105585';
const CATEGORY_ID = String(process.env.PICKER_CATEGORY_ID || '');

const shots = 'verify/media-library/';
const failures = [];

function check(condition, message) {
  if (!condition) {
    failures.push(message);
  }
}

if (!CATEGORY_ID) {
  console.error('PICKER-CATEGORY-FAIL: PICKER_CATEGORY_ID is required');
  process.exit(1);
}

const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome',
  args: ['--no-sandbox'],
});

try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();

  await page.goto(`${BASE}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="email"]', EMAIL);
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30000 }),
    page.click('button[type="submit"]'),
  ]);

  await page.goto(`${BASE}/admin/products/create`, { waitUntil: 'domcontentloaded' });
  await page.selectOption('#category_id', CATEGORY_ID);

  const mainPicker = page.locator('[data-media-picker]').first();
  const [response] = await Promise.all([
    page.waitForResponse(
      (res) => res.url().includes('/admin/media/picker') && res.request().method() === 'GET',
      { timeout: 20000 },
    ),
    mainPicker.locator('[data-media-picker-open]').click(),
  ]);

  await page.waitForSelector('#mediaPickerModal.show', { timeout: 15000 });
  await page.waitForFunction(
    () => document.querySelectorAll('#mediaPickerModal .media-picker-item').length > 0,
    { timeout: 15000 },
  );

  const requested = new URL(response.url());
  check(
    requested.searchParams.get('category_id') === CATEGORY_ID,
    `picker request category_id=${requested.searchParams.get('category_id')}, expected ${CATEGORY_ID}`,
  );

  const payload = await response.json();
  const items = Array.isArray(payload.items) ? payload.items : [];
  check(items.length > 0, 'picker returned no items for the category');

  const matched = items.filter((item) => String(item.category_id || '') === CATEGORY_ID);
  const foreign = items.filter(
    (item) => item.category_id !== null && item.category_id !== undefined && String(item.category_id) !== CATEGORY_ID,
  );
  const uncategorised = items.filter((item) => item.category_id === null || item.category_id === undefined);

  check(matched.length > 0, 'picker returned no category-matched rows');
  check(foreign.length === 0, `picker leaked ${foreign.length} row(s) from another category`);

  const firstUncategorised = items.findIndex(
    (item) => item.category_id === null || item.category_id === undefined,
  );
  const lastMatched = items.map((item) => String(item.category_id || '') === CATEGORY_ID).lastIndexOf(true);
  check(
    firstUncategorised === -1 || lastMatched < firstUncategorised,
    'uncategorised rows appear before category-matched rows',
  );

  const hint = await page.locator('[data-media-category-hint]').textContent();
  check((hint || '').includes('Category:'), 'the modal does not show the category hint');

  await page.screenshot({ path: shots + 'product-picker-category.png', fullPage: false });

  if (failures.length > 0) {
    console.error('PICKER-CATEGORY-FAIL');
    failures.forEach((failure) => console.error(' - ' + failure));
    process.exitCode = 1;
  } else {
    console.log(
      `PICKER-CATEGORY-LIVE-OK matched=${matched.length} uncategorised=${uncategorised.length}`,
    );
  }
} finally {
  await browser.close();
}
