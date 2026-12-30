import { expect, test, type Page, type Route } from '@playwright/test';
import { EMAIL, language, signIn, speak } from './support/shell';

/**
 * tk-os-everyday-windows-speak-the-console-language: Notes, Terminal, Prompts and Calendar as a
 * person whose console speaks Ukrainian uses them. The endpoints that would change the site are
 * answered here; the pages, their scripts and their words are the site's own. Updates and Queues
 * have no script: what they say is in WindowsLanguageTest, how it fits a phone is here. Users is in
 * UsersLanguageTest word for word; here is what reaches its page by itself.
 */
const SIGNED_OUT = 'Ваш сеанс завершено: перезавантажте сторінку та увійдіть.';
const NO_ANSWER = 'Сайт не відповів. Спробуйте ще раз.';

const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });

/** What the page shows and says to a screen reader, less what its data blocks hold: names of skills and prompts, and what is written about them. A <noscript> is shown by no browser that runs this. */
const inLatin = (page: Page) => page.evaluate(() => {
    const given = new Set<string>();
    const take = (value: unknown): void => {
        if (typeof value === 'string') given.add(value.trim());
        else if (value && typeof value === 'object') Object.values(value).forEach(take);
    };
    document.querySelectorAll('script[type="application/json"]:not(#app-words)').forEach((block) => take(JSON.parse(block.textContent || 'null')));
    const seen: string[] = [document.title];
    document.querySelectorAll('body *:not(script, style, noscript)').forEach((element) => {
        element.childNodes.forEach((node) => { if (node.nodeType === Node.TEXT_NODE) seen.push(node.nodeValue || ''); });
        ['placeholder', 'title', 'aria-label'].forEach((name) => seen.push(element.getAttribute(name) || ''));
    });

    return [...new Set(seen.map((text) => text.trim()))]
        .filter((text) => !given.has(text) && !/^\{\{ \w+ \}\}$/.test(text))
        .filter((text) => /[A-Za-z]{2,}/.test(text.replace(/\bEnter\b/, '')));
});

/** What is left of $texts without the words no language changes: names, addresses, commands. */
const without = (same: string[], texts: string[]) => texts
    .map((text) => same.reduce((rest, word) => rest.split(word).join(''), text).trim())
    .filter((text) => /[A-Za-z]{2,}/.test(text));

let found = 'en';

test.beforeEach(async ({ page }) => {
    await signIn(page);
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });
    found = await language(page);
    await speak(page, 'uk');
});

test.afterEach(async ({ page }) => {
    await page.goto('/os/app/terminal', { waitUntil: 'domcontentloaded' }); // Notes saves as it goes: into this spec's answers still
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await speak(page, found);
});

test('Notes says in Ukrainian whether the note was kept', async ({ page }) => {
    let answer: (route: Route) => Promise<void> = (route) => json(route, { ok: true });
    await page.route('**/os/notes', (route) => answer(route));
    await page.goto('/os/app/notes', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'uk');
    await expect(page.locator('.bar')).toContainText('Цю нотатку бачите лише ви');
    const [note, saved] = [page.locator('#n'), page.locator('#saved')];

    await note.fill('раз');
    await expect(saved).toHaveText('збережено');
    answer = (route) => json(route, {}, 500);
    await note.fill('два');
    await expect(saved).toHaveText('не збережено (500)');
    answer = (route) => route.abort();
    await note.fill('три');
    await expect(saved).toHaveText('не збережено: немає зв’язку');
    expect(await inLatin(page)).toEqual([]);

    // What the site itself refuses: it is really asked, and writes nothing. The box keeps trying to save what was
    // not saved, and that must not get there.
    const tooLong = 'н'.repeat(40_000);
    answer = (route) => (route.request().postData()!.includes(tooLong) ? route.continue() : json(route, { ok: true }));
    await note.fill(tooLong);
    await expect(saved).toHaveText('Нотатка вміщує щонайбільше 64 КіБ.');
});

