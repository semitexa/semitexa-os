import { expect, test } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, signIn } from './support/shell';

/**
 * CodeRabbit, os#85: two skills leave their second half to the shell. attach-folder looks the folder up on the
 * person's machine and attaches it, show-in-world opens the Workspace at what was found. After a skill that was
 * refused, the chat said it had failed and the shell attached the folder all the same. os#99: nor did it go on when the
 * message ended with something else than that skill, such as the assistant's own words.
 */
type Turn = { skill: string; arguments: Record<string, string> };
const chain = [{ skill: 'sell', arguments: {} }];
const ENDINGS = [
    { name: 'ran', exitCode: 0, looked: ['/list?path='], attached: [{ path: '/home/anna/Reports', kind: 'folder', connect_to: 'Museum', narrate: '1' }], workspace: true },
    { name: 'was refused', exitCode: 1, looked: [], attached: [], workspace: false },
    { name: 'ran, and the assistant ended with words of its own', exitCode: 0, says: (turn: Turn) => ({ decision: 'answer', message: 'Here you are.', skill: null, arguments: [], exit_code: null, pipeline: [turn] }), looked: ['/list?path='], attached: [{ path: '/home/anna/Reports', kind: 'folder', connect_to: 'Museum', narrate: '1' }], workspace: true },
    { name: 'ran in a chain that was approved', exitCode: 0, approved: true, looked: ['/list?path='], attached: [{ path: '/home/anna/Reports', kind: 'folder', connect_to: 'Museum', narrate: '1' }], workspace: true },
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
        const turns: Record<string, Turn> = {
            'attach my reports': { skill: 'attach-folder', arguments: { folder: 'reports', connect_to: 'Museum' } },
            'show the museum': { skill: 'show-in-world', arguments: { query: 'Museum' } },
        };
        const ran = (intent: string) => ({ decision: 'executed', surface: 'none', intent, ...turns[intent], exit_code: ending.exitCode, output: 'Said.', pipeline: [turns[intent]], done: ending.exitCode === 0 ? [turns[intent]] : [], ...ending.says?.(turns[intent]) });
        await page.route('**/os/intent', (route) => {
            const { intent } = route.request().postDataJSON() as { intent: string };
            const outcome = ending.approved ? { decision: 'needs_confirmation', intent, skill: turns[intent].skill, arguments: [], pipeline: [turns[intent], ...chain], done: [] } : ran(intent);
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify(outcome) });
        });
        await page.route('**/os/pipeline', (route) => {
            const { intent, steps } = route.request().postDataJSON() as { intent: string; steps: Turn[] };
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ...ran(intent), skill: null, arguments: [], pipeline: steps, done: steps }) });
        });
        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat

        for (const intent of Object.keys(turns)) {
            const input = page.locator('#intent-input');
            await expect(input).toBeVisible({ timeout: 10_000 });
            await input.fill(intent);
            const history = page.waitForResponse('**/os/conversation**');
            await input.press('Enter');
            if (ending.approved) await page.locator('.os-confirm [data-act="approve"]').click();
            await history; // the turn is over: whatever the shell does next has begun
        }

        await expect.poll(() => attached).toEqual(ending.attached);
        expect(looked).toEqual(ending.looked);
        await expect(page.locator('#weave-layer')).toBeVisible({ visible: ending.workspace });
    });
}

