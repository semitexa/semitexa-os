import { expect, test, type FrameLocator, type Page } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, openLauncher, signIn, speak } from './support/shell';

/**
 * idea-os-windows-speak-the-console-language: a person picks their language in Settings, and the
 * window and the desktop around it speak it at once. The spec picks the other one of the two this
 * package has words in, then the one it found.
 */
const SPOKEN: Record<string, { title: string; modes: string[]; date: RegExp }> = {
    en: { title: 'Settings', modes: ['Chat', 'Focus', 'Chill'], date: /^[\x20-\x7e]+$/ },
    uk: { title: 'Налаштування', modes: ['Чат', 'Фокус', 'Чілінг'], date: /[а-яіїєґ]/ },
};

/** A window that holds a token just made says so (settings-app.js): it is shown once, and loading the page again would lose it. */
const holdsToken = (settings: FrameLocator, held: boolean) => settings.locator('html').evaluate((html, on) => { html.toggleAttribute('data-keep', on); }, held);

const json = (body: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });

/** The desktop asks for the preferences, and is told this language. (A page that has left takes its answer along.) */
const told = (page: Page, locale: string) => page.waitForResponse(async (answer) => answer.url().endsWith('/os/preferences') && answer.request().method() === 'GET'
    && (await answer.json().catch(() => null))?.locale === locale);

/** The desktop with no window on it. */
async function cleanDesktop(page: Page): Promise<void> {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
}

