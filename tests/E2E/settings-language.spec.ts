import { expect, test } from '@playwright/test';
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

test('the language picked in Settings is the desktop’s at once', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await openLauncher(page);
    await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Settings"]').first().click();

    const win = page.locator('#wm-layer .os-win');
    await expect(win).toHaveCount(1, { timeout: 10_000 });
    const settings = win.frameLocator('iframe');
    const language = settings.locator('#language');
    await expect(language).toBeVisible({ timeout: 10_000 });
    const found = await language.inputValue();
    const offered = await language.locator('option').evaluateAll((options) => options.map((o) => (o as HTMLOptionElement).value));
    const other = offered.find((code) => code in SPOKEN && code !== found);
    expect(other, 'the console has words in two languages here').toBeDefined();

    // A token made just now is on the page once: picking a language would load the page again.
    // The place for it is there already where this site gives tokens out.
    await settings.locator('body').evaluate((body) => {
        const once = body.querySelector<HTMLElement>('#token-once') ?? body.appendChild(Object.assign(document.createElement('div'), { id: 'token-once' }));
        once.hidden = false;
        once.dataset.kept = 'yes';
    });
    await language.selectOption(other!);
    await expect(settings.locator('#language-hint')).toHaveClass('hint err');
    await expect(language).toHaveValue(found);
    await expect(settings.locator('#token-once')).toHaveAttribute('data-kept', 'yes');
    await settings.locator('#token-once').evaluate((token) => { (token as HTMLElement).hidden = true; });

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
