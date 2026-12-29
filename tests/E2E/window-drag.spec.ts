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
        // The window stops with 160px inside; its bar starts 1px in, after the frame's border.
        expect(Math.abs(box.x - (width - 160)), what + ': 160px of it stay on screen (at ' + box.x + ')').toBeLessThanOrEqual(2);
        expect(box.y + box.height, what + ': its bottom is on screen').toBeLessThanOrEqual(height);
        // The window stops with its whole 48px bar over the taskbar, 60px high.
        expect(Math.abs(box.y - (height - 60 - 48)), what + ': all 48px of the bar stay on screen (at ' + box.y + ')').toBeLessThanOrEqual(2);
    };
    await inside(1280, 800, 'dragged out');

    await page.setViewportSize({ width: 900, height: 560 });
    await expect.poll(async () => (await bar.boundingBox())?.y ?? 9999, { message: 'brought back after the browser shrank' }).toBeLessThanOrEqual(560 - 30);
    await inside(900, 560, 'after the browser shrank');
});

/**
 * tk-os-window-bottom-behind-the-taskbar: a window placed on a tall screen kept its top on a lower one,
 * and the buttons at its bottom lay behind the taskbar.
 */
test('a window comes up whole on a lower screen, and goes back when there is room', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    // One low enough to have room under it here, whatever the launcher begins with.
    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Notes"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    // Read as it is placed: the opening animation scales the box.
    const place = () => win.evaluate((node: HTMLElement) => ({ x: node.offsetLeft, y: node.offsetTop, right: node.offsetLeft + node.offsetWidth, bottom: node.offsetTop + node.offsetHeight }));
    const layer = () => page.locator('#wm-layer').evaluate((node) => ({ right: node.clientWidth, bottom: node.clientHeight }));
    const drag = async (dx: number, dy: number): Promise<void> => {
        const bar = (await win.locator('.os-win__bar').boundingBox())!;
        await page.mouse.move(bar.x + 40, bar.y + bar.height / 2);
        await page.mouse.down();
        await page.mouse.move(bar.x + 40 + dx, bar.y + bar.height / 2 + dy, { steps: 20 }); // out of the bar by small ones
        await page.mouse.up();
    };
    const screen = async (width: number, height: number): Promise<void> => {
        await page.setViewportSize({ width, height });
        await expect.poll(async () => (await layer()).right).toBe(width);
        await page.waitForTimeout(100); // the frame that puts the windows in their places
    };
    const lower = () => screen(1000, 600);
    const pull = async (dir: 'w' | 's', dx: number, dy: number): Promise<void> => {
        const edge = (await win.locator('.os-win__rs[data-dir="' + dir + '"]').boundingBox())!;
        const [x, y] = dir === 'w' ? [edge.x + edge.width / 2, edge.y + 20] : [edge.x + 20, edge.y + edge.height / 2];
        await page.mouse.move(x, y);
        await page.mouse.down();
        await page.mouse.move(x + dx, y + dy, { steps: 8 });
        await page.mouse.up();
    };

    const placed = await place();
    await lower();
    await expect.poll(async () => (await place()).bottom, { message: 'its bottom is above the taskbar' }).toBeLessThanOrEqual((await layer()).bottom);
    expect((await place()).right, 'and its right edge is on the screen').toBeLessThanOrEqual(1000);
    await page.setViewportSize({ width: 1280, height: 1000 });
    await expect.poll(place, { message: 'there is room again' }).toEqual(placed);

    // One put lower by hand, and whole there, is no other.
    await drag(100, 60);
    const moved = await place();
    expect(moved.y).toBeGreaterThan(placed.y);
    expect(moved.bottom).toBeLessThanOrEqual((await layer()).bottom);
    await lower();
    await expect.poll(async () => (await place()).bottom).toBeLessThanOrEqual((await layer()).bottom);
    // Made narrower here, it still goes back down where there is room: its height and its place there are not touched.
    const risen = await place();
    await pull('w', 20, 0);
    expect(await place()).toMatchObject({ x: risen.x + 20, y: risen.y });
    await screen(1280, 1000);
    expect((await place()).y).toBe(moved.y);
    await lower();
    // Made lower from its bottom, it stays where it was seen: it does not follow its bottom down.
    await pull('s', 0, -30);
    await screen(1010, 600);
    expect(await place()).toMatchObject({ y: risen.y, bottom: risen.bottom - 30 });
    // It moves from where it is seen, not from where it would be on the bigger screen.
    const seen = await place();
    await drag(-20, 0);
    expect(await place()).toMatchObject({ x: seen.x - 20, y: seen.y });

    // Left past the edge by hand, it stays there.
    await drag(0, 200);
    const left = await place();
    expect(left.bottom).toBeGreaterThan((await layer()).bottom);
    await screen(1010, 600);
    expect((await place()).y).toBe(left.y);
    // Made narrower there, it stays there too; also when that was done on a screen where all of it is seen.
    await pull('w', 40, 0);
    expect((await place()).x).toBe(left.x + 40);
    await lower();
    expect(await place()).toMatchObject({ x: left.x + 40, y: left.y });
    await screen(1280, 1000);
    expect((await place()).bottom).toBeLessThanOrEqual((await layer()).bottom);
    await pull('w', 20, 0);
    await lower();
    expect(await place()).toMatchObject({ x: left.x + 60, y: left.y });
    // A new height there is a new bottom edge, and that one is seen whole.
    await screen(1280, 1000);
    await pull('s', 0, -20);
    await lower();
    expect((await place()).bottom).toBeLessThanOrEqual((await layer()).bottom);
    // So it is across.
    await drag(1000 - (await place()).right + 100, 0);
    expect((await place()).right).toBe(1100);
    await screen(1280, 1000);
    await pull('w', 20, 0);
    await lower();
    expect((await place()).right).toBe(1000);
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

/**
 * Review, os#71: the resize floors were measured when the window was made, so after the browser
 * shrank below a window's 260px minimum the pointer still could not make it narrower than 260.
 * On a 240px-wide layer, a phone's, the window is all of it, and a drag of its edge changes nothing.
 */
test('a window fills a phone-wide layer that shrank after it opened, and its edge does not move', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });

    await page.setViewportSize({ width: 240, height: 700 });
    // The resync after the shrink has run: the window's left end is back inside the layer.
    await expect.poll(async () => (await win.boundingBox())?.x ?? 9999, { message: 'brought inside the 240px layer' }).toBeLessThanOrEqual(240 - 100);
    const edge = win.locator('.os-win__rs[data-dir="w"]');
    const grip = await edge.boundingBox();
    expect(grip, 'the left edge is on screen').not.toBeNull();
    if (!grip) return;
    await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
    await page.mouse.down();
    await page.mouse.move(grip.x + 600, grip.y + grip.height / 2, { steps: 12 });
    await page.mouse.up();

    // verify:accept-test-change a phone's window has no width of its own to squeeze any more: what is seen is checked, not the inline style
    const box = await win.boundingBox();
    expect([box?.x, box?.width], 'the whole 240px layer').toEqual([0, 240]);
});

