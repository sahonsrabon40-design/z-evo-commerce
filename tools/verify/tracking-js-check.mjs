/**
 * Runtime check for the browser half of the tracking fixes.
 *
 * The two tracker scripts are loaded into a small fake DOM and driven through
 * the real code paths. Nothing is stubbed inside the scripts themselves; only
 * the browser surface (document, localStorage, fbq, ttq) is faked, which is
 * exactly the boundary the production page provides.
 *
 * Checks:
 *   PAGEVIEW_SINGLE_OK          tracker init emits no PageView; the head
 *                               snippet owns the single page view.
 *   SHARED_EVENT_ID_BROWSER_OK  one click writes one tracking_event_id into
 *                               the form and both trackers send that same id.
 *   TIKTOK_VIEWCONTENT_OK       TikTok ViewContent carries value + currency.
 *   GA4_PAYLOAD_OK              the GA4 bridge maps ecommerce fields into
 *                               value/items for both event_data and flat meta.
 *   TRACKING_FIXES_VERIFIED     all of the above passed.
 */

import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const failures = [];
function check(ok, label, detail) {
    if (!ok) failures.push(label + (detail ? ': ' + detail : ''));
    return ok;
}

// ── Fake DOM ────────────────────────────────────────────────────────────────
class FakeElement {
    constructor(tag, attrs = {}) {
        this.tagName = String(tag).toUpperCase();
        this.attrs = { ...attrs };
        this.listeners = {};
        this.children = [];
        this.parent = null;
        this.value = attrs.value != null ? String(attrs.value) : '';
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attrs, name)
            ? String(this.attrs[name])
            : null;
    }

    setAttribute(name, value) {
        this.attrs[name] = String(value);
    }

    addEventListener(type, fn) {
        (this.listeners[type] = this.listeners[type] || []).push(fn);
    }

    dispatch(type) {
        (this.listeners[type] || []).forEach((fn) => fn({ type, target: this, preventDefault() {} }));
    }

    closest(selector) {
        if (selector === 'form') {
            if (this.tagName === 'FORM') return this;
            return this.parent && this.parent.tagName === 'FORM' ? this.parent : null;
        }
        return null;
    }

    querySelector(selector) {
        const match = /\[name="([^"]+)"\]/.exec(selector);
        if (!match) return null;
        const name = match[1];
        return this.children.find((child) => child.tagName === 'INPUT'
            && (child.attrs.name === name || child.name === name)) || null;
    }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    getElementsByTagName() {
        return [];
    }
}

