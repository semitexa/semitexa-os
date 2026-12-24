import { expect, test, type FrameLocator } from '@playwright/test';
import { closeKeptWindows, openLauncher, signIn } from './support/shell';

/**
 * idea-os-windows-speak-the-console-language: a person picks their language in Settings, and the
 * window and the desktop around it speak it at once. The spec picks the other one of the two this
 * package has words in, then the one it found.
 */
const SPOKEN: Record<string, { title: string; desktop: string; date: RegExp }> = {
    en: { title: 'Settings', desktop: 'Desktop', date: /^[\x20-\x7e]+$/ },
    uk: { title: 'Налаштування', desktop: 'Робочий стіл', date: /[а-яіїєґ]/ },
};

/** A window that holds a token just made says so (settings-app.js): it is shown once, and loading the page again would lose it. */
const holdsToken = (settings: FrameLocator, held: boolean) => settings.locator('html').evaluate((html, on) => { html.toggleAttribute('data-keep', on); }, held);

test('the language picked in Settings is the desktop’s at once', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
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

    await holdsToken(settings, true);
    await language.selectOption(other!);
    await expect(settings.locator('#language-hint')).toHaveClass('hint err');
    await expect(language).toHaveValue(found);
    await holdsToken(settings, false);

    // In a second window of Settings: the first one speaks the new language, and the desktop, which would
    // take both windows with it, waits until the token is put away.
    await page.locator('[data-act="open-dialog"][data-skill="Settings"]').first().dispatchEvent('click');
    await expect(windows).toHaveCount(2, { timeout: 10_000 });
    const second = windows.nth(1).frameLocator('iframe');
    await expect(second.locator('#language')).toBeVisible({ timeout: 10_000 });
    await holdsToken(second, true);
    await language.selectOption(other!);
    await expect(settings.locator('h2')).toHaveText(SPOKEN[other!.split('-')[0]].title, { timeout: 10_000 });
    await page.waitForTimeout(2_500); // the desktop looks again every two seconds
    await expect(second.locator('html')).toHaveAttribute('data-keep', '');
    await expect(page.locator('html')).toHaveAttribute('lang', found.split('-')[0]);
    // A window that finds itself signed out loads the desktop again at once: the browser asks first.
    await second.locator('h2').click(); // it asks for a page somebody has used
    const asked = page.waitForEvent('dialog');
    await settings.locator('html').evaluate(() => { window.setTimeout(() => window.top!.location.reload(), 0); });
    const question = await asked;
    expect(question.type()).toBe('beforeunload');
    await question.dismiss();
    await expect(second.locator('html')).toHaveAttribute('data-keep', '');
    await holdsToken(second, false);
    await expect(page.locator('html')).toHaveAttribute('lang', other!.split('-')[0], { timeout: 15_000 });
    await language.selectOption(found);
    await expect(page.locator('html')).toHaveAttribute('lang', found.split('-')[0], { timeout: 15_000 });

    for (const code of [other!, found]) {
        const said = SPOKEN[code.split('-')[0]];
        await language.selectOption(code);
        await expect(page.locator('html')).toHaveAttribute('lang', code.split('-')[0], { timeout: 15_000 });
        await expect(page.locator('[data-act="mode"][data-mode="focus"]')).toHaveText(said.desktop);
        await expect(page.locator('.os-clock__date')).toHaveText(said.date);
        await expect(win.locator('.os-win__title')).toHaveText(new RegExp('^\\s*' + said.title + '\\s*$'));
        await expect(settings.locator('h2')).toHaveText(said.title, { timeout: 10_000 });
        await expect(language).toHaveValue(code);
    }
    await closeKeptWindows(page);
});
