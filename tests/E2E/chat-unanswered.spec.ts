import { expect, test, type Page, type Route } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, signIn, speak } from './support/shell';

/**
 * tk-os-shell-is-silent-on-a-failed-request: a message or an approval that got no answer of the OS's own (an error, a
 * gateway's page, no network) was gone without a word. It stays, with a card that says why and sends it again, and it
 * is there again when the desktop is loaded anew. The assistant and the conversation are played here.
 */
type Turn = { at: string; role: 'user' | 'assistant'; text: string; meta: Record<string, unknown> };
type Asked = { path: string; intent: string; ref: string };
type Answer = (route: Route, asked: Asked) => Promise<void>;

const json = (body: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });
const failing: Answer = (route) => route.fulfill(json({ error: 'Internal Server Error' }, 500));
const unreachable: Answer = (route) => route.abort();

/** The chat of a site where "hi" was said and answered before. */
async function openChat(page: Page) {
    const thread: Turn[] = [];
    const add = (role: Turn['role'], text: string, meta: Turn['meta'] = {}) => { thread.push({ at: '2026-12-26T00:00:00+00:00', role, text, meta }); };
    add('user', 'hi');
    add('assistant', 'Hello.', { decision: 'answer' });
    const sent: Asked[] = [];
    const next: Answer[] = []; // what comes instead of the site's own answers, in order
    const answers = (...of: Answer[]) => { next.push(...of); };
    await page.route('**/os/conversation', (route) => route.fulfill(json({ turns: thread, count: thread.length })));
    for (const path of ['intent', 'skill', 'pipeline']) {
        await page.route(`**/os/${path}`, async (route) => {
            const { intent, ref } = route.request().postDataJSON() as Asked;
            const asked = { path, intent, ref };
            sent.push(asked);
            const instead = next.shift();
            if (instead) return instead(route, asked);
            add('user', intent, { ref });
            add('assistant', `Done: ${intent}`, { decision: 'answer', ref });
            await route.fulfill(json({ decision: 'answer', message: `Done: ${intent}`, pipeline: [] }));
        });
    }
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await assistantIsOff(page), 'this site has no assistant');
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    const input = page.locator('#intent-input');
    const said = page.locator('.os-msg__bubble');
    await expect(said).toHaveText(['hi', 'Hello.']);
    const say = async (...messages: string[]) => {
        for (const message of messages) {
            await input.fill(message);
            await input.press('Enter');
        }
    };
    const asks = page.locator('.os-gate');

    return {
        thread, add, sent, answers, input, said, say, asks,
        why: asks.locator('.os-ask__q'),
        doubt: asks.locator('.os-confirm__doubt'),
        press: (what: string) => asks.locator(`[data-act="${what}"]`).click(),
        asked: () => sent.map(({ path, intent }) => `${path}: ${intent}`),
        /** The assistant wants a yes before it sells. */
        proposes: (async (route, { intent, ref }) => {
            add('user', intent, { ref });
            add('assistant', 'It costs money.', { decision: 'needs_confirmation', skill: 'sell', ref });
            await route.fulfill(json({ decision: 'needs_confirmation', skill: 'sell', arguments: { price: '1' }, message: 'It costs money.', pipeline: [] }));
        }) as Answer,
        sells: (async (route, { ref }) => {
            add('assistant', 'Sold.', { decision: 'executed', skill: null, ref });
            await route.fulfill(json({ decision: 'executed', skill: 'sell', exit_code: 0, output: 'Sold.', pipeline: [] }));
        }) as Answer,
    };
}

