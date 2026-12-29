import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { networkInterfaces } from 'node:os';
import { expect, type FrameLocator, type Locator, type Page, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * tk-os-model-connections-window: the server's owner connects model providers in a window of the OS. The provider is
 * played here, on an address of this machine that the site can reach, and the keys are made up.
 */
const KEY = 'made-up-key-of-a-browser-test';
const NEW_KEY = 'made-up-key-that-came-later';
const WRONG_KEY = 'made-up-key-nobody-gave';
const ANSWER = `The played provider says hello for the time ${Date.now()}.`; // the chat keeps what it said to an earlier run

let provider: Server;
let address = '';
/** What the provider was asked, and with which key. */
let asked: { path: string; key: string }[] = [];
/** Who asked it for all its models, and with which key. */
let listed: { path: string; key: string }[] = [];
/** The models it lists: names and titles. */
let has: Record<string, string> = {};
/** What its answers wait for. */
let ready: Promise<void> | null = null;
/** It answers whoever asks, with a key or without. */
let open = false;

/** From now on the provider thinks, until what this gives back is called. */
function think(): () => void {
    let answer = () => {};
    ready = new Promise((done) => { answer = done; });

    return () => { ready = null; answer(); };
}

test.beforeAll(async () => {
    provider = createServer(async (request, response) => {
        const path = request.url ?? '';
        const key = String(request.headers['x-goog-api-key'] ?? request.headers.authorization ?? '').replace('Bearer ', '');
        const lists = /\/models(\?|$)/.test(path);
        (lists ? listed : asked).push({ path, key });
        await ready;
        let body = '';
        for await (const part of request) body += part;
        const chat = path.startsWith('/v1/'); // as a service compatible with OpenAI does
        const chats = path === '/v1/chat/completions';
        const model = chats ? JSON.parse(body).model : /^\/models\/([^/:]+)/.exec(path)?.[1] ?? '';
        const [status, said] = !open && ![KEY, NEW_KEY].includes(key) ? [401, { error: { message: `API key not valid: ${key}` } }]
            : path.startsWith('/nowhere/') ? [404, { error: { message: 'no such page' } }]
            : lists && chat ? [200, { data: Object.keys(has).map((id) => ({ id })) }]
            : lists ? [200, { models: Object.entries(has).map(([id, displayName]) => ({ name: `models/${id}`, displayName, supportedGenerationMethods: ['generateContent'] })) }]
            : !['e2e-one', 'e2e-two'].includes(model) ? [404, { error: { message: 'no such model' } }]
            : chats ? [200, { choices: [{ message: { role: 'assistant', content: 'OK' }, finish_reason: 'stop' }] }]
            : path.endsWith(':generateContent') ? [200, { candidates: [{ content: { role: 'model', parts: [{ text: ANSWER }] }, finishReason: 'STOP' }] }]
            : [200, { name: `models/${model}` }];
        response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(said));
    });
    const here = Object.values(networkInterfaces()).flat().find((one) => one?.family === 'IPv4' && !one.internal)!.address;
    await new Promise<void>((done) => { provider.listen(0, here, done); });
    address = `http://${here}:${(provider.address() as AddressInfo).port}`;
});
test.afterAll(() => new Promise<void>((done) => { provider.close(() => done()); provider.closeAllConnections(); }));

// The connections are the server's own, one list for everybody: these cases take turns.
test.describe.configure({ mode: 'serial' });
test.beforeEach(async ({ page }) => {
    await signIn(page);
    await clear(page);
    asked = [];
    listed = [];
    has = { 'e2e-one': 'E2E One', 'e2e-two': 'E2E Two' };
    ready = null;
    open = false;
});
test.afterEach(({ page }) => clear(page));

type Shown = { id: string; revision: number; name: string; broken: boolean; key: string };

/** What the window would ask for itself. */
async function ask(page: Page, path: string, body: object): Promise<Shown[]> {
    return page.evaluate(async ([url, fields]) => {
        const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
        const answer = await fetch(url as string, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(fields) });
        const said = await answer.json();
        if (!answer.ok) throw new Error(`${answer.status} ${said.error}`);

        return said.connections;
    }, [`/os/app/providers/${path}`, body] as const);
}

type OfSettings = { name: string; title: string; address: string; models: string[]; inUse: boolean; said: string; replace: string };

/** What this machine's .env names is its own: here the window is told $settings instead, by the page and by every answer. */
async function settingsSay(page: Page, settings: OfSettings[]): Promise<void> {
    const told = (json: string) => {
        const said = JSON.parse(json);
        if ('connections' in said) expect(Array.isArray(said.settings)).toBe(true); // the site says them with each list
        return JSON.stringify('connections' in said ? { ...said, settings } : said).replace(/</g, '\\u003c');
    };
    await page.route(/\/os\/app\/providers(?=$|[/?])/, async (route) => {
        const response = await route.fetch();
        const body = await response.text();
        const isPage = (response.headers()['content-type'] ?? '').includes('html');
        await route.fulfill({ response, body: isPage ? body.replace(/(id="providers-data">)(.*?)(?=<\/script>)/s, (_, tag, json) => tag + told(json)) : told(body) });
    });
}

const connect = (page: Page, name: string): Promise<Shown[]> => ask(page, 'save', { name, provider: 'gemini', address, models: 'e2e-one', apiKey: KEY });

/** No connection of these cases is left, also not one of a run that was stopped half way. */
async function clear(page: Page): Promise<void> {
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const there: Shown[] = await page.locator('#providers-data').evaluate((data) => JSON.parse(data.textContent!).connections);
    for (const { id, revision } of there.filter(({ name }) => name.startsWith('E2E '))) await ask(page, 'act', { act: 'remove', id, revision });
}

const parts = (at: Page | FrameLocator) => ({
    note: at.locator('#note'),
    spoken: at.locator('#spoken'),
    add: at.getByRole('button', { name: 'Add a connection' }),
    cards: at.locator('#connections article'),
    ofSettings: at.locator('#settings article'),
    card: (name: string) => at.locator('#connections article', { has: at.getByRole('heading', { name, exact: true }) }),
    title: at.locator('#form-title'),
    kind: at.getByLabel('Provider', { exact: true }),
    name: at.getByLabel('Name', { exact: true }),
    key: at.getByLabel('API key', { exact: true }),
    models: at.getByLabel('Models', { exact: true }),
    said: at.locator('#model-hint'),
    rows: at.locator('#model-rows li'),
    row: (model: string) => at.locator('#model-rows li', { has: at.getByText(model, { exact: true }) }),
    find: at.getByLabel('Find a model'),
    again: at.getByRole('button', { name: 'Ask for the models' }),
    address: at.getByLabel('Address', { exact: true }),
    save: at.getByRole('button', { name: 'Check and save' }),
    cancel: at.getByRole('button', { name: 'Cancel' }),
    hint: (field: string) => at.locator(`#${field}-hint`),
});

