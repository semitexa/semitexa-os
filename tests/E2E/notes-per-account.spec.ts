import { expect, test, type Page, type Route } from '@playwright/test';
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
    const note = page.locator('#n');
    const copy = () => page.evaluate(() => [localStorage.getItem('semitexa-os-notes'), localStorage.getItem('semitexa-os-notes-for')]);
    const left = (whose: string | null) => page.evaluate((mark) => {
        localStorage.setItem('semitexa-os-notes', 'left by an older version');
        if (mark === null) localStorage.removeItem('semitexa-os-notes-for');
        else localStorage.setItem('semitexa-os-notes-for', mark);
    }, whose);
    const saves: { text: string; adopt: boolean }[] = [];
    page.on('request', (r) => { if (r.url().endsWith('/os/notes') && r.method() === 'POST') saves.push(r.postDataJSON()); });
    const mark = () => page.evaluate(() => JSON.parse(document.getElementById('notes-data')!.textContent!).account as string);
    /** The next save is answered with this and reaches no server. */
    const answer = (status: number, json: object) => page.route('**/os/notes', (route) => route.fulfill({ status, json }), { times: 1 });
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });

    // It is another account's from the moment that one took it, whether its save arrived or not.
    await left('of another account');
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('');
    expect(await copy()).toEqual(['left by an older version', 'of another account']);

    // First visit with no note of their own: the device's text is taken and saved, and its copy
    // goes with the save, not with the word about it: here the window's words do not arrive.
    await left(null);
    let withoutWords = 0;
    await page.route('**/js/app-words.js*', (route) => { withoutWords++; return route.abort(); }, { times: 1 });
    await answer(200, { ok: true });
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(note).toHaveValue('left by an older version');
    await expect.poll(copy).toEqual([null, null]);
    expect(withoutWords).toBe(1);

    // Saved elsewhere since the page was made: nothing goes over that note, and the old text goes under it.
    expect(saves.splice(0)).toEqual([expect.objectContaining({ text: 'left by an older version', adopt: true })]);
    await left(null);
    let atSave: unknown;
    await page.route('**/os/notes', async (route) => { atSave = await copy(); await route.fulfill({ status: 200, json: { ok: true } }); }, { times: 1 });
    await answer(409, { ok: false, text: 'written on the phone' });
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('written on the phone\n\nleft by an older version');
    await expect.poll(copy).toEqual([null, null]);
    expect(atSave, 'it is there until the two are saved together').toEqual(['left by an older version', await mark()]);
    expect(saves.splice(0)).toEqual([
        expect.objectContaining({ text: 'left by an older version', adopt: true }),
        expect.objectContaining({ text: 'written on the phone\n\nleft by an older version', adopt: false }),
    ]);

    // Another window had the same text, and it is in that note: it does not go under it once more.
    await left(null);
    await answer(409, { ok: false, text: 'edited there\nleft by an older version\nand more' });
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('edited there\nleft by an older version\nand more');
    expect(await copy()).toEqual([null, null]);
    expect(saves.splice(0)).toHaveLength(1);

    // What was typed while the old text was on its way goes under it, also when its words are somewhere in there.
    await left(null);
    let arrive: () => void = () => {};
    const way = new Promise<void>((resolve) => { arrive = resolve; });
    await page.route('**/os/notes', async (route) => { await way; await route.fulfill({ status: 409, json: { ok: false, text: 'written on the phone' } }); }, { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect.poll(() => saves.length).toBe(1);
    await answer(200, { ok: true });
    await note.fill('the phone');
    arrive();
    await expect(note).toHaveValue('written on the phone\n\nthe phone');
    await expect.poll(() => saves.slice(1)).toEqual([expect.objectContaining({ text: 'written on the phone\n\nthe phone', adopt: false })]);
    await expect.poll(copy).toEqual([null, null]);

    // Nothing goes under it when the box was emptied meanwhile.
    await left(null);
    saves.length = 0;
    await page.route('**/os/notes', async (route) => { await note.fill(''); await route.fulfill({ status: 409, json: { ok: false, text: 'written on the phone' } }); }, { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('written on the phone');
    await expect.poll(copy).toEqual([null, null]);
    expect(saves).toHaveLength(1);

    // Another window of theirs was closed meanwhile, and what it left in the browser is not this one's to take away.
    await left(null);
    await page.route('**/os/notes', async (route) => {
        await page.evaluate(([words, whose]) => {
            localStorage.setItem('semitexa-os-notes', words);
            localStorage.setItem('semitexa-os-notes-for', whose);
        }, ['the last words of another window', await mark()]);
        await route.fulfill({ status: 200, json: { ok: true } });
    }, { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect(page.locator('#saved')).not.toHaveText('');
    expect(await copy()).toEqual(['the last words of another window', await mark()]);

    // A window that closes meanwhile hears of no such note: its last words go over none either, and wait in the browser
    // for the next one (CodeRabbit on os#91). For one of this account, also when another window took its mark away.
    await left(null);
    const held: Route[] = [];
    const hold = (route: Route) => { held.push(route); };
    await page.route('**/os/notes', hold);
    saves.length = 0;
    await page.reload({ waitUntil: 'load' });
    await expect.poll(() => held.length).toBe(1);
    await note.fill('the last words');
    await page.evaluate(() => { localStorage.clear(); window.dispatchEvent(new Event('pagehide')); });
    await expect.poll(() => held.length).toBe(2);
    expect(await copy()).toEqual(['the last words', await mark()]);
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('the last words');
    await expect.poll(() => held.length).toBe(3);
    expect(saves).toEqual([
        expect.objectContaining({ text: 'left by an older version', adopt: true }),
        ...Array(2).fill(expect.objectContaining({ text: 'the last words', adopt: true })),
    ]);
    // One that is only hidden hears of it, and what comes later about the save before changes nothing.
    await answer(200, { ok: true });
    await answer(409, { ok: false, text: 'written on the phone' });
    await note.fill('the very last words');
    await page.evaluate(() => { window.dispatchEvent(new Event('pagehide')); });
    await expect(note).toHaveValue('written on the phone\n\nthe very last words');
    await expect.poll(copy).toEqual([null, null]);
    for (const route of held) await route.fulfill({ status: 409, json: { ok: false, text: 'written on the phone' } });
    await page.unroute('**/os/notes', hold);
    await expect(note).toHaveValue('written on the phone\n\nthe very last words');

    // No word comes about it, and it is edited: the edit goes over the old text, which may be the note by now, and over no other.
    await left(null);
    await page.route('**/os/notes', (route) => route.abort('connectionreset'), { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect(page.locator('#saved')).toHaveClass(/\bbad\b/);
    await answer(200, { ok: true });
    await note.fill('left by an older version, edited');
    await expect.poll(copy).toEqual([null, null]);
    expect(saves.at(-1)).toEqual(expect.objectContaining({ text: 'left by an older version, edited', adopt: true }));
    await answer(200, { ok: true });
    await note.fill('and once more');
    await expect.poll(() => saves.at(-1)).toEqual(expect.objectContaining({ text: 'and once more', adopt: false }));

    // The server keeps it, and the word about it gets lost: it is asked again, and what it has is the same text.
    await left(null);
    await page.route('**/os/notes', async (route) => { await route.fetch(); await route.abort('connectionreset'); }, { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect(page.locator('#saved')).toHaveClass(/\bbad\b/);
    expect(await copy(), 'nobody else is offered it from now on').toEqual(['left by an older version', await mark()]);
    await expect.poll(copy, { timeout: 10_000 }).toEqual([null, null]);
    await expect(note).toHaveValue('left by an older version');

    // Or it is not asked again, because the window was closed: the next visit sees that it is there.
    await left('of another account');
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('left by an older version');
    expect(await copy()).toEqual([null, null]);

    // What they type is kept on the server: a reload with an empty browser shows it.
    const typed = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.request().postDataJSON()?.text === 'kept with the account');
    await note.fill('kept with the account');
    expect((await typed).status()).toBe(200);
    await page.evaluate(() => localStorage.clear());
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(note).toHaveValue('kept with the account');

    // With a note of their own, a device text is never taken again.
    await page.evaluate(() => localStorage.setItem('semitexa-os-notes', 'somebody else on this device'));
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(note).toHaveValue('kept with the account');
    expect((await copy())[0]).toBe('somebody else on this device');

    // One this account took before, in a window that was closed before it heard of the note, goes under the note.
    // Its copy stays until that is saved.
    await left(await mark());
    await page.route('**/os/notes', (route) => route.abort('connectionreset'), { times: 1 });
    await page.reload({ waitUntil: 'load' });
    await expect(note).toHaveValue('kept with the account\n\nleft by an older version');
    await expect(page.locator('#saved')).toHaveClass(/\bbad\b/);
    expect(await copy()).toEqual(['left by an older version', await mark()]);
    await expect.poll(copy, { timeout: 10_000 }).toEqual([null, null]);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(note).toHaveValue('kept with the account\n\nleft by an older version');
});

/**
 * CodeRabbit on os#56: a page saves with the cookies the browser has by then. Somebody else may have
 * signed in in another tab, or nobody is any more: the text stays in the box, and the page says why.
 */
test('a page whose account is gone saves nothing, keeps the text and says why', async ({ page, context }) => {
    await signIn(page);
    const note = page.locator('#n');
    const word = page.locator('#saved');
    const run = Date.now().toString(36);
    const onServer = async () => (await page.request.get('/os/app/notes')).text();
    const shownAgain = () => page.evaluate(() => { document.dispatchEvent(new Event('visibilitychange')); });
    const shownAsBad = /^saved (bad show|show bad)$/; // the word before it may be there still
    /** So much later that it would have asked again by itself, and stopped saying why. */
    const later = async () => {
        await page.clock.fastForward(6_000);
        await page.waitForTimeout(500);
    };
    await page.clock.install();
    const saves: number[] = [];
    page.on('response', (r) => { if (r.url().endsWith('/os/notes')) saves.push(r.status()); });
    await page.goto('/os/app/notes', { waitUntil: 'load' });
    await note.fill(`A-${run}`);
    await expect.poll(() => saves).toEqual([200]);

    // As another account's page would ask: the server knows by the mark that it is not this one's.
    const ofAnother = (route: Route) => route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON(), account: 'another' }) });
    await page.route('**/os/notes', ofAnother);
    const refused = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.status() === 409);
    await note.fill(`B-${run}`);
    const { error: why } = await (await refused).json() as { error: string };
    await expect(word).toHaveText(why);
    await expect(word).toHaveClass(shownAsBad);
    expect(await onServer()).toContain(`"text":"A-${run}"`);

    // It does not ask again and again, and it does not stop saying so.
    await later();
    expect(saves).toEqual([200, 409]);
    await expect(word).toHaveClass(shownAsBad);
    await expect(word).toHaveText(why);
    await expect(note).toHaveValue(`B-${run}`);

    // Its account is back in the browser.
    await page.unroute('**/os/notes', ofAnother);
    await shownAgain();
    await expect.poll(onServer).toContain(`"text":"B-${run}"`);
    await expect(word).toHaveClass(/^saved( show)?$/);

    // Signed out in another tab, and in again.
    const signedIn = await context.cookies();
    await context.clearCookies();
    await note.fill(`C-${run}`);
    const signedOut = await page.locator('#app-words').evaluate((words) => JSON.parse(words.textContent!)['signed-out'] as string);
    await expect(word).toHaveText(signedOut);
    await later();
    expect(saves).toEqual([200, 409, 200, 401]);
    await expect(word).toHaveClass(shownAsBad);
    await expect(note).toHaveValue(`C-${run}`);
    await context.addCookies(signedIn);
    await shownAgain();
    await expect.poll(onServer).toContain(`"text":"C-${run}"`);
    expect(saves).toEqual([200, 409, 200, 401, 200]);

    // Typed back after a refusal it goes again: a save before may have been written, its answer not heard.
    await page.route('**/os/notes', ofAnother);
    await note.fill(`D-${run}`);
    await expect.poll(() => saves.length).toBe(6);
    await page.unroute('**/os/notes', ofAnother);
    await note.fill(`C-${run}`);
    await expect.poll(() => saves).toEqual([200, 409, 200, 401, 200, 409, 200]);
    await expect(word).toHaveClass(/^saved( show)?$/);

    // One too long to keep is the person's to shorten: it is not sent again as it is.
    const tooLong = page.waitForResponse((r) => r.url().endsWith('/os/notes') && r.status() === 422);
    await note.fill('x'.repeat(65_537));
    const { error: howLong } = await (await tooLong).json() as { error: string };
    await expect(word).toHaveText(howLong);
    await later();
    expect(saves.splice(7)).toEqual([422]);
    await expect(word).toHaveClass(shownAsBad);
    await note.fill(`D-${run}`);
    await expect.poll(onServer).toContain(`"text":"D-${run}"`);
    expect(saves.splice(7)).toEqual([200]);

    /** `first` is on its way, and meanwhile the box is made to hold `then`; the server has the first, unless it is answered with `status`. */
    const changedMeanwhile = async (first: string, then: string, status = 0) => {
        let arrive!: () => void;
        const arrives = new Promise<void>((resolve) => { arrive = resolve; });
        let asked = 0;
        await page.route('**/os/notes', async (route) => {
            if (asked++ > 0) return route.continue();
            await arrives;
            await (status ? route.fulfill({ status, json: null }) : route.continue());
        });
        await note.fill(first);
        await expect.poll(() => asked).toBe(1);
        await note.fill(then);
        await later();
        arrive();
    };
    const { saved: kept, 'not-saved': notKept } = await page.locator('#app-words').evaluate((words) => JSON.parse(words.textContent!) as Record<string, string>);
    await word.evaluate((bar) => {
        const said: string[] = [];
        Object.assign(window, { said });
        new MutationObserver(() => said.push(bar.textContent!)).observe(bar, { childList: true });
    });
    const said = () => page.evaluate(() => (window as unknown as { said: string[] }).said);

    // Shortened while the long one was on its way: that is another text, and it goes without a word about the long one.
    await changedMeanwhile('x'.repeat(65_537), `F-${run}`);
    await expect.poll(onServer).toContain(`"text":"F-${run}"`);
    expect(saves.splice(7)).toEqual([422, 200]);
    await expect.poll(said).toEqual([kept]);

    // An answer without a word is no yes. That is said at once, whatever is in the box by now, and what is there goes by itself.
    await changedMeanwhile(`E-${run}`, `G-${run}`, 502);
    await expect(word).toHaveClass(shownAsBad);
    await later();
    await expect.poll(onServer).toContain(`"text":"G-${run}"`);
    await expect.poll(said).toEqual([kept, notKept.replace('{{status}}', '502'), kept]);
});

/**
 * CodeRabbit on os#56: what was typed while an earlier save was on its way went with the window. Now it
 * goes beside that save, and the server keeps the one the page sent later, whichever comes first.
 */
test('the last words go with the closing of the window, also while a save is on its way', async ({ page }) => {
    await signIn(page);
    const run = Date.now().toString(36);
    const onServer = async () => (await page.request.get('/os/app/notes')).text();
    // The page keeps the first save of a window, for as long as the test wants: a request that Playwright
    // holds would keep the browser from sending the window's last one.
    type Desktop = { saves: RequestInit[]; keepsTheFirst: boolean };
    await page.addInitScript(() => {
        const send = window.fetch;
        window.fetch = (input, init) => {
            const { saves, keepsTheFirst } = window.top as unknown as Desktop;
            if (input !== '/os/notes' || !saves) return send(input, init);

            return saves.push(init!) === 1 && keepsTheFirst ? new Promise(() => {}) : send(input, init);
        };
    });
    const open = async (keepsTheFirst: boolean) => {
        await page.goto('/os/app/settings', { waitUntil: 'load' });
        await page.evaluate((desktop) => {
            Object.assign(window, desktop);
            document.body.innerHTML = '<iframe id="window" src="/os/app/notes" style="width:600px;height:400px"></iframe>';
        }, { saves: [], keepsTheFirst });

        return page.frameLocator('#window').locator('#n');
    };
    /** The saves of the window, and whether each outlives it. */
    const saves = () => page.evaluate(() => (window as unknown as Desktop).saves.map((save) => [JSON.parse(save.body as string).text, save.keepalive]));
    // As the desktop closes one.
    const close = () => page.evaluate(() => { document.getElementById('window')!.remove(); });

    // Within the half second.
    let note = await open(false);
    await note.fill(`A-${run}`);
    await close();
    await expect.poll(onServer).toContain(`"text":"A-${run}"`);
    expect(await saves()).toEqual([[`A-${run}`, true]]);

    // While the one before is on its way, which comes after it. Requests that outlive their page may carry
    // 64 KiB in all, and all of it is for the last one.
    note = await open(true);
    await note.fill(`B-${run}`);
    await expect.poll(saves).toEqual([[`B-${run}`, false]]);
    await note.fill(`C-${run}`);
    await close();
    await expect.poll(onServer).toContain(`"text":"C-${run}"`);
    expect(await saves()).toEqual([[`B-${run}`, false], [`C-${run}`, true]]);
    expect(await page.evaluate(async () => (await fetch('/os/notes', (window as unknown as Desktop).saves[0])).status)).toBe(200);
    expect(await onServer()).toContain(`"text":"C-${run}"`);

    // And when that one, which ends with the window, carries the very same words.
    note = await open(true);
    await note.fill(`D-${run}`);
    await expect.poll(saves).toEqual([[`D-${run}`, false]]);
    await close();
    await expect.poll(onServer).toContain(`"text":"D-${run}"`);
    expect(await saves()).toEqual([[`D-${run}`, false], [`D-${run}`, true]]);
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
    const posts: string[] = [];
    page.on('request', (r) => { if (r.url().endsWith('/os/notes') && r.method() === 'POST') posts.push(r.postDataJSON().text); });
    let saved = posted();
    await note.fill(A);
    await saved;

    // B's save is held on the wire; meanwhile the person types A back.
    let release: () => void = () => {};
    const held = new Promise<void>((resolve) => { release = resolve; });
    let first: string | undefined;
    let late: number | undefined;
    await page.route('**/os/notes', async (route) => {
        first = route.request().postDataJSON().text;
        await held;
        const answer = await route.fetch();
        late = answer.status();
        await route.fulfill({ response: answer });
    }, { times: 1 });
    await note.fill(B);
    await expect.poll(() => first).toBe(B);
    // Typed back and the page hidden at once, inside the half second, while B
    // is on its way: the edit must not be dropped because it equals what was
    // stored before. B comes after it, and is not kept.
    await note.fill(A);
    saved = posted();
    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    expect((await saved).request().postDataJSON().text).toBe(A);
    release();
    await expect.poll(() => late).toBe(200);
    await page.waitForTimeout(300);
    expect(posts, 'the late answer starts nothing again').toEqual([A, B, A]);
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
    await page.evaluate(() => { window.dispatchEvent(new Event('pagehide')); }); // as when the tab is closed: one save is enough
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

/** The note as a page made now shows it. */
async function noteNow(page: Page): Promise<string> {
    const [, data] = /<script type="application\/json" id="notes-data"[^>]*>(.*?)<\/script>/s.exec(await (await page.request.get('/os/app/notes')).text())!;

    return (JSON.parse(data) as { text: string }).text;
}

/** Another device of this account: opens Notes, and leaves this text there. */
async function writeElsewhere(page: Page, text: string): Promise<void> {
    const phone = await page.context().newPage();
    await phone.goto('/os/app/notes', { waitUntil: 'load' });
    await phone.locator('#n').fill(text);
    await phone.waitForResponse((r) => r.url().endsWith('/os/notes') && r.status() === 200);
    await phone.close();
    expect(await noteNow(page)).toBe(text);
}

/**
 * tk-notes-page-older-than-the-note: a window left open at the desk went over the note written on the phone
 * meanwhile, whole, with the next letter typed in it.
 */
test('what is typed on a page older than the note goes under the newer one', async ({ page }) => {
    await signIn(page);
    const run = Date.now().toString(36);
    const note = page.locator('#n');
    const word = page.locator('#saved');
    const saves: { text: string; lines: number[]; over: string }[] = [];
    const versions: string[] = [];
    page.on('request', (r) => { if (r.url().endsWith('/os/notes')) saves.push(r.postDataJSON()); });
    page.on('response', async (r) => { if (r.url().endsWith('/os/notes')) versions.push((await r.json()).version); });
    /** It is typed, and what became of it has come to the page. */
    const typed = async (how: () => Promise<void>) => {
        const before = versions.length;
        await how();
        await page.clock.fastForward(1_000);
        await expect.poll(() => versions.length).toBe(before + 1);
    };
    await page.clock.install();
    await page.goto('/os/app/notes', { waitUntil: 'load' });
    const { saved, under } = await page.locator('#app-words').evaluate((words) => JSON.parse(words.textContent!) as Record<string, string>);
    await typed(() => note.fill(`plans ${run}\nmilk\nbread`));
    await expect(word).toHaveText(saved);
    await typed(() => note.fill(`plans ${run}\nmilk\nbread\nsalt`));

    // Only the lines that were changed go under it, and not the rest of the older note once more, nor a line that was
    // moved. One that stands there twice by now was typed.
    const phone = `plans ${run}\nmilk\nbread\nsalt\ncall mother`;
    await writeElsewhere(page, phone);
    await typed(() => note.fill(`plans ${run}\nsalt\nmilk and tea\nbread\nbread\npepper`));
    await expect(note).toHaveValue(`${phone}\n\nmilk and tea\nbread\npepper`);
    expect(await noteNow(page)).toBe(`${phone}\n\nmilk and tea\nbread\npepper`);
    expect(saves.at(-1)!.lines).toEqual([2, 3, 4, 6]);

    // The person can read why the text has changed, also when they type on and that is saved.
    await expect(word).toHaveText(under);
    await expect(word).toHaveClass('saved show');
    await expect(word).toHaveAttribute('aria-live', 'polite');
    await typed(() => note.pressSequentially(', sugar'));
    expect(await noteNow(page)).toBe(`${phone}\n\nmilk and tea\nbread\npepper, sugar`);
    await expect(word).toHaveText(under);
    await expect(word).toHaveClass('saved show');
    await page.clock.fastForward(3_500);
    await typed(() => note.pressSequentially(', salt'));
    await expect(word).toHaveText(saved);
    expect(await noteNow(page)).toBe(`${phone}\n\nmilk and tea\nbread\npepper, sugar, salt`);

    // Again, with empty lines around it, which do not come along, and one in it, which does. So does what was typed while
    // that was on its way, and it is saved.
    const tablet = `written on the tablet ${run}\nread a book`;
    await writeElsewhere(page, tablet);
    let arrive!: () => void;
    const arrives = new Promise<void>((resolve) => { arrive = resolve; });
    let written = 0;
    await page.route('**/os/notes', async (route) => {
        const answer = await route.fetch();
        written++;
        await arrives;
        await route.fulfill({ response: answer });
    }, { times: 1 });
    const older = await note.inputValue();
    await note.fill(`\n\nfirst\n\nthird\n\n${older}`);
    await page.clock.fastForward(1_000);
    await expect.poll(() => written).toBe(1);
    expect(saves.at(-1)!.lines).toEqual([0, 6]);
    await note.fill(`\n\nfirst\n\nsecond\nthird\n\n${older}`);
    arrive();
    await expect(note).toHaveValue(`${tablet}\n\nfirst\n\nsecond\nthird`);
    await expect(word).toHaveText(under);
    await expect.poll(() => noteNow(page)).toBe(`${tablet}\n\nfirst\n\nsecond\nthird`);
    await expect.poll(() => versions.length).toBe(7);

    // From then on it is the note this page changes, any line of it, and each save has said which one it was.
    await typed(() => note.fill(`written on the tablet ${run}\nfirst`));
    expect(await noteNow(page)).toBe(`written on the tablet ${run}\nfirst`);
    expect(saves).toHaveLength(8);
    expect(saves.slice(1).map((save) => save.over)).toEqual(versions.slice(0, -1));

    // Also when the two together are, word for word, the note that was here before.
    await typed(() => note.fill('head\n\nkeep'));
    await writeElsewhere(page, 'head');
    await typed(() => note.fill('head\n\nkeep\nkeep'));
    await expect(note).toHaveValue('head\n\nkeep');
    await typed(() => note.fill('new head\n\nkeep'));
    await expect(note).toHaveValue('new head\n\nkeep');
    expect(await noteNow(page)).toBe('new head\n\nkeep');

    // One that was emptied elsewhere is a newer note too, and nothing stands above what is typed then.
    await writeElsewhere(page, '');
    await typed(() => note.pressSequentially('\nthis alone'));
    await expect(note).toHaveValue('this alone');
    expect(await noteNow(page)).toBe('this alone');
});

/** And one where nobody has typed shows the newer note, when somebody comes back to it. */
test('a page nobody has typed in shows the newer note when somebody comes back to it', async ({ page }) => {
    await signIn(page);
    const run = Date.now().toString(36);
    const note = page.locator('#n');
    const selected = () => note.evaluate((box: HTMLTextAreaElement) => [box.selectionStart, box.selectionEnd, box.selectionDirection]);
    const comesBack = (how: 'focus' | 'visibilitychange') => page.evaluate((event) => {
        (event === 'focus' ? window : document).dispatchEvent(new Event(event));
    }, how);
    await writeElsewhere(page, `at the desk ${run}`);
    await page.goto('/os/app/notes', { waitUntil: 'load' });
    await expect(note).toHaveValue(`at the desk ${run}`);
    let looks = 0;
    const saves: string[] = [];
    page.on('request', (r) => {
        if (r.url().endsWith('/os/app/notes')) looks++;
        if (r.url().endsWith('/os/notes')) saves.push(r.postDataJSON().text);
    });

    /** The page has read the note there is, and done what it does with it. */
    const looked = () => page.waitForFunction(() => (window as unknown as { looks: boolean }).looks === false);

    // What is selected stays so, where nothing has changed, and as long as the text up to there is the same.
    for (const [from, to] of [[3, `at the desk ${run}`.length], [3, 6]] as const) {
        await note.evaluate((box: HTMLTextAreaElement, [from, to]) => { box.setSelectionRange(from, to, 'backward'); }, [from, to] as const);
        looks = 0;
        await comesBack('focus');
        await looked();
        expect(looks).toBe(1);
        expect(await selected()).toEqual([from, to, 'backward']);
    }
    await writeElsewhere(page, `at the phone ${run}`);
    await expect(note, 'nobody has come back yet').toHaveValue(`at the desk ${run}`);
    looks = 0;
    await page.evaluate(() => { window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange')); });
    await expect(note).toHaveValue(`at the phone ${run}`);
    expect(await selected()).toEqual([3, 6, 'backward']);
    expect(looks, 'both come at once').toBe(1);
    await note.evaluate((box: HTMLTextAreaElement) => { box.setSelectionRange(0, 8); });
    await writeElsewhere(page, `at the pub ${run}`);
    await comesBack('visibilitychange');
    await expect(note).toHaveValue(`at the pub ${run}`);
    expect((await selected()).slice(0, 2)).toEqual([0, 8]);
    await writeElsewhere(page, `on the tablet ${run}`);
    await comesBack('visibilitychange');
    await expect(note).toHaveValue(`on the tablet ${run}`);
    expect((await selected()).slice(0, 2)).toEqual(Array(2).fill(`on the tablet ${run}`.length));

    // Nobody else's, whoever is signed in by now; nor one read before a save of this page, whatever it shows since.
    const answers: ((text: string, account?: string) => Promise<void>)[] = [];
    await page.route('**/os/app/notes', async (route) => {
        const response = await route.fetch();
        answers.push(async (text, account) => {
            const data = (await response.text()).replace(/(id="notes-data"[^>]*>)(.*?)(<\/script>)/s, (_, open, json, close) =>
                open + JSON.stringify({ ...JSON.parse(json), text, version: 'another', ...(account ? { account } : {}) }) + close);
            await route.fulfill({ response, body: data });
        });
    });
    /** The page has the answer to every save. */
    const stored = () => page.waitForFunction(() => {
        const page = window as unknown as { going: object | null; stored: string | null; t: HTMLTextAreaElement };

        return page.going === null && page.stored === page.t.value;
    });
    await comesBack('focus');
    await expect.poll(() => answers.length).toBe(1);
    await answers[0]('somebody else’s', 'another');
    await looked();
    await expect(note).toHaveValue(`on the tablet ${run}`);
    await comesBack('focus');
    await expect.poll(() => answers.length).toBe(2);
    for (const text of [`on the tablet ${run}\nmilk`, `on the tablet ${run}`]) {
        await note.fill(text);
        await stored();
        expect(await noteNow(page)).toBe(text);
    }
    await answers[1]('written before that');
    await looked();
    await expect(note).toHaveValue(`on the tablet ${run}`);
    expect(saves.splice(0)).toEqual([`on the tablet ${run}\nmilk`, `on the tablet ${run}`]);

    // Nor over what was typed while it was on its way.
    await comesBack('focus');
    await expect.poll(() => answers.length).toBe(3);
    await note.fill(`on the tablet ${run}\nmilk, bread`);
    await answers[2]('written meanwhile');
    await looked();
    await expect(note).toHaveValue(`on the tablet ${run}\nmilk, bread`);
    await expect.poll(() => noteNow(page)).toBe(`on the tablet ${run}\nmilk, bread`);
    expect(saves.splice(0)).toEqual([`on the tablet ${run}\nmilk, bread`]);

    // Nor while something typed here is not saved yet, or its save is on its way: that note is told of by its answer.
    looks = 0;
    let arrive!: () => void;
    const arrives = new Promise<void>((resolve) => { arrive = resolve; });
    await page.route('**/os/notes', async (route) => { await arrives; await route.continue(); }, { times: 1 });
    await note.fill(`on the tablet ${run}\nmilk\ntea`);
    await comesBack('focus');
    await expect.poll(() => saves.length).toBe(1);
    // Typed back to the text the page knows to be stored.
    await note.fill(`on the tablet ${run}\nmilk, bread`);
    await comesBack('focus');
    arrive();
    await expect.poll(() => saves.length).toBe(2);
    await expect.poll(() => noteNow(page)).toBe(`on the tablet ${run}\nmilk, bread`);
    expect(looks).toBe(0);
});

/** Closed at once, a page hears of no newer note: what was typed there is under it all the same, once. */
test('the last words of a page older than the note go under the newer one', async ({ page }) => {
    await signIn(page);
    const run = Date.now().toString(36);
    await writeElsewhere(page, `plans ${run}`);
    // The server has the first save of a window, and the window never hears of it.
    await page.addInitScript(() => {
        const send = window.fetch;
        let saves = 0;
        window.fetch = (input, init) => send(input, init).then((answer) => (input === '/os/notes' && saves++ === 0 ? new Promise(() => {}) : answer));
    });
    await page.goto('/os/app/settings', { waitUntil: 'load' });
    await page.evaluate(() => { document.body.innerHTML = '<iframe id="window" src="/os/app/notes" style="width:600px;height:400px"></iframe>'; });
    const note = page.frameLocator('#window').locator('#n');
    await expect(note).toHaveValue(`plans ${run}`);

    await writeElsewhere(page, `plans ${run}\ncall mother`);
    await note.pressSequentially('\nmilk');
    await expect.poll(() => noteNow(page)).toBe(`plans ${run}\ncall mother\n\nmilk`);
    await note.pressSequentially(', bread');
    await page.evaluate(() => { document.getElementById('window')!.remove(); });
    await expect.poll(() => noteNow(page)).toBe(`plans ${run}\ncall mother\n\nmilk, bread`);
});
