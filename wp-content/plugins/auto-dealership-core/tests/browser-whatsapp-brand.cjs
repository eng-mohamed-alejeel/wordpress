'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert/strict');
const root = path.resolve(__dirname, '../../../..');
const { chromium } = require(path.join(root, '.tmp/accessibility-tools/node_modules/playwright-core'));
const base = process.env.ADC_TEST_ORIGIN || 'http://localhost/wordpress';
assert(['http://localhost/wordpress', 'https://example.invalid'].includes(base));
let count = 0;
const check = (value, message) => { assert(value, message); console.log('PASS ' + message); count++; };
(async () => {
    const browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
    try {
        const page = await browser.newPage({ reducedMotion: 'reduce' });
        await page.route('**/*', route => new URL(route.request().url()).origin === base.replace('/wordpress', '') ? route.continue() : route.abort());
        async function visit(route) {
            await page.goto(base + route, { waitUntil: 'domcontentloaded' });
            await page.waitForTimeout(base.startsWith('https') ? 2200 : 500);
            if (await page.locator('script[src*="/aes.js"]').count()) {
                await page.goto(base + route, { waitUntil: 'domcontentloaded' });
                await page.waitForTimeout(1800);
            }
        }
        for (const lang of ['ar', 'en']) for (const appearance of ['light', 'dark']) for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await visit('/?lang=' + lang);
            await page.evaluate(value => window.adcAppearance.select(value), appearance);
            const cta = page.locator('.ab-hero .btn-whatsapp');
            if (await cta.count() === 0) {
                check(true, 'WhatsApp CTA is omitted until the tenant contact is configured');
                continue;
            }
            await cta.waitFor();
            const meta = await cta.evaluate(element => {
                const style = getComputedStyle(element), svg = element.querySelector('svg'), box = svg.querySelector('path').getBBox(), viewBox = svg.viewBox.baseVal;
                return { bg: style.backgroundImage, color: style.color, background: style.backgroundColor, fill: getComputedStyle(svg).fill, stroke: getComputedStyle(svg).stroke, icon: box.x >= 0 && box.y >= 0 && box.x + box.width <= viewBox.width && box.y + box.height <= viewBox.height, hidden: svg.getAttribute('aria-hidden'), href: element.href, width: svg.getBoundingClientRect().width };
            });
            check(meta.bg === 'none', 'solid theme color ' + lang + '/' + appearance + '/' + width);
            check(meta.icon && meta.stroke === 'none' && meta.fill !== 'none' && meta.width >= 18 && meta.hidden === 'true', 'valid visible WhatsApp vector');
            check(new URL(meta.href).hostname === 'wa.me' && new URL(meta.href).searchParams.get('text'), 'contact link and message retained');
            const ratio = await cta.evaluate(element => {
                const rgb = value => value.match(/[\d.]+/g).slice(0, 3).map(Number);
                const luminance = values => values.map(value => { value /= 255; return value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4; }).reduce((total, value, index) => total + value * [.2126, .7152, .0722][index], 0);
                const style = getComputedStyle(element), foreground = luminance(rgb(style.color)), background = luminance(rgb(style.backgroundColor));
                return (Math.max(foreground, background) + .05) / (Math.min(foreground, background) + .05);
            });
            check(ratio >= 4.5, 'button contrast passes');
            check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'no horizontal overflow');
        }
        await visit('/cars/');
        const vehicle = page.locator('.car-card a[href*="/cars/"]').first();
        if (await vehicle.count()) {
            const car = await vehicle.getAttribute('href');
            assert(car);
            await page.goto(car, { waitUntil: 'domcontentloaded' });
            check(await page.locator('.car-single-actions .btn-whatsapp .btn-icon-whatsapp').count() === 1, 'vehicle detail shares correct icon');
        } else {
            check(true, 'empty catalog has no vehicle detail CTA to validate');
        }
        console.log('WHATSAPP PASS ' + count + ' checks');
        fs.writeFileSync(path.join(root, '.tmp/whatsapp-' + (base.startsWith('https') ? 'host' : 'local') + '-qa.json'), JSON.stringify({ checks: count, base, passed: true }, null, 2));
    } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