/** The desktop with one window: this app's, opened from the launcher. */
async function openApp(page: Page): Promise<Locator> {
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Providers"]').first().click();
    const win = page.locator('#wm-layer .os-win');
    await expect(win).toHaveCount(1, { timeout: 10_000 });
    await expect(parts(win.frameLocator('iframe')).add).toBeVisible({ timeout: 15_000 });

    return win;
}

test('a provider is asked before a connection is stored, and its key is seen nowhere again', async ({ page }) => {
    await settingsSay(page, []);
    const answers: Promise<string>[] = [];
    page.on('response', (response) => { if (response.url().includes('/os/app/providers')) answers.push(response.text()); });
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, cards, card, title, kind, name, key, models, address: where, save, hint } = parts(at);
    await expect(at.getByText('Nothing is connected yet.')).toBeVisible();

    await add.click();
    await expect(title).toHaveText('New connection');
    await expect(kind).toBeFocused();
    await kind.selectOption({ label: 'Google Gemini' });
    await name.fill('E2E Main');
    await key.fill(WRONG_KEY);
    await models.fill('e2e-one\ne2e-three');
    await where.fill(`${address}/`);
    await save.click();
    await expect(hint('apiKey')).toHaveText('The provider does not accept this key.');
    await expect(key).toBeFocused();
    await expect(key).toHaveAttribute('aria-invalid', 'true');

    await key.fill(KEY);
    await expect(key).not.toHaveAttribute('aria-invalid');
    await save.click();
    await expect(hint('models')).toHaveText('The provider does not find “e2e-three”. Check its name and, if you gave one, the address.');
    await expect(cards).toHaveCount(0);

    await models.fill('e2e-one\ne2e-two');
    await save.click();
    await expect(note).toHaveText('“E2E Main” is connected.');
    await expect(key).toHaveValue(''); // nor is it left in the form that is put away
    await expect(card('E2E Main').locator('.tag')).toHaveText('In use');
    await expect(card('E2E Main')).toContainText(`Google Gemini · e2e-one, e2e-two · ${address}`);
    await expect(card('E2E Main')).toContainText(/The key was set .+ by .+\./);
    expect(asked.slice(-2)).toEqual([{ path: '/models/e2e-one', key: KEY }, { path: '/models/e2e-two', key: KEY }]);

    // Neither what the site answered nor what is on the page holds it, here and after the page is loaded again.
    await holdsNoKey(at);
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    await holdsNoKey(page);
    const said = await Promise.all(answers);
    expect(said.length).toBeGreaterThan(4);
    expect(said.filter((body) => body.includes(KEY) || body.includes(WRONG_KEY))).toEqual([]);
});

/** The list was empty while the assistant answered by a key of the server's settings, and its owner took it that nothing is connected. */
test('a provider of the server’s settings is listed, and a connection can take its place', async ({ page }) => {
    const gemini = { name: 'gemini', title: 'Google Gemini', address, models: ['e2e-one', 'e2e-two'], inUse: true, said: 'From the server’s settings.', replace: 'gemini' };
    const lacking = { name: 'acme', title: 'Acme AI', address: '', models: ['medium'], inUse: false, said: 'From the server’s settings. Not used: ACME_API_KEY is empty there.', replace: '' };
    await settingsSay(page, [gemini, lacking]);
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, cards, ofSettings, card, title, kind, name, key, models, address: where, save, cancel } = parts(at);
    await expect(ofSettings).toHaveCount(2);
    await expect(ofSettings.first()).toContainText('Google Gemini');
    await expect(ofSettings.first()).toContainText(`e2e-one, e2e-two · ${address}`);
    await expect(ofSettings.first()).toContainText('From the server’s settings.');
    await expect(ofSettings.locator('.tag')).toHaveText(['In use']);
    await expect(ofSettings.last().getByRole('button')).toHaveCount(0);
    await expect(cards).toHaveCount(0);
    await expect(at.getByText('Nothing is connected yet.')).toBeHidden();
    await expect(at.locator('#lead')).toBeVisible();

    const replace = ofSettings.first().getByRole('button', { name: 'Replace with my own' });
    await replace.click();
    await expect(title).toHaveText('New connection');
    await expect(kind).toHaveValue('gemini');
    await expect(models).toHaveValue('e2e-one\ne2e-two');
    await expect(where).toHaveValue(address);
    await expect(key).toBeFocused();
    await expect(key).toHaveValue('');
    await expect(at.locator('html')).not.toHaveAttribute('data-unsaved');
    await cancel.click();
    await expect(replace).toBeFocused();

    await replace.click();
    await name.fill('E2E Main');
    await key.fill(KEY);
    await settingsSay(page, [{ ...gemini, inUse: false, said: 'From the server’s settings. Not used: a connection answers instead.', replace: '' }]);
    await save.click();
    await expect(note).toHaveText('“E2E Main” is connected.');
    await expect(card('E2E Main').locator('.tag')).toHaveText('In use');
    await expect(ofSettings).toHaveText([/Not used: a connection answers instead\./]);
    await expect(ofSettings.locator('.tag')).toHaveCount(0);
    await expect(ofSettings.getByRole('button')).toHaveCount(0);
});

/** What the site leaves out of an address may be a key, and `…` in the field would be taken for a part of the address. */
test('an address that is not said whole is not put into the form', async ({ page }) => {
    await settingsSay(page, [{ name: 'gemini', title: 'Google Gemini', address: 'https://ai.example.com/…', models: ['e2e-one'], inUse: true, said: 'From the server’s settings.', replace: 'gemini' }]);
    const at = (await openApp(page)).frameLocator('iframe');
    const { ofSettings, models, address: where } = parts(at);
    await expect(ofSettings).toContainText('e2e-one · https://ai.example.com/…');
    await ofSettings.getByRole('button', { name: 'Replace with my own' }).click();
    await expect(models).toHaveValue('e2e-one');
    await expect(where).toHaveValue('');
});