test('a message that got no answer stays, says why, and goes again when one asks for it', async ({ page }) => {
    const { thread, sent, answers, said, say, asks, why, press, asked } = await openChat(page);
    const failures: [Answer, string][] = [
        [(route) => route.fulfill({ status: 502, contentType: 'text/html', body: '<h1>Bad gateway</h1>' }), 'The site answered with an error: 502.'],
        [failing, 'The site answered with an error: 500.'],
        [unreachable, 'The site cannot be reached.'],
    ];
    answers(...failures.map(([fails]) => fails));
    await say('hi', 'and this');
    for (const [nth, [, reason]] of failures.entries()) {
        await expect(why).toHaveText(`No answer came back. ${reason}`);
        await expect(page.locator('.os-decision .os-pill')).toHaveCount(0); // which says what the planner decided
        // The same words were said once before, and answered: these are not those.
        await expect(said).toHaveText(['hi', 'Hello.', 'hi', 'and this']);
        expect(asked()).toEqual(Array(nth + 1).fill('intent: hi'));
        await press('send-again');
    }
    await expect(said).toHaveText(['hi', 'Hello.', 'hi', 'Done: hi', 'and this', 'Done: and this']);
    await expect(asks).toHaveCount(0);
    // One message has one mark however often it is sent, and no two have the same.
    const marks = sent.map(({ ref }) => ref);
    expect(marks[0]).toMatch(/^[a-z0-9-]{8,64}$/);
    expect(marks).toEqual([...Array(4).fill(marks[0]), marks[4]]);
    expect(marks[4]).not.toBe(marks[0]);

    // Taken back, it makes way for the next.
    answers(unreachable);
    await say('never mind', 'the last one');
    await expect(asks).toBeVisible();
    await press('dismiss');
    await expect(said).toHaveText(['hi', 'Hello.', 'hi', 'Done: hi', 'and this', 'Done: and this', 'the last one', 'Done: the last one']);
    expect(thread.map(({ text }) => text)).not.toContain('never mind');
});

test('a message the site had is there once, and its own answer closes the card whenever it comes', async ({ page }) => {
    await page.clock.install();
    const { add, sent, answers, said, say, asks, why, asked } = await openChat(page);
    // A slow model behind a gateway that waits a minute.
    answers(async (route, { intent, ref }) => {
        add('user', intent, { ref });
        await route.fulfill({ status: 504, contentType: 'text/html', body: 'Gateway time-out' });
    });
    await say('hi', 'and this');
    // Sent again now it might be done twice.
    await expect(why).toHaveText('No answer came back. The site answered with an error: 504. The site has the message and may still be at it.');
    await expect(said).toHaveText(['hi', 'Hello.', 'hi', 'and this']);

    // What else is said there meanwhile is not its answer: the assistant of itself, another window's exchange, and what
    // more came with than the words, which are all the conversation has: a question whether to do it, and the skills
    // whose second half is the desktop's.
    const { ref } = sent[0];
    add('assistant', 'I noticed a thing.', { proactive: true });
    add('user', 'hi', { ref: 'another-window' });
    add('assistant', 'Hello there.', { decision: 'answer', ref: 'another-window' });
    add('assistant', 'Shall I?', { decision: 'needs_confirmation', ref });
    add('assistant', 'Looking for the folder.', { decision: 'executed', skill: 'attach-folder', done: ['attach-folder'], ref });
    add('assistant', 'Here it is.', { decision: 'answer', skill: null, done: ['show-in-world'], ref });
    await page.clock.fastForward(6_000);
    const meanwhile = ['hi', 'Hello.', 'hi', 'I noticed a thing.', 'hi', 'Hello there.', 'Shall I?', 'Looking for the folder.attach-folder', 'Here it is.'];
    await expect(said).toHaveText([...meanwhile, 'and this']);
    await expect(why).toHaveText('No answer came back. The site answered with an error: 504.');
    expect(asked()).toEqual(['intent: hi']);

    add('assistant', 'Late: hi', { decision: 'answer', ref });
    await page.clock.fastForward(6_000);
    await expect(said).toHaveText([...meanwhile, 'Late: hi', 'and this', 'Done: and this']);
    await expect(asks).toHaveCount(0);
    expect(asked()).toEqual(['intent: hi', 'intent: and this']);
});

