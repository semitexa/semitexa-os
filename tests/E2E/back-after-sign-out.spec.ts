import { expect, test, type Page, type Route } from '@playwright/test';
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

/** tk-os-window-opened-as-a-page-is-shown-by-back: the browser kept a window that was opened as a page of its own. */
test('back after a sign-out shows no window that was opened as a page', async ({ page }) => {
    await signIn(page);
    const shown = await page.goto('/os/app/users', { waitUntil: 'domcontentloaded' });
    expect(shown?.headers()['cache-control']).toBe('no-store');
    await expect(page.getByText(EMAIL).first()).toBeVisible();
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await theDesktop(page).click();
    await page.getByRole('button', { name: 'Sign out' }).click();
    await page.waitForURL('**/os/login*');

    for (let step = 0; step < 4; step++) {
        await page.goBack({ waitUntil: 'domcontentloaded' });
        if (new URL(page.url()).pathname === '/os/app/users') break;
    }
    expect(new URL(page.url()).pathname, 'the window was come back to').toMatch(/^\/os\/(app\/users|login)$/);
    await expect(page.getByText(EMAIL)).toHaveCount(0);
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

/** tk-os-asked-reload-outlives-the-page-it-was-asked-on: a load is not asked for again within a minute, and that minute went with the page. */
for (const [what, address] of [['desktop', '/os'], ['window opened as a page', '/os/app/users']]) test(`a ${what} that was left while it loaded anew loads as soon as it is come back to`, async ({ page }) => {
    await signIn(page);
    await page.goto(address, { waitUntil: 'load' });
    await expect(address === '/os' ? theDesktop(page) : page.getByText(EMAIL).first()).toBeVisible();
    // Somebody stays each time for a text that one of the windows has not saved.
    let loads = 0;
    page.on('dialog', (dialog) => { loads++; void dialog.dismiss(); });
    await page.locator('body').click({ position: { x: 5, y: 5 } }); // a browser asks only somebody who did something here
    await page.evaluate(() => { window.addEventListener('beforeunload', (ev) => ev.preventDefault()); });
    await page.route('**/os/preferences', async (route) => route.fulfill({ json: { ...(await (await route.fetch()).json()), account: 'f'.repeat(32) } }));

    for (const time of [1, 2]) {
        await goesAway(page);
        await isShown(page);
        await expect.poll(() => loads, { timeout: 4000 }).toBe(time);
    }
});

test('an earlier question that fails late does not load the desktop its answer has opened', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    let failNow = () => {};
    const late = new Promise<void>((done) => { failNow = done; });
    let questions = 0;
    await page.route('**/os/preferences', async (route) => {
        if (++questions > 1) return route.continue();
        await late;
        await route.abort();
    });
    await page.evaluate(() => { (window as unknown as { same: boolean }).same = true; });
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => questions).toBe(1);
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => page.evaluate(() => document.body.inert)).toBe(false);

    failNow();
    await page.waitForTimeout(1000);
    expect(await page.evaluate(() => [(window as unknown as { same?: boolean }).same, document.body.inert])).toEqual([true, false]);
});

test('a window opened as a page that was kept alive is shown again to whoever it belongs to alone', async ({ page }) => {
    await signIn(page);
    const seen = () => page.evaluate(() => getComputedStyle(document.documentElement).visibility);
    const same = () => page.evaluate(() => (window as unknown as { same?: boolean }).same);
    for (const other of [false, true]) {
        const first = page.waitForResponse('**/os/preferences');
        await page.goto('/os/app/users', { waitUntil: 'load' });
        await first;
        await page.evaluate(() => { (window as unknown as { same: boolean }).same = true; });
        let answer = () => {};
        const held = new Promise<void>((done) => { answer = done; });
        await page.route('**/os/preferences', async (route) => {
            const own = await (await route.fetch()).json();
            await held;
            await route.fulfill({ json: other ? { ...own, account: 'f'.repeat(32) } : own });
        }, { times: 1 });
        await goesAway(page);
        await isShown(page);
        expect(await seen()).toBe('hidden');
        const loaded = other ? page.waitForEvent('load') : null;
        answer();
        await loaded;
        await expect.poll(seen).toBe('visible');
        expect(await same(), other ? 'loaded anew' : 'the same page, with all that was typed in it').toBe(other ? undefined : true);
    }
});