test('the language picked in Settings is the desktop’s at once', async ({ page }) => {
    await cleanDesktop(page);
    await openLauncher(page);
    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Settings"]').first().click();

    const windows = page.locator('#wm-layer .os-win');
    await expect(windows).toHaveCount(1, { timeout: 10_000 });
    const win = windows.first();
    const settings = win.frameLocator('iframe');
    const language = settings.locator('#language');
    await expect(language).toBeVisible({ timeout: 10_000 });
    const found = await language.inputValue();
    const offered = await language.locator('option').evaluateAll((options) => options.map((o) => (o as HTMLOptionElement).value));
    const other = offered.find((code) => code in SPOKEN && code !== found);
    expect(other, 'the console has words in two languages here').toBeDefined();
    const desktop = page.locator('html');
    const modes = !(await assistantIsOff(page)); // without an assistant the desktop has no other mode to offer

    // Not while this window shows a new token.
    const hint = settings.locator('#language-hint');
    await holdsToken(settings, true);
    await language.selectOption(other!);
    await expect(hint).toHaveClass('hint err');
    await expect(language).toHaveValue(found);
    await holdsToken(settings, false);

    // Signed out meanwhile: it says so and gives the field back. No page goes anywhere.
    const signedOut = await settings.locator('#app-words').evaluate((words) => JSON.parse(words.textContent!)['signed-out'] as string);
    await page.route('**/os/preferences', (route) => (route.request().method() === 'POST' ? route.fulfill(json({ error: 'authentication_required' }, 401)) : route.continue()));
    await language.selectOption(other!);
    await expect(hint).toHaveText(signedOut);
    await expect(language).toBeEnabled();
    await expect(language).toHaveValue(found);
    await settings.locator('#user').fill('Somebody else');
    await settings.locator('#save').click();
    await expect(settings.locator('#hint')).toHaveText(signedOut);
    await page.unroute('**/os/preferences');
    // The specs sign in as the site's owner, who has the site's own fields here: those say the same.
    await page.route(/\/os\/(product-name|home-app|site-skin|registration)$/, (route) => route.fulfill(json({ error: 'authentication_required' }, 401)));
    for (const [field, says] of [
        ['#product-name-save', '#product-name-hint'],
        ['#home-app', '#home-app-hint'],
        ['#site-skin-share', '#site-skin-hint'],
        ['#registration-open', '#registration-hint'],
    ]) {
        const control = settings.locator(field);
        await expect(control, field).toBeVisible();
        await expect(control, field).toBeEnabled();
        if (field === '#home-app') await control.dispatchEvent('change');
        else await control.click();
        await expect(settings.locator(says), field).toHaveText(signedOut);
    }

    // A second window of Settings shows a new token. The first one speaks the new language; the desktop would
    // take both with it, so the browser asks, and whoever stays is not asked again by the desktop's next poll.
    const asked: string[] = [];
    page.on('dialog', async (question) => { asked.push(question.type()); await question.dismiss(); });
    await page.locator('[data-act="open-dialog"][data-skill="Settings"]').first().dispatchEvent('click');
    await expect(windows).toHaveCount(2, { timeout: 10_000 });
    const second = windows.nth(1).frameLocator('iframe');
    await expect(second.locator('#language')).toBeVisible({ timeout: 10_000 });
    await holdsToken(second, true);
    await second.locator('h2').click(); // it asks for a page somebody has used
    await language.selectOption(other!);
    await expect(settings.locator('h2')).toHaveText(SPOKEN[other!.split('-')[0]].title, { timeout: 10_000 });
    await expect.poll(() => asked).toEqual(['beforeunload']);
    const refused = page.waitForResponse((answer) => answer.url().endsWith('/os/skin') && answer.status() === 401);
    await page.route('**/os/skin', (route) => route.fulfill(json({}, 401)));
    await refused;
    await page.unroute('**/os/skin');
    await expect(second.locator('html')).toHaveAttribute('data-keep', '');
    await expect(desktop).toHaveAttribute('lang', found.split('-')[0]);

    // Another tab has started an act: this desktop goes at once, whatever its windows show.
    await settings.locator('html').evaluate(() => { new BroadcastChannel('semitexa-os-acting').postMessage('an act'); });
    await expect(desktop).toHaveAttribute('lang', other!.split('-')[0], { timeout: 15_000 });
    expect(asked, 'and nobody is asked').toEqual(['beforeunload']);
    await expect(windows).toHaveCount(2, { timeout: 10_000 });
    await expect(second.locator('html')).not.toHaveAttribute('data-keep', '');
    await language.selectOption(found);
    await expect(desktop).toHaveAttribute('lang', found.split('-')[0], { timeout: 15_000 });

    for (const code of [other!, found]) {
        const said = SPOKEN[code.split('-')[0]];
        await language.selectOption(code);
        await expect(page.locator('html')).toHaveAttribute('lang', code.split('-')[0], { timeout: 15_000 });
        if (modes) await expect(page.locator('[data-act="mode"]')).toHaveText(said.modes);
        await expect(win, 'and its window is still before the person').toBeVisible();
        await expect(page.locator('.os-clock__date')).toHaveText(said.date);
        await expect(win.locator('.os-win__title')).toHaveText(new RegExp('^\\s*' + said.title + '\\s*$'));
        await expect(settings.locator('h2')).toHaveText(said.title, { timeout: 10_000 });
        await expect(language).toHaveValue(code);
    }
    // Opened anew it starts where it always does.
    await page.reload({ waitUntil: 'domcontentloaded' });
    if (modes) await expect(page.locator('.os-modebtn.active')).toHaveAttribute('data-mode', 'ambient');
    await closeKeptWindows(page);
});