test('an approval that got no answer does not say that nothing ran', async ({ page }) => {
    await page.clock.install();
    const { add, sent, answers, proposes, said, say, asks, doubt, press, asked } = await openChat(page);
    const sum = asks.locator('.os-confirm__sum');
    const perhaps = 'It is not known whether this has run: look before you approve it again.';

    // The second yes is long on its way back: what it did is in the conversation first.
    let comes: () => void = () => {};
    const held = new Promise<void>((done) => { comes = done; });
    answers(proposes, failing, async (route, { ref }) => {
        add('assistant', 'Sold.', { decision: 'executed', ref });
        await held;
        await route.fulfill(json({ decision: 'executed', skill: 'sell', exit_code: 0, output: 'Sold.', pipeline: [] }));
    });
    await say('sell it', 'and this');
    await expect(sum).toHaveText('It costs money.');
    await expect(doubt).toHaveCount(0);
    await press('approve');
    await expect(doubt).toHaveText(`No answer came back. The site answered with an error: 500. ${perhaps}`);
    await expect(sum).toHaveText('It costs money.');
    await press('approve');
    await expect(doubt).toHaveCount(0);
    await page.clock.fastForward(12_000);
    expect(asked()).toEqual(['intent: sell it', 'skill: sell it', 'skill: sell it']);
    comes();
    await expect(asks).toHaveCount(0);
    await expect(said).toHaveText(['hi', 'Hello.', 'sell it', 'It costs money.sell', 'Sold.', 'and this', 'Done: and this']);

    // It ran, and only the answer was lost: the conversation tells.
    answers(proposes, unreachable);
    await say('sell it');
    await press('approve');
    await expect(doubt).toHaveText(`No answer came back. The site cannot be reached. ${perhaps}`);
    // A late answer to the message itself says nothing of what the yes has done.
    const [message, yes] = sent.slice(-2).map(({ ref }) => ref);
    add('assistant', 'What do you mean?', { decision: 'ask', ref: message });
    await page.clock.fastForward(6_000);
    await expect(said.last()).toHaveText('What do you mean?');
    await expect(doubt).toBeVisible();
    add('assistant', 'Sold again.', { decision: 'executed', ref: yes });
    await page.clock.fastForward(6_000);
    await expect(asks).toHaveCount(0);
    await expect(said.last()).toHaveText('Sold again.');
    expect(sent).toHaveLength(6);
});

test('what was written is there again when the desktop is loaded anew', async ({ page }) => {
    await page.clock.install();
    const { answers, proposes, sells, input, said, say, asks, why, doubt, press, asked } = await openChat(page);
    /** The desktop is loaded again, by what $by does. */
    const reloaded = async (by: () => unknown) => {
        const loaded = page.waitForEvent('domcontentloaded');
        await by();
        await loaded;
        await expect(page.locator('#intent-input')).toBeVisible();
    };
    /** Not the chat finds that the session has ended, but the skin's poll. */
    const endsElsewhere = async () => {
        await page.route('**/os/skin', (route) => route.fulfill(json({}, 401)), { times: 1 });
        await page.clock.fastForward(4_000);
    };

    let ends: () => void = () => {};
    const held = new Promise<void>((done) => { ends = done; });
    answers(async (route) => { await held; await route.fulfill(json({ error: 'authentication_required' }, 401)); });
    await say('hi', 'and this');
    await input.fill('half a thought');
    await reloaded(ends);
    await expect(why).toHaveText('No answer came back. The session had ended.');
    await expect(said).toHaveText(['hi', 'Hello.', 'hi', 'and this']);
    await expect(input).toHaveValue('half a thought');
    expect(asked()).toEqual(['intent: hi']);
    await press('send-again');
    const before = ['hi', 'Hello.', 'hi', 'Done: hi', 'and this', 'Done: and this'];
    await expect(said).toHaveText(before);

    // A question that waits for a yes waits on. One that had its yes may have run.
    answers(proposes, () => new Promise(() => {}), sells);
    await say('sell it', 'the last one');
    await expect(asks.locator('.os-confirm__sum')).toHaveText('It costs money.');
    await reloaded(() => page.reload()); // by the person
    await expect(asks.locator('.os-confirm__sum')).toHaveText('It costs money.');
    await expect(doubt).toHaveCount(0);
    await press('approve');
    await expect(asks.locator('[data-act="approve"]')).toHaveCount(0);
    await reloaded(endsElsewhere);
    await expect(doubt).toHaveText('No answer came back. The page was loaded again. It is not known whether this has run: look before you approve it again.');
    await press('approve');
    await expect(said).toHaveText([...before, 'sell it', 'It costs money.sell', 'Sold.', 'the last one', 'Done: the last one']);
    expect(asked().slice(3)).toEqual(['intent: sell it', 'skill: sell it', 'skill: sell it', 'intent: the last one']);

    // The browser may keep this desktop alive behind another page. A desktop loaded there meanwhile takes what waits
    // here, and may be given the yes: brought back, this one does not ask for it a second time.
    const broughtBack = () => page.evaluate(() => {
        window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
        sessionStorage.removeItem('semitexa_os_unsent');
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    });
    answers(proposes, proposes);
    await say('sell it', 'one more');
    await expect(asks.locator('.os-confirm__sum')).toHaveText('It costs money.');
    await reloaded(broughtBack);
    await expect(said.last()).toHaveText('It costs money.sell');
    await expect(asks).toHaveCount(0);

    // Text that is not saved in one of its windows may hold it from loading: it has no card even then, and the chat works.
    await say('sell it', 'one more');
    await expect(asks.locator('.os-confirm__sum')).toHaveText('It costs money.');
    await page.evaluate(() => { window.onbeforeunload = (e) => e.preventDefault(); });
    const declined = page.waitForEvent('dialog').then((leaving) => leaving.dismiss());
    await broughtBack();
    await declined;
    await expect(asks).toHaveCount(0);
    await say('and now?');
    await expect(said.last()).toHaveText('Done: and now?');

    // Nobody waits there for what was asked before: its answer changes nothing, and what is asked since has its turn.
    for (const approved of [false, true]) {
        let comes: () => void = () => {};
        const late = new Promise<void>((done) => { comes = done; });
        answers(...(approved ? [proposes] : []), async (route, what) => { await late; await sells(route, what); });
        await say('sell it');
        if (approved) await press('approve');
        await expect(page.locator('.os-intentbar__field')).toHaveClass(/is-busy/);
        await broughtBack();
        await say(`and then? ${approved}`);
        comes();
        await expect(said.last()).toHaveText(`Done: and then? ${approved}`);
    }
    expect(asked().slice(7)).toEqual([
        'intent: sell it', 'intent: sell it', 'intent: and now?',
        'intent: sell it', 'intent: and then? false', 'intent: sell it', 'skill: sell it', 'intent: and then? true',
    ]);
});

