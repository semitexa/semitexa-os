import { expect, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * ep-os-users-app: the owner opens Users from the launcher, sees the accounts,
 * opens one in its own window (a link with ?ref= opens a child window,
 * tk-os-window-opens-record), renames it there, and the grid shows the new
 * name. The fixture owner renames themselves, the one account every run has,
 * and puts the name back.
 */
test('an owner opens Users, opens a user in its own window and renames them', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Users"]').first().click();
    const listWin = page.locator('#wm-layer .os-win', { has: page.locator('.os-win__title', { hasText: 'Users' }) }).first();
    await expect(listWin).toBeVisible({ timeout: 10_000 });

    const list = listWin.frameLocator('iframe');
    const row = list.locator('tr', { hasText: process.env.CMS_E2E_EMAIL ?? 'owner@semitexa.test' }).first();
    await expect(row).toBeVisible({ timeout: 15_000 });

    // Twice before the shell answers: one child window, and the list keeps its page.
    await row.locator('[data-ui-grid-row-action="Open"]').evaluate((a: HTMLElement) => { a.click(); a.click(); });
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(2, { timeout: 10_000 });
    const cardWin = page.locator('#wm-layer .os-win').filter({ hasNot: page.locator('.os-win__title', { hasText: /^\s*Users\s*$/ }) }).last();
    const card = cardWin.frameLocator('iframe');
    await expect(card.locator('[data-users-card]')).toBeVisible({ timeout: 10_000 });
    await page.waitForTimeout(1_200); // past the 800 ms after which an unanswered link is followed in place
    await expect(list.locator('[data-users-card]'), 'the list window kept its page').toHaveCount(0);

    const name = card.locator('input[name="displayName"]');
    const before = await name.inputValue();
    const renamed = `E2E Owner ${Date.now() % 100000}`;
    await name.fill(renamed);
    await card.locator('form', { has: name }).locator('button[type="submit"]').click();
    await expect(card.getByText('Saved.')).toBeVisible({ timeout: 10_000 });

    await expect(list.locator('tr', { hasText: renamed }).first(), 'the grid shows the new name').toBeVisible({ timeout: 15_000 });

    await name.fill(before);
    await card.locator('form', { has: name }).locator('button[type="submit"]').click();
    await expect(card.getByText(/Saved\.|Nothing to change\./)).toBeVisible({ timeout: 10_000 });

    // A link no app claims is followed in its own window: with its fragment, and on this host.
    const source = await (await listWin.locator('iframe').elementHandle())!.contentFrame();
    const origin = new URL(page.url()).origin;
    for (const link of ['/unclaimed?ref=7#details', '//elsewhere.test/unclaimed?ref=7#details']) {
        await source!.goto('/os/app/users', { waitUntil: 'load' });
        await source!.evaluate((href: string) => {
            const a = document.createElement('a');
            a.href = href;
            document.body.append(a);
            a.click();
        }, origin + link);
        await expect.poll(() => source!.url(), { timeout: 10_000 }).toBe(origin + link);
    }

    // How many answers the shell has read and acted on. The page itself cannot be asked: one the
    // person has left gets no word from the shell.
    await page.evaluate(() => {
        const shell = window as unknown as { handled: number; listed: number };
        shell.handled = 0;
        shell.listed = 0;
        for (const read of ['json', 'text'] as const) {
            const original = Response.prototype[read];
            Response.prototype[read] = async function (this: Response) {
                const body = await original.call(this);
                if (this.url.endsWith('/os/dialog/open')) setTimeout(() => { shell.handled++; }, 0);
                if (this.url.endsWith('/os/dialogs')) setTimeout(() => { shell.listed++; }, 0);
                return body;
            };
        }
    });
    // The links followed inside the window. One followed wrongly shows here even if it went by unseen,
    // so the list is checked at the end, when every answer has long been dealt with.
    const followed: string[] = [];
    page.on('request', (request) => {
        const url = new URL(request.url());
        if (url.pathname === '/unclaimed') followed.push(url.searchParams.get('ref') ?? '');
    });
    // The answers are held here: each is given to the shell when the test says so.
    const held: Record<string, Promise<() => Promise<void>>[]> = {};
    await page.route('**/os/dialog/open', async (route) => {
        // In the order of the clicks, whichever answer the server gives first.
        (held[/ref=(\w+)/.exec(route.request().postData() ?? '')![1]] ??= []).push(route.fetch().then((answer) => () => route.fulfill({ response: answer })));
    });
    const give = async (ref: string) => {
        await expect.poll(() => held[ref]?.length ?? 0, { timeout: 10_000 }).toBeGreaterThan(0);
        const before = await page.evaluate(() => (window as unknown as { handled: number }).handled);
        await (await held[ref].shift()!)();
        await expect.poll(() => page.evaluate(() => (window as unknown as { handled: number }).handled), { timeout: 10_000 }).toBe(before + 1);
    };
    const click = (...hrefs: string[]) => source!.evaluate((links: string[]) => {
        for (const href of links) {
            const a = document.createElement('a');
            a.href = href;
            document.body.append(a);
            a.click();
        }
    }, hrefs);

    // A late answer does not replace a page the person went to meanwhile.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await click('/unclaimed?ref=late');
    await expect.poll(() => 'late' in held, { timeout: 10_000 }).toBe(true);
    await source!.goto('/os/app/settings', { waitUntil: 'load' });
    await give('late');
    expect(new URL(source!.url()).pathname).toBe('/os/app/settings');

    // Nor one that is still on its way.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    let arrive = () => {};
    const arrived = new Promise<void>((done) => { arrive = done; });
    await page.route('**/os/app/settings?slow', async (route) => { await arrived; await route.continue(); });
    await click('/unclaimed?ref=pending');
    await expect.poll(() => 'pending' in held, { timeout: 10_000 }).toBe(true);
    await click('/os/app/settings?slow');
    await give('pending');
    arrive();
    await expect.poll(() => new URL(source!.url()).search, { timeout: 10_000 }).toBe('?slow');

    // Of two links followed one after the other the last one stands, whichever answer comes first.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await click('/unclaimed?ref=one', '/unclaimed?ref=two');
    await give('one');
    expect(new URL(source!.url()).pathname).toBe('/os/app/users');
    await give('two');
    await expect.poll(() => new URL(source!.url()).search, { timeout: 10_000 }).toBe('?ref=two');

    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await click('/unclaimed?ref=three', '/unclaimed?ref=four');
    await give('four');
    await expect.poll(() => new URL(source!.url()).search, { timeout: 10_000 }).toBe('?ref=four');
    await source!.waitForLoadState('load');
    await give('three');
    expect(new URL(source!.url()).search).toBe('?ref=four');

    // An answer to the first of two clicks on one link says nothing of the second.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await click('/unclaimed?ref=again', '/unclaimed?ref=between', '/unclaimed?ref=again');
    await expect.poll(() => held['again']?.length ?? 0, { timeout: 10_000 }).toBe(2);
    await give('again');
    await source!.goto('/os/app/settings', { waitUntil: 'load' });

    // A record's window is on screen though the list of windows cannot be read.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    const windows = await page.locator('#wm-layer .os-win').count();
    await page.route('**/os/dialogs', (route) => route.abort());
    await click('/os/app/users?ref=shown');
    await give('shown');
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(windows + 1, { timeout: 5_000 });
    await page.unroute('**/os/dialogs');

    // Nor does a list of windows asked for before it was opened take it away when it arrives late.
    const count = await page.locator('#wm-layer .os-win').count();
    let release = () => {};
    const released = new Promise<void>((done) => { release = done; });
    let read = false;
    let lists = 0;
    await page.route('**/os/dialogs', async (route) => {
        if (lists++ > 0) return route.abort();
        const answer = await route.fetch();
        read = true;
        await released;
        await route.fulfill({ response: answer });
    });
    // Minimizing a window and showing it again are the shell's own reasons to ask for the list.
    await listWin.locator('[data-act="dlg-min"]').evaluate((button: HTMLElement) => button.click());
    await expect.poll(() => read, { timeout: 10_000 }).toBe(true);
    await click('/os/app/users?ref=kept');
    await give('kept');
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(count + 1, { timeout: 5_000 });
    const listed = () => page.evaluate(() => (window as unknown as { listed: number }).listed);
    const readBefore = await listed();
    release();
    await expect.poll(listed, { timeout: 10_000 }).toBe(readBefore + 1);
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(count + 1);
    await page.unroute('**/os/dialogs');

    // One more link, followed as it should be: a wrong one begun before it is in the list ahead of it.
    await click('/unclaimed?ref=last');
    await give('last');
    await expect.poll(() => new URL(source!.url()).search, { timeout: 10_000 }).toBe('?ref=last');
    expect(followed).toEqual(['two', 'four', 'last']);

    // Nor does the window of a record come back once the one that asked for it is closed.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await click('/os/app/users?ref=orphan');
    await expect.poll(() => held['orphan']?.length ?? 0, { timeout: 10_000 }).toBe(1);
    await held['orphan'][0]; // the server has opened it
    await page.route('**/os/dialogs', (route) => route.abort()); // closed from the answer, not from the list
    await listWin.locator('[data-act="dlg-close"]').evaluate((button: HTMLElement) => button.click());
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(0, { timeout: 10_000 });
    await give('orphan');
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(0);
});
