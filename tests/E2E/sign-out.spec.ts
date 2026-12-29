import { expect, test } from '@playwright/test';
import { EMAIL, signIn } from './support/shell';

/** tk-os-has-a-visible-sign-out: the desktop says as whom one is signed in, and has the way out of it. */
test('signing out is on the desktop, and the session that ended opens nothing', async ({ page, context }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    const account = page.getByRole('button', { name: `Account: ${EMAIL}` });
    const out = page.getByRole('button', { name: 'Sign out' });
    await expect(account).toHaveAttribute('aria-expanded', 'false');
    await expect(out).toHaveCount(0);

    // By the keyboard alone: it opens, says who, closes, and the focus stays where one was.
    await account.focus();
    await page.keyboard.press('Enter');
    await expect(out).toBeFocused();
    await expect(page.locator('.os-accountmenu')).toContainText(`Signed in as${EMAIL}`);
    await page.keyboard.press('Escape');
    await expect(out).toHaveCount(0);
    await expect(account).toBeFocused();
    // What draws the desktop again meanwhile does not take the focus from there.
    await page.route('**/os/preferences', (route) => route.fulfill({ json: { ok: true } }));
    await account.evaluate((button) => { button.dataset.old = '1'; });
    await page.locator('.os-themebtn.active').dispatchEvent('click');
    await expect(account).not.toHaveAttribute('data-old', '1');
    await expect(account).toBeFocused();
    await account.click();
    await expect(out).toBeVisible();
    await page.locator('.os-stage').click({ position: { x: 5, y: 5 } });
    await expect(out).toHaveCount(0);

    const kept = await context.cookies();
    await account.click();
    await out.click();
    await page.waitForURL('**/os/login*');
    await expect(page.locator('input[name="password"]')).toBeVisible();

    // Neither this browser nor the cookies it had before open the console again.
    for (const cookies of [await context.cookies(), kept]) {
        await context.clearCookies();
        await context.addCookies(cookies);
        expect((await page.request.get('/os/dialogs', { headers: { Accept: 'application/json' } })).status()).toBe(401);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        await expect(page).toHaveURL(/\/os\/login/);
    }
});
