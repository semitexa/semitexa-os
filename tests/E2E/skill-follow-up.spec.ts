import { expect, test } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, signIn } from './support/shell';

/**
 * CodeRabbit, os#85: two skills leave their second half to the shell. attach-folder looks the folder up on the
 * person's machine and attaches it, show-in-world opens the Workspace at what was found. After a skill that was
 * refused, the chat said it had failed and the shell attached the folder all the same.
 */
const ENDINGS = [
    { name: 'ran', exitCode: 0, looked: ['/list?path='], attached: [{ path: '/home/anna/Reports', kind: 'folder', connect_to: 'Museum', narrate: '1' }], workspace: true },
    { name: 'was refused', exitCode: 1, looked: [], attached: [], workspace: false },
];

for (const ending of ENDINGS) {
    test(`the shell goes on with a skill only when it ran: it ${ending.name}`, async ({ page }) => {
        await signIn(page);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        test.skip(await assistantIsOff(page), 'this site has no assistant, so no skill runs');
        await closeKeptWindows(page);

        // The person's machine: a bridge with one folder on it.
        const looked: string[] = [];
        await page.route(/^http:\/\/127\.0\.0\.1:8777\/(?!list)/, (route) => route.abort());
        await page.route('http://127.0.0.1:8777/list**', (route) => {
            looked.push(new URL(route.request().url()).pathname + new URL(route.request().url()).search);
            return route.fulfill({
                contentType: 'application/json',
                headers: { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*' },
                body: JSON.stringify({ path: '/home/anna', root: '/home/anna', entries: [{ name: 'Reports', type: 'dir' }] }),
            });
        });
        const attached: unknown[] = [];
        await page.route('**/os/weave/attach', (route) => {
            attached.push(route.request().postDataJSON());
            return route.fulfill({ contentType: 'application/json', body: '{"ok":true}' });
        });
        const turns: Record<string, { skill: string; arguments: Record<string, string> }> = {
            'attach my reports': { skill: 'attach-folder', arguments: { folder: 'reports', connect_to: 'Museum' } },
            'show the museum': { skill: 'show-in-world', arguments: { query: 'Museum' } },
        };
        await page.route('**/os/intent', (route) => {
            const { intent } = route.request().postDataJSON() as { intent: string };
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ decision: 'executed', surface: 'none', intent, ...turns[intent], exit_code: ending.exitCode, output: 'Said.', pipeline: [] }) });
        });
        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat

        for (const intent of Object.keys(turns)) {
            const input = page.locator('#intent-input');
            await expect(input).toBeVisible({ timeout: 10_000 });
            await input.fill(intent);
            const history = page.waitForResponse('**/os/conversation**');
            await input.press('Enter');
            await history; // the turn is over: whatever the shell does next has begun
        }

        await expect.poll(() => attached).toEqual(ending.attached);
        expect(looked).toEqual(ending.looked);
        await expect(page.locator('#weave-layer')).toBeVisible({ visible: ending.workspace });
    });
}