/** What the site itself says of this machine's .env, whatever that is. */
test('of a provider of the settings the site says seven things, and a key is none of them', async ({ page }) => {
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const said: OfSettings[] = await page.locator('#providers-data').evaluate((data) => JSON.parse(data.textContent!).settings);

    await expect(parts(page).ofSettings).toHaveCount(said.length);
    for (const one of said) expect(Object.keys(one).sort()).toEqual(['address', 'inUse', 'models', 'name', 'replace', 'said', 'title']);
});

/** Its card and its form say that there is a key and since when, and that is all there is of it. */
async function holdsNoKey(at: Page | FrameLocator): Promise<void> {
    const { card, key, hint, rows, cancel } = parts(at);
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(key).toHaveValue('');
    await expect(rows).toHaveCount(2); // the list it was asked for with that key has come
    await expect(hint('apiKey')).toHaveText(/^The key was set .+ Leave this empty to keep it\.$/);
    expect(await at.locator('html').evaluate((html, secret) => html.outerHTML.includes(secret), KEY)).toBe(false);
    await cancel.click();
}

test('a new key that is refused leaves the old one at work', async ({ page }) => {
    await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { note, spoken, card, key, save, hint, cancel } = parts(page);
    const main = card('E2E Main');

    await main.getByRole('button', { name: 'Change the key' }).click();
    await expect(key).toBeFocused();
    await key.fill(WRONG_KEY);
    await save.click();
    await expect(hint('apiKey')).toHaveText('The provider does not accept this key.');
    await cancel.click();
    await main.getByRole('button', { name: 'Check' }).click();
    const good = 'The provider accepts the key and knows the models. Whether the account has credit left, a check does not always show.';
    await expect(main.locator('.hint')).toHaveText(good);
    await expect(spoken).toHaveText(good);
    await expect(main.getByRole('button', { name: 'Check' })).toBeFocused();
    expect(asked.at(-1)).toEqual({ path: '/models/e2e-one', key: KEY });

    await main.getByRole('button', { name: 'Change the key' }).click();
    await key.fill(NEW_KEY);
    await save.click();
    await expect(note).toHaveText('“E2E Main” works with the new key.');
    asked = [];
    await main.getByRole('button', { name: 'Check' }).click();
    await expect(main.locator('.hint')).toHaveText(good);
    expect(asked).toEqual([{ path: '/models/e2e-one', key: NEW_KEY }]);

    // Another address is somebody else's: it is not sent the key that was given for this one.
    asked = [];
    await main.getByRole('button', { name: 'Edit' }).click();
    await parts(page).address.fill(`${address}/elsewhere`);
    await expect(hint('apiKey')).toHaveText('For another provider or address the key has to be given again.');
    await save.click();
    await expect(hint('apiKey')).toHaveText('The stored key was given for another provider or address, and is sent nowhere else. Paste the key for this one.');
    expect(asked).toEqual([]);
});

/** Its owner had to know the names by heart, and took the one in grey for the only one there is. */
test('the models of a provider are chosen from its own list, and one that is not there is typed', async ({ page }) => {
    const answers: Promise<string>[] = [];
    page.on('response', (response) => { if (response.url().includes('/os/app/providers')) answers.push(response.text()); });
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, card, kind, name, key, models, address: where, save, cancel, hint, said, rows, row, find } = parts(at);
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await expect(said).toHaveText('Once the key is entered, the provider’s models are shown here to choose from.');
    await expect(hint('models')).toHaveText(/ Empty: gemini-\S+ is used\.$/);
    await expect(models).not.toHaveAttribute('placeholder', /./); // the grey name is not there to be taken for the list
    await where.fill(address);
    await name.fill('E2E Main');
    expect(listed).toEqual([]);
    await key.fill(KEY);
    await key.press('Tab');

    await expect(said).toHaveText('Mark the models to use. The provider has 2.');
    expect(listed).toEqual([{ path: '/models?pageSize=1000', key: KEY }]);
    await expect(rows).toHaveText(['E2E Onee2e-oneMain', 'E2E Twoe2e-twoMain']);
    await expect(find).toBeHidden(); // two are seen at once
    await expect(rows.getByRole('radio')).toHaveCount(0); // none is marked, so none is the main one
    await row('E2E Two').getByRole('checkbox').check();
    await row('E2E One').getByRole('checkbox').check();
    await expect(models).toHaveValue('e2e-two\ne2e-one');
    await expect(row('E2E Two').getByRole('radio', { name: 'Main: E2E Two', exact: true })).toBeChecked(); // read out alone, it says of which
    await row('E2E One').getByRole('radio', { name: 'Main' }).check();
    await expect(models).toHaveValue('e2e-one\ne2e-two');
    await expect(row('E2E Two').getByRole('radio', { name: 'Main' })).not.toBeChecked();
    await expect(at.getByLabel('The chat').locator('option')).toHaveText(['The main one: e2e-one', 'e2e-one', 'e2e-two']);

    // What is typed is what counts: the list follows it.
    await models.fill('e2e-of-my-own\ne2e-two');
    await expect(row('E2E One').getByRole('checkbox')).not.toBeChecked();
    await expect(row('E2E Two').getByRole('checkbox')).toBeChecked();
    await expect(row('E2E Two').getByRole('radio', { name: 'Main' })).not.toBeChecked();
    await row('E2E Two').getByRole('checkbox').uncheck();
    await expect(models).toHaveValue('e2e-of-my-own');
    await models.fill('');
    await row('E2E One').getByRole('checkbox').check();
    await save.click();
    await expect(note).toHaveText('“E2E Main” is connected.');
    await expect(card('E2E Main')).toContainText(`Google Gemini · e2e-one · ${address}`);
    await expect(rows).toHaveCount(0); // nothing of it is left behind

    // One that is stored is asked about with the key it has, which nobody has to paste again.
    listed = [];
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(row('E2E One').getByRole('checkbox')).toBeChecked();
    await expect(row('E2E Two').getByRole('checkbox')).not.toBeChecked();
    expect(listed).toEqual([{ path: '/models?pageSize=1000', key: KEY }]);
    // Not at another address: that one never got it.
    await where.fill('https://elsewhere.example.com');
    await expect(rows).toHaveCount(0);
    await expect(said).toHaveText('Once the key is entered, the provider’s models are shown here to choose from.');
    await where.press('Tab');
    expect(listed).toHaveLength(1);
    await cancel.click();
    await holdsNoKey(at);
    const all = await Promise.all(answers);
    expect(all.filter((body) => body.includes('"models":[{"name":"e2e-one"'))).toHaveLength(3); // the form was opened three times
    expect(all.filter((body) => body.includes(KEY))).toEqual([]);
});

