import { expect, test } from '@playwright/test';
import { closeKeptWindows, EMAIL, openLauncher, signIn } from './support/shell';

/** tk-os-has-a-visible-sign-out: the desktop says as whom one is signed in, and has the way out of it. */
test('signing out is on the desktop, and the session that ended opens nothing', async ({ page, context }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    const account = page.getByRole('button', { name: `Account: ${EMAIL}` });
    const out = page.getByRole('button', { name: 'Sign out' });
    await expect(account).toHaveAttribute('aria-expanded', 'false');
    await expect(out).toHaveCount(0);

    // By the keyboard alone: it opens, says who, closes, and the focus stays where one was. Enter held down on the
    // button opens and closes it, and never comes to what is in it.
    await account.focus();
    for (let press = 0; press < 3; press++) await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(out).toBeVisible();
    await expect(account).toBeFocused();
    await expect(page.locator('.os-accountmenu')).toContainText(`Signed in as${EMAIL}`);
    await page.keyboard.press('Tab');
    await expect(out).toBeFocused();
    await out.evaluate((button) => { button.dataset.old = '1'; });
    await page.evaluate(() => window.postMessage({ type: 'os:prefs-changed' }, window.location.origin)); // draws the desktop again
    await expect(out).not.toHaveAttribute('data-old', '1');
    await expect(out).toBeFocused();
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

/** A note saves itself half a second after the last letter: the sign-out came before it, and the save was answered 401. */
test('what was typed in a window is stored before the session ends', async ({ page }) => {
    await signIn(page);
    await closeKeptWindows(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    await page.locator('#launcher-input').fill('Notes');
    await page.locator('#launcher-input').press('Enter');
    const note = page.frameLocator('#wm-layer .os-win iframe').locator('#n');
    await expect(note).toBeVisible();
    const account = page.getByRole('button', { name: `Account: ${EMAIL}` });
    const out = page.getByRole('button', { name: 'Sign out' });

    // A press anywhere in a window closes the menu, as one on the desktop does.
    for (const elsewhere of [note, page.locator('#wm-layer .os-win__bar')]) {
        await account.click();
        await expect(out).toBeVisible();
        await elsewhere.click({ position: { x: 60, y: 12 } });
        await expect(out).toHaveCount(0);
    }

    const sent: string[] = [];
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;
        if (request.method() === 'POST' && ['/os/notes', '/os/login/out'].includes(path)) sent.push(path);
    });
    // Not stored: the browser asks before the text is lost, and who stays can leave later.
    await page.route('**/os/notes', (route) => route.fulfill({ status: 500, json: {} }), { times: 1 });
    const asked = page.waitForEvent('dialog');
    await note.fill('typed last');
    await account.click();
    await out.click();
    const question = await asked;
    expect(question.type()).toBe('beforeunload');
    await question.dismiss();
    expect(sent).toEqual(['/os/notes']);
    await expect(note).toHaveValue('typed last');

    let store: () => void = () => {};
    const stored = new Promise<void>((resolve) => { store = resolve; });
    await page.route('**/os/notes', async (route) => { await stored; await route.fulfill({ status: 200, json: { ok: true, version: 'e2e' } }); });
    sent.length = 0;
    await note.fill('typed at the very last');
    if (await out.count() === 0) await account.click();
    await out.click();
    await expect.poll(() => sent).toEqual(['/os/notes']);
    await out.click(); // once more, while nothing seems to happen
    await page.waitForTimeout(500);
    expect(sent, 'the session has not ended yet').toEqual(['/os/notes']);
    store();
    await page.waitForURL('**/os/login*');
    expect(sent).toEqual(['/os/notes', '/os/login/out']);
});
