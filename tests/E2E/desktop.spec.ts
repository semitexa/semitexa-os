import { expect, test } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, openLauncher, signIn } from './support/shell';

/** The three modes of the desktop. Without an assistant there is Focus alone: shell-without-assistant.spec.ts. */
test('it opens in the chat, where one can type at once, with Focus and Chill beside it', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await assistantIsOff(page), 'this site has no assistant');
    const modes = page.locator('.os-modebtn');
    const here = page.locator('.os-modebtn.active');
    await expect(here).toHaveAttribute('data-mode', 'ambient');
    expect(await modes.evaluateAll((tabs) => tabs.map((tab) => (tab as HTMLElement).dataset.mode))).toEqual(['ambient', 'focus', 'chill']);
    await expect(page.locator('#intent-input')).toBeFocused();

    // The apps are in Focus. Whoever opens the OS anew is in the chat again, also when it was about to
    // load itself again in Chill, for another language, and somebody declined.
    await page.evaluate(() => history.replaceState({ mode: 'chill', spoke: 'another language' }, ''));
    await modes.nth(1).click();
    await expect(page.locator('#launcher-input')).toBeFocused();
    await modes.nth(0).click();
    await expect(page.locator('#intent-input')).toBeFocused();
    await modes.nth(1).click();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(here).toHaveAttribute('data-mode', 'ambient');
});

test('the web apps are in Focus whichever way one comes there', async ({ page }) => {
    await signIn(page);
    await page.route('**/os/webapps', (route) => route.fulfill({
        status: 200, contentType: 'application/json', body: JSON.stringify({ apps: [{ id: 'e2e-web', name: 'A site', host: 'site.test', icon: 'globe' }] }),
    }));
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await page.evaluate(() => JSON.parse(document.getElementById('os-boot')?.textContent || '{}').features?.webApps !== true), 'semitexa/webapps is not installed here');
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.locator('.os-topbar__clock').click(); // it opens the Calendar, and Focus with it
    await expect(page.locator('#wm-layer .os-win')).toBeVisible({ timeout: 10_000 });
    await expect(page.locator('.os-launcher-default [data-act="open-webapp"][data-id="e2e-web"]')).toBeVisible();
    await closeKeptWindows(page);
});

test('what is typed in the chat goes on where it was when the conversation arrives behind it', async ({ page }) => {
    await signIn(page);
    await page.addInitScript(() => localStorage.setItem('semitexa_os_chatdock', 'open')); // Focus has a chat beside it too
    let arrives: () => void = () => {};
    const late = new Promise<void>((done) => { arrives = done; });
    await page.route('**/os/conversation', async (route) => {
        await late;
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ turns: [{ role: 'assistant', text: 'Said meanwhile.', meta: {} }], count: 1 }) });
    });
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await assistantIsOff(page), 'this site has no assistant');
    const input = page.locator('#intent-input');
    await expect(input).toBeFocused();
    await page.keyboard.type('helo');
    await page.keyboard.press('ArrowLeft');
    arrives();
    await expect(page.locator('.os-msg'), 'the screen is drawn again').toHaveText('Said meanwhile.');
    await page.keyboard.type('l');
    await expect(input).toHaveValue('hello');

    // Not into another mode, where the shell goes by itself for a window that opens there: a phone's keyboard would lie over it.
    await page.locator('.os-modebtn[data-mode="chill"]').evaluate((tab: HTMLElement) => tab.click());
    await expect(page.locator('.os-chatdock #intent-input')).toHaveValue('hello');
    await expect(input).not.toBeFocused();
});

test.describe('on a touch screen', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('neither the chat it opens in nor Focus throws the keyboard up', async ({ page }) => {
        await signIn(page);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        test.skip(await assistantIsOff(page), 'this site has no assistant');
        const input = page.locator('#intent-input');
        await expect(input).toBeVisible();
        await expect(input).not.toBeFocused();
        await input.tap();
        await expect(input).toBeFocused();
        await page.locator('.os-modebtn[data-mode="focus"]').tap();
        await expect(page.locator('#launcher-input')).toBeVisible();
        await expect(page.locator('#launcher-input')).not.toBeFocused();
    });
});

/**
 * Focus: a search box over the apps, windows large enough to work in, and a taskbar that keeps
 * every one of them in reach.
 */
test('the search finds an app by its name first, and Enter opens it in a window to work in', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    const tile = page.locator('.os-launcher-default [data-act="open-dialog"]').first();
    const icon = await tile.locator('.os-appicon__sym').boundingBox();
    expect(icon?.width, 'a large icon').toBeGreaterThanOrEqual(72);

    // The last app of the list, by its name's first letters.
    const last = page.locator('.os-launcher-default [data-skill="Users"] .os-appicon__label').first();
    const name = (await last.innerText()).trim();
    await page.locator('#launcher-input').fill(name.slice(0, 3));
    await expect(page.locator('.os-launch-tile:visible').first().locator('.os-appicon__label')).toHaveText(name);
    await page.locator('#launcher-input').press('Enter');

    const win = page.locator('#wm-layer .os-win');
    await expect(win).toHaveCount(1, { timeout: 10_000 });
    await expect(win).toHaveClass(/focused/);
    await page.waitForTimeout(400); // the opening animation scales it
    const box = await win.boundingBox();
    expect(box?.width).toBeGreaterThanOrEqual(1000);
    expect(box?.height).toBeGreaterThanOrEqual(680);

    // Minimized, it is still in the taskbar, and comes back from there.
    const task = page.locator('.os-taskbar .os-task');
    await expect(task).toHaveText(name);
    await win.locator('[data-act="dlg-min"]').click();
    await expect(win).toBeHidden();
    await task.click();
    await expect(win).toBeVisible();

    // Maximized, it covers neither the topbar nor the taskbar.
    await win.locator('.os-win__bar').dblclick({ position: { x: 200, y: 20 } });
    await expect(win).toHaveClass(/max/);
    const bar = await page.locator('.os-taskbar').boundingBox();
    const top = await page.locator('.os-topbar').boundingBox();
    await expect.poll(async () => (await win.boundingBox())?.y).toBe((top?.y ?? 0) + (top?.height ?? 0));
    const max = await win.boundingBox();
    expect((max?.y ?? 0) + (max?.height ?? 0)).toBeLessThanOrEqual((bar?.y ?? 0) + 1);

    await win.locator('[data-act="dlg-close"]').click();
    await expect(page.locator('.os-taskbar')).toHaveCount(0);
});

