import { expect, type Page } from '@playwright/test';

/** What the shell specs share: signing in, a clean window list, the assistant's state. */
export const EMAIL = process.env.CMS_E2E_EMAIL ?? 'owner@semitexa.test';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? 'walkthrough-2026';

export async function signIn(page: Page): Promise<void> {
    await page.goto('/os/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[name="email"]').fill(EMAIL);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await Promise.all([
        page.waitForLoadState('domcontentloaded'),
        page.locator('form button[type="submit"], form input[type="submit"]').first().click(),
    ]);
}

/**
 * Windows are kept per account across visits, restored after the first paint
 * and possibly minimized (hidden): close every kept one through the API the
 * shell itself uses, before the shell is opened, so the spec starts from none.
 */
export async function closeKeptWindows(page: Page): Promise<void> {
    const left = await page.evaluate(async () => {
        const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
        const list = async () => ((await (await fetch('/os/dialogs', { headers: { Accept: 'application/json' } })).json()).dialogs ?? []) as { id: string }[];
        for (const d of await list()) {
            await fetch('/os/dialog/close', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token },
                body: JSON.stringify({ id: d.id }),
            });
        }
        return (await list()).length;
    });
    expect(left, 'every kept window is closed before the shell opens').toBe(0);
}

export async function assistantIsOff(page: Page): Promise<boolean> {
    return page.evaluate(() => {
        const boot = JSON.parse(document.getElementById('os-boot')?.textContent || '{}');
        return boot.features?.assistant === false;
    });
}

/** The language to give an account back: the one Settings shows as its own, which it offers too, also when the account chose none. */
export async function language(page: Page): Promise<string> {
    return page.evaluate(async () => {
        const settings = new DOMParser().parseFromString(await (await fetch('/os/app/settings')).text(), 'text/html');
        return settings.querySelector<HTMLSelectElement>('#language')!.value;
    });
}

/** This person's console speaks another language from now on, and a window says so, as Settings does. */
export async function speak(page: Page, locale: string): Promise<void> {
    expect(await page.evaluate(async (language) => {
        const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
        const answer = await fetch('/os/preferences', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify({ locale: language }) });
        const said = [answer.status, (await answer.json()).ok]; // a language the console does not offer is refused with a 200
        // Last: the shell loads itself again for it, and that ended this call before it had answered.
        window.postMessage({ type: 'os:prefs-changed', locale: language }, window.location.origin);

        return said;
    }, locale)).toEqual([200, true]);
}

/** The launcher on screen. It is in Focus: with an assistant /os opens in the chat, and without one there is nothing else. */
export async function openLauncher(page: Page): Promise<void> {
    if (!(await assistantIsOff(page))) await page.locator('.os-modebtn[data-mode="focus"]').click();
    await expect(page.locator('#launcher-input')).toBeVisible({ timeout: 10_000 });
}
