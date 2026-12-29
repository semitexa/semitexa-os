import { expect, test, type Page } from '@playwright/test';
import { EMAIL, signIn } from './support/shell';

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
    }
});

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
        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
        expect(await seen(), 'it goes away shut: the first thing drawn of it later is not somebody\'s windows').toEqual({ style: 'hidden', pressed: false });
        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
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
