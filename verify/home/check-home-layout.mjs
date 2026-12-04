#!/usr/bin/env node
/**
 * Home page geometry check.
 *
 * Reproduces the demo template layout on the real rendered page:
 *   - 374px hero slider box, no white gap above the featured category row
 *   - 300x510 right promo banner next to the slider (hidden below 1400px)
 *   - service section: 4 cards, 60x50 template icons, no extra heading
 *
 * Prints HERO-ROW-OK / HERO-BANNER-OK / SERVICE-OK only for the checks that
 * pass, and exits non-zero if any check fails.
 *
 * Usage: node verify/home/check-home-layout.mjs [url]
 */
import { chromium } from 'playwright';

const url = process.argv[2] || process.env.HOME_URL || 'http://127.0.0.1:8000/';
const failures = [];

const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || '/snap/bin/chromium',
  args: ['--no-sandbox', '--disable-dev-shm-usage'],
});

try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });

  const response = await page.goto(url, { waitUntil: 'load', timeout: 60000 });
  if (!response || !response.ok()) {
    throw new Error(`home page did not load: HTTP ${response ? response.status() : 'no response'}`);
  }
  await page.waitForTimeout(3000);

  const m = await page.evaluate(() => {
    const rect = (selector) => {
      const el = document.querySelector(selector);
      if (!el) return null;
      const r = el.getBoundingClientRect();
      return { top: r.top + window.scrollY, width: r.width, height: r.height, bottom: r.bottom + window.scrollY };
    };
    const serviceIcons = [...document.querySelectorAll('.service-section .services-card')].map((card) => {
      const img = card.querySelector('.services-card__icon img');
      if (!img) return { missing: true };
      const r = img.getBoundingClientRect();
      return {
        src: img.currentSrc || img.src,
        width: r.width,
        height: r.height,
        naturalWidth: img.naturalWidth,
        naturalHeight: img.naturalHeight,
      };
    });

    const heroBanner = document.querySelector('.hero-section .hero-banner');
    const heroBannerImg = heroBanner ? heroBanner.querySelector('img') : null;

    return {
      hero: rect('.hero-section'),
      slider: rect('.hero-section .slider-wrapper'),
      featured: rect('.hero-section .featured-category-slider'),
      heroBanner: heroBanner ? rect('.hero-section .hero-banner') : null,
      heroBannerImg: heroBannerImg
        ? { src: heroBannerImg.currentSrc || heroBannerImg.src, naturalWidth: heroBannerImg.naturalWidth, naturalHeight: heroBannerImg.naturalHeight }
        : null,
      serviceCards: document.querySelectorAll('.service-section .services-card').length,
      serviceHeader: document.querySelector('.service-section .section-header') !== null,
      serviceIcons,
    };
  });

  // 1. Hero row: slider box 374px, row 500-560px, no gap before featured categories.
  if (!m.hero || !m.slider || !m.featured) {
    failures.push('HERO: hero, slider or featured category row is missing');
  } else {
    const gap = Math.round(m.featured.top - m.slider.bottom);
    const rowOk = m.hero.height >= 500 && m.hero.height <= 560;
    const sliderOk = Math.abs(m.slider.height - 374) <= 4;
    const gapOk = gap >= 0 && gap <= 40;
    if (rowOk && sliderOk && gapOk) {
      console.log(`HERO-ROW-OK row=${Math.round(m.hero.height)} slider=${Math.round(m.slider.height)} gap=${gap}`);
    } else {
      failures.push(`HERO-ROW row=${Math.round(m.hero.height)} slider=${Math.round(m.slider.height)} gap=${gap} (want row 500-560, slider 374, gap <= 40)`);
    }
  }

  // 2. Right promo banner: 300x510 template asset, visible at 1440px.
  if (!m.heroBanner || !m.heroBannerImg) {
    failures.push('HERO-BANNER: .hero-section .hero-banner is missing');
  } else if (
    m.heroBanner.width >= 290 && m.heroBanner.width <= 310 &&
    m.heroBanner.height >= 500 && m.heroBanner.height <= 520 &&
    m.heroBannerImg.naturalWidth === 300 && m.heroBannerImg.naturalHeight === 510
  ) {
    console.log(`HERO-BANNER-OK ${Math.round(m.heroBanner.width)}x${Math.round(m.heroBanner.height)} natural=${m.heroBannerImg.naturalWidth}x${m.heroBannerImg.naturalHeight}`);
  } else {
    failures.push(`HERO-BANNER box=${Math.round(m.heroBanner.width)}x${Math.round(m.heroBanner.height)} natural=${m.heroBannerImg.naturalWidth}x${m.heroBannerImg.naturalHeight} (want 300x510)`);
  }

  // 3. Service section: 4 cards, 60x50 icons from the template service set, no heading.
  const iconProblems = [];
  if (m.serviceCards !== 4) {
    iconProblems.push(`card count ${m.serviceCards} (want 4)`);
  }
  if (m.serviceHeader) {
    iconProblems.push('section-header still rendered (demo has no heading)');
  }
  m.serviceIcons.forEach((icon, index) => {
    if (icon.missing) {
      iconProblems.push(`card ${index + 1}: no icon img`);
      return;
    }
    if (!icon.src.includes('assets/images/frontend/services/')) {
      iconProblems.push(`card ${index + 1}: icon not from frontend/services (${icon.src.split('/').slice(-2).join('/')})`);
    }
    if (Math.abs(icon.width - 60) > 2 || Math.abs(icon.height - 50) > 2) {
      iconProblems.push(`card ${index + 1}: icon box ${Math.round(icon.width)}x${Math.round(icon.height)} (want 60x50)`);
    }
    if (icon.naturalWidth === 0) {
      iconProblems.push(`card ${index + 1}: icon failed to load`);
    }
  });
  if (iconProblems.length === 0) {
    console.log('SERVICE-OK cards=4 icons=60x50 heading=none');
  } else {
    failures.push(`SERVICE: ${iconProblems.join('; ')}`);
  }

} finally {
  await browser.close();
}

if (failures.length) {
  failures.forEach((failure) => console.error(`FAIL ${failure}`));
  process.exit(1);
}