test('a thought half written stays over a change of the language, and is for its own account alone', async ({ page }) => {
    const { input, said, asks } = await openChat(page);
    await input.fill('half a thought');
    const desktop = page.locator('html');
    const found = (await desktop.getAttribute('lang'))!;
    const other = found === 'uk' ? 'en' : 'uk';
    try {
        await speak(page, other);
        await expect(desktop).toHaveAttribute('lang', other, { timeout: 15_000 });
        await expect(input).toHaveValue('half a thought');
        await expect(asks).toHaveCount(0);
    } finally {
        await speak(page, found);
    }
    await expect(desktop).toHaveAttribute('lang', found, { timeout: 15_000 });
    await expect(input).toHaveValue('half a thought');

    // The browser may keep the desktop alive behind another page, and bring it back with all it had. No copy is left
    // then: a tab that started from it would send the same words again.
    const storedAfter = (event: 'pagehide' | 'pageshow') => page.evaluate((name) => {
        window.dispatchEvent(new PageTransitionEvent(name, { persisted: true }));
        return sessionStorage.getItem('semitexa_os_unsent');
    }, event);
    const copy = (await storedAfter('pagehide'))!;
    expect(JSON.parse(copy)).toMatchObject({ typed: 'half a thought', waiting: [], run: null });
    expect(await storedAfter('pageshow')).toBeNull();
    await expect(input).toHaveValue('half a thought');

    // Another desktop was loaded in this tab meanwhile, and went away with more: that is what is there then.
    const loaded = page.waitForEvent('domcontentloaded');
    await page.evaluate((more) => {
        window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
        sessionStorage.setItem('semitexa_os_unsent', more);
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    }, copy.replace('half a thought', 'half a thought and more'));
    await loaded;
    await expect(input).toHaveValue('half a thought and more');
    await input.fill('half a thought');

    // A reload by the person alone, with nothing asked and no session ended, brings it back too. Taken out by them, it is gone.
    const reload = async () => {
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(said).toHaveText(['hi', 'Hello.']);
    };
    await reload();
    await expect(input).toHaveValue('half a thought');
    await input.fill('');
    await reload();
    await expect(input).toHaveValue('');

    // What somebody else left in this tab is not shown to whoever signs in after them, and does not stay.
    expect(await page.evaluate(() => JSON.parse(document.getElementById('os-boot')!.textContent!).account)).toMatch(/^[0-9a-f]{32}$/);
    const theirs = { account: 'somebody else', typed: 'a secret', waiting: [{ text: 'another', ref: 'a-mark' }], run: null };
    await page.addInitScript((left) => sessionStorage.setItem('semitexa_os_unsent', JSON.stringify(left)), theirs);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(said).toHaveText(['hi', 'Hello.']);
    await expect(input).toHaveValue('');
    expect(await page.evaluate(() => sessionStorage.getItem('semitexa_os_unsent'))).toBeNull();
});