test('the Workspace is shown when nothing is asked any more, and not in place of a question', async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await assistantIsOff(page), 'this site has no assistant, so no skill runs');
    await closeKeptWindows(page);
    await page.reload({ waitUntil: 'domcontentloaded' });
    const shown = [{ skill: 'show-in-world', arguments: { query: 'Museum' } }];
    await page.route('**/os/intent', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ intent: 'x', surface: 'none', decision: 'needs_confirmation', skill: 'remember', message: 'May I?', arguments: {}, pipeline: [], done: shown }) }));
    await page.route('**/os/skill', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ intent: 'x', surface: 'none', decision: 'answer', message: 'Done.', pipeline: [], done: [] }) }));
    await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat
    for (const press of ['approve', 'dismiss']) { // said in the chat, and then in the Workspace
        await page.locator('#intent-input').fill('show the museum and remember it');
        await page.locator('#intent-input').press('Enter');
        await expect(page.locator('.os-confirm')).toBeVisible();
        if (press === 'dismiss') await page.reload({ waitUntil: 'domcontentloaded' }); // with the Workspace as the view that is kept
        await expect(page.locator('.os-confirm')).toBeVisible();
        await expect(page.locator('#weave-layer')).toBeHidden();
        await page.locator(`.os-confirm [data-act="${press}"]`).click();
        await expect(page.locator('#weave-layer')).toBeVisible();
    }
});

/** The server opened it: the shell learns of it from the list of windows, which it looks at once more when nothing is asked any more. */
const opened = [{ skill: 'open-web-app', arguments: { url: 'https://example.com' } }];
const asks = { decision: 'needs_confirmation', skill: 'sell', message: 'It costs money.' };
const REVEALS = [
    { name: 'after the words the assistant ended with', first: { decision: 'answer', message: 'It is open.', done: opened }, by: 'intent' },
    { name: 'after the yes it waited for', first: asks, press: 'approve', by: 'skill' },
    { name: 'after a yes to what was asked next', first: { ...asks, done: opened }, press: 'approve', by: 'intent' },
    { name: 'after a yes whose answer was lost', first: { ...asks, done: opened }, press: 'approve', by: 'intent', lost: true },
    { name: 'after a no to what was asked next', first: { ...asks, done: opened }, press: 'dismiss', by: 'intent' },
];
for (const reveal of REVEALS) {
    test(`a window that a skill opened is shown ${reveal.name}`, async ({ page }) => {
        await signIn(page);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        test.skip(await assistantIsOff(page), 'this site has no assistant, so no skill runs');
        await closeKeptWindows(page);
        await page.reload({ waitUntil: 'domcontentloaded' });
        const answers = (request: string, outcome: object) => page.route(`**/os/${request}`, async (route) => {
            if (reveal.by === request) {
                expect(await page.evaluate(async () => {
                    const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
                    const answer = await fetch('/os/dialog/open', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify({ skill: 'Notes' }) });

                    return answer.status;
                })).toBe(200);
            }
            if (reveal.lost && request === 'skill') { // it is in the conversation, and nowhere else
                const { ref } = route.request().postDataJSON() as { ref: string };
                await page.route('**/os/conversation', (asked) => asked.fulfill({ contentType: 'application/json', body: JSON.stringify({ turns: [{ at: '2026-12-26T00:00:00+00:00', role: 'assistant', text: 'Done.', meta: { decision: 'executed', ref, done: [] } }], count: 1 }) }));
                return route.abort();
            }
            await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ intent: 'open it', surface: 'none', skill: null, arguments: {}, pipeline: [], done: [], ...outcome }) });
        });
        await answers('intent', reveal.first);
        await answers('skill', { decision: 'executed', exit_code: 0, output: 'Done.', done: reveal.by === 'skill' ? opened : [] });
        await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat
        const windows = page.locator('#wm-layer .os-win .os-win__title', { hasText: 'Notes' });
        await expect(windows).toHaveCount(0);

        await page.locator('#intent-input').fill('open it');
        await page.locator('#intent-input').press('Enter');
        if (reveal.press) {
            // The question comes first: the window does not take it off the screen.
            await expect(page.locator('.os-confirm')).toBeVisible();
            await expect(windows).toHaveCount(0);
            await page.locator(`.os-confirm [data-act="${reveal.press}"]`).click();
        }

        await expect(windows).toBeVisible();
        await expect(page.locator('.os-modebtn[data-mode="focus"]')).toHaveClass(/\bactive\b/);
        await closeKeptWindows(page);
    });
}
