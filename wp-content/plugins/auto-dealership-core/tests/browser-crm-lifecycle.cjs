/* eslint-disable no-console */
const fs = require('fs');
const path = require('path');
const assert = require('assert/strict');

const root = path.resolve(__dirname, '..', '..', '..', '..');
const sessionPath = path.join(root, '.tmp', 'dashboard-browser-session.json');
const fixturePath = path.join(root, '.tmp', 'crm-browser-fixture.json');
const { chromium } = require(path.join(root, '.tmp', 'accessibility-tools', 'node_modules', 'playwright-core'));

const origin = process.env.ADC_SITE_ORIGIN || 'http://localhost/wordpress';
const chromePath = process.env.ADC_CHROME_PATH || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const session = JSON.parse(fs.readFileSync(sessionPath, 'utf8'));
const fixture = JSON.parse(fs.readFileSync(fixturePath, 'utf8'));
const checks = [];

function check(condition, message) {
	assert.ok(condition, message);
	checks.push(message);
}

function localDateTime(offsetMinutes) {
	const date = new Date(Date.now() + offsetMinutes * 60 * 1000);
	const pad = (value) => String(value).padStart(2, '0');
	return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
}

async function waitForStage(page, leadId, stage) {
	const card = page.locator('[data-lead-card][data-lead-id="' + leadId + '"]');
	await card.waitFor({ state: 'attached' });
	await page.waitForFunction(({ id, expected }) => {
		const cardNode = document.querySelector('[data-lead-card][data-lead-id="' + id + '"]');
		return cardNode && cardNode.dataset.stage === expected && cardNode.closest('[data-lead-stage="' + expected + '"]');
	}, { id: leadId, expected: stage });
	return card;
}

async function moveCard(page, leadId, stage) {
	await page.evaluate(({ id, targetStage }) => {
		const card = document.querySelector('[data-lead-card][data-lead-id="' + id + '"]');
		const destination = document.querySelector('[data-lead-stage="' + targetStage + '"]');
		if (!card || !destination) throw new Error('CRM drag target was not found.');
		const dataTransfer = new DataTransfer();
		const eventOptions = { bubbles: true, cancelable: true, dataTransfer };
		card.dispatchEvent(new DragEvent('dragstart', eventOptions));
		destination.dispatchEvent(new DragEvent('dragover', eventOptions));
		destination.dispatchEvent(new DragEvent('drop', eventOptions));
		card.dispatchEvent(new DragEvent('dragend', eventOptions));
	}, { id: leadId, targetStage: stage });
}

async function submitDialog(page, fill) {
	const dialog = page.locator('dialog.adc-crm-board-dialog[open]');
	await dialog.waitFor({ state: 'visible' });
	await fill(dialog);
	await dialog.locator('button[type="submit"]').click();
	await dialog.waitFor({ state: 'detached' });
}

async function reloadBoard(page) {
	await page.reload({ waitUntil: 'networkidle' });
	await page.locator('.adc-crm-board').waitFor({ state: 'visible' });
}

