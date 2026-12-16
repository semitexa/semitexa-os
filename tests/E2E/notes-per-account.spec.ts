import { expect, test } from '@playwright/test';
import { signIn } from './support/shell';

/**
 * tk-osbase-isolation-suite: the Notes app kept one note in the browser's
 * localStorage, so the next account to sign in on the device read it. The note
 * is now the account's own, kept on the server. The owner, whom the console
 * served before, takes the text an older version left in the browser, once,
 * and the browser copy is removed.
 */
test('the owner takes the device note once, and the note then lives with the account', async ({ page }) => {
    await signIn(page);
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });
    await page.evaluate(() => localStorage.setItem('semitexa-os-notes', 'left by an older version'));

    // First visit with no note of their own: the device's text is taken and saved.
    const saved = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().method() === 'POST');
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect((await saved).status()).toBe(200);
    await expect(page.locator('#n')).toHaveValue('left by an older version');
    await expect.poll(() => page.evaluate(() => localStorage.getItem('semitexa-os-notes'))).toBeNull();

    // What they type is kept on the server: a reload with an empty browser shows it.
    const typed = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().method() === 'POST');
    await page.locator('#n').fill('kept with the account');
    expect((await typed).status()).toBe(200);
    await page.evaluate(() => localStorage.clear());
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('#n')).toHaveValue('kept with the account');

    // With a note of their own, a device text is never taken again.
    await page.evaluate(() => localStorage.setItem('semitexa-os-notes', 'somebody else on this device'));
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('#n')).toHaveValue('kept with the account');
});
