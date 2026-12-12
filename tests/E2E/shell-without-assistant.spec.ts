import { expect, test, type Page } from '@playwright/test';

/**
 * tk-osbase-shell-without-assistant: with SEMITEXA_OS_ASSISTANT off (or auto
 * with no model provider) the shell is its launcher, driven by clicks.
 *
 * The setting is the server's, so one run sees one state. Every app opening
 * from its launcher tile holds in both; with the assistant off the spec also
 * checks that the launcher is there with no interaction and that nothing of
 * the assistant is rendered or asked.
 */
const EMAIL = process.env.CMS_E2E_EMAIL ?? 'owner@semitexa.test';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? 'walkthrough-2026';
const ASSISTANT_ROUTE = /\/os\/(intent|skill|suggestions|proactive|conversation)(\/|\?|$)/;

async function signIn(page: Page): Promise<void> {
    await page.goto('/os/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[name="email"]').fill(EMAIL);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await Promise.all([
        page.waitForLoadState('domcontentloaded'),
        page.locator('form button[type="submit"], form input[type="submit"]').first().click(),
    ]);
}

/**
 * Windows are kept per account across visits, restored after the first paint
 * and possibly minimized (hidden): close every kept one through the API the
 * shell itself uses, before the shell is opened, so the spec starts from none.
 */
async function closeKeptWindows(page: Page): Promise<void> {
    const left = await page.evaluate(async () => {
        const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
        const list = async () => ((await (await fetch('/os/dialogs', { headers: { Accept: 'application/json' } })).json()).dialogs ?? []) as { id: string }[];
        for (const d of await list()) {
            await fetch('/os/dialog/close', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token },
                body: JSON.stringify({ id: d.id }),
            });
        }
        return (await list()).length;
    });
    expect(left, 'every kept window is closed before the shell opens').toBe(0);
}

async function assistantIsOff(page: Page): Promise<boolean> {
    return page.evaluate(() => {
        const boot = JSON.parse(document.getElementById('os-boot')?.textContent || '{}');
        return boot.features?.assistant === false;
    });
}

test('every app opens from its launcher tile, and with the assistant off the launcher is home', async ({ page }) => {
    const asked: string[] = [];
    page.on('request', (r) => { if (ASSISTANT_ROUTE.test(new URL(r.url()).pathname + new URL(r.url()).search)) asked.push(r.url()); });

    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    const off = await assistantIsOff(page);

    if (off) {
        // No interaction: the launcher is already there, and nothing of the assistant is.
        await expect(page.locator('#launcher-input')).toBeVisible();
        await expect(page.locator('[data-act="awaken"]')).toHaveCount(0);
        await expect(page.locator('#intent-input')).toHaveCount(0);
        await expect(page.locator('.os-modeswitch')).toHaveCount(0);
        await expect(page.locator('.os-chatdock, [data-act="chatdock-toggle"]')).toHaveCount(0);
    } else {
        // With the assistant the shell is as before: wake it, then go to Focus.
        const awaken = page.locator('[data-act="awaken"]');
        if (await awaken.count()) await awaken.click();
        const resume = page.locator('[data-act="enter-continue"], [data-act="enter-fresh"]').first();
        await expect(resume.or(page.locator('.os-modebtn').first())).toBeVisible({ timeout: 10_000 });
        if (await resume.isVisible()) await resume.click();
        await expect(page.locator('.os-modeswitch')).toBeVisible();
        await page.locator('.os-modebtn[data-mode="focus"]').click();
        await expect(page.locator('#launcher-input')).toBeVisible();
    }

    const names = await page.locator('.os-launcher-default [data-act="open-dialog"]').evaluateAll(
        (tiles) => [...new Set(tiles.map((t) => (t as HTMLElement).dataset.skill || ''))].filter(Boolean),
    );
    expect(names.length).toBeGreaterThan(0);

    for (const name of names) {
        await page.locator(`.os-launcher-default [data-act="open-dialog"][data-skill="${name}"]`).first().click();
        const win = page.locator('#wm-layer .os-win__title', { hasText: name });
        await expect(win.first(), `${name} opens its window`).toBeVisible({ timeout: 10_000 });
        await page.locator('#wm-layer [data-act="dlg-close"]').first().click();
        await expect(page.locator('#wm-layer .os-win__title')).toHaveCount(0, { timeout: 10_000 });
    }

    if (off) expect(asked, 'no request reaches an assistant route').toEqual([]);
});
