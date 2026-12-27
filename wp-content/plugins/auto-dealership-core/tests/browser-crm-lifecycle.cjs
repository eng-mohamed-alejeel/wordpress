/* eslint-disable no-console */
const fs = require('fs');
const path = require('path');
const assert = require('assert/strict');

const packageConfig = process.env.ADC_PRODUCT_CRM_ONLY === '1' ? JSON.parse(fs.readFileSync(0, 'utf8')) : null;
const root = packageConfig?.root || path.resolve(__dirname, '..', '..', '..', '..');
const sessionPath = path.join(root, '.tmp', 'dashboard-browser-session.json');
const fixturePath = path.join(root, '.tmp', 'crm-browser-fixture.json');
const { chromium } = require(path.join(root, '.tmp', 'accessibility-tools', 'node_modules', 'playwright-core'));

const origin = packageConfig?.base || process.env.ADC_SITE_ORIGIN || 'http://localhost/wordpress';
const chromePath = process.env.ADC_CHROME_PATH || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const session = packageConfig ? { cookies: packageConfig.crm_session } : JSON.parse(fs.readFileSync(sessionPath, 'utf8'));
const fixture = packageConfig ? packageConfig.crm_fixture : JSON.parse(fs.readFileSync(fixturePath, 'utf8'));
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
		const page = await context.newPage();
		if (packageConfig) {
			await page.goto(origin + '/adc-product-session?key=' + encodeURIComponent(packageConfig.key));
		} else {
			await context.addCookies((session.cookies || []).map((cookie) => ({
				name: cookie.name,
				value: cookie.value,
				url: origin + '/',
			})));
		}
		const consoleErrors = [];
		const pageErrors = [];
		let conflictResponses = 0;
		page.on('console', (message) => {
			if (message.type() === 'error' && !/^Failed to load resource:/.test(message.text())) consoleErrors.push(message.text());
		});
		page.on('pageerror', (error) => pageErrors.push(error.message));
		page.on('response', (response) => { if (response.status() === 409) conflictResponses += 1; });
		await page.goto(origin + '/wp-admin/admin.php?page=adc-crm', { waitUntil: 'networkidle' });
		await page.locator('.adc-crm-board').waitFor({ state: 'visible' });

		const quickStageValues = await page.locator('table.widefat select[name="stage"] option').evaluateAll((options) => options.map((option) => option.value));
		check(quickStageValues.length > 0, 'quick CRM table is rendered');
		check(!quickStageValues.includes('lost') && !quickStageValues.includes('won'), 'quick CRM table excludes terminal stages');
		check(await page.locator('table.widefat a.button-link', { hasText: 'التفاصيل والإغلاق' }).count() > 0, 'quick CRM table links terminal actions to lead details');

		const duplicateId = fixture.leads.duplicate.id;
		const autoScrollStart = await page.evaluate((id) => {
			const card = document.querySelector('[data-lead-card][data-lead-id="' + id + '"]');
			const track = document.querySelector('.adc-crm-board-track');
			if (!card || !track) throw new Error('CRM auto-scroll fixture was not found.');
			const dataTransfer = new DataTransfer();
			const rect = track.getBoundingClientRect();
			card.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer }));
			track.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer, clientX: rect.left + 2, clientY: rect.top + 120 }));
			return track.scrollLeft;
		}, duplicateId);
		await page.waitForTimeout(240);
		const autoScrollEnd = await page.evaluate((id) => {
			const card = document.querySelector('[data-lead-card][data-lead-id="' + id + '"]');
			const track = document.querySelector('.adc-crm-board-track');
			if (card) card.dispatchEvent(new DragEvent('dragend', { bubbles: true, cancelable: true, dataTransfer: new DataTransfer() }));
			return track ? track.scrollLeft : 0;
		}, duplicateId);
		check(autoScrollEnd < autoScrollStart, 'CRM board auto-scrolls toward a distant target during drag');
		check(await page.evaluate(() => !document.querySelector('.adc-crm-board').classList.contains('is-dragging-active')), 'CRM board clears drag state after auto-scroll ends');

		const keyboardCard = page.locator('[data-lead-card][data-lead-id="' + fixture.leads.contact.id + '"]');
		await keyboardCard.focus();
		await page.keyboard.press('Space');
		const keyboardDialog = page.locator('dialog.adc-crm-keyboard-dialog[open]');
		await keyboardDialog.waitFor({ state: 'visible' });
		check(await keyboardDialog.locator('select option').count() > 0, 'keyboard move dialog lists only permitted stages');
		await keyboardDialog.locator('button[type="button"]').click();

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

		await moveCard(page, contactId, 'qualified');
		const qualificationDialog = page.locator('dialog.adc-crm-board-dialog[open]');
		await qualificationDialog.waitFor({ state: 'visible' });
		check(!(await qualificationDialog.textContent()).includes('ريال'), 'stage transition dialog uses the stage label, not the currency label');
		check(await qualificationDialog.locator('select option[value="interested"]').count() === 1, 'qualification dialog exposes stage-specific quick choices');
		await qualificationDialog.locator('select').selectOption('interested');
		await qualificationDialog.locator('textarea').fill('Browser acceptance qualification choice.');
		await qualificationDialog.locator('input[type="datetime-local"]').fill(localDateTime(90));
		await qualificationDialog.locator('button[type="submit"]').click();
		await qualificationDialog.waitFor({ state: 'detached' });
		await waitForStage(page, contactId, 'qualified');
		check(true, 'stage-specific qualification transition persists successfully');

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
			await dialog.locator('textarea').fill('Browser acceptance duplicate sale attempt.');
		});
		await page.locator('[data-crm-board-status]').waitFor({ state: 'visible' });
		await page.waitForResponse((response) => response.status() === 409, { timeout: 10000 });
		await page.waitForFunction(() => Boolean((document.querySelector('[data-crm-board-status]')?.textContent || '').trim()));
		check(await saleCard.getAttribute('data-stage') === 'reserved', 'duplicate sale is rejected and the lead returns to its original stage');
		check((await page.locator('[data-crm-board-status]').textContent()).trim().length > 0, 'duplicate sale rejection is announced in the CRM board status region');

		check(conflictResponses === 1, 'duplicate sale produces exactly one expected 409 response');
		check(consoleErrors.length === 0, 'CRM lifecycle browser has no unexpected JavaScript console errors (' + consoleErrors.length + '): ' + consoleErrors.join(' | '));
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