test('where no list comes the form says why, and a model is typed', async ({ page }) => {
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, kind, name, key, models, address: where, save, said, rows, again } = parts(at);
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await name.fill('E2E Main');
    await where.fill(address);
    await key.fill(WRONG_KEY);
    await key.press('Tab');
    await expect(said).toHaveText('There is no list of models. The provider does not accept this key. Names can be typed below.');
    await expect(rows).toHaveCount(0);
    await expect(models).toBeEditable();

    // What was said of one key is not left to stand beside another.
    await key.fill(KEY);
    await expect(said).toHaveText('');
    has = {};
    await key.press('Tab');
    await expect(said).toHaveText('The provider names no models. Type their names below.');
    has = { 'e2e-one': '<b>One</b>' };
    await again.press('Enter');
    await expect(rows).toHaveText(['<b>One</b>e2e-oneMain']); // its words are text
    await expect(again).toBeHidden();
    await expect(rows.getByRole('checkbox')).toBeFocused(); // whoever pressed the button is not left nowhere when it goes

    // A server that has no such page, as some that are compatible with OpenAI.
    await kind.selectOption({ label: 'OpenAI-compatible' });
    await where.fill(`${address}/nowhere`);
    await again.click();
    await expect(said).toHaveText('This provider gives no list of its models. Type their names below.');
    await expect(again).toBeFocused(); // it stays, and so does who pressed it
    await expect(rows).toHaveCount(0);
    await where.fill(`${address}/v1`);
    await models.fill('e2e-one');
    await save.click();
    await expect(note).toHaveText('“E2E Main” is connected.');
});

/** Nothing was pressed: the key of one provider is not another's to see, nor that of a server whose address is still being typed. */
test('a key goes by itself only to the provider and the address it was typed for', async ({ page }) => {
    await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const sent: { provider: string; address: string; apiKey: string }[] = [];
    page.on('request', (request) => { if (request.url().endsWith('/providers/models')) sent.push(request.postDataJSON()); });
    const { add, kind, key, models, address: where, cancel, said, rows, again, spoken } = parts(page);
    const other = 'The key was typed for another provider or address, so it was not sent to this one. If it is for this one too, press “Ask for the models”.';
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await where.fill(address);
    await key.fill(KEY);
    await key.press('Tab');
    await expect(rows).toHaveCount(2);
    expect(sent).toHaveLength(1);

    await kind.selectOption({ label: 'Anthropic Claude' });
    await expect(said).toHaveText(other);
    await expect(spoken).toHaveText(other);
    await kind.press('Tab');
    for (const [what, back] of [['End', KEY], ['x', `${KEY}x`], ['Backspace', KEY], ['Backspace', KEY.slice(0, -1)], ['ControlOrMeta+a', KEY.slice(0, -1)], ['Delete', ''], ['ControlOrMeta+z', KEY.slice(0, -1)]]) {
        await key.press(what); // mended, taken out and brought back, it is the same key
        await expect(key).toHaveValue(back);
    }
    await key.press('Tab');
    await expect(said).toHaveText(other);
    await kind.selectOption({ label: 'Google Gemini' }); // back where it was typed: it is asked again
    await expect(said).toHaveText(/^There is no list of models\. The provider does not accept this key\./);
    await key.fill(KEY);
    await key.press('Tab');
    await expect(rows).toHaveCount(2);
    await where.fill(`${address}/v1`);
    await where.press('Tab');
    await expect(said).toHaveText(other);
    await expect(rows).toHaveCount(0);
    expect(sent.map((one) => [one.provider, one.address, one.apiKey])).toEqual([KEY, KEY.slice(0, -1), KEY].map((one) => ['gemini', address, one]));

    // Pressed, it is meant: also when the same is asked once more.
    await kind.selectOption({ label: 'OpenAI-compatible' });
    await again.click();
    await expect(rows).toHaveCount(2);
    await kind.selectOption({ label: 'Google Gemini' });
    await kind.selectOption({ label: 'OpenAI-compatible' });
    await expect(rows).toHaveCount(2);
    expect(sent.slice(3).map((one) => [one.provider, one.address, one.apiKey])).toEqual(Array(2).fill(['openai_compatible', `${address}/v1`, KEY]));

    // Another key, typed for the place that stands there now, is asked with at once.
    await where.fill(address);
    await key.fill(WRONG_KEY);
    await key.press('Tab');
    await expect(said).toHaveText(/^There is no list of models\./);
    expect(sent.slice(5).map((one) => [one.address, one.apiKey])).toEqual([[address, WRONG_KEY]]);

    // A service that may need no key is not asked before it is known whether there is one, and can be.
    await key.fill('');
    await expect(said).toHaveText('');
    await expect(again).toBeVisible();
    await models.fill('');
    await cancel.click();
});

