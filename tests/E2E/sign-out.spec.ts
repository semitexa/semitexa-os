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
    test.setTimeout(60_000); // it waits out the five seconds that the desktop gives a server without an answer
    await signIn(page);
    await closeKeptWindows(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    const openNotes = async (): Promise<void> => {
        await page.locator('#launcher-input').fill('Notes');
        await page.locator('#launcher-input').press('Enter');
    };
    await openNotes();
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
    // And the press does there what it does without the menu.
    await account.click();
    await page.locator('#wm-layer .os-win [data-act="dlg-close"]').click();
    await expect(note).toHaveCount(0);
    await expect(out).toHaveCount(0);
    await openNotes();
    await expect(note).toBeVisible();

    const sent: string[] = [];
    let words = '';
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;
        if (request.method() !== 'POST' || !['/os/notes', '/os/login/out'].includes(path)) return;
        sent.push(path);
        if (path === '/os/notes') words = request.postDataJSON().text;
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
    let stored = Promise.resolve();
    await page.route('**/os/notes', async (route) => { await stored; await route.fulfill({ status: 200, json: { ok: true, version: 'e2e' } }); });
    const signOut = async (text: string): Promise<void> => {
        sent.length = 0;
        await note.fill(text);
        if (await out.count() === 0) await account.click();
        await out.click(); // waits until it is offered again: a moment after somebody stayed
        await expect(out).toBeDisabled();
        await expect.poll(() => sent).toEqual(['/os/notes']);
    };

    // Stored after all, so that only the save on its way is what the browser asks about next.
    const unsaved = (): Promise<boolean> => note.evaluate((el) => el.ownerDocument.documentElement.hasAttribute('data-unsaved'));
    await note.fill('typed once more');
    await expect.poll(unsaved).toBe(false);

    // No answer for five seconds: the desktop goes on, and the browser asks here too.
    stored = new Promise<void>((resolve) => { store = resolve; });
    const late = page.waitForEvent('dialog', { timeout: 15_000 });
    await signOut('nobody answers');
    await (await late).dismiss();
    expect(sent).toEqual(['/os/notes']);
    store();
    await expect.poll(unsaved, { message: 'stored at last' }).toBe(false);

    stored = new Promise<void>((resolve) => { store = resolve; });
    // The second press of a double one, while the server has not answered the first. Pressed in the page: a browser that
    // is leaving it answers no command of the test.
    await page.route('**/os/login/out', async (route) => { await new Promise((late) => { setTimeout(late, 1500); }); await route.continue(); });
    await page.evaluate(() => {
        const submit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function (): void {
            submit.call(this);
            setTimeout(() => { document.querySelector<HTMLElement>('[data-act="sign-out"]')!.click(); console.log('pressed twice'); }, 100);
        };
    });
    // Typed as the answer to a save comes in, too late for that one.
    await note.evaluate((el: HTMLTextAreaElement) => {
        const read = Response.prototype.json;
        Response.prototype.json = function (): Promise<unknown> {
            Response.prototype.json = read;
            el.value += ' of all';
            el.dispatchEvent(new Event('input', { bubbles: true }));
            return read.call(this);
        };
    });
    const twice = page.waitForEvent('console', { predicate: (message) => message.text() === 'pressed twice', timeout: 15_000 });
    await signOut('typed at the very last');
    await page.waitForTimeout(500);
    expect(sent, 'the session has not ended yet').toEqual(['/os/notes']);
    store();
    await twice;
    await page.waitForURL('**/os/login*');
    expect(sent).toEqual(['/os/notes', '/os/notes', '/os/login/out']);
    expect(words).toBe('typed at the very last of all');
});
