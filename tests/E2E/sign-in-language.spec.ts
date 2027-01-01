import { expect, test } from '@playwright/test';

/**
 * tk-os-sign-in-pages-speak-the-console-language: the page before the desktop speaks the language of
 * its address, else the one the browser asks for, and what it answers comes back in the same one.
 */
for (const [address, browser, language, submit, wrong] of [
    ['/uk/os/login', 'en-US', 'uk', 'Увійти', 'Неправильна пошта або пароль.'],
    ['/os/login', 'en-US', 'en', 'Sign in', 'Wrong email or password.'],
    ['/os/login', 'uk-UA', 'uk', 'Увійти', 'Неправильна пошта або пароль.'],
]) {
    test(`${address} speaks ${language} to a browser in ${browser}, and so does its refusal`, async ({ browser: chromium }) => {
        const context = await chromium.newContext({ locale: browser });
        const page = await context.newPage();
        await page.goto(address, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('html')).toHaveAttribute('lang', language);
        await page.locator('#os-login-email').fill('nobody@example.test');
        await page.locator('#os-login-password').fill('not-a-password');
        await page.getByRole('button', { name: submit, exact: true }).click();
        await expect(page.getByRole('alert')).toHaveText(wrong);
        await expect(page.locator('html')).toHaveAttribute('lang', language);
        await expect(page.locator('#os-login-email')).toHaveValue('nobody@example.test');
        await context.close();
    });
}
