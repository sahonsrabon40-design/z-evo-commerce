/*
 * Captures the Media Library and the Watermark pageas real screenshots
 * against a live `php artisan serve`.
 *
 * Run from the project root:
 *   node verify/media-library/capture.mjs
 *
 * Preconditions: the dev server on 127.0.0.1:8000 and the admin fixture user
 * (admin@gmail.com / 105585). Nothing here is mocked: every screenshot is the
 * page the browser received.
 */
import { chromium } from '@playwright/test';

const BASE = process.env.ADMIN_BASE_URL || 'http://127.0.0.1:8000';
const EMAIL = process.env.ADMIN_EMAIL || 'admin@gmail.com';
const PASSWORD = process.env.ADMIN_PASSWORD || '105585';

const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome',
  args: ['--no-sandbox'],
});
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });

// The Laravel debug toolbar is pinned to the viewport bottom and hides form
// rows in a full-page shot; hide it so the evidence shows the page itself.
await context.addInitScript(() => {
  document.addEventListener('DOMContentLoaded', () => {
    const style = document.createElement('style');
    style.textContent = '#phpdebugbar, .phpdebugbar { display: none !important; }';
    document.head.appendChild(style);
  });
});

const page = await context.newPage();

const consoleErrors = [];
page.on('console', (message) => {
  if (message.type() === 'error') {
    consoleErrors.push(message.text());
  }
});

async function login() {
  await page.goto(`${BASE}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="email"]', EMAIL);
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30000 }),
    page.click('button[type="submit"]'),
  ]);
}

await login();

// Library: grid view with the attachment-details offcanvas open.
await page.goto(`${BASE}/admin/media?view=grid`, { waitUntil: 'networkidle' });
await page.waitForSelector('.media-library-card');
await page.locator('.media-library-card [data-media-open]').first().click();
await page.waitForSelector('#mediaDetails.show');
const fileUrl = await page.locator('#mediaDetailsFileUrl').inputValue();
await page.screenshot({ path: 'verify/media-library/library-separated.png', fullPage: true });
await page.locator('#mediaDetails [data-bs-dismiss="offcanvas"]').click();

// Library: list view.
await page.goto(`${BASE}/admin/media?view=list`, { waitUntil: 'networkidle' });
await page.waitForSelector('table.table-hover');
await page.screenshot({ path: 'verify/media-library/library-list.png', fullPage: true });

// Library: the Add Media File panel with the upload-time watermark toggle.
await page.goto(`${BASE}/admin/media?view=grid`, { waitUntil: 'networkidle' });
await page.locator('[data-bs-target="#mediaUploadPanel"]').first().click();
await page.waitForSelector('#mediaUploadPanel.show');
const watermarkToggle = page.locator('#mediaWatermark');
const toggleVisible = await watermarkToggle.isVisible();
await page.screenshot({ path: 'verify/media-library/library-upload.png', fullPage: true });
await page.locator('#mediaUploadPanel [data-bs-dismiss="offcanvas"]').first().click();

// Library: the main grid evidence shot.
await page.goto(`${BASE}/admin/media?view=grid`, { waitUntil: 'networkidle' });
await page.screenshot({ path: 'verify/media-library/media-library.png', fullPage: true });

// Product form picker still works and is tabbed.
await page.goto(`${BASE}/admin/products/create`, { waitUntil: 'networkidle' });
const picker = page.locator('[data-media-picker-open]').first();
await picker.scrollIntoViewIfNeeded();
await picker.click();
await page.waitForSelector('#mediaPickerModal.show', { timeout: 15000 });
await page.waitForLoadState('networkidle');
await page.screenshot({ path: 'verify/media-library/product-picker.png', fullPage: true });

// Watermark: the page polls /admin/watermark/preview every 3 seconds and the
// server render appears without any button. Select the photo sample first.
await page.goto(`${BASE}/admin/watermark`, { waitUntil: 'networkidle' });
await page.waitForSelector('#wmPreviewImage');
await page.selectOption('#wmSampleSelect', 'photo');

await page.waitForFunction(() => {
  const image = document.getElementById('wmPreviewImage');
  return image && !image.classList.contains('d-none') && image.complete && image.naturalWidth > 0;
}, { timeout: 20000 });

const firstPoll = {
  status: await page.locator('#wmPreviewStatus').textContent(),
  src: await page.locator('#wmPreviewImage').getAttribute('src'),
  type: await page.locator('#wmPreviewType').textContent(),
};

// No click here: wait for the interval to fire again and read the timestamp.
await page.waitForTimeout(3500);
const secondPoll = {
  status: await page.locator('#wmPreviewStatus').textContent(),
  src: await page.locator('#wmPreviewImage').getAttribute('src'),
};

await page.screenshot({ path: 'verify/media-library/watermark-preview.png', fullPage: true });
await page.screenshot({ path: 'verify/media-library/watermark-real-preview.png', fullPage: true });

// Type switch proof: image tab hides the text panel and vice versa.
await page.locator('[data-wm-type-value="image"]').click();
const imagePanelVisible = await page.locator('#wmImagePanel').isVisible();
const textPanelHidden = await page.locator('#wmTextPanel').isHidden();
await page.screenshot({ path: 'verify/media-library/watermark-image-type.png', fullPage: true });

const report = {
  fileUrl,
  watermarkToggleVisible: toggleVisible,
  firstPoll,
  secondPoll,
  pollingChanged: firstPoll.status !== secondPoll.status,
  imagePanelVisible,
  textPanelHidden,
  consoleErrors,
};

console.log(JSON.stringify(report, null, 2));

await browser.close();