test('a list that is asked for a connection that changed meanwhile says so, and a refused name that is taken out is said no more', async ({ page }) => {
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const [{ id, revision }] = (await connect(page, 'E2E Main')).filter((one) => one.name === 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    await ask(page, 'save', { id, revision, name: 'E2E Renamed', provider: 'gemini', address, models: 'e2e-two', apiKey: '' });
    const { note, card, models, save, hint, said, rows, row, again, title } = parts(page);
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(page.locator('#form-hint')).toHaveText(`This connection was changed meanwhile. It is now: E2E Renamed · Google Gemini · e2e-two · ${address}. Save again to put what stands here in its place.`);
    await expect(title).toHaveText('Edit “E2E Renamed”');
    await expect(said).toHaveText('');
    await again.click();
    await expect(rows).toHaveCount(2);

    has = { 'e2e-one': 'E2E One', 'e2e-three': 'E2E Three' };
    await page.locator('#address').fill(`${address}/`);
    await page.locator('#address').press('Tab');
    await row('E2E Three').getByRole('checkbox').check();
    await save.click();
    await expect(hint('models')).toHaveText(/^The provider does not find “e2e-three”/);
    await expect(models).toHaveAttribute('aria-invalid', 'true');
    await row('E2E Three').getByRole('checkbox').uncheck();
    await expect(models).not.toHaveAttribute('aria-invalid');
    await expect(hint('models')).toHaveText(/^Names, one to a line/);
    await save.click();
    await expect(note).toHaveText('“E2E Main” is saved.');
});

test('a change from elsewhere that comes to light while the form is saved is not saved over without a word', async ({ page }) => {
    await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { card, save, cancel, hint, said } = parts(page);
    const now = await page.locator('#providers-data').evaluate((data) => JSON.parse(data.textContent!).connections);
    const theirs = now.map((one: Shown) => ({ ...one, revision: one.revision + 1 }));
    let tell = () => {};
    let refuse = () => {};
    const [changed, refused] = [new Promise<void>((done) => { tell = done; }), new Promise<void>((done) => { refuse = done; })];
    const revisions: number[] = [];
    await page.route('**/os/app/providers/models', async (route) => { await changed; await route.fulfill({ status: 409, json: { error: 'It was changed.', connections: theirs, settings: [] } }); });
    await page.route('**/os/app/providers/save', async (route) => { revisions.push(route.request().postDataJSON().revision); await refused; await route.fulfill({ status: 422, json: { error: 'Too many.', errors: { models: ['Too many.'] } } }); });
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(said).toHaveText('Asking the provider for its models…');
    await save.click();
    tell();
    await expect(said).toHaveText('');
    refuse();
    await expect(hint('models')).toHaveText('Too many.');
    await save.click();
    await expect.poll(() => revisions).toHaveLength(2);
    expect(revisions[1]).toBe(revisions[0]); // the site is still told which one was seen, and says that it is not there any more
    await expect(save).toBeEnabled();
    await cancel.click();
});

test('a list that comes late is nobody’s, and a long one is looked through', async ({ page }) => {
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { add, kind, key, models, address: where, cancel, title, said, rows, find } = parts(page);
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await where.fill(address);
    const late = think();
    await key.fill(KEY);
    await key.press('Tab');
    await expect(said).toHaveText('Asking the provider for its models…');
    await expect.poll(() => listed).toHaveLength(1);
    await models.fill('e2e-typed'); // it holds nobody up
    const came = page.waitForResponse('**/os/app/providers/models');
    await kind.selectOption({ label: 'Anthropic Claude' });
    await key.fill('');
    late();
    await (await came).finished();
    await expect(said).toHaveText('Once the key is entered, the provider’s models are shown here to choose from.');
    await expect(rows).toHaveCount(0);

    has = Object.fromEntries(Array.from({ length: 30 }, (_, i) => [`e2e-${i}`, i % 10 ? '' : `Round ${i}`]));
    await kind.selectOption({ label: 'Google Gemini' });
    await key.fill(KEY);
    await key.press('Tab');
    await expect(said).toHaveText('Mark the models to use. The provider has 30.');
    await find.fill('ROUND');
    await expect(rows.filter({ visible: true })).toHaveText(['Round 0e2e-0Main', 'Round 10e2e-10Main', 'Round 20e2e-20Main']);
    await find.press('Enter'); // it looks for a model, and saves nothing
    await expect(title).toBeVisible();
    expect(asked).toEqual([]);
    await rows.filter({ visible: true }).nth(1).getByRole('checkbox').check();
    await find.fill('nothing like it');
    await expect(page.getByText('No model has that in its name.')).toBeVisible();
    await expect(models).toHaveValue('e2e-typed\ne2e-10');
    await key.fill('');
    await cancel.click();
});

test('what comes for a form that was left does not put an older list over the one that is shown', async ({ page }) => {
    await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { card, cards, cancel, title } = parts(page);
    const there = await cards.count();
    let answer = () => {};
    const late = new Promise<void>((done) => { answer = done; });
    await page.route('**/os/app/providers/models', async (route) => { await late; await route.fulfill({ status: 404, json: { error: 'It is gone.', connections: [], settings: [] } }); });
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(title).toHaveText('Edit “E2E Main”');
    await cancel.click();
    const came = page.waitForResponse('**/os/app/providers/models');
    answer();
    await (await came).finished();
    await page.evaluate(() => new Promise((done) => setTimeout(done))); // and has been read
    await expect(cards).toHaveCount(there);
    await expect(card('E2E Main')).toBeVisible();
});

test('one of two is chosen, and removing one says what is used after it', async ({ page }) => {
    await settingsSay(page, [{ name: 'acme', title: 'Acme AI', address: '', models: [], inUse: false, said: 'From the server’s settings. Not used: ACME_API_KEY is empty there.', replace: 'gemini' }]);
    await connect(page, 'E2E Main');
    await connect(page, 'E2E Second');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { note, cards, ofSettings, card } = parts(page);
    await expect(cards.getByRole('heading')).toHaveText(['E2E Main', 'E2E Second']);

    await card('E2E Second').getByRole('button', { name: 'Use' }).click();
    await expect(cards.getByRole('heading')).toHaveText(['E2E Second', 'E2E Main']);
    await expect(cards.locator('.tag')).toHaveCount(1);
    await expect(card('E2E Second').locator('.tag')).toHaveText('In use');
    await expect(card('E2E Second').locator('.hint')).toHaveText('“E2E Second” is in use now.');
    await expect(card('E2E Second').getByRole('button', { name: 'Check' })).toBeFocused();

    await card('E2E Second').getByRole('button', { name: 'Remove' }).click();
    await expect(card('E2E Second')).toContainText('Remove “E2E Second” together with its key? After that “E2E Main” is used.');
    await expect(card('E2E Second').locator('.hint')).toBeHidden();
    await card('E2E Second').getByRole('button', { name: 'Keep' }).click();
    await expect(cards).toHaveCount(2);
    await card('E2E Second').getByRole('button', { name: 'Remove' }).click();
    await card('E2E Second').getByRole('button', { name: 'Remove' }).click();
    await expect(note).toHaveText('“E2E Second” is removed.');
    await expect(cards.getByRole('heading')).toHaveText(['E2E Main']);

    await card('E2E Main').getByRole('button', { name: 'Remove' }).click();
    await expect(card('E2E Main')).toContainText('After that the models named in the server’s settings are asked, if there are any.');
    await card('E2E Main').getByRole('button', { name: 'Remove' }).click();
    await expect(page.getByText('Nothing is connected yet.')).toBeVisible(); // what the settings name lacks its key
    await expect(ofSettings).toHaveCount(1);
});

test('a service that may need no key is connected without one, and with one when it asks', async ({ page }) => {
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, card, kind, name, key, models, address: where, save, hint } = parts(at);
    open = true;
    await add.click();
    await kind.selectOption({ label: 'OpenAI-compatible' });
    await expect(key).toBeVisible();
    await expect(hint('apiKey')).toHaveText('It is checked with the provider, stored encrypted and never shown again. Leave this empty if the service asks for none.');
    // It has no model and no address of its own to be left with.
    await expect(hint('models')).toHaveText('Names, one to a line; the first is the main one.');
    await expect(hint('address')).toHaveText('The address this provider answers at.');
    await expect(where).toHaveAttribute('placeholder', 'https://ai.example.com/v1');
    await name.fill('E2E Own');
    await models.fill('e2e-one');
    await where.fill(`${address}/v1`);
    await save.click();

    await expect(note).toHaveText('“E2E Own” is connected.');
    expect(asked).toEqual([{ path: '/v1/chat/completions', key: '' }]);
    const own = card('E2E Own');
    await expect(own.getByText('Works without a key.')).toBeVisible();
    await expect(own.getByRole('button', { name: 'Change the key' })).toHaveCount(0);

    // Now it asks for one: that is said where the key goes, and nothing is lost.
    open = false;
    asked = [];
    await own.getByRole('button', { name: 'Edit' }).click();
    await expect(hint('apiKey')).toHaveText('Works without a key.');
    await models.fill('e2e-one\ne2e-two');
    await save.click();
    await expect(hint('apiKey')).toHaveText('Paste the provider’s API key.');
    await expect(key).toBeFocused();
    await key.fill(KEY);
    await save.click();
    await expect(note).toHaveText('“E2E Own” works with the new key.');
    expect(asked.map((one) => one.key)).toEqual(['', KEY, KEY]);
    await expect(own.getByText(/^The key was set /)).toBeVisible();

    // From then on it is one to change or to keep; for another address it is given again, or left out.
    await own.getByRole('button', { name: 'Change the key' }).click();
    await expect(hint('apiKey')).toHaveText(/^The key was set .* Leave this empty to keep it\.$/);
    await where.fill('https://elsewhere.example.com/v1');
    await expect(hint('apiKey')).toHaveText('For another provider or address the key has to be given again. Leave this empty if the service asks for none.');
    // An Ollama server takes none, so its form has no field to say it in, and what was typed there before goes nowhere.
    await key.fill(NEW_KEY);
    await kind.selectOption({ label: 'Ollama' });
    await expect(key).toBeHidden();
    await expect(hint('models')).toHaveText(/^Names, one to a line; the first is the main one\. Empty: \S+ is used\.$/);
    await where.fill(address);
    await models.fill('e2e-one');
    const sent = page.waitForRequest(/\/os\/app\/providers\/save$/);
    await save.click();
    expect((await sent).postDataJSON().apiKey).toBe('');
    await expect(hint('address')).toHaveText('A key is asked for at this address, and a connection of this kind has none.');
    await expect(where).toBeFocused();
});