test('Terminal answers in Ukrainian around what a command prints', async ({ page }) => {
    let answer: (route: Route) => Promise<void> = (route) => json(route, { output: '', error: null, exit_code: 0 });
    await page.route('**/os/terminal/run', (route) => answer(route));
    await page.goto('/os/app/terminal', { waitUntil: 'domcontentloaded' });
    const [out, command] = [page.locator('#out'), page.locator('#cmd')];
    await expect(out).toContainText('Введіть назву навички й натисніть Enter.');
    const run = async (name: string) => { await command.fill(name); await command.press('Enter'); };
    const known = (await page.locator('.chip').first().textContent())!;

    await run('<b>ні</b>');
    await expect(out).toContainText('немає такої консольної навички: <b>ні</b>');
    await run(known);
    await expect(out).toContainText('виконується…\n(без виводу)\nкод виходу: 0');
    answer = (route) => json(route, { output: 'printed', error: null, exit_code: null });
    await run(known);
    await expect(out).toContainText('виконується…\nprinted\nкод виходу: ?');
    answer = (route) => json(route, { error: 'authentication_required' }, 401);
    await run(known);
    await expect(out).toContainText(`виконується…\n${SIGNED_OUT}`);
    answer = (route) => route.abort();
    await run(known);
    await expect(out).toContainText(NO_ANSWER);
    expect(new Set(await inLatin(page)), 'what was typed and what the command printed').toEqual(new Set([`> ${known}`, 'printed']));
});

