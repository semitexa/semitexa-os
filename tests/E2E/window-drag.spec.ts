import { expect, test } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * bug-os-window-stops-below-the-search-row: a window dragged up stopped over
 * the launcher's search row, as if that were the top of the screen (the window
 * layer began 112px down). It now goes up to the topbar, and its bar, the
 * handle, is still under the pointer there.
 */
test('a window drags up past the search row to the topbar', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });

    const search = await page.locator('.os-launcher__bar').boundingBox();
    const topbar = await page.locator('.os-topbar').boundingBox();
    const bar = await win.locator('.os-win__bar').boundingBox();
    expect(search && topbar && bar, 'the search row, the topbar and the window bar are on screen').toBeTruthy();
    if (!search || !topbar || !bar) return;

    const x = bar.x + bar.width / 2;
    await page.mouse.move(x, bar.y + bar.height / 2);
    await page.mouse.down();
    await page.mouse.move(x, 0, { steps: 12 });
    await page.mouse.up();

    const after = await win.boundingBox();
    expect(after).not.toBeNull();
    if (!after) return;
    expect(Math.round(after.y), 'the window reaches the topbar').toBe(Math.round(topbar.y + topbar.height));
    expect(after.y, 'and stands above the search row').toBeLessThan(search.y);
    await page.locator('.os-win__bar').first().hover({ position: { x: 40, y: 10 } });
});

/**
 * idea-os-window-placement-and-off-screen: a window dragged past the right or bottom edge went
 * out of view with no way back but a reload. Its bar now stays inside, also when the browser
 * window gets smaller afterwards.
 */
test('a window dragged past the right and bottom edges keeps its bar on screen', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    const bar = win.locator('.os-win__bar');
    const start = await bar.boundingBox();
    expect(start, 'the window bar is on screen').not.toBeNull();
    if (!start) return;

    await page.mouse.move(start.x + 40, start.y + start.height / 2);
    await page.mouse.down();
    await page.mouse.move(1279 + 600, 799 + 600, { steps: 16 });
    await page.mouse.up();

    const inside = async (width: number, height: number, what: string): Promise<void> => {
        const box = await bar.boundingBox();
        expect(box, what).not.toBeNull();
        if (!box) return;
        // The window stops with 120px inside; its bar starts 1px in, after the frame's border.
        expect(Math.abs(box.x - (width - 120)), what + ': 120px of it stay on screen (at ' + box.x + ')').toBeLessThanOrEqual(2);
        expect(box.y + box.height, what + ': its bottom is on screen').toBeLessThanOrEqual(height);
    };
    await inside(1280, 800, 'dragged out');

    await page.setViewportSize({ width: 900, height: 560 });
    await expect.poll(async () => (await bar.boundingBox())?.y ?? 9999, { message: 'brought back after the browser shrank' }).toBeLessThanOrEqual(560 - 30);
    await inside(900, 560, 'after the browser shrank');
});

/**
 * idea-os-window-placement-and-off-screen: a new window opened at a fixed 90,142, so on a
 * 1024x640 screen it was cut off below while a third of the screen above stood empty. It now
 * opens centred and whole.
 */
test('a new window opens centred and whole on a short screen', async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 640 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    await page.waitForTimeout(300); // the opening animation scales the box
    const box = await win.boundingBox();
    const layer = await page.locator('#wm-layer').boundingBox();
    expect(box && layer, 'the window and its layer are measured').toBeTruthy();
    if (!box || !layer) return;

    expect(box.y, 'it starts inside the layer').toBeGreaterThanOrEqual(layer.y);
    expect(box.y + box.height, 'and ends inside it').toBeLessThanOrEqual(layer.y + layer.height + 1);
    expect(Math.abs(box.x + box.width / 2 - (layer.x + layer.width / 2)), 'centred across').toBeLessThan(40);
    expect(Math.abs(box.y + box.height / 2 - (layer.y + layer.height / 2)), 'centred down').toBeLessThan(40);
});

/**
 * Review, os#71: a window kept minimized across a reload has no position yet and, hidden,
 * measures 0 by 0. Placed then, it landed half off a short screen once restored. It is now
 * placed when it is first shown, and whole.
 */
test('a window minimized across a reload opens whole when restored', async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 640 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    const id = await win.getAttribute('data-id');
    await win.locator('[data-act="dlg-min"]').click();
    await expect(win).toBeHidden();

    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    await page.locator('[data-act="task-click"][data-id="' + id + '"]').click();
    const back = page.locator('#wm-layer .os-win[data-id="' + id + '"]');
    await expect(back).toBeVisible({ timeout: 10_000 });
    await page.waitForTimeout(300); // the opening animation scales the box
    const box = await back.boundingBox();
    const layer = await page.locator('#wm-layer').boundingBox();
    expect(box && layer, 'the window and its layer are measured').toBeTruthy();
    if (!box || !layer) return;
    expect(box.y, 'it starts inside the layer').toBeGreaterThanOrEqual(layer.y);
    expect(box.y + box.height, 'and ends inside it').toBeLessThanOrEqual(layer.y + layer.height + 1);
    expect(box.x + box.width, 'and fits across').toBeLessThanOrEqual(layer.x + layer.width + 1);
});
