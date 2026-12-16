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