test('Prompts says in Ukrainian what an override is and what became of it', async ({ page }) => {
    let [answer, history]: ((route: Route) => Promise<void>)[] = [(route) => json(route, { ok: true, system: 'Відновлений.' }), (route) => json(route, { versions: [] })];
    await page.route('**/os/prompts/save', (route) => answer(route));
    await page.route('**/os/prompts/history*', (route) => history(route));
    await page.clock.install();
    await page.goto('/os/app/prompts', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#empty')).toHaveText('Оберіть промпт, щоб переглянути або перевизначити його.');
    const [badge, status, text, versions] = ['#badge', '#status', '#ta', '#history'].map((id) => page.locator(id));
    const prompt = page.locator('.item:not(.ov)').first();
    const save = async (words: string) => { await text.fill(words); await page.locator('#save').click(); };

    await prompt.click();
    await expect(badge).toHaveText('з каталогу');
    await page.locator('#histbox summary').click();
    await expect(versions).toHaveText('Збережених версій ще немає.');
    expect(await inLatin(page)).toEqual([]);

    // An empty text is refused by the site itself, by its own sentence.
    answer = (route) => route.continue();
    await save('');
    await expect(status).toHaveText('Текст не може бути порожнім. Щоб прибрати перевизначення, поверніть текст із каталогу.');
    answer = (route) => json(route, {}, 500);
    await save('Новий.');
    await expect(status).toHaveText('Не вдалося зберегти');
    answer = (route) => route.abort();
    await save('Новий.');
    await expect(status).toHaveText(NO_ANSWER);
    await page.clock.fastForward(5_000);
    answer = (route) => json(route, { error: 'authentication_required' }, 401);
    await save('Новий.');
    await expect(status).toHaveText(SIGNED_OUT);
    // It is there for its own time, not for what was left of the words before it.
    await page.clock.fastForward(2_000);
    await expect(status).toHaveClass(/\bshow\b/);
    await page.clock.fastForward(4_500);
    await expect(status).not.toHaveClass(/\bshow\b/);

    history = (route) => json(route, { versions: [{ version: 3, system: 'Старий.', created_at: '2026-12-24T10:00:00+00:00' }] });
    answer = (route) => json(route, { ok: true, system: 'Відновлений.' });
    await save('Новий.');
    await expect(status).toHaveText('Збережено · діє перевизначення');
    await expect(badge).toHaveText('перевизначено');
    await expect(page.locator('.edit summary').first()).toHaveText('Текст із каталогу');
    await page.locator('#histbox summary').click();
    const restore = versions.getByRole('button', { name: 'Відновити' });
    await restore.click();
    await expect(status).toHaveText('Відновлено версію 3');
    await expect(text).toHaveValue('Відновлений.');
    expect(await inLatin(page)).toEqual([]);

    const reset = page.getByRole('button', { name: 'Повернути текст із каталогу' });
    answer = (route) => json(route, { ok: false }, 500);
    await page.locator('#histbox summary').click();
    await restore.click();
    await expect(status).toHaveText('Не вдалося відновити');
    await reset.click();
    await expect(status).toHaveText('Не вдалося повернути текст із каталогу');
    answer = (route) => json(route, { ok: true });
    history = (route) => route.abort();
    await reset.click();
    await expect(status).toHaveText('Повернуто текст із каталогу');
    await page.locator('#histbox summary').click();
    await expect(versions).toHaveText('Не вдалося завантажити історію.');
    expect(await inLatin(page)).toEqual([]);
});

test('Calendar names its days, its month and its buttons in Ukrainian', async ({ page }) => {
    await page.goto('/os/app/calendar', { waitUntil: 'domcontentloaded' });
    const calendar = page.locator('[data-ui-calendar]');
    await expect(calendar.getByText('Сьогодні')).toBeVisible();
    for (const words of [/^＋ Нова подія$/, /^＋ Додати на цей день$/, /^Пн$/, /^Нд$/, /^(Січень|Лютий|Березень|Квітень|Травень|Червень|Липень|Серпень|Вересень|Жовтень|Листопад|Грудень) \d{4}/]) {
        await expect(calendar.getByText(words).first()).toBeVisible();
    }
    await calendar.getByText('＋ Нова подія').click();
    await expect(calendar.getByText('Зберегти')).toBeVisible();
    // An event is what a person named it.
    const titles = await calendar.locator('[class*="event"], [class*="ev-"]').allTextContents();
    expect((await inLatin(page)).filter((text) => !titles.some((title) => title.includes(text)))).toEqual([]);
});

test('Updates and Queues fit a phone in Ukrainian: a wide table moves in its own place', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    for (const path of ['/os/app/updates', '/os/app/queues']) {
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('html')).toHaveAttribute('lang', 'uk');
        const table = page.locator('table').last();
        expect(await table.evaluate((wide) => wide.scrollWidth), `${path}: what is asked about is there`).toBeGreaterThan(390);
        expect(await page.evaluate(() => document.documentElement.scrollWidth), path).toBe(390);
        await table.locator('th').last().scrollIntoViewIfNeeded();
        await expect(table.locator('th').last()).toBeInViewport({ ratio: 1 });
    }
});

/** The rows come by the grid's own request and the answers of a card by its form's, not with the page: each has to find the language itself. */
test('Users names its columns, its filters and what became of a change in Ukrainian', async ({ page }) => {
    await page.goto('/os/app/users?list-q=' + encodeURIComponent(EMAIL), { waitUntil: 'domcontentloaded' });
    const row = page.locator('[data-ui-grid-row-id]', { hasText: EMAIL });
    await expect(row).toBeVisible({ timeout: 15_000 });
    expect(await page.locator('thead th').allTextContents()).toEqual(expect.arrayContaining([expect.stringContaining('Роль'), expect.stringContaining('Останній вхід')]));
    // A grid writes its dates in the browser's language, not in the page's: tk-grid-dates-are-in-the-browsers-language.
    const inTheList = without(await row.locator('time').allTextContents(), await inLatin(page));

    await page.goto((await row.locator('[data-ui-grid-row-action]').getAttribute('href'))!, { waitUntil: 'domcontentloaded' });
    const same = [EMAIL, await page.locator('[data-users-card] h1').innerText(), await page.locator('[data-users-facts] code').innerText(), 'ID', 'UTC', 'bin/semitexa user:email'];
    expect(without(same, inTheList)).toEqual([]);
    const form = page.locator('form', { has: page.locator('input[name="displayName"]') });
    const save = form.getByRole('button', { name: 'Зберегти' });
    await save.click();
    await expect(page.getByText('Змінювати нічого.')).toBeVisible({ timeout: 10_000 });
    // Refused by the site, so nothing is written.
    await form.locator('input[name="email"]').fill('someone@else.test');
    await save.click();
    await expect(page.getByText('Не збережено.')).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText('Вашу ел. пошту змінює інший адміністратор або команда bin/semitexa user:email.')).toBeVisible();
    expect(without(same, await inLatin(page))).toEqual([]);
});

