import { expect, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * The desktop /os opens on: a search box over the apps, windows large enough to work in, and a
 * taskbar that keeps every one of them in reach.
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
});
