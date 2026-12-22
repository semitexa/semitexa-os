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

    // The shell's late answer does not replace a page the person went to meanwhile.
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    let answered = false;
    await page.route('**/os/dialog/open', async (route) => {
        await new Promise((done) => setTimeout(done, 2_000));
        await route.continue();
        answered = true;
    });
    await source!.evaluate(() => {
        const a = document.createElement('a');
        a.href = '/unclaimed?ref=8';
        document.body.append(a);
        a.click();
    });
    await page.waitForTimeout(300); // the shell takes the link
    await source!.goto('/os/app/settings', { waitUntil: 'load' });
    await expect.poll(() => answered, { timeout: 10_000 }).toBe(true);
    await page.waitForTimeout(1_000);
    expect(new URL(source!.url()).pathname).toBe('/os/app/settings');

    // Of two links followed one after the other, the last one stands, whichever answer comes first.
    await page.unroute('**/os/dialog/open');
    let answers = 0;
    await page.route('**/os/dialog/open', async (route) => {
        const first = (route.request().postData() ?? '').includes('ref=1');
        await new Promise((done) => setTimeout(done, first ? 300 : 1_500));
        await route.continue();
        answers++;
    });
    await source!.goto('/os/app/users', { waitUntil: 'load' });
    await source!.evaluate(() => {
        for (const ref of ['1', '2']) {
            const a = document.createElement('a');
            a.href = `/unclaimed?ref=${ref}`;
            document.body.append(a);
            a.click();
        }
    });
    await expect.poll(() => answers, { timeout: 10_000 }).toBe(2);
    await expect.poll(() => new URL(source!.url()).search, { timeout: 5_000 }).toBe('?ref=2');
});