/**
 * Fable's read of os#71: the left edge's resize handle could carry a window parked at the right
 * stop wholly off screen, and a window wider than a browser that shrank kept its close button
 * outside. The resize keeps the bar's 160px inside, and no window is wider than the layer.
 */
test('resizing from the left edge keeps the bar on screen, and a big window fits a shrunk browser', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    const bar = await win.locator('.os-win__bar').boundingBox();
    expect(bar, 'the window bar is on screen').not.toBeNull();
    if (!bar) return;
    await page.mouse.move(bar.x + 40, bar.y + bar.height / 2);
    await page.mouse.down();
    await page.mouse.move(1279 + 600, bar.y + bar.height / 2, { steps: 12 });
    await page.mouse.up();

    const grip = await win.locator('.os-win__rs[data-dir="w"]').boundingBox();
    expect(grip, 'the left edge is on screen').not.toBeNull();
    if (!grip) return;
    await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
    await page.mouse.down();
    await page.mouse.move(1279 + 600, grip.y + grip.height / 2, { steps: 12 });
    await page.mouse.up();
    const after = await win.boundingBox();
    expect(after).not.toBeNull();
    if (!after) return;
    expect(Math.abs(after.x - (1280 - 160)), 'the left edge stops 160px inside (at ' + after.x + ')').toBeLessThanOrEqual(2);

    // Make it wide from the left, then shrink the browser below its width.
    await page.mouse.move(after.x + 2, after.y + after.height / 2);
    await page.mouse.down();
    await page.mouse.move(0, after.y + after.height / 2, { steps: 12 });
    await page.mouse.up();
    await page.setViewportSize({ width: 600, height: 800 });
    await expect.poll(async () => {
        const box = await win.boundingBox();
        return box ? Math.round(box.x + box.width) : 9999;
    }, { message: 'the whole window, close button included, fits the 600px browser' }).toBeLessThanOrEqual(600);
});