async function main() {
	const browser = await chromium.launch({
		headless: true,
		executablePath: chromePath,
		args: ['--no-sandbox', '--disable-dev-shm-usage'],
	});
	const context = await browser.newContext({ viewport: { width: 1440, height: 1100 }, ignoreHTTPSErrors: true });
	try {
		await context.addCookies((session.cookies || []).map((cookie) => ({
			name: cookie.name,
			value: cookie.value,
			url: origin + '/',
		})));
		const page = await context.newPage();
		const consoleErrors = [];
		const pageErrors = [];
		let conflictResponses = 0;
		page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
		page.on('pageerror', (error) => pageErrors.push(error.message));
		page.on('response', (response) => { if (response.status() === 409) conflictResponses += 1; });
		await page.goto(origin + '/wp-admin/admin.php?page=adc-crm', { waitUntil: 'networkidle' });
		await page.locator('.adc-crm-board').waitFor({ state: 'visible' });

		const quickStageValues = await page.locator('table.widefat select[name="stage"] option').evaluateAll((options) => options.map((option) => option.value));
		check(quickStageValues.length > 0, 'quick CRM table is rendered');
		check(!quickStageValues.includes('lost') && !quickStageValues.includes('won'), 'quick CRM table excludes terminal stages');
		check(await page.locator('table.widefat a.button-link', { hasText: 'التفاصيل والإغلاق' }).count() > 0, 'quick CRM table links terminal actions to lead details');

		const contactId = fixture.leads.contact.id;
		await moveCard(page, contactId, 'contacted');
		await submitDialog(page, async (dialog) => {
			const dateFields = dialog.locator('input[type="datetime-local"]');
			await dateFields.nth(0).fill(localDateTime(-5));
			await dialog.locator('input:not([type="datetime-local"])').fill('Browser acceptance first contact');
			await dialog.locator('textarea').fill('Recorded by the real Chromium acceptance flow.');
			if (await dateFields.count() > 1) await dateFields.nth(1).fill(localDateTime(60));
		});
		await waitForStage(page, contactId, 'contacted');
		check(true, 'first contact records and advances the lead');

		const duplicateId = fixture.leads.duplicate.id;
		await moveCard(page, duplicateId, 'lost');
		await submitDialog(page, async (dialog) => {
			await dialog.locator('select').selectOption('duplicate');
			await dialog.locator('textarea').fill('Browser acceptance duplicate closure.');
		});
		await waitForStage(page, duplicateId, 'lost');
		await reloadBoard(page);
		const duplicateCard = await waitForStage(page, duplicateId, 'lost');
		check((await duplicateCard.textContent()).includes('فرصة مكررة'), 'duplicate closure preserves the classified reason');

		const unreachableId = fixture.leads.unreachable.id;
		await moveCard(page, unreachableId, 'lost');
		await submitDialog(page, async (dialog) => {
			await dialog.locator('select').selectOption('unreachable');
			await dialog.locator('textarea').fill('Browser acceptance unreachable closure.');
		});
		await waitForStage(page, unreachableId, 'lost');
		await reloadBoard(page);
		const unreachableCard = await waitForStage(page, unreachableId, 'lost');
		check((await unreachableCard.textContent()).includes('تعذر الوصول إلى العميل'), 'unreachable closure preserves the classified reason');

		const deferredId = fixture.leads.deferred.id;
		await moveCard(page, deferredId, 'lost');
		await submitDialog(page, async (dialog) => {
			await dialog.locator('select').selectOption('deferred');
			await dialog.locator('input[type="datetime-local"]').fill(localDateTime(120));
			await dialog.locator('textarea').fill('Browser acceptance deferred follow-up.');
		});
		await waitForStage(page, deferredId, 'lost');
		await reloadBoard(page);
		const deferredCard = await waitForStage(page, deferredId, 'lost');
		check((await deferredCard.textContent()).includes('مؤجلة لإعادة التواصل'), 'deferred closure preserves the classified reason');

		await moveCard(page, deferredId, 'new');
		await submitDialog(page, async (dialog) => {
			await dialog.locator('textarea').fill('Browser acceptance reopened sales cycle.');
		});
		await waitForStage(page, deferredId, 'new');
		await reloadBoard(page);
		const reopenedCard = await waitForStage(page, deferredId, 'new');
		check(!(await reopenedCard.textContent()).includes('مؤجلة لإعادة التواصل'), 'reopening clears the prior closure presentation');

		const saleId = fixture.leads.sale.id;
		const saleCard = page.locator('[data-lead-card][data-lead-id="' + saleId + '"]');
		await moveCard(page, saleId, 'won');
		await submitDialog(page, async (dialog) => {
			const selects = dialog.locator('select');
			await selects.nth(0).selectOption({ index: 0 });
			await dialog.locator('input[type="number"]').fill('100000');
			if (await selects.count() > 1) await selects.nth(1).selectOption('cash');
			await dialog.locator('textarea').fill('Browser acceptance duplicate sale attempt.');
		});
		await page.locator('[data-crm-board-status]').waitFor({ state: 'visible' });
		await page.waitForFunction(() => {
			const node = document.querySelector('[data-crm-board-status]');
			return node && /عملية بيع فعالة|إتمام البيع|فعالة/.test(node.textContent || '');
		});
		check(await saleCard.getAttribute('data-stage') === 'negotiation', 'duplicate sale is rejected and the lead returns to its original stage');
		check((await page.locator('[data-crm-board-status]').textContent()).includes('عملية بيع فعالة'), 'duplicate sale rejection is visible in the CRM board');

		check(conflictResponses === 1, 'duplicate sale produces exactly one expected 409 response');
		check(consoleErrors.length === conflictResponses, 'CRM lifecycle browser has no unexpected console errors (' + consoleErrors.length + '): ' + consoleErrors.join(' | '));
		check(pageErrors.length === 0, 'CRM lifecycle browser has no page errors (' + pageErrors.length + '): ' + pageErrors.join(' | '));
		console.log('CRM lifecycle browser acceptance: ' + checks.length + ' checks passed.');
	} finally {
		await browser.close();
	}
}

main().catch((error) => {
	console.error(error.stack || error.message || String(error));
	process.exitCode = 1;
});