test('a form that is late keeps what was typed and says what there is now', async ({ page }) => {
    const [main] = await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { note, spoken, cards, card, title, name, key, save, hint } = parts(page);
    const said = page.locator('#form-hint');

    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await name.fill('E2E Mine');
    await key.fill(NEW_KEY);
    // Refused for a reason that is no change of the connection, it says that reason and nothing of a change.
    await page.route('**/os/app/providers/save', (route) => route.fulfill({ status: 429, json: {} }), { times: 1 });
    await save.click();
    await expect(said).toHaveText('Too many requests in a short time. Try again later.');
    await expect(title).toHaveText('Edit “E2E Main”');

    await ask(page, 'save', { id: main.id, revision: main.revision, name: 'E2E Theirs', provider: 'gemini', address, models: 'e2e-two', apiKey: '', routes: { chat: 'e2e-two' } });
    await save.click();
    const now = `This connection was changed meanwhile. It is now: E2E Theirs · Google Gemini · e2e-two · ${address} · The chat: e2e-two. Save again to put what stands here in its place.`;
    await expect(said).toHaveText(now);
    await expect(spoken).toHaveText(now);
    await expect(title).toHaveText('Edit “E2E Theirs”');
    await expect(name).toHaveValue('E2E Mine');
    await expect(key).toHaveValue(NEW_KEY);
    await expect(save).toBeFocused();
    await save.click();
    await expect(note).toHaveText('“E2E Mine” works with the new key.');
    await expect(cards.getByRole('heading')).toHaveText(['E2E Mine']);
    await expect(card('E2E Mine')).toContainText(`Google Gemini · e2e-one · ${address}`);

    // One that is gone is added anew, with the key that has to be given then.
    await card('E2E Mine').getByRole('button', { name: 'Edit' }).click();
    await name.fill('E2E Again');
    const [mine] = await ask(page, 'act', { act: 'check', id: main.id });
    await ask(page, 'act', { act: 'remove', id: mine.id, revision: mine.revision });
    await save.click();
    await expect(said).toHaveText('This connection was removed meanwhile. Save again to add it anew.');
    await expect(title).toHaveText('New connection');
    await expect(hint('apiKey')).toHaveText('It is checked with the provider, stored encrypted and never shown again.');
    await key.fill(KEY);
    await save.click();
    await expect(note).toHaveText('“E2E Again” is connected.');

    // Nor is one put to use that is not what its card shows.
    const [, second] = await connect(page, 'E2E Second');
    await page.reload({ waitUntil: 'load' });
    await ask(page, 'save', { id: second.id, revision: second.revision, name: 'E2E Other', provider: 'gemini', address, models: 'e2e-two', apiKey: '' });
    await card('E2E Second').getByRole('button', { name: 'Use' }).click();
    await expect(card('E2E Other').locator('.hint')).toHaveText('This connection was changed meanwhile, so nothing was done. The list shows what it is now.');
    await expect(cards.getByRole('heading')).toHaveText(['E2E Again', 'E2E Other']);
});

