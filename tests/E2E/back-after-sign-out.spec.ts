import { expect, test, type Page } from '@playwright/test';
import { assistantIsOff, EMAIL, signIn } from './support/shell';

/**
 * tk-os-back-brings-the-desktop-of-who-signed-out: somebody signed out, the next one signed in, and the browser's Back
 * brought the desktop of the first from its cache. What was pressed there went as the second.
 */
const theDesktop = (page: Page) => page.getByRole('button', { name: `Account: ${EMAIL}` });

test('back after a sign-out and another sign-in loads the desktop anew', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await theDesktop(page).click();
    await page.getByRole('button', { name: 'Sign out' }).click();
    await page.waitForURL('**/os/login*');
    await signIn(page);
    await expect(theDesktop(page)).toBeVisible();

    // The sign-in page is first, and leads to the desktop by itself; the one from before is a step further.
    for (let step = 0; step < 2; step++) {
        const [came] = await Promise.all([
            page.waitForResponse((answer) => new URL(answer.url()).pathname === '/os' && answer.request().isNavigationRequest()),
            page.goBack({ waitUntil: 'commit' }),
        ]);
        expect(await came.headerValue('cache-control')).toBe('no-store');
        await expect(theDesktop(page)).toBeVisible();
        expect(await page.evaluate(() => (performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming).transferSize), 'not from the cache of the browser').toBeGreaterThan(0);
        // Nor is it filled from there, with what the one before had: the chat, the windows, the settings.
        const reads = () => page.evaluate(() => (performance.getEntriesByType('resource') as PerformanceResourceTiming[])
            .filter((one) => one.initiatorType === 'fetch' && new URL(one.name).pathname.startsWith('/os/'))
            .map((one) => ({ path: new URL(one.name).pathname, kept: one.transferSize === 0 })));
        await expect.poll(async () => (await reads()).map((one) => one.path)).toEqual(expect.arrayContaining(['/os/preferences', '/os/dialogs', '/os/snapshot']));
        expect((await reads()).filter((one) => one.kept)).toEqual([]);
    }
});

const goesAway = (page: Page) => page.evaluate(() => { window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })); });
const isShown = (page: Page) => page.evaluate(() => { window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })); });

/** Some browsers keep the whole page alive behind another one, whatever it says of its cache. */
test('a desktop that was kept alive is shown again to whoever it belongs to alone', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    const seen = () => page.evaluate(() => {
        const at = document.elementFromPoint(innerWidth / 2, innerHeight / 2);
        return { style: getComputedStyle(document.body).visibility, pressed: at !== null && at !== document.documentElement && at !== document.body };
    });
    let answer: () => void = () => {};
    let asked = 0;
    const comesBack = async (as: (own: { account: string }) => object | null): Promise<void> => {
        const held = new Promise<void>((resolve) => { answer = resolve; });
        asked = 0;
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await page.route('**/os/preferences', async (route) => {
            // A desktop just loaded asks for its settings as well: that one is let through.
            if (!(await page.evaluate(() => document.body.inert))) return route.continue();
            const own = await (await route.fetch()).json();
            asked++;
            await held;
            const said = as(own);
            await (said === null ? route.abort() : route.fulfill({ json: said }));
        });
        await goesAway(page);
        expect(await seen(), 'it goes away shut: the first thing drawn of it later is not somebody\'s windows').toEqual({ style: 'hidden', pressed: false });
        await isShown(page);
        await expect.poll(() => asked).toBe(1);
        expect(await seen(), 'nothing is seen or can be pressed before the answer').toEqual({ style: 'hidden', pressed: false });
    };

    await comesBack((own) => own);
    await page.evaluate(() => { (window as unknown as { same: boolean }).same = true; });
    answer();
    await expect.poll(seen).toEqual({ style: 'visible', pressed: true });
    expect(await page.evaluate(() => (window as unknown as { same?: boolean }).same), 'the same page, with all it had').toBe(true);

    for (const other of [
        (own: { account: string }) => ({ ...own, account: 'f'.repeat(32) }), // somebody else is signed in
        () => ({ error: 'Unauthorized' }), // nobody is
        () => null, // the site did not answer
    ]) {
        await comesBack(other);
        const loaded = page.waitForEvent('domcontentloaded');
        answer();
        await loaded;
        await expect(theDesktop(page)).toBeVisible();
        expect(await page.evaluate(() => (window as unknown as { same?: boolean }).same)).toBeUndefined();
    }
});

test('a desktop that is shut sends nothing and has no keyboard', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    test.skip(await assistantIsOff(page), 'this site has no assistant, so nothing waits');
    const sent: string[] = [];
    const waiting: (() => Promise<void>)[] = [];
    await page.route('**/os/intent', (route) => {
        sent.push(route.request().postDataJSON().intent);
        waiting.push(() => route.fulfill({ json: { decision: 'answer', message: 'Said.', pipeline: [] } }));
    });
    await page.locator('.os-modebtn[data-mode="ambient"]').click();
    for (const message of ['one', 'two']) {
        await page.locator('#intent-input').fill(message);
        await page.locator('#intent-input').press('Enter');
    }
    await expect.poll(() => sent).toEqual(['one']);

    // A window is a page of its own inside the desktop, and may have the keyboard.
    await page.evaluate(async () => {
        const own = document.createElement('iframe');
        own.srcdoc = '<input>';
        const loaded = new Promise((done) => { own.onload = done; });
        document.body.append(own);
        await loaded;
        own.contentDocument!.querySelector('input')!.focus();
    });
    const focused = () => page.evaluate(() => document.activeElement?.tagName);
    expect(await focused()).toBe('IFRAME');
    await goesAway(page);
    expect(await focused()).toBe('BODY');

    let isTheSame = () => {};
    const held = new Promise<void>((resolve) => { isTheSame = resolve; });
    await page.route('**/os/preferences', async (route) => { await held; await route.continue(); });
    await isShown(page);
    const answered = page.waitForResponse('**/os/intent');
    await waiting[0]();
    await answered;
    await page.waitForTimeout(1000);
    expect(sent, 'the second waits: whose session it would go with is not known').toEqual(['one']);
    isTheSame();
    await expect.poll(() => sent, 'and goes when it is known').toEqual(['one', 'two']);
    await waiting[1]();
});

test('a slow load is not broken off by the next one', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    let loads = 0;
    await page.route((url) => url.pathname === '/os', async (route) => {
        loads++;
        await new Promise((go) => { setTimeout(go, 7000); }); // the desktop asks again every 5 s
        await route.continue();
    });
    await page.route('**/os/preferences', (route) => route.fulfill({ status: 401, json: { error: 'Unauthorized' } }), { times: 2 });
    const loaded = page.waitForEvent('domcontentloaded', { timeout: 20_000 });
    await goesAway(page);
    await isShown(page);
    await loaded;
    expect(loads).toBe(1);
    await expect(theDesktop(page)).toBeVisible();
});