test('the desktop does not load itself again over a chat message that waits for its answer', async ({ page }) => {
    await cleanDesktop(page);
    test.skip(await assistantIsOff(page), 'this site has no assistant, so nothing waits');
    const desktop = page.locator('html');
    const found = (await desktop.getAttribute('lang'))!;
    const other = Object.keys(SPOKEN).find((code) => code !== found)!;
    const sent: string[] = [];
    const waiting: ((answer?: Record<string, unknown>) => Promise<void>)[] = [];
    await page.route('**/os/intent', (route) => {
        sent.push(route.request().postDataJSON().intent);
        waiting.push((answer = { decision: 'answer', message: 'Said.' }) => route.fulfill(json({ pipeline: [], ...answer })));
    });
    const say = async (...messages: string[]) => {
        await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat
        const input = page.locator('#intent-input');
        await expect(input).toBeVisible({ timeout: 10_000 });
        for (const message of messages) {
            await input.fill(message);
            await input.press('Enter');
        }
    };

    await say('one', 'two');
    await expect.poll(() => sent).toEqual(['one']);
    const over = told(page, other);
    await speak(page, other);
    await over;
    const between = told(page, other);
    await waiting[0]();
    await expect.poll(() => sent, 'the second message was not lost').toEqual(['one', 'two']);
    await between;
    await page.waitForRequest('**/os/skin'); // the next poll: a desktop that had begun to load itself again has done it
    await expect(desktop).toHaveAttribute('lang', found);
    await waiting[1]();
    await expect(desktop).toHaveAttribute('lang', other, { timeout: 15_000 });

    // A card that asks something holds its message too, and any of its buttons takes the message away.
    let [spoken, picked] = [other, found];
    let open = () => {};
    await page.route('**/os/dialog/open', async (route) => { await new Promise<void>((go) => { open = go; }); await route.continue(); });
    for (const [nth, button] of ['dismiss', 'dlg-switch', 'dlg-open-another'].entries()) {
        await say('open it');
        await expect.poll(() => sent.length).toBe(3 + nth);
        await waiting[2 + nth]({ decision: 'dialog_exists', skill: 'Calendar', message: 'It is open.' });
        await expect(page.locator(`[data-act="${button}"]`)).toBeVisible({ timeout: 10_000 });
        const waits = told(page, picked);
        await speak(page, picked);
        await waits;
        await expect(desktop).toHaveAttribute('lang', spoken);
        await page.locator(`[data-act="${button}"]`).click();
        if (button === 'dlg-open-another') {
            await page.waitForRequest('**/os/skin');
            await expect(desktop, 'the window is opened first').toHaveAttribute('lang', spoken);
            open();
        }
        await expect(desktop, button).toHaveAttribute('lang', picked, { timeout: 15_000 });
        [spoken, picked] = [picked, spoken];
    }
    await expect(page.locator('#wm-layer .os-win')).toHaveCount(1, { timeout: 10_000 });
    await speak(page, found);
    await expect(desktop).toHaveAttribute('lang', found, { timeout: 15_000 });
    await closeKeptWindows(page);
});

test('the desktop goes on in its mode only for the language it loads itself again for', async ({ page }) => {
    await cleanDesktop(page);
    test.skip(await assistantIsOff(page), 'this site has no assistant, so there is one mode');
    const desktop = page.locator('html');
    const here = page.locator('.os-modebtn.active');
    const found = (await desktop.getAttribute('lang'))!;
    const other = Object.keys(SPOKEN).find((code) => code !== found)!;
    await openLauncher(page);

    // One stays at the browser's question, and picks the old language again: nothing is kept for the next visit.
    await page.evaluate(() => {
        const stay = (leaving: Event) => leaving.preventDefault();
        window.addEventListener('beforeunload', stay);
        window.addEventListener('e2e:let-go', () => window.removeEventListener('beforeunload', stay));
    });
    const asked = page.waitForEvent('dialog');
    await speak(page, other);
    await (await asked).dismiss();
    const back = told(page, found);
    await speak(page, found);
    await back;
    await page.evaluate(() => window.dispatchEvent(new Event('e2e:let-go')));
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(here).toHaveAttribute('data-mode', 'ambient');

    await openLauncher(page);
    await speak(page, other);
    await expect(desktop).toHaveAttribute('lang', other, { timeout: 15_000 });
    await expect(here).toHaveAttribute('data-mode', 'focus');
    await speak(page, found);
    await expect(desktop).toHaveAttribute('lang', found, { timeout: 15_000 });
});

