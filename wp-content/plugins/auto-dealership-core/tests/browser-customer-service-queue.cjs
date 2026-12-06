/* Authenticated Chromium acceptance for the customer-service request split. */
const fs = require('fs');
const path = require('path');
const assert = require('assert/strict');
const root = path.resolve(__dirname, '..', '..', '..', '..');
const sessionPath = path.join(root, '.tmp', 'dashboard-browser-session.json');
const fixturePath = path.join(root, '.tmp', 'customer-service-browser-fixture.json');
const { chromium } = require(path.join(root, '.tmp', 'accessibility-tools', 'node_modules', 'playwright-core'));
const origin = process.env.ADC_SITE_ORIGIN || 'http://localhost/wordpress';
const chromePath = process.env.ADC_CHROME_PATH || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const session = JSON.parse(fs.readFileSync(sessionPath, 'utf8'));
const fixture = JSON.parse(fs.readFileSync(fixturePath, 'utf8'));
const checks = [];
const check = (condition, message) => { assert.ok(condition, message); checks.push(message); };

async function main() {
	const browser = await chromium.launch({ headless: true, executablePath: chromePath, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
	const context = await browser.newContext({ viewport: { width: 1440, height: 1100 }, ignoreHTTPSErrors: true });
	try {
		await context.addCookies((session.cookies || []).map((cookie) => ({ name: cookie.name, value: cookie.value, url: origin + '/' })));
		const page = await context.newPage();
		page.setDefaultTimeout(10000);
		page.setDefaultNavigationTimeout(15000);
		const label = fixture.key;
		console.log('Opening customer-service queue for ' + label + '...');
		await page.goto(origin + '/wp-admin/admin.php?page=adc-customer-requests&s=' + encodeURIComponent(label), { waitUntil: 'domcontentloaded' });
		const row = page.locator('table.widefat tbody tr').filter({ hasText: label }).first();
		await row.waitFor({ state: 'visible' });
		check(await row.locator('form[action*="admin-post.php"] input[name="action"][value="adc_update_customer_request"]').count() === 1, 'general request is present in the dedicated customer-service queue');
		await page.goto(origin + '/wp-admin/admin.php?page=adc-crm&s=' + encodeURIComponent(label), { waitUntil: 'domcontentloaded' });
		check(await page.locator('[data-lead-card]').filter({ hasText: label }).count() === 0, 'general request is excluded from the vehicle CRM board');

		await page.goto(origin + '/wp-admin/admin.php?page=adc-customer-requests&s=' + encodeURIComponent(label), { waitUntil: 'domcontentloaded' });
		const serviceRow = page.locator('table.widefat tbody tr').filter({ hasText: label }).first();
		await serviceRow.locator('form').filter({ has: page.locator('select[name="status"]') }).locator('select[name="status"]').selectOption('assigned');
		await serviceRow.locator('form').filter({ has: page.locator('select[name="status"]') }).locator('button').click();
		await page.waitForLoadState('domcontentloaded');
		check(new URL(page.url()).searchParams.get('page') === 'adc-customer-requests', 'service status update returns to the dedicated queue');

		await page.goto(origin + '/wp-admin/admin.php?page=adc-customer-requests&s=' + encodeURIComponent(label), { waitUntil: 'domcontentloaded' });
		const conversionRow = page.locator('table.widefat tbody tr').filter({ hasText: label }).first();
		const conversionForm = conversionRow.locator('form').filter({ has: page.locator('select[name="car_id"]') });
		await conversionForm.locator('select[name="car_id"]').selectOption(String(fixture.car_id));
		await conversionForm.locator('button').click();
		await page.waitForLoadState('domcontentloaded');
		console.log('Conversion response URL: ' + page.url());
		console.log('Conversion row text: ' + await page.locator('table.widefat tbody tr').filter({ hasText: label }).first().innerText());
		console.log('Conversion row links: ' + JSON.stringify(await page.locator('table.widefat tbody tr').filter({ hasText: label }).first().locator('a').evaluateAll((links) => links.map((link) => link.getAttribute('href')))));
		console.log('Admin notices: ' + await page.locator('.notice').allTextContents());
		const opportunityLink = page.locator('table.widefat tbody tr').filter({ hasText: label }).locator('a[href*="page=adc-crm"][href*="lead_id="]').first();
		await opportunityLink.waitFor({ state: 'visible' });
		const opportunityHref = await opportunityLink.getAttribute('href');
		const opportunityId = new URL(opportunityHref, origin + '/').searchParams.get('lead_id');
		check(Number(opportunityId) > 0, 'conversion creates a linked vehicle opportunity reference');

		await page.goto(origin + '/wp-admin/admin.php?page=adc-crm&lead_id=' + encodeURIComponent(opportunityId), { waitUntil: 'domcontentloaded' });
		check(await page.locator('[data-lead-card][data-lead-id="' + opportunityId + '"]').count() === 1 || (await page.locator('body').innerText()).includes(label), 'converted request is available through the vehicle CRM opportunity path');
		console.log('Customer-service browser acceptance: ' + checks.length + ' checks passed.');
	} finally { await browser.close(); }
}

main().catch((error) => { console.error(error.stack || error.message || String(error)); process.exitCode = 1; });