test('while the provider is asked nothing else can be pressed, and what it says is read out', async ({ page }) => {
    await settingsSay(page, []);
    await connect(page, 'E2E Main');
    await connect(page, 'E2E Second');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const { note, spoken, card, key } = parts(page);
    const stopped = (part: string) => page.locator(`${part} button:visible`).evaluateAll((all) => all.map((one) => (one as HTMLButtonElement).disabled));

    let answer = think();
    await card('E2E Second').getByRole('button', { name: 'Check' }).click();
    await expect(page.locator('#connections .hint').filter({ hasText: 'Asking the provider…' })).toHaveCount(1);
    await expect(spoken).toHaveText('Asking the provider…');
    expect(await stopped('#providers-list')).toEqual(Array(10).fill(true));
    answer();
    await expect(spoken).toHaveText(/^The provider accepts the key/);
    expect(await stopped('#providers-list')).toEqual(Array(10).fill(false));

    answer = think();
    await card('E2E Second').getByRole('button', { name: 'Change the key' }).click();
    await expect(spoken).toHaveText('');
    await key.fill(NEW_KEY);
    await page.keyboard.press('Enter');
    await expect(page.locator('#form-hint')).toHaveText('Asking the provider…');
    await expect(spoken).toHaveText('Asking the provider…');
    expect(await stopped('#connection-form')).toEqual(Array(3).fill(true)); // the one that asks for the models too
    await expect(page.locator('#connection-form')).toHaveJSProperty('inert', true);
    answer();
    await expect(note).toHaveText('“E2E Second” works with the new key.');
    await expect(spoken).toHaveText('“E2E Second” works with the new key.');
    await card('E2E Second').getByRole('button', { name: 'Edit' }).click();
    expect(await stopped('#connection-form')).toEqual([false, false]);
    await expect(page.locator('#connection-form')).toHaveJSProperty('inert', false);
});

test('a key that does not open is asked for, not offered to be kept', async ({ page }) => {
    const [main] = await connect(page, 'E2E Main');
    const lost = 'The stored key cannot be read: the server’s secret has changed. Paste the key again.';
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    const answer = { status: 422, json: { error: lost, errors: { apiKey: [lost] }, connections: [{ ...main, broken: true, key: lost }] } };
    await page.route('**/os/app/providers/act', (route) => route.fulfill(answer), { times: 1 });
    const { card, hint, key, address: where } = parts(page);
    await card('E2E Main').getByRole('button', { name: 'Check' }).click();
    await expect(card('E2E Main').locator('.fact.bad')).toHaveText(lost);
    await card('E2E Main').getByRole('button', { name: 'Change the key' }).click();
    await expect(hint('apiKey')).toHaveText(lost);
    await where.fill(`${address}/elsewhere`);
    await expect(hint('apiKey')).toHaveText('For another provider or address the key has to be given again.');

    // The secret may as well change while the form is open, which offers to keep the key until then.
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    await page.route('**/os/app/providers/save', (route) => route.fulfill(answer), { times: 1 });
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(hint('apiKey')).toHaveText(/ Leave this empty to keep it\.$/);
    await page.getByRole('button', { name: 'Check and save' }).click();
    await expect(hint('apiKey')).toHaveText(lost);
    await expect(key).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#form-hint')).toHaveText('');
    await key.fill(NEW_KEY);
    await expect(key).not.toHaveAttribute('aria-invalid');
    await expect(hint('apiKey')).toHaveText(lost);
});

test('a task that has a model in .env is said to be served by that one until another is chosen', async ({ page }) => {
    // What the server says of a set LLM_ROUTE_CHAT, before the page's script reads it.
    await page.addInitScript(() => document.addEventListener('readystatechange', () => {
        const data = document.readyState === 'interactive' && document.querySelector('#providers-data');
        if (!data) return;
        const said = JSON.parse(data.textContent!) as { tasks: { route: string; setting: string }[] };
        for (const task of said.tasks) task.setting = task.route === 'chat' ? 'LLM_ROUTE_CHAT' : '';
        data.textContent = JSON.stringify(said);
    }));
    const at = (await openApp(page)).frameLocator('iframe');
    const { add, kind, models } = parts(at);
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await models.fill('e2e-one\ne2e-two');
    const first = (task: string) => at.getByLabel(task).locator('option').first();
    await expect(first('The chat')).toHaveText('As LLM_ROUTE_CHAT says');
    await expect(first('Adding what was said to the workspace')).toHaveText('The main one: e2e-one');
});

test('a task whose model the project names itself says so, and what a task is called changes nothing', async ({ page }) => {
    // What the server says of an application's own rule for the chat, before the page's script reads it.
    await page.addInitScript(() => document.addEventListener('readystatechange', () => {
        const data = document.readyState === 'interactive' && document.querySelector('#providers-data');
        if (!data) return;
        const said = JSON.parse(data.textContent!) as { tasks: { route: string; title: string; setting: string; decided: boolean }[] };
        for (const task of said.tasks) task.decided = task.route === 'chat';
        for (const [route, title] of [['__proto__', 'An odd one'], ['constructor', 'The other odd one']]) said.tasks.push({ route, title, setting: '', decided: false });
        data.textContent = JSON.stringify(said);
    }));
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, card, kind, name, key, models, address: where, save } = parts(at);
    const chat = at.getByLabel('The chat');
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await name.fill('E2E Main');
    await key.fill(KEY);
    await where.fill(address);
    await models.fill('e2e-one\ne2e-two');
    const theirs = 'The project itself names the model for this task now, so a choice here is not used.';
    await expect(chat).toHaveAccessibleDescription(theirs);
    await expect(at.getByText(theirs, { exact: true })).toHaveClass('hint'); // once, and no error
    await chat.selectOption('e2e-two');
    await at.getByLabel('An odd one').selectOption('e2e-two');
    await at.getByLabel('Adding what was said to the workspace').selectOption('e2e-two');
    const sent = page.waitForRequest('**/os/app/providers/save');
    await save.click();
    const { routes } = JSON.parse((await sent).postData()!) as { routes: Record<string, string> };
    expect(Object.entries(routes).filter(([, model]) => model !== '').map(([route]) => route).sort()).toEqual(['__proto__', 'chat', 'workspace']);

    // It is kept for the day the rule goes, and is not shown as what serves the task.
    await expect(note).toHaveText('“E2E Main” is connected.');
    const facts = card('E2E Main').locator('.fact');
    await expect(facts.filter({ hasText: 'e2e-two' })).toHaveText([/^Google Gemini · e2e-one, e2e-two · /, 'Adding what was said to the workspace: e2e-two']);
    await expect(card('E2E Main')).not.toContainText('odd one');
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(chat).toHaveValue('e2e-two');
    await expect(at.getByLabel('The other odd one')).toHaveValue('');
});