for (const why of ['the session has ended', 'the language is another one']) {
    test(`whoever stays at the desktop’s question is asked again a minute later, not before: ${why}`, async ({ page }) => {
        await page.clock.install();
        await cleanDesktop(page);
        const desktop = page.locator('html');
        const found = (await desktop.getAttribute('lang'))!;
        const other = Object.keys(SPOKEN).find((code) => code !== found)!;
        await openLauncher(page);
        await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Settings"]').first().click();
        const settings = page.locator('#wm-layer .os-win').first().frameLocator('iframe');
        await expect(settings.locator('h2')).toBeVisible({ timeout: 10_000 });
        await holdsToken(settings, true);
        await settings.locator('h2').click();

        const asked: string[] = [];
        page.on('dialog', async (question) => { asked.push(question.type()); await question.dismiss(); });
        let ended = why === 'the session has ended';
        await page.route('**/os/skin', (route) => (ended ? route.fulfill(json({}, 401)) : route.continue()));
        /** The desktop hears once more what it was asked to load itself again for. */
        const again = async () => {
            if (ended) {
                await page.waitForResponse((answer) => answer.url().endsWith('/os/skin') && answer.status() === 401);
            } else {
                const hears = told(page, other);
                await speak(page, other);
                await hears;
            }
        };
        await again();
        await expect.poll(() => asked, { timeout: 10_000 }).toEqual(['beforeunload']);
        await again();
        await again();
        expect(asked).toEqual(['beforeunload']);

        await page.clock.fastForward(60_000);
        await expect.poll(() => asked, { timeout: 10_000 }).toEqual(['beforeunload', 'beforeunload']);

        // The token is copied and its window says nothing any more.
        await holdsToken(settings, false);
        const goes = page.waitForRequest((request) => request.isNavigationRequest() && request.frame() === page.mainFrame(), { timeout: 15_000 });
        const loaded = page.waitForEvent('domcontentloaded', { timeout: 15_000 });
        await page.clock.fastForward(60_000);
        await goes;
        const language = ended ? found : other;
        ended = false;
        await loaded;
        await expect(desktop).toHaveAttribute('lang', language);
        expect(asked).toEqual(['beforeunload', 'beforeunload']);
        await speak(page, found);
        await expect(desktop).toHaveAttribute('lang', found, { timeout: 15_000 });
        await closeKeptWindows(page);
    });
}

/** tk-os-chat-first-screen-speaks-half-ukrainian: an empty chat, so that nobody's own words are on it. */
test('the chat’s first screen speaks one language, in one typeface', async ({ page }) => {
    await cleanDesktop(page);
    test.skip(await assistantIsOff(page), 'this site has no assistant, so there is no chat');
    const found = (await page.locator('html').getAttribute('lang'))!;
    const other = Object.keys(SPOKEN).find((code) => code !== found)!;
    await page.route('**/os/conversation', (route) => route.fulfill(json({ turns: [], count: 0 })));
    let offered: { text: string; hint: string; source: string }[] = [];
    await page.route('**/os/suggestions?*', async (route) => {
        const answer = await route.fetch();
        offered = (await answer.json()).suggestions;
        await route.fulfill({ response: answer });
    });
    for (const code of [other, found]) {
        const [own, face] = code === 'uk' ? [/^[^a-z]*[а-яіїєґ][^a-z]*$/i, /^"?IBM Plex Sans/] : [/^[\x20-\x7e’…—]+$/, /^"?Syne/];
        await speak(page, code); // the desktop loads itself again for it
        await expect(page.locator('html')).toHaveAttribute('lang', code, { timeout: 15_000 });
        offered = [];
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect.poll(() => offered.length, 'the console suggests something').toBeGreaterThan(1);
        for (const one of offered.filter((suggestion) => suggestion.source !== 'history')) {
            expect(one.text).toMatch(own);
            expect(one.hint).toMatch(own);
            await expect(page.locator(`.os-suggest-chip[data-text="${one.text}"]`)).toBeVisible();
        }
        expect(offered.some((suggestion) => suggestion.source !== 'history'), 'one of them at least is the console’s own').toBe(true);
        const greeting = page.locator('.os-calm__greet');
        expect(await greeting.evaluate((element) => getComputedStyle(element).fontFamily)).toMatch(face);
        await expect(page.locator('.os-calm__sub')).toHaveText(own);
        await expect(page.locator('#intent-input')).toHaveAttribute('placeholder', own);
        // This browser is American: it says AM and PM.
        await expect(page.locator('.os-clock__time')).toHaveText(code === 'uk' ? /^\d\d:\d\d$/ : /^\d\d:\d\d [AP]M$/);
    }
});
