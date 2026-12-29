import { expect, test } from '@playwright/test';
import { language, signIn, speak } from './support/shell';

/** At 320 px the last control lay past the edge, and at 360 px the row fitted only because its pictures were pressed to nothing. */
test('every control of the top bar is within reach on a phone, in both languages and both modes', async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-09-30T12:58:00')); // a long date and a long time
    // The mode is switched for this page only: the account keeps its own.
    await page.route('**/os/preferences', (route) => (route.request().postData() ?? '').includes('theme_mode')
        ? route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' })
        : route.fallback());
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    const before = await language(page);

    try {
        for (const locale of ['en', 'uk']) {
            await page.goto('/os/app/settings', { waitUntil: 'domcontentloaded' }); // no shell here to load itself again
            await speak(page, locale);
            await page.goto('/os', { waitUntil: 'domcontentloaded' });
            await expect(page.locator('html')).toHaveAttribute('lang', locale);
            await expect(page.locator('.os-topbar .os-themebtn')).toHaveCount(3);
            for (const width of [320, 360, 400]) for (const theme of ['light', 'dark']) {
                await page.setViewportSize({ width, height: 780 });
                await page.locator(`.os-themebtn[data-mode="${theme}"]`).click();
                await expect(page.locator(`.os-themebtn.active[data-mode="${theme}"]`)).toBeVisible();
                expect(await page.locator('.os-topbar').evaluate((bar) => {
                    const wrong: string[] = [];
                    const edge = document.documentElement.clientWidth;
                    const controls = Array.from(bar.querySelectorAll<HTMLElement>('button'));
                    const boxes = controls.map((control) => control.getBoundingClientRect());
                    controls.forEach((control, i) => {
                        const [box, name] = [boxes[i], control.getAttribute('aria-label') || control.title || control.textContent];
                        const top = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
                        if (box.left < 4 || box.right > edge - 4) wrong.push(`${name} is ${Math.round(box.right - edge)} px past the edge, or at it`);
                        if (box.width < 24 || box.height < 24) wrong.push(`${name} is too small to touch`);
                        if (top === null || !control.contains(top)) wrong.push(`${name} lies under something`);
                        if (control.scrollWidth > control.clientWidth + 1) wrong.push(`${name} does not hold its text`);
                        if (boxes.some((other, j) => j > i && other.left < box.right - 0.5 && box.left < other.right - 0.5 && other.top < box.bottom - 0.5 && box.top < other.bottom - 0.5)) wrong.push(`${name} overlaps another`);
                        for (const picture of control.querySelectorAll('svg')) {
                            const drawn = picture.getBoundingClientRect();
                            if (drawn.width > 0 && drawn.width < drawn.height - 1) wrong.push(`the picture of ${name} is pressed`);
                        }
                    });
                    return controls.length < 5 ? ['the bar is not drawn'] : wrong;
                }), `${locale}, ${width} px, ${theme}`).toEqual([]);
            }
        }
    } finally {
        await page.goto('/os/app/settings', { waitUntil: 'domcontentloaded' });
        await speak(page, before);
    }
});