function buildSandbox() {
    const capture = { fbq: [], ttq: [], beacons: [], logger: [] };

    const form = new FakeElement('form', {
        'data-add-to-cart': '1',
        'data-id': '42',
        'data-product-name': 'Test Rice',
        'data-product-price': '250',
        'data-quantity': '2',
    });
    form.appendChild(new FakeElement('input', { name: 'id', value: '42' }));
    form.appendChild(new FakeElement('input', { name: 'qty', value: '2' }));

    const document = {
        readyState: 'complete',
        title: 'Test Rice',
        cookie: '',
        addEventListener() {},
        createElement(tag) { return new FakeElement(tag); },
        getElementsByTagName() { return []; },
        querySelectorAll(selector) {
            if (selector.includes('[data-add-to-cart]')) {
                return form.getAttribute('data-add-to-cart') ? [form] : [];
            }
            if (selector.trim() === '[data-product-id]') {
                return form.getAttribute('data-product-id') ? [form] : [];
            }
            return [];
        },
    };

    const storage = new Map();
    const localStorage = {
        getItem: (k) => (storage.has(k) ? storage.get(k) : null),
        setItem: (k, v) => storage.set(k, String(v)),
        removeItem: (k) => storage.delete(k),
    };

    function fbq(...args) { capture.fbq.push(args); }
    fbq.queue = [];
    fbq.push = fbq;
    fbq.loaded = true;
    fbq.version = '2.0';
    fbq.callMethod = null;

    function ttq(...args) { capture.ttq.push(['call', ...args]); }
    ttq.track = (...args) => capture.ttq.push(['track', ...args]);
    ttq.page = (...args) => capture.ttq.push(['page', ...args]);

    const navigator = {
        userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
        sendBeacon(url, blob) { capture.beacons.push({ url, blob }); return true; },
    };

    const sandbox = {
        console,
        setTimeout,
        clearTimeout,
        Blob,
        fetch: () => Promise.resolve({ ok: true }),
        crypto: globalThis.crypto,
        navigator,
        localStorage,
        document,
        location: {
            href: 'https://shop.test/product/42',
            search: '',
            pathname: '/product/42',
            protocol: 'https:',
        },
        fbq,
        ttq,
        __EVENT_LOGGER__: {
            queue(name, meta, id) { capture.logger.push({ name, meta, id }); },
            flush() {},
        },
        __EVENT_LAYER__: { push() {} },
        dataLayer: [],
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    sandbox.facebookTrackingConfig = {
        enabled: true,
        pixelId: '1234567890',
        serverSide: false,
        enhancedEcommerce: true,
        apiVersion: 'v18.0',
    };
    sandbox.tiktokTrackingConfig = {
        enabled: true,
        pixelId: 'TT-PIXEL-TEST',
        serverSideEnabled: true,
        testMode: false,
    };

    vm.createContext(sandbox);

    return { sandbox, capture, form };
}

function loadScript(sandbox, relative) {
    const source = fs.readFileSync(path.join(ROOT, relative), 'utf8');
    vm.runInContext(source, sandbox, { filename: relative });
}

// ── 1. PageView single ──────────────────────────────────────────────────────
const { sandbox, capture, form } = buildSandbox();

loadScript(sandbox, 'public/assets/js/facebook-tracking.js');
loadScript(sandbox, 'public/assets/js/tiktok-tracking.js');

const fbPageViews = capture.fbq.filter((call) => call[0] === 'track' && call[1] === 'PageView');
const ttPageViews = capture.ttq.filter((call) => call[0] === 'track' && call[1] === 'PageView');

check(sandbox.window.facebookTracker && sandbox.window.facebookTracker.initialized === true,
    'PAGEVIEW_SINGLE', 'facebook tracker did not initialise');
check(sandbox.window.__ttTracker && sandbox.window.__ttTracker.initialized === true,
    'PAGEVIEW_SINGLE', 'tiktok tracker did not initialise');
check(fbPageViews.length === 0,
    'PAGEVIEW_SINGLE', 'facebook init fired ' + fbPageViews.length + ' PageView');
check(ttPageViews.length === 0,
    'PAGEVIEW_SINGLE', 'tiktok init fired ' + ttPageViews.length + ' PageView');
if (fbPageViews.length === 0 && ttPageViews.length === 0) console.log('PAGEVIEW_SINGLE_OK');

// ── 2. Shared event id on one click ────────────────────────────────────────
form.dispatch('click');

const fbAdd = capture.fbq.find((call) => call[0] === 'track' && call[1] === 'AddToCart');
const ttAdd = capture.ttq.find((call) => call[0] === 'track' && call[1] === 'AddToCart');
const hidden = form.querySelector('input[name="tracking_event_id"]');
const hiddenId = hidden ? hidden.value : '';

const fbId = fbAdd && fbAdd[3] ? fbAdd[3].eventID : null;
const ttId = ttAdd && ttAdd[3] ? ttAdd[3].eventID : null;

check(!!fbAdd, 'SHARED_EVENT_ID_BROWSER', 'no Facebook AddToCart call');
check(!!ttAdd, 'SHARED_EVENT_ID_BROWSER', 'no TikTok AddToCart call');
check(!!hiddenId, 'SHARED_EVENT_ID_BROWSER', 'form got no tracking_event_id');
check(fbId && fbId === hiddenId,
    'SHARED_EVENT_ID_BROWSER', 'facebook id ' + fbId + ' != form id ' + hiddenId);
check(ttId && ttId === hiddenId,
    'SHARED_EVENT_ID_BROWSER', 'tiktok id ' + ttId + ' != form id ' + hiddenId);

const beaconPayloads = await Promise.all(capture.beacons.map(async (entry) => {
    try { return JSON.parse(await entry.blob.text()); } catch (e) { return null; }
}));
const ttServerAdd = beaconPayloads.find((p) => p && p.event_name === 'AddToCart');
check(ttServerAdd && ttServerAdd.event_id === hiddenId,
    'SHARED_EVENT_ID_BROWSER',
    'tiktok server event id ' + (ttServerAdd && ttServerAdd.event_id) + ' != form id ' + hiddenId);

if (fbId && fbId === hiddenId && ttId === hiddenId) console.log('SHARED_EVENT_ID_BROWSER_OK');

// ── 3. TikTok ViewContent value ────────────────────────────────────────────
sandbox.window.__ttTracker.trackViewContent({
    product_id: '42',
    name: 'Test Rice',
    price: 250,
    currency: 'BDT',
    category: 'Food',
}, 'tt_view_1');

const ttView = capture.ttq.find((call) => call[0] === 'track' && call[1] === 'ViewContent');
const ttViewPayload = ttView ? ttView[2] : null;
const ttViewMeta = ttView ? ttView[3] : null;

check(!!ttViewPayload, 'TIKTOK_VIEWCONTENT', 'no ViewContent call');
check(ttViewPayload && ttViewPayload.value === 250,
    'TIKTOK_VIEWCONTENT', 'value missing or wrong: ' + JSON.stringify(ttViewPayload && ttViewPayload.value));
check(ttViewPayload && ttViewPayload.currency === 'BDT',
    'TIKTOK_VIEWCONTENT', 'currency missing');
check(ttViewMeta && ttViewMeta.eventID === 'tt_view_1',
    'TIKTOK_VIEWCONTENT', 'explicit event id not forwarded');
if (ttViewPayload && ttViewPayload.value === 250 && ttViewPayload.currency === 'BDT') {
    console.log('TIKTOK_VIEWCONTENT_OK');
}

// ── 4. GA4 bridge mapping ──────────────────────────────────────────────────
const ga4Source = fs.readFileSync(
    path.join(ROOT, 'resources/views/frontend/partials/analytics-ga4.blade.php'),
    'utf8'
);
const ga4Start = ga4Source.indexOf('window.__GA4__ = (function () {');
const ga4End = ga4Start === -1 ? -1 : ga4Source.indexOf('})();', ga4Start);
check(ga4Start !== -1 && ga4End !== -1, 'GA4_PAYLOAD', 'could not extract the GA4 bridge');

if (ga4Start !== -1 && ga4End !== -1) {
    const ga4Code = ga4Source.slice(ga4Start, ga4End + '})();'.length);
    const ga4Calls = [];
    const ga4Sandbox = { gtag: (...args) => ga4Calls.push(args), console };
    ga4Sandbox.window = ga4Sandbox;
    vm.createContext(ga4Sandbox);
    vm.runInContext(ga4Code, ga4Sandbox, { filename: 'analytics-ga4.bridge.js' });

    const bridge = ga4Sandbox.window.__GA4__;
    check(!!bridge && typeof bridge.send === 'function', 'GA4_PAYLOAD', 'bridge did not load');

    if (bridge) {
        bridge.send('AddToCart', {
            event_data: {
                value: 500,
                currency: 'BDT',
                content_ids: ['42'],
                content_name: 'Test Rice',
                price: 250,
                quantity: 2,
            },
        }, { url: 'https://shop.test/product/42' });

        const addCall = ga4Calls.find((call) => call[0] === 'event' && call[1] === 'add_to_cart');
        const addParams = addCall ? addCall[2] : null;
        check(addParams && addParams.value === 500,
            'GA4_PAYLOAD', 'event_data value not mapped: ' + JSON.stringify(addParams && addParams.value));
        check(addParams && addParams.currency === 'BDT',
            'GA4_PAYLOAD', 'currency not mapped');
        check(addParams && Array.isArray(addParams.items) && addParams.items.length === 1
            && addParams.items[0].item_id === '42',
            'GA4_PAYLOAD', 'content_ids did not become items');

        bridge.send('ViewContent', {
            product_id: '7',
            product_name: 'Test Dal',
            product_price: 90,
        }, {});

        const viewCall = ga4Calls.find((call) => call[0] === 'event' && call[1] === 'view_item');
        const viewParams = viewCall ? viewCall[2] : null;
        check(viewParams && Array.isArray(viewParams.items) && viewParams.items.length === 1
            && viewParams.items[0].item_id === '7',
            'GA4_PAYLOAD', 'flat meta product_id did not become items');
        check(viewParams && viewParams.items && viewParams.items[0].price === 90,
            'GA4_PAYLOAD', 'flat meta product_price not mapped');

        if (addParams && addParams.value === 500 && viewParams
            && viewParams.items && viewParams.items[0].item_id === '7') {
            console.log('GA4_PAYLOAD_OK');
        }
    }
}

// ── Verdict ────────────────────────────────────────────────────────────────
if (failures.length) {
    failures.forEach((failure) => console.error('FAIL ' + failure));
    process.exit(1);
}

console.log('TRACKING_FIXES_VERIFIED');
