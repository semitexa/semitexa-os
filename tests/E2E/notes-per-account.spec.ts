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

    // First visit with no note of their own: the device's text is taken and saved, and its copy
    // goes with the save, not with the word about it: here the window's words do not arrive.
    let withoutWords = 0;
    await page.route('**/js/app-words.js*', (route) => { withoutWords++; return route.abort(); }, { times: 1 });
    const saved = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().method() === 'POST');
    await page.reload({ waitUntil: 'domcontentloaded' });
    expect((await saved).status()).toBe(200);
    await expect(page.locator('#n')).toHaveValue('left by an older version');
    await expect.poll(() => page.evaluate(() => localStorage.getItem('semitexa-os-notes'))).toBeNull();
    expect(withoutWords).toBe(1);

    // What they type is kept on the server: a reload with an empty browser shows it.
    await page.reload({ waitUntil: 'domcontentloaded' });
    const typed = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().postDataJSON()?.text === 'kept with the account');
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

/**
 * The save queue (CodeRabbit and an independent review on os#56): a text typed
 * back to the stored one, with the page hidden at once, while a different save
 * is on its way is still sent; and so is one typed back after a save whose
 * answer was lost although the server wrote it.
 */
test('a text typed back is saved, whether the other save was on its way or its answer was lost', async ({ page }) => {
    await signIn(page);
    const note = page.locator('#n');
    const posted = () => page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().method() === 'POST');
    const serverText = async () => {
        await page.reload({ waitUntil: 'domcontentloaded' });
        return note.inputValue();
    };

    // Texts of this run only: a second run on the same database must still post.
    const run = Date.now().toString(36);
    const [A, B, C] = ['A', 'B', 'C'].map((x) => `${x}-${run}`);
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });
    let saved = posted();
    await note.fill(A);
    await saved;

    // B's save is held on the wire; meanwhile the person types A back.
    let release: () => void = () => {};
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route('**/os/notes', async (route) => {
        await held;
        await route.continue();
    }, { times: 1 });
    await note.fill(B);
    await page.waitForTimeout(700);
    // Typed back and the page hidden at once, inside the half second, while B
    // is on its way: the close-time save waits (none goes beside B), and the
    // edit must not be dropped because it equals what was stored before.
    await note.fill(A);
    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    // Both answers are awaited from before the release: A's may come quickly.
    const both = new Promise<void>((resolve) => {
        let seen = 0;
        const onResponse = (r: import('@playwright/test').Response) => {
            if (r.url().endsWith('/os/notes') && r.request().method() === 'POST' && ++seen === 2) {
                page.off('response', onResponse);
                resolve();
            }
        };
        page.on('response', onResponse);
    });
    release();
    await both; // B lands, and A follows it
    expect(await serverText()).toBe(A);

    // C is written by the server but its answer never reaches the page.
    await page.route('**/os/notes', async (route) => {
        await route.fetch();
        await route.abort('connectionreset');
    }, { times: 1 });
    const offline = await page.locator('#app-words').evaluate((words) => JSON.parse(words.textContent!).offline as string);
    await note.fill(C);
    await expect(page.locator('#saved')).toHaveText(offline); // in whatever language this person's console speaks
    // The server did keep C: the page's own copy of the note says so.
    const onServer = await (await page.request.get('/os/app/notes')).text();
    expect(onServer).toContain(`"text":"${C}"`);
    saved = posted();
    await note.fill(A);
    expect((await saved).status()).toBe(200);
    expect(await serverText()).toBe(A);
});

/**
 * CodeRabbit on os#56: a save sent as the page hides must keep its place in
 * the queue. Shown again before it lands, the page must not send a later save
 * beside it, or the late one could overwrite the newer text.
 */
test('a save sent on hide holds the queue until it lands', async ({ page }) => {
    await signIn(page);
    const note = page.locator('#n');
    const run = Date.now().toString(36);
    const [B, C] = ['B', 'C'].map((x) => `${x}-${run}`);
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });

    let release: () => void = () => {};
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route('**/os/notes', async (route) => {
        await held;
        await route.continue();
    }, { times: 1 });
    const setVisibility = (state: 'hidden' | 'visible') => page.evaluate((v) => {
        Object.defineProperty(document, 'visibilityState', { value: v, configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    }, state);

    const posts: string[] = [];
    page.on('request', (r) => {
        if (r.url().endsWith('/os/notes') && r.method() === 'POST') posts.push(JSON.parse(r.postData() ?? '{}').text);
    });
    await note.fill(B);
    await setVisibility('hidden'); // B goes at once, held on the wire
    await setVisibility('visible');
    await note.fill(C);
    await page.waitForTimeout(800); // the debounce has fired: C must still wait for B
    expect(posts, 'nothing goes beside the held save').toEqual([B]);

    const landed = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().postDataJSON()?.text === C);
    release();
    expect((await landed).status()).toBe(200);
    expect(posts).toEqual([B, C]);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(note).toHaveValue(C);
});