test('a task gets a model of its own, and one that is not in the list any more is told of', async ({ page }) => {
    const at = (await openApp(page)).frameLocator('iframe');
    const { note, add, card, kind, name, key, models, address: where, save, title } = parts(at);
    const tasks = at.locator('#tasks');
    const chat = at.getByLabel('The chat');
    const html = at.locator('html');

    // With one model there is nothing to choose.
    await add.click();
    await kind.selectOption({ label: 'Google Gemini' });
    await name.fill('E2E Main');
    await key.fill(KEY);
    await where.fill(address);
    await models.fill('e2e-one\n e2e-one');
    await expect(tasks).toBeHidden();
    await models.fill('e2e-one\ne2e-two');
    await expect(tasks).toBeVisible();
    await expect(chat).toHaveValue('');
    expect(await chat.locator('option').allTextContents()).toEqual(['The main one: e2e-one', 'e2e-one', 'e2e-two']);
    await chat.selectOption('e2e-two');
    await save.click();
    await expect(note).toHaveText('“E2E Main” is connected.');
    await expect(card('E2E Main')).toContainText('The chat: e2e-two');

    // What is chosen in a form that is put away is not chosen.
    const edit = card('E2E Main').getByRole('button', { name: 'Edit' });
    await edit.click();
    await chat.selectOption('e2e-one');
    await at.getByRole('button', { name: 'Cancel' }).click();
    await add.click();
    await expect(chat).toHaveValue('');
    await at.getByRole('button', { name: 'Cancel' }).click();

    // The one it has leaves the list: it is still shown, told of, and not stored.
    await edit.click();
    await expect(title).toHaveText('Edit “E2E Main”');
    await expect(chat).toHaveValue('e2e-two');
    await expect(html).not.toHaveAttribute('data-unsaved');
    await chat.selectOption('e2e-one');
    await expect(html).toHaveAttribute('data-unsaved');
    await chat.selectOption('e2e-two');
    await expect(html).not.toHaveAttribute('data-unsaved');
    await models.fill('e2e-one');
    const lost = '“e2e-two” is not among the models above any more. Choose another one, or put it back.';
    await expect(chat).toHaveValue('e2e-two');
    await expect(chat).toHaveAttribute('aria-invalid', 'true');
    await expect(chat).toHaveAccessibleDescription(lost);
    asked = [];
    await save.click();
    await expect(at.locator('#form-hint')).toHaveText('“e2e-two” is chosen for a task and is not among the models of this connection.');
    await expect(chat).toBeFocused();
    expect(asked).toEqual([]);
    await chat.selectOption('');
    await expect(tasks).toBeHidden(); // one model again
    await save.click();
    await expect(note).toHaveText('“E2E Main” is saved.');
    await expect(card('E2E Main')).not.toContainText('The chat:');
});

test('a half filled form is asked about, and one left empty is not', async ({ page }) => {
    const win = await openApp(page);
    const { add, name, title, cancel } = parts(win.frameLocator('iframe'));
    const question = page.locator('dialog.os-question');
    await add.click();
    await name.fill('E2E Half');
    await win.locator('[data-act="dlg-close"]').click();
    await expect(question).toContainText('Close without saving?');
    await question.getByRole('button', { name: 'Stay' }).click();
    await expect(name).toHaveValue('E2E Half');

    await cancel.click();
    await add.click();
    await expect(title).toHaveText('New connection');
    await expect(name).toHaveValue('');
    await win.locator('[data-act="dlg-close"]').click();
    await expect(win).toHaveCount(0);
    await expect(question).toHaveCount(0);
});

test('the assistant answers through the connection in use', async ({ page }) => {
    // By the model the chat has of its own; what is asked by no name goes to the main one.
    await ask(page, 'save', { name: 'E2E Main', provider: 'gemini', address, models: 'e2e-one\ne2e-two', apiKey: KEY, routes: { chat: 'e2e-two' } });
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(2_100); // every worker knows of it by now
    asked = [];
    await page.locator('#intent-input').fill('Say hello, please.');
    await page.keyboard.press('Enter');
    await expect(page.getByText(ANSWER).last()).toBeVisible({ timeout: 20_000 });
    expect(asked.filter(({ path }) => path.endsWith(':generateContent')).map(({ path, key }) => `${path} ${key}`)).toContain(`/models/e2e-two:generateContent ${KEY}`);
});

test('nothing hangs over the edge of a phone', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 640 });
    await settingsSay(page, [{ name: 'acme', title: 'An OpenAI-compatible service', address: 'https://a-long-name-of-a-server.example.test/openai/v1', models: ['a-model-with-a-long-name-'.repeat(4)], inUse: true, said: 'From the server’s settings.', replace: 'openai_compatible' }]);
    await connect(page, 'E2E Main');
    await page.goto('/os/app/providers', { waitUntil: 'load' });
    has = { 'e2e-one': 'E2E One', ['a-model-with-a-long-name-'.repeat(4)]: '' };
    const { card, name, models, save, rows } = parts(page);
    const over = () => page.evaluate(() => [...document.querySelectorAll('.os-window *')].filter((el) => el.getBoundingClientRect().right > innerWidth + 1).map((el) => el.outerHTML.slice(0, 80)));
    await expect(card('E2E Main').getByRole('button', { name: 'Remove' })).toBeVisible();
    expect(await over()).toEqual([]);
    await card('E2E Main').getByRole('button', { name: 'Remove' }).click();
    expect(await over()).toEqual([]);
    await card('E2E Main').getByRole('button', { name: 'Keep' }).click();
    await card('E2E Main').getByRole('button', { name: 'Edit' }).click();
    await expect(name).toBeVisible();
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(1).getByText('a-model-with-a-long-name-', { exact: false })).toBeVisible();
    expect(await over()).toEqual([]);
    await models.fill(`e2e-one\n${'a-model-with-a-long-name-'.repeat(4)}`);
    await page.getByLabel('The chat').selectOption({ index: 2 });
    await expect(save).toBeInViewport();
    expect(await over()).toEqual([]);
});
