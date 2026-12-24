import { expect, test } from '@playwright/test';

/**
 * tk-os-sign-in-pages-speak-the-console-language: the page before the desktop speaks the language of
 * its address, and what it answers comes back in the same one.
 */
for (const [address, language, submit, wrong] of [
    ['/uk/os/login', 'uk', 'Увійти', 'Неправильна пошта або пароль.'],
    ['/os/login', 'en', 'Sign in', 'Wrong email or password.'],
]) {
    test(`${address} speaks ${language}, and so does its refusal`, async ({ page }) => {
        await page.goto(address, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('html')).toHaveAttribute('lang', language);
        await page.locator('#os-login-email').fill('nobody@example.test');
        await page.locator('#os-login-password').fill('not-a-password');
        await page.getByRole('button', { name: submit, exact: true }).click();
        await expect(page.getByRole('alert')).toHaveText(wrong);
        await expect(page.locator('html')).toHaveAttribute('lang', language);
        await expect(page.locator('#os-login-email')).toHaveValue('nobody@example.test');
    });
}