/**
 * tk-os-settings-says-the-servers-own-words: a person read "rate_limit" and "Internal Server Error", what the framework
 * calls these for a program. What a handler of the console answers is a sentence for the person, and is shown.
 */
test('a refusal of the framework is told in the words of the window', async ({ page }) => {
    const said = 'Сказано самим сайтом.';
    const refusals = [
        { status: 429, body: { error: 'rate_limit', message: 'Too many requests.', context: { retry_after: 60 } }, words: 'asked-too-often' },
        { status: 500, body: { error: 'Internal Server Error', message: 'An unexpected error occurred.' }, words: '' },
        { status: 403, body: { error: said }, words: null },
        { status: 404, body: { error: said, exit_code: null }, words: null }, // Terminal, of a skill that is gone
    ];
    const press = (selector: string) => page.locator(selector).click();
    // The form of a new token, as whoever may hold one has it: the account of this run may not.
    await page.route('**/os/app/settings', async (route) => {
        const [its, script] = [await route.fetch(), '<script type="application/json" id="settings-names"'];
        const html = await its.text();
        const form = '<form id="token-form"><input id="token-name"><button id="create-token">+</button><p id="token-hint"></p></form><div id="token-once" hidden></div>';
        await route.fulfill({ response: its, body: html.includes('id="token-form"') ? html : html.replace(script, form + script) });
    });
    const windows: { path: string; url: string; does: () => Promise<void>; hint: string; own: string; failed?: string }[] = [
        { path: 'terminal', url: 'terminal/run', hint: '#out', own: 'not-run', does: async () => {
            await page.locator('#cmd').fill((await page.locator('.chip').first().textContent())!);
            await page.locator('#cmd').press('Enter');
        } },
        { path: 'prompts', url: 'prompts/save', hint: '#status', own: 'not-saved', does: async () => {
            await press('.item >> nth=0');
            await page.locator('#ta').fill('Новий.');
            await press('#save');
        } },
        { path: 'settings', url: 'preferences', hint: '#hint', own: 'not-saved', does: async () => {
            await page.locator('#user').fill('Хтось інший');
            await press('#save');
        } },
        { path: 'settings', url: 'preferences', hint: '#language-hint', own: 'language-not-saved', does: () => page.locator('#language').dispatchEvent('change') },
        { path: 'settings', url: 'product-name', hint: '#product-name-hint', own: 'product-not-saved', does: () => press('#product-name-save') },
        { path: 'settings', url: 'home-app', hint: '#home-app-hint', own: 'home-not-saved', does: () => page.locator('#home-app').dispatchEvent('change') },
        { path: 'settings', url: 'site-skin', hint: '#site-skin-hint', own: 'look-not-saved', does: () => press('#site-skin-share') },
        { path: 'settings', url: 'registration', hint: '#registration-hint', own: 'registration-not-changed', failed: 'registration-unknown', does: () => page.locator('#registration-open').dispatchEvent('change') },
        { path: 'settings', url: 'tokens', hint: '#token-hint', own: 'token-not-created', does: async () => {
            await page.locator('#token-name').fill('Мій скрипт');
            await press('#create-token');
        } },
    ];
    for (const { path, url, does, hint, own, failed = own } of windows) {
        for (const { status, body, words } of refusals) {
            await page.route(`**/os/${url}`, (route) => (route.request().method() === 'POST' ? json(route, body, status) : route.continue()));
            await page.goto(`/os/app/${path}`, { waitUntil: 'load' });
            const its = await page.locator('#app-words').evaluate((block) => JSON.parse(block.textContent!) as Record<string, string>);
            const expected = words === null ? said : its[words || failed];
            expect(expected, `${url}: ${words || failed}`).toMatch(/[А-Яа-яІіЇїЄє]{4}/);
            await does();
            await expect(page.locator(hint), `${url} ${status}`).toContainText(expected);
            await expect(page.locator(hint), `${url} ${status}`).not.toContainText(/[A-Za-z_]{8,}/);
            if (path === 'terminal') { // nothing ran: no output of it, and no exit code
                await expect(page.locator(hint)).not.toContainText(its['no-output']);
                await expect(page.locator(hint)).not.toContainText(its.exit.split('{{')[0]);
            }
            await page.unroute(`**/os/${url}`);
        }
    }
});

