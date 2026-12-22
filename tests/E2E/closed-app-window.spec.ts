import { expect, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * tk-os-app-access: a window whose app was turned off, or taken from this person, while it was
 * open closes when the app next answers 403 with X-Os-App-Closed. The owner this spec signs in
 * as is never refused, so the two answers the server gives anyone else are given here; which
 * windows the server leaves in the list is OsAppAccessTest's.
 */
test('a window closes when its app is no longer open to the person', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Notes"]').first().click();
    const windows = page.locator('#wm-layer .os-win');
    await expect(windows).toHaveCount(1, { timeout: 10_000 });
    const frame = await (await windows.locator('iframe').elementHandle())!.contentFrame();
    await frame!.waitForLoadState('load');

    let header = false;
    await page.route('**/os/notes', (route) => route.fulfill({
        status: 403,
        headers: header ? { 'X-Os-App-Closed': 'Notes' } : {},
        contentType: 'application/json',
        body: '{"error":"no"}',
    }));
    await page.route('**/os/dialogs', (route) => route.fulfill({ contentType: 'application/json', body: '{"dialogs":[]}' }));
    const ask = () => frame!.evaluate(async () => (await fetch('/os/notes', { method: 'POST' })).status);

    expect(await ask(), 'the page still gets its own answer').toBe(403);
    await page.waitForTimeout(500);
    await expect(windows, 'a 403 that says nothing of the app closes nothing').toHaveCount(1);

    header = true;
    await frame!.evaluate(() => { void fetch('/os/notes', { method: 'POST' }); });
    await expect(windows).toHaveCount(0, { timeout: 5_000 });

    await page.unroute('**/os/dialogs');
    await closeKeptWindows(page);
});
