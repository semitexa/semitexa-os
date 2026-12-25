import { expect, type FrameLocator, type Locator, type Page, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * tk-os-window-holds-a-data-grid: what fills a window keeps its top and its bottom in place while the
 * middle scrolls, and a window that holds changes nobody saved asks before it closes.
 *
 * The order demo (src/modules/OsWindowsDemo) has one page in two windows: the main one, as any app that
 * declares none, and `quick`, declared with #[AppWindow]: it does not ask, and has no Reset and Cancel.
 */
const DEMO = '/os/app/order-demo';
type Edges = { top: number; bottom: number };

const edges = (part: Locator): Promise<Edges> => part.evaluate((el) => {
    const { top, bottom } = el.getBoundingClientRect();

    return { top: Math.round(top), bottom: Math.round(bottom) };
});
const pageScrolls = (page: Page): Promise<boolean> => page.evaluate(() => {
    const main = document.querySelector('.os-window')!;

    return [document.scrollingElement!, main].some((el) => el.scrollHeight > el.clientHeight);
});
/** The parts of the order's form. */
const order = (at: Page | FrameLocator) => {
    const form = at.locator('[data-ui-form-aggregate]').first();
    const buttons = form.locator('[data-ui-form-submit-row] button:visible');

    return {
        form,
        title: form.locator('[ui-zone="top"]'),
        fields: form.locator('[data-ui-form-fields]'),
        row: form.locator('[data-ui-form-submit-row]'),
        customer: form.locator('input[name="customer"]'),
        note: form.locator('textarea[name="note"]'),
        buttons,
        button: (text: string) => buttons.filter({ hasText: text }),
    };
};

test.describe('what fills a window', () => {
    test.use({ viewport: { width: 900, height: 480 } });
    test.beforeEach(({ page }) => signIn(page));

    test('a table stands between its filters and its pages', async ({ page }) => {
        await page.goto('/os/app/users', { waitUntil: 'load' });
        const grid = page.locator('[data-ui-grid-v2][data-ui-grid-v2-state="ready"]');
        await expect(grid).toBeVisible({ timeout: 15_000 });
        const heading = await edges(page.locator('h1'));
        const filters = await edges(grid.locator('[data-ui-grid-form]'));
        const rows = await edges(grid.locator('[data-ui-grid-table-wrap]'));
        const pages = await edges(grid.locator('[data-ui-grid-foot]'));
        expect(filters.top).toBeGreaterThan(heading.bottom);
        expect(rows.top).toBe(filters.bottom);
        expect(pages.top).toBe(rows.bottom);
        expect(pages.bottom).toBe(480);
        expect(await pageScrolls(page)).toBe(false);
        expect(await grid.evaluate((el) => el.getBoundingClientRect().width)).toBe(900);
    });

    test('a form stands between its title and its buttons', async ({ page }) => {
        await page.goto(DEMO, { waitUntil: 'load' });
        const { title, fields, row, note, buttons } = order(page);
        await expect(buttons).toHaveText(['Reset', 'Cancel', 'Save order']);
        const before = [await edges(title), await edges(row)];
        expect(before[1].bottom).toBe(480);
        expect(await fields.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(true);

        await fields.evaluate((el) => { el.scrollTop = el.scrollHeight; });
        expect([await edges(title), await edges(row)]).toEqual(before);
        expect((await edges(note)).bottom).toBeLessThanOrEqual(before[1].top);
        expect(await pageScrolls(page)).toBe(false);
    });

    test('a window has the buttons its app declares', async ({ page }) => {
        await page.goto(`${DEMO}?window=quick`, { waitUntil: 'load' });
        await expect(order(page).button('Save order')).toBeVisible();
        await expect(order(page).buttons).toHaveText(['Save order']);
        await expect(page.locator('html')).not.toHaveAttribute('data-asks-unsaved');

        // A name nobody declared is the main window.
        await page.goto(`${DEMO}?window=other`, { waitUntil: 'load' });
        await expect(order(page).buttons).toHaveText(['Reset', 'Cancel', 'Save order']);
        await expect(page.locator('html')).toHaveAttribute('data-asks-unsaved', '');
    });

    test('beside more than a heading a form is a part of a page that scrolls', async ({ page }) => {
        await page.goto(`${DEMO}?with=lines`, { waitUntil: 'load' });
        const { fields, row, button } = order(page);
        await expect(button('Save order')).toBeVisible();
        expect((await edges(row)).bottom).toBeGreaterThan(480);
        expect(await fields.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(false);
        expect(await pageScrolls(page)).toBe(true);
        // As it stood before windows had zones: room around it, and its own button only.
        expect(await page.locator('.os-window').evaluate((el) => el.getBoundingClientRect().left)).toBeGreaterThan(8);
        await expect(order(page).buttons).toHaveText(['Save order']);
    });

    test('a top and a bottom of the page itself stay as well', async ({ page }) => {
        await page.setViewportSize({ width: 900, height: 620 }); // room for the form between them
        await page.goto(`${DEMO}?with=bars`, { waitUntil: 'load' });
        const { title, fields, row, buttons } = order(page);
        const top = await edges(page.locator('.os-window > [ui-zones] > [ui-zone="top"]'));
        const bottom = await edges(page.locator('.os-window > [ui-zones] > [ui-zone="bottom"]'));
        expect(top.top).toBe(0);
        expect(bottom.bottom).toBe(620);
        await expect(page.locator('.os-window > [ui-zones] > [ui-zone="top"]')).toHaveCSS('padding', '12px 16px');
        expect((await edges(title)).top).toBeGreaterThanOrEqual(top.bottom);
        expect((await edges(row)).bottom).toBe(bottom.top);
        expect(await fields.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(true);
        await expect(buttons).toHaveText(['Reset', 'Cancel', 'Save order']);
        expect(await pageScrolls(page)).toBe(false);
    });
});

test.describe('unsaved changes', () => {
    const windows = (page: Page) => page.locator('#wm-layer .os-win');
    const cross = (win: Locator) => win.locator('[data-act="dlg-close"]');
    const question = (page: Page) => page.locator('dialog.os-question');

    /** The desktop with one window: this app's. */
    async function openApp(page: Page, name: string): Promise<Locator> {
        await signIn(page);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        await closeKeptWindows(page);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await openLauncher(page);
        await page.locator(`.os-launcher-default [data-act="open-dialog"][data-skill="${name}"]`).first().click();
        await expect(windows(page)).toHaveCount(1, { timeout: 10_000 });

        return windows(page).first();
    }

    async function openDemo(page: Page): Promise<Locator> {
        const win = await openApp(page, 'Order demo');
        await expect(order(win.frameLocator('iframe')).customer).toBeVisible({ timeout: 15_000 });

        return win;
    }

    /** What `link` in a window opens beside those there are. */
    async function openFrom(page: Page, from: Locator, link: string): Promise<Locator> {
        const before = await windows(page).evaluateAll((all) => all.map((win) => (win as HTMLElement).dataset.id));
        await from.frameLocator('iframe').getByRole('link', { name: link }).click();
        const opened = page.locator(`#wm-layer .os-win${before.map((id) => `:not([data-id="${id}"])`).join('')}`);
        await expect(opened).toHaveCount(1, { timeout: 10_000 });
        await expect(order(opened.frameLocator('iframe')).customer).toBeVisible({ timeout: 15_000 });

        return opened;
    }

    test('the cross and Cancel ask first, and staying keeps what was typed', async ({ page }) => {
        const win = await openDemo(page);
        const { customer, button, form } = order(win.frameLocator('iframe'));
        await customer.fill('Ada');
        await expect(form).toHaveAttribute('data-ui-form-dirty', '');

        for (const [way, stay] of [[cross(win), 'Enter'], [button('Cancel'), 'Escape']] as const) {
            await way.click();
            await expect(question(page)).toContainText('Close without saving?');
            await expect(question(page).getByRole('listitem')).toHaveText(['Order demo']);
            await expect(question(page).getByRole('button', { name: 'Stay' })).toBeFocused();
            await expect(question(page)).toHaveCSS('width', '440px');
            await page.keyboard.press(stay);
            await expect(question(page)).toHaveCount(0);
            await expect(customer).toHaveValue('Ada');
        }

        await button('Cancel').click();
        await question(page).getByRole('button', { name: 'Close without saving' }).click();
        await expect(windows(page)).toHaveCount(0);
    });

    test('a window that holds nothing unsaved closes at once', async ({ page }) => {
        const win = await openDemo(page);
        const { customer, button, form } = order(win.frameLocator('iframe'));
        await customer.fill('Ada');
        await button('Save order').click();
        await expect(form).toHaveAttribute('ui-state', 'valid');
        await cross(win).click();
        await expect(windows(page)).toHaveCount(0);
        await expect(question(page)).toHaveCount(0);
    });

    test('a window with a page of another site closes at once, and by its cross alone', async ({ page }) => {
        const win = await openDemo(page);
        let closes = 0;
        page.on('request', (request) => { if (request.url().endsWith('/os/dialog/close')) closes++; });
        await win.locator('iframe').evaluate((frame: HTMLIFrameElement) => new Promise<void>((done) => {
            window.addEventListener('message', ({ data }) => { if (data?.type === 'os:close-dialog') done(); });
            frame.src = 'data:text/html,<script>parent.postMessage({ type: "os:close-dialog" }, "*")</script>';
        }));
        await cross(win).click();
        await expect(windows(page)).toHaveCount(0);
        await expect(question(page)).toHaveCount(0);
        expect(closes).toBe(1);
    });

    test('two windows of one app over one page: one asks, the other closes at once', async ({ page }) => {
        const main = await openDemo(page);
        const quick = await openFrom(page, main, 'Quick order');
        await expect(quick.locator('.os-win__title')).toHaveText('Quick order');
        await expect(order(quick.frameLocator('iframe')).buttons).toHaveText(['Save order']);
        await expect(order(main.frameLocator('iframe')).buttons).toHaveText(['Reset', 'Cancel', 'Save order']);
        for (const win of [main, quick]) await order(win.frameLocator('iframe')).customer.fill('Ada');

        await cross(quick).click();
        await expect(windows(page)).toHaveCount(1);
        await expect(question(page)).toHaveCount(0);

        await cross(main).click();
        await expect(question(page)).toBeVisible();
        await expect(windows(page)).toHaveCount(1);
    });

    test('closing a list asks about the records opened from it, whatever window they were opened by', async ({ page }) => {
        const list = await openDemo(page);
        const quick = await openFrom(page, list, 'Quick order');
        const record = await openFrom(page, quick, 'Order 8');
        const { customer } = order(record.frameLocator('iframe'));
        await customer.fill('Grace');
        // The others stand over the cross of the list: it comes to the front by its button in the bar below.
        const closeTheList = async () => {
            await page.locator(`.os-task[data-id="${await list.getAttribute('data-id')}"]`).click();
            await expect(list).toHaveClass(/focused/);
            await cross(list).click();
            await expect(question(page).getByRole('listitem')).toHaveText(['Order 8 <Ada & Co>']);
        };

        for (const [act, stands] of [['dlg-min', /^os-win focused$/], ['dlg-max', /^os-win (focused max|max focused)$/]] as const) {
            await record.locator(`[data-act="${act}"]`).click();
            await closeTheList();
            await question(page).getByRole('button', { name: 'Stay' }).click();
            await expect(record, 'the one with the text is in front').toHaveClass(stands);
            await expect(customer).toBeVisible();
            await expect(customer).toHaveValue('Grace');
            await expect(windows(page)).toHaveCount(3);
        }

        await closeTheList();
        await question(page).getByRole('button', { name: 'Close without saving' }).click();
        await expect(windows(page)).toHaveCount(0);
    });

    test('a note asks while its words could not be saved, or could not be sent by a page that closes', async ({ page }) => {
        // No save reaches the server.
        let answer = { status: 502, json: { ok: false } };
        let arrive = Promise.resolve();
        let saves = 0;
        await page.route('**/os/notes', async (route) => { saves++; await arrive; await route.fulfill(answer); });
        const win = await openApp(page, 'Notes');
        const root = win.frameLocator('iframe').locator('html');
        const unsaved = win.frameLocator('iframe').locator('html[data-unsaved]');
        const note = win.frameLocator('iframe').locator('#n');
        await expect(note).toBeVisible({ timeout: 15_000 });
        await note.fill('Milk');
        await expect(root).toHaveAttribute('data-unsaved', '');
        await cross(win).click();
        await expect(question(page).getByRole('listitem')).toHaveText(['Notes']);
        await question(page).getByRole('button', { name: 'Stay' }).click();
        await expect(note).toHaveValue('Milk');
        // It goes again by itself.
        answer = { status: 200, json: { ok: true } };
        await expect(root).not.toHaveAttribute('data-unsaved', { timeout: 10_000 });

        // The last save of a page that closes may carry some 60 KB, and a Cyrillic letter is two bytes.
        let come = () => {};
        arrive = new Promise((done) => { come = done; });
        saves = 0;
        await note.fill('я'.repeat(29_000));
        expect(await unsaved.count()).toBe(0);
        await expect.poll(() => saves).toBe(1);
        expect(await unsaved.count(), 'on its way').toBe(0);
        await note.fill('я'.repeat(30_000));
        expect(await unsaved.count(), 'at once').toBe(1);
        come();
        await expect(root).not.toHaveAttribute('data-unsaved');

        // Put back to what is saved while another text is on its way: that one may be what the server ends with.
        arrive = new Promise((done) => { come = done; });
        saves = 0;
        await note.fill('Milk');
        await expect.poll(() => saves).toBe(1);
        await note.fill('Milk and honey');
        expect(await unsaved.count(), 'a short one can still be sent').toBe(0);
        await note.fill('я'.repeat(30_000));
        expect(await unsaved.count(), 'put back').toBe(1);
        come();
        await expect(root).not.toHaveAttribute('data-unsaved');
        expect(saves).toBe(2);

        // Put back just before the word comes that it is saved: what was typed in between goes to the server after it.
        arrive = new Promise((done) => { come = done; });
        saves = 0;
        await note.fill('я'.repeat(30_001));
        await expect.poll(() => saves).toBe(1);
        await note.fill('Milk');
        await page.waitForTimeout(700); // it is the next one to be saved
        await note.fill('я'.repeat(30_001));
        const first = come;
        arrive = new Promise((done) => { come = done; });
        first();
        await expect.poll(() => saves).toBe(2);
        expect(await unsaved.count(), 'another text goes over it').toBe(1);
        come();
        await expect(root).not.toHaveAttribute('data-unsaved');
        expect(saves).toBe(3);

        // Hidden, and shown again before the server has answered: what goes then ends with the page all the same when
        // it is too long. A shorter one comes without the page, and leaves no room for another as long beside it.
        const hideAndShow = () => root.evaluate(() => { window.dispatchEvent(new Event('pagehide')); document.dispatchEvent(new Event('visibilitychange')); });
        arrive = new Promise((done) => { come = done; });
        saves = 0;
        await note.fill('x'.repeat(60_000));
        await hideAndShow();
        await expect.poll(() => saves).toBe(1);
        expect(await unsaved.count(), 'ends with the page').toBe(1);
        come();
        await expect(root).not.toHaveAttribute('data-unsaved');
        arrive = new Promise((done) => { come = done; });
        saves = 0;
        await note.fill('x'.repeat(40_000));
        await hideAndShow();
        await expect.poll(() => saves).toBe(1);
        expect(await unsaved.count(), 'on its way without the page').toBe(0);
        await note.fill('x'.repeat(40_001));
        expect(await unsaved.count(), 'no room').toBe(1);
        await note.fill('Milk');
        expect(await unsaved.count(), 'room').toBe(0);
        await note.fill('x'.repeat(40_001));
        come();
        await expect(root).not.toHaveAttribute('data-unsaved');
        await expect.poll(() => saves).toBe(2);
        await note.fill('x'.repeat(40_002));
        expect(await unsaved.count(), 'room again').toBe(0);
        await expect.poll(() => saves).toBe(3);
        await cross(win).click();
        await expect(windows(page)).toHaveCount(0);
        await expect(question(page)).toHaveCount(0);
    });

    test('a window on its way out takes nothing more, and one the server keeps does again', async ({ page }) => {
        const list = await openDemo(page);
        const record = await openFrom(page, list, 'Order 8');
        const { customer } = order(record.frameLocator('iframe'));
        const answers: Array<() => void> = [];
        // The list of the windows open, asked for after each answer, may be slow.
        let listed = Promise.resolve();
        await page.route('**/os/dialogs', async (route) => { await listed; await route.continue(); });
        await page.route('**/os/dialog/close', async (route) => {
            const first = answers.length === 0;
            await new Promise<void>((done) => { answers.push(done); });
            await (first ? route.fulfill({ status: 500, json: { ok: false } }) : route.continue());
        });
        // As somebody does who saw nothing happen: types on, then clicks into the field and types again.
        const type = async (text: string) => {
            await page.keyboard.type(text);
            const { x, y } = (await customer.boundingBox())!;
            await page.mouse.click(x + 8, y + 8);
            await page.keyboard.type(text);
        };
        const close = () => order(list.frameLocator('iframe')).button('Cancel').evaluate((el: HTMLElement) => el.click());

        await customer.click();
        await close();
        await expect.poll(() => answers.length).toBe(1);
        await type('Ada');
        await expect(customer).toHaveValue('');
        let come = () => {};
        listed = new Promise((done) => { come = done; });
        answers[0]();
        await expect(record).toHaveJSProperty('inert', false);
        await customer.click();
        await page.keyboard.type('Ada');
        await expect(customer).toHaveValue('Ada');
        come();

        await close();
        await question(page).getByRole('button', { name: 'Close without saving' }).click();
        await expect.poll(() => answers.length).toBe(2);
        await type('Lin');
        await expect(customer).toHaveValue('Ada');
        answers[1]();
        await expect(windows(page)).toHaveCount(0);
    });

    test('one that comes while the window that asked for it is closing takes nothing either', async ({ page }) => {
        const list = await openDemo(page);
        const held: Array<() => void> = [];
        for (const step of ['open', 'close']) {
            await page.route(`**/os/dialog/${step}`, async (route) => {
                await new Promise<void>((done) => { held.push(done); });
                await route.continue();
            });
        }
        await list.frameLocator('iframe').getByRole('link', { name: 'Order 8' }).click();
        await expect.poll(() => held.length).toBe(1);
        await order(list.frameLocator('iframe')).button('Cancel').click();
        await expect.poll(() => held.length).toBe(2);

        held[0]();
        await expect(windows(page)).toHaveCount(2, { timeout: 10_000 });
        const record = windows(page).nth(1);
        const { customer } = order(record.frameLocator('iframe'));
        await expect(record.locator('.os-win__title')).toHaveText('Order 8 <Ada & Co>', { timeout: 15_000 });
        const { x, y } = (await customer.boundingBox())!;
        await page.mouse.click(x + 8, y + 8);
        await page.keyboard.type('Ada');
        await expect(record).toHaveJSProperty('inert', true);
        await expect(customer).toHaveValue('');
        held[1]();
        await expect(windows(page)).toHaveCount(0);
    });

    test('in a window of its own the browser asks', async ({ page }) => {
        await signIn(page);
        const asked: string[] = [];
        page.on('dialog', async (dialog) => { asked.push(dialog.type()); await dialog.dismiss(); });
        await page.goto('/os/app/users', { waitUntil: 'load' });
        for (const [address, expected] of [[`${DEMO}?window=quick`, []], [DEMO, ['beforeunload']]] as const) {
            await page.goto(address, { waitUntil: 'load' });
            await order(page).customer.fill('Ada');
            await expect(order(page).form).toHaveAttribute('data-ui-form-dirty', '');
            await page.evaluate(() => { window.location.href = '/os/app/users'; });
            if (expected.length === 0) await page.waitForURL('**/os/app/users');
            else await expect.poll(() => asked).toEqual(expected);
        }
        await expect(order(page).customer).toHaveValue('Ada');
    });

    test('Cancel in a window of its own closes it, or goes back', async ({ page, context }) => {
        await signIn(page);
        await page.goto('/os/app/users', { waitUntil: 'load' });
        const open = async () => {
            const [opened] = await Promise.all([context.waitForEvent('page'), page.evaluate((demo) => { window.open(demo, '_blank'); }, DEMO)]);

            return opened;
        };
        const opened = await open();
        await order(opened).button('Cancel').click();
        await expect.poll(() => opened.isClosed()).toBe(true);

        // Over unsaved changes the browser asks, once, and the page of somebody who stays goes nowhere.
        await page.goto(DEMO, { waitUntil: 'load' });
        for (const own of [await open(), page]) {
            let asked = 0;
            own.on('dialog', async (dialog) => { asked++; await dialog.dismiss(); });
            await order(own).customer.fill('Ada');
            await order(own).button('Cancel').click();
            await expect.poll(() => asked).toBe(1);
            await own.evaluate(() => new Promise((done) => { setTimeout(done, 400); })); // it goes back after 200
            expect(asked).toBe(1);
            await expect(order(own).customer).toHaveValue('Ada');
        }
        await order(page).customer.fill('');
        await order(page).button('Cancel').click();
        await page.waitForURL('**/os/app/users');
    });
});