/** Review, os#123: the new password was kept, then the site failed. "Could not change the password" sent the person back to the old one. */
test('a password that may have been changed is not called unchanged', async ({ page }) => {
    const said = 'Сказано самим сайтом.';
    let answer: (route: Route) => Promise<void> = (route) => route.abort();
    await page.route('**/os/password', (route) => answer(route));
    await page.goto('/os/app/settings', { waitUntil: 'load' });
    const its = await page.locator('#app-words').evaluate((block) => JSON.parse(block.textContent!) as Record<string, string>);
    for (const [answers, expected] of [
        [(route: Route) => route.abort(), its['password-unknown']],
        [(route: Route) => route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":' }), its['password-unknown']],
        [(route: Route) => json(route, { error: 'service_unavailable', message: 'Your session could not be stored.' }, 503), its['password-unknown']],
        [(route: Route) => json(route, { error: 'access_denied', message: 'Access denied.' }, 403), its['password-not-changed']],
        [(route: Route) => json(route, { error: said }, 422), said],
    ] as const) {
        answer = answers;
        for (const field of ['#current-password', '#new-password', '#repeat-password']) await page.locator(field).fill('a password of nobody');
        await page.locator('#change-password').click();
        await expect(page.locator('#password-hint')).toHaveText(expected);
        await expect(page.locator('#change-password')).toBeEnabled();
    }
    expect(its['password-unknown']).toContain('Увійдіть із новим');
});

/** A site may word these texts itself: markup in one is shown as it is written. */
test('a word of the site’s own is text, not markup', async ({ page }) => {
    await page.route('**/app-words.js*', async (route) => {
        const script = await route.fetch();
        await route.fulfill({ response: script, body: `${await script.text()}\nsay=(function(own){ return function(key, values){ return '<i class="own">'+own(key, values)+'</i>'; }; })(say);` });
    });
    await page.route('**/os/prompts/history*', (route) => json(route, { versions: [] }));
    await page.route('**/os/terminal/run', (route) => json(route, { output: '', error: null, exit_code: 0 }));

    await page.goto('/os/app/prompts', { waitUntil: 'domcontentloaded' });
    await page.locator('.item:not(.ov)').first().click();
    await page.locator('#histbox summary').click();
    await expect(page.locator('#history')).toHaveText('<i class="own">Збережених версій ще немає.</i>');
    await expect(page.locator('#badge')).toHaveText('<i class="own">з каталогу</i>');
    await expect(page.locator('.item .dot').first()).toHaveAttribute('title', '<i class="own">перевизначено</i>');
    await expect(page.locator('.own')).toHaveCount(0);

    await page.goto('/os/app/terminal', { waitUntil: 'domcontentloaded' });
    await page.locator('#cmd').fill((await page.locator('.chip').first().textContent())!);
    await page.locator('#cmd').press('Enter');
    await page.locator('#cmd').fill('ні');
    await page.locator('#cmd').press('Enter');
    await expect(page.locator('#out')).toContainText('<i class="own">код виходу: 0</i>');
    await expect(page.locator('#out')).toContainText('<i class="own">немає такої консольної навички: ні</i>');
    await expect(page.locator('.own')).toHaveCount(0);
});
