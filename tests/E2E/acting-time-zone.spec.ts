import { expect, test } from '@playwright/test';
import { signIn } from './support/shell';

test.use({ timezoneId: 'Pacific/Auckland' }); // nobody's own here: the desktop has something to send

test('a desktop keeps the zone of its own person, and not of an owner who acts as them', async ({ page }) => {
    let sent: string[] = [];
    // From before the first desktop, the one signing in leads to: nothing of this reaches the account.
    await page.route('**/os/preferences', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        sent.push((JSON.parse(route.request().postData() ?? '{}') as { timezone?: string }).timezone ?? 'another setting');
        await route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' });
    });
    const sentByADesktop = async (): Promise<string[]> => {
        await page.goto('/os/app/settings', { waitUntil: 'load' }); // no desktop, whose own would be counted too
        sent = [];
        const read = page.waitForResponse((r) => new URL(r.url()).pathname === '/os/preferences' && r.request().method() === 'GET');
        await page.goto('/os', { waitUntil: 'load' });
        await (await read).finished();
        await page.waitForTimeout(500); // it sends right after it has read them
        return sent;
    };
    await signIn(page);

    expect(await sentByADesktop(), 'their own desktop').toEqual(['Pacific/Auckland']);

    // What the server puts on the page during an act (OsActBanner).
    await page.route((url) => url.pathname === '/os', async (route) => {
        const answer = await route.fetch();
        await route.fulfill({ response: answer, body: (await answer.text()).replace('</body>', '<form data-os-acting="act-1"></form></body>') });
    });
    expect(await sentByADesktop(), 'an owner acts as them').toEqual([]);
    await expect(page.locator('[data-os-acting="act-1"]')).toBeAttached();
});