test('a window that could not ask at first whose it is was drawn with the answer', async ({ page }) => {
    await signIn(page);
    // One interception for the whole case: taken off while a page loads, it can leave a request with no answer for good.
    // A page asks as it loads and may ask again when it gets the focus, before its load is over: none of these is answered.
    let asked = 0;
    let answers = false;
    await page.route('**/os/preferences', async (route) => {
        asked++;
        if (!answers) return route.abort();
        // Somebody else signed in with another tab.
        await route.fulfill({ json: { ...(await (await route.fetch()).json()), account: 'f'.repeat(32) } });
    });
    // Both kinds of page: one made of templates, one a handler writes.
    for (const address of ['/os/app/users', '/os/app/settings']) {
        answers = false;
        asked = 0;
        await page.goto(address, { waitUntil: 'load' });
        await expect.poll(() => asked).toBeGreaterThan(0);
        // The page asks for its mode again.
        answers = true;
        const answered = page.waitForResponse('**/os/preferences');
        await page.evaluate(() => { window.dispatchEvent(new Event('focus')); });
        await answered;

        const loaded = page.waitForEvent('load');
        await goesAway(page);
        await isShown(page);
        await loaded;
    }
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('a slow load of a window opened as a page is not broken off by the next one', async ({ page }) => {
    await signIn(page);
    await page.goto('/os/app/users', { waitUntil: 'load' });
    let loads = 0;
    await page.route((url) => url.pathname === '/os/app/users', async (route) => {
        loads++;
        await new Promise((go) => { setTimeout(go, 10_000); }); // the page asks again every 8 s
        await route.continue();
    });
    await page.route('**/os/preferences', (route) => route.fulfill({ status: 401, json: { error: 'Unauthorized' } }), { times: 2 });
    const loaded = page.waitForEvent('domcontentloaded', { timeout: 20_000 });
    await goesAway(page);
    await isShown(page);
    await loaded;
    expect(loads).toBe(1);
    await expect(page.getByText(EMAIL).first()).toBeVisible();
});

/** A question that is not answered says nothing: the page waits for one that is, with all that was typed in it. */
for (const [how, fails] of Object.entries({
    'not answered': () => new Promise<void>(() => {}),
    'answered by a gateway': (route: Route) => route.fulfill({ status: 502, json: { error: 'Bad gateway' } }),
    'answered with nothing': (route: Route) => route.abort(),
})) {
    test(`a window opened as a page whose question is ${how} is shown by the next answer`, async ({ page }) => {
        await signIn(page);
        const first = page.waitForResponse('**/os/preferences');
        await page.goto('/os/app/users', { waitUntil: 'load' });
        await first;
        await page.evaluate(() => { (window as unknown as { same: boolean }).same = true; });
        await page.route('**/os/preferences', fails, { times: 1 });
        await goesAway(page);
        await isShown(page);
        await page.waitForTimeout(1000);
        expect(await page.evaluate(() => getComputedStyle(document.documentElement).visibility)).toBe('hidden');
        await expect.poll(() => page.evaluate(() => getComputedStyle(document.documentElement).visibility), { timeout: 12_000 }).toBe('visible');
        expect(await page.evaluate(() => (window as unknown as { same?: boolean }).same), 'the same page').toBe(true);
    });
}

test('a window opened as a page is shown by a server that takes longer to answer than the page waits to ask again', async ({ page }) => {
    await signIn(page);
    const first = page.waitForResponse('**/os/preferences');
    await page.goto('/os/app/users', { waitUntil: 'load' });
    await first;
    await page.route('**/os/preferences', async (route) => {
        const own = await route.fetch();
        await new Promise((go) => { setTimeout(go, 9000); });
        await route.fulfill({ response: own });
    });
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => page.evaluate(() => getComputedStyle(document.documentElement).visibility), { timeout: 14_000 }).toBe('visible');
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

/** Or the next one it is shown to would see it for as long as their question is on its way. */
for (const [what, address] of [['desktop', '/os'], ['window opened as a page', '/os/app/users']]) test(`a ${what} is not shown by an answer that comes while it goes away`, async ({ page }) => {
    await signIn(page);
    const first = page.waitForResponse('**/os/preferences');
    await page.goto(address, { waitUntil: 'load' });
    await first;
    let answerNow = () => {};
    const late = new Promise<void>((done) => { answerNow = done; });
    let questions = 0;
    await page.route('**/os/preferences', async (route) => {
        if (++questions > 1) return; // nobody answers the next one
        const own = await route.fetch();
        await late;
        await route.fulfill({ response: own });
    });
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => questions).toBe(1);
    await goesAway(page);
    const answered = page.waitForResponse('**/os/preferences');
    answerNow();
    await (await answered).finished();
    await page.waitForTimeout(300);
    const seen = () => page.evaluate(() => getComputedStyle(document.body).visibility);
    expect(await seen(), 'as it goes').toBe('hidden');
    await isShown(page);
    expect(await seen()).toBe('hidden');
});

/** It has no AbortSignal.timeout: the script ended on it, before the page had learned to go away hidden. */
test('a window opened as a page goes away hidden in an older browser too', async ({ page }) => {
    await signIn(page);
    await page.addInitScript(() => { delete (AbortSignal as unknown as { timeout?: unknown }).timeout; });
    const first = page.waitForResponse('**/os/preferences');
    await page.goto('/os/app/users', { waitUntil: 'load' });
    await first;
    const seen = () => page.evaluate(() => getComputedStyle(document.body).visibility);
    await goesAway(page);
    expect(await seen()).toBe('hidden');
    await isShown(page);
    await expect.poll(seen).toBe('visible');
});

/** The page is asked for by its address: loaded again as it came, the form would go once more, as the one signed in now. */
for (const [who, answer] of Object.entries({
    'is of somebody else': (route: Route) => route.fulfill({ json: { account: 'f'.repeat(32) } }),
    'is asked for by a proxy that wants a sign-in': (route: Route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Sign in</title>' }),
    'is asked for by a proxy that sends to its own address': (route: Route) => route.fulfill({ status: 302, headers: { location: 'https://sign-in.example.test/' } }),
})) {
    test(`a window that was the answer to a form and ${who} is loaded anew without the form`, async ({ page }) => {
        await signIn(page);
        await page.goto('/os/app/users', { waitUntil: 'load' });
        const came: string[] = [];
        await page.route((url) => url.pathname === '/os/app/users', async (route) => {
            came.push(route.request().method());
            await route.fulfill({ response: await route.fetch({ method: 'GET', postData: '' }) });
        });
        const first = page.waitForResponse('**/os/preferences');
        await page.evaluate(() => {
            const form = Object.assign(document.createElement('form'), { method: 'post', action: '/os/app/users' });
            document.body.append(form);
            form.submit();
        });
        await first;
        await expect(page.getByText(EMAIL).first()).toBeVisible();
        expect(came).toEqual(['POST']);

        await page.route('**/os/preferences', answer, { times: 1 });
        await goesAway(page);
        await isShown(page);
        await expect.poll(() => came).toEqual(['POST', 'GET']);
        await expect(page.getByText(EMAIL).first()).toBeVisible();
    });
}

test('a window opened as a page is not shown by the answer to an earlier question', async ({ page }) => {
    await signIn(page);
    await page.goto('/os/app/users', { waitUntil: 'load' });
    await expect(page.getByText(EMAIL).first()).toBeVisible();
    // Somebody stays for a text that is not saved.
    page.on('dialog', (dialog) => { void dialog.dismiss(); });
    await page.locator('body').click({ position: { x: 5, y: 5 } });
    await page.evaluate(() => { window.addEventListener('beforeunload', (ev) => ev.preventDefault()); });
    let answerNow = () => {};
    const late = new Promise<void>((done) => { answerNow = done; });
    let questions = 0;
    await page.route('**/os/preferences', async (route) => {
        const own = await (await route.fetch()).json();
        const isFirst = ++questions === 1;
        if (isFirst) await late;
        await route.fulfill({ json: isFirst ? own : { ...own, account: 'f'.repeat(32) } });
    });
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => questions).toBe(1);
    const other = page.waitForResponse('**/os/preferences');
    await goesAway(page);
    await isShown(page);
    await other;

    answerNow();
    await page.waitForTimeout(1000);
    expect(await page.evaluate(() => getComputedStyle(document.documentElement).visibility)).toBe('hidden');
});

test('a window opened as a page that an earlier answer has shown is hidden when a later one names somebody else', async ({ page }) => {
    await signIn(page);
    const first = page.waitForResponse('**/os/preferences');
    await page.goto('/os/app/users', { waitUntil: 'load' });
    await first;
    // Somebody stays for a text that was not saved, so what is hidden is this page and not one that was loaded instead.
    let loads = 0;
    page.on('dialog', (dialog) => { loads++; void dialog.dismiss(); });
    await page.locator('body').click({ position: { x: 5, y: 5 } });
    await page.evaluate(() => { window.addEventListener('beforeunload', (ev) => ev.preventDefault()); });
    const seen = (): Promise<string> => page.evaluate(() => getComputedStyle(document.documentElement).visibility);

    let wasShown = (): void => {};
    const shown = new Promise<void>((done) => { wasShown = done; });
    const back = Date.now();
    await page.route('**/os/preferences', async (route) => {
        const earlier = Date.now() - back < 5000; // the page asks a second time after 8 s
        const own = await (await route.fetch()).json();
        await (earlier ? new Promise((go) => { setTimeout(go, 9000); }) : shown);
        await route.fulfill({ json: earlier ? own : { ...own, account: 'f'.repeat(32) } });
    });
    await goesAway(page);
    await isShown(page);
    await expect.poll(seen, { timeout: 15_000 }).toBe('visible');
    wasShown();
    await expect.poll(() => loads, { timeout: 5000 }).toBe(1);
    expect(await seen()).toBe('hidden');
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('a language that waited for its load when the desktop was left is taken when it is shown again', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    // Somebody stays for a text that is not saved, and the desktop keeps the language it has.
    let loads = 0;
    page.on('dialog', (dialog) => { loads++; void dialog.dismiss(); });
    await page.locator('body').click({ position: { x: 5, y: 5 } });
    await page.evaluate(() => { window.addEventListener('beforeunload', (ev) => ev.preventDefault()); });
    const own = await (await page.request.get('/os/preferences')).json();
    await page.route('**/os/preferences', (route) => route.fulfill({ json: { ...own, locale: own.locale === 'uk' ? 'en' : 'uk' } }));
    await goesAway(page);
    await isShown(page);
    await expect.poll(() => loads, { timeout: 4000 }).toBe(1);
});

/**
 * tk-os-desktop-in-another-tab-goes-on-as-somebody-else: the tabs share the session. The first desktop here is as one that
 * was drawn for another account: all it says of whose it is, is that account's mark.
 */
test('a desktop goes as soon as another tab shows the one of somebody else', async ({ page, context }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'load' });
    await expect(theDesktop(page)).toBeVisible();
    const same = () => page.evaluate(() => (window as unknown as { same?: boolean }).same);
    await page.evaluate(() => { (window as unknown as { same: boolean }).same = true; });

    const own = await context.newPage();
    await own.goto('/os', { waitUntil: 'load' });
    await own.waitForTimeout(1000);
    expect(await same(), 'the same person has two of them open').toBe(true);

    await drawnFor(own, 'f'.repeat(32));
    await own.route('**/os/*', (route) => { // and that account is the one signed in there
        const { 'x-os-account': _, ...headers } = route.request().headers();
        return route.continue({ headers });
    });
    await own.reload({ waitUntil: 'commit' });
    await expect.poll(async () => same().catch(() => true)).toBe(undefined);
    await expect(theDesktop(page)).toBeVisible();
});

/** The next desktop this page is given is as one that was drawn for another account. */
const drawnFor = (page: Page, mark: string) => page.route((url) => url.pathname === '/os', async (route) => {
    const drawn = await route.fetch();
    await route.fulfill({ response: drawn, body: (await drawn.text()).replace(/"account":"[0-9a-f]{32}"/, `"account":"${mark}"`) });
}, { times: 1 });

test('a desktop drawn for somebody else sends nothing as the one signed in now, and loads itself again', async ({ page }) => {
    await signIn(page);
    await drawnFor(page, 'f'.repeat(32));
    const answers: Record<string, number[]> = {};
    page.on('response', (answer) => {
        const mark = answer.request().headers()['x-os-account'];
        if (mark) (answers[mark] ??= []).push(answer.status());
    });

    await page.goto('/os', { waitUntil: 'commit' });
    await expect.poll(() => answers['f'.repeat(32)]?.length ?? 0).toBeGreaterThan(0);
    const drawnForNow = () => page.evaluate(() => JSON.parse(document.getElementById('os-boot')!.textContent!).account as string);
    await expect.poll(() => drawnForNow().catch(() => 'f'.repeat(32)), { timeout: 15_000 }).not.toBe('f'.repeat(32));
    expect([...new Set(answers['f'.repeat(32)])], 'neither is it told anything of the one signed in').toEqual([401]);
    await expect(theDesktop(page)).toBeVisible();
});