/**
 * Review, os#71: a resize measured the layer once, at mousedown, so a browser shrinking while the
 * button was held let the next move put the bar outside; and a height-only resize of a window
 * the layer capped saved the capped width as the window's own. Each axis now keeps its own size,
 * and the layer is measured on every move.
 */
test('a resize keeps the other axis and reads the layer as it is now', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);

    await page.locator('.os-launcher-default [data-act="open-dialog"]').first().click();
    const win = page.locator('#wm-layer .os-win').first();
    await expect(win).toBeVisible({ timeout: 10_000 });
    const pull = async (dir: string, dx: number, dy: number, during?: () => Promise<void>): Promise<void> => {
        const grip = await win.locator('.os-win__rs[data-dir="' + dir + '"]').boundingBox();
        expect(grip, 'the ' + dir + ' edge is on screen').not.toBeNull();
        if (!grip) return;
        // Grab near the edge's start: a window parked at the right stop has most of its edge off screen.
        const gx = grip.x + Math.min(grip.width / 2, 20), gy = grip.y + Math.min(grip.height / 2, 20);
        await page.mouse.move(gx, gy);
        await page.mouse.down();
        if (during) await during();
        await page.mouse.move(gx + dx, gy + dy, { steps: 8 });
        await page.mouse.up();
    };
    const saved = async (): Promise<{ x: number; w?: number }> => win.evaluate((n) => {
        const left = parseFloat((n as HTMLElement).style.left);
        return { x: left, w: parseFloat((n as HTMLElement).style.width) || undefined };
    });

    // The window's bar dragged to x, so each step starts from a known place, whatever app opened.
    const moveTo = async (x: number): Promise<void> => {
        const bar = await win.locator('.os-win__bar').boundingBox();
        expect(bar, 'the window bar is on screen').not.toBeNull();
        if (!bar) return;
        await page.mouse.move(bar.x + 40, bar.y + bar.height / 2);
        await page.mouse.down();
        await page.mouse.move(x + 40, bar.y + bar.height / 2, { steps: 8 });
        await page.mouse.up();
    };

    // 900px wide from the left edge, then a browser of 600: the window is capped there.
    await moveTo(0);
    const box = await win.boundingBox();
    expect(box).not.toBeNull();
    if (!box) return;
    expect(Math.round(box.x), 'it starts at the left edge').toBe(0);
    await pull('e', 900 - box.width, 0);
    expect((await win.boundingBox())?.width ?? 0, 'pulled to 900').toBeGreaterThan(880);
    await page.setViewportSize({ width: 600, height: 800 });
    await expect.poll(async () => Math.round((await win.boundingBox())?.width ?? 9999), { message: 'capped by the 600px browser' }).toBeLessThanOrEqual(600);

    // Height only: the 900px width is still the window's own when the browser grows back.
    await pull('s', 0, 40);
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect.poll(async () => Math.round((await win.boundingBox())?.width ?? 0), { message: 'its width comes back' }).toBeGreaterThan(880);

    // The browser shrinks while the bottom edge is held: the bar ends inside the new layer. The
    // window starts beyond the new bound (500 - 120), so a bound read at mousedown would leave it there.
    await moveTo(1100);
    const before = await saved();
    expect(before.x, 'it starts beyond 380 (at ' + before.x + ')').toBeGreaterThan(500 - 120);
    // The resync that follows the shrink runs before the moves, so only the move's own bounds can hold the bar.
    await pull('s', 0, 20, async () => { await page.setViewportSize({ width: 500, height: 800 }); await page.waitForTimeout(300); });
    const after = await saved();
    expect(after.x, 'its left end at most 500 - 120 (at ' + after.x + ')').toBeLessThanOrEqual(500 - 120);
});