test('on a phone a window is the whole screen between the bars', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth), 'nothing scrolls sideways').toBeLessThanOrEqual(390);

    await page.locator('.os-launcher-default [data-skill="Settings"]').first().click();
    const win = page.locator('#wm-layer .os-win');
    await expect(win).toHaveCount(1, { timeout: 10_000 });
    await expect.poll(async () => (await win.boundingBox())?.width).toBe(390);

    // A place and a size taken on a wide screen do not reach the phone, and are there again after it.
    await page.setViewportSize({ width: 1280, height: 844 });
    const bar = (await win.locator('.os-win__bar').boundingBox())!;
    await page.mouse.move(bar.x + 200, bar.y + 20);
    await page.mouse.down();
    await page.mouse.move(bar.x + 290, bar.y + 50, { steps: 4 });
    await page.mouse.up();
    const moved = (await win.boundingBox())!;
    const grip = (await win.locator('.os-win__rs[data-dir="ne"]').boundingBox())!;
    await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
    await page.mouse.down();
    await page.mouse.move(grip.x - 112, grip.y + 88, { steps: 4 });
    await page.mouse.up();
    const wide = (await win.boundingBox())!;
    expect(wide.x).toBeGreaterThan(bar.x);
    expect(wide.width).toBeLessThan(moved.width - 60);
    expect(wide.height).toBeLessThan(moved.height - 40);
    await page.setViewportSize({ width: 390, height: 844 });
    const whole = await page.locator('#wm-layer').boundingBox();
    await expect.poll(() => win.boundingBox()).toEqual(whole);
    await page.mouse.move(100, whole!.y + 20);
    await page.mouse.down();
    await page.mouse.move(200, whole!.y + 120, { steps: 4 });
    await page.mouse.up();
    expect(await win.boundingBox()).toEqual(whole);
    await page.setViewportSize({ width: 1280, height: 844 });
    await expect.poll(() => win.boundingBox()).toEqual(wide);

    // Narrowed while the button is held, on the bar and then on an edge: the rest of that move changes nothing.
    for (const from of [{ x: wide.x + 200, y: wide.y + 20 }, { x: wide.x + wide.width - 1, y: wide.y + 200 }]) {
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(() => win.boundingBox()).toEqual(whole);
        await page.mouse.move(150, 300, { steps: 4 });
        await page.mouse.up();
        expect(await win.boundingBox()).toEqual(whole);
        await page.setViewportSize({ width: 1280, height: 844 });
        await expect.poll(() => win.boundingBox()).toEqual(wide);
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await win.locator('[data-act="dlg-close"]').click();
    await expect(win).toHaveCount(0);
});

test('a page inside a window wears the mode and the theme of the shell, and changes with them', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    // A site's theme, as OsThemeCss writes it into the head of the shell.
    await page.evaluate(() => {
        document.getElementById('os-theme')?.remove();
        const theme = document.createElement('style');
        theme.id = 'os-theme';
        theme.textContent = ':root{--accent:#aa3300;--os-win-body:#102030}:root[data-skin-mode="light"]{--accent:#aa3300;--os-win-body:#fff0e0}';
        document.head.appendChild(theme);
    });
    await page.locator('.os-launcher-default [data-skill="Settings"]').first().click();
    const win = page.locator('#wm-layer .os-win');
    await expect(win).toHaveCount(1, { timeout: 10_000 });
    const inside = win.frameLocator('iframe').locator('body');

    await page.locator('[data-act="theme-mode"][data-mode="light"]').click();
    await expect(inside).toHaveCSS('background-color', 'rgb(255, 240, 224)');
    await page.locator('[data-act="theme-mode"][data-mode="dark"]').click();
    await expect(inside).toHaveCSS('background-color', 'rgb(16, 32, 48)');
    await expect(win.frameLocator('iframe').locator('#save')).toHaveCSS('background-color', 'rgb(170, 51, 0)');

    await win.locator('[data-act="dlg-close"]').click();
    await expect(win).toHaveCount(0);

    // tk-os-prompts-asks-for-the-theme-twice: this one asked the server for the mode as well, every four seconds.
    const asked: string[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/os/preferences') && request.method() === 'GET' && request.frame() !== page.mainFrame()) asked.push(request.frame().url());
    });
    await page.locator('.os-launcher-default [data-skill="Prompts"]').first().click();
    await expect(inside).toHaveCSS('background-color', 'rgb(16, 32, 48)');
    await page.locator('[data-act="theme-mode"][data-mode="light"]').click();
    await expect(inside).toHaveCSS('background-color', 'rgb(255, 240, 224)');
    await page.waitForTimeout(4500);
    expect(asked).toEqual([]);
    await win.locator('[data-act="dlg-close"]').click();
    await expect(win).toHaveCount(0);
});
