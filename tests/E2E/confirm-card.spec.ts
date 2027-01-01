import { expect, test } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, signIn } from './support/shell';

/**
 * tk-os-pipeline-refusal-says-what-ran: what the confirm card says and what its button runs. The model's answer
 * is given here; which outcome the server sends for a turn is ChatSaysWhatRanTest's.
 */
const SELL = { skill: 'sell', arguments: { price: '1' } };
const FIRST = { skill: 'first', arguments: {} };
const CARDS = [
    {
        name: 'one skill, after two that ran',
        outcome: { skill: 'sell', arguments: SELL.arguments, reason: 'It costs money.', message: 'Already done: first, second.\n\nIt costs money.', pipeline: [] },
        says: 'Already done: first, second.\n\nIt costs money.',
        path: '/os/skill',
        sends: { intent: 'sell it', ...SELL },
    },
    {
        name: 'a chain',
        outcome: { skill: 'first', arguments: {}, reason: 'Two steps.', message: null, pipeline: [FIRST, SELL] },
        says: 'Two steps.',
        path: '/os/pipeline',
        sends: { intent: 'sell it', steps: [FIRST, SELL] },
    },
];

const MARK = /^[a-z0-9]+-[a-z0-9]+$/;
for (const card of CARDS) {
    test(`the confirm card runs what it asks about: ${card.name}`, async ({ page }) => {
        await signIn(page);
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        test.skip(await assistantIsOff(page), 'this site has no assistant, so nothing asks');
        await closeKeptWindows(page);
        await page.reload({ waitUntil: 'domcontentloaded' });

        const json = (body: unknown) => ({ contentType: 'application/json', body: JSON.stringify(body) });
        let asked = '';
        await page.route('**/os/intent', (route) => {
            asked = (route.request().postDataJSON() as { ref: string }).ref;
            return route.fulfill(json({ decision: 'needs_confirmation', intent: 'sell it', ...card.outcome }));
        });
        const sent: { path: string; body: unknown }[] = [];
        for (const path of ['/os/skill', '/os/pipeline']) {
            await page.route(`**${path}`, (route) => {
                sent.push({ path, body: route.request().postDataJSON() });
                return route.fulfill(json({ decision: 'executed', exit_code: 0, output: 'Sold.', pipeline: [] }));
            });
        }

        await page.locator('.os-modebtn[data-mode="ambient"]').click(); // Chat
        const input = page.locator('#intent-input');
        await expect(input).toBeVisible({ timeout: 10_000 });
        await input.fill('sell it');
        await input.press('Enter');

        // As it is painted, its line breaks too: toHaveText() reads every run of whitespace as one space.
        await expect.poll(() => page.locator('.os-confirm__sum').innerText()).toBe(card.says);
        await page.locator('.os-confirm [data-act="approve"]').click();
        // Its mark is the page's own: by that it knows the answer in the conversation. And it names the message that was asked about.
        await expect.poll(() => sent).toEqual([{ path: card.path, body: { ...card.sends, ref: expect.stringMatching(MARK), question: asked } }]);
        expect(asked).toMatch(MARK);
        expect((sent[0].body as { ref: string }).ref).not.toBe(asked);
        await expect(page.locator('.os-confirm')).toHaveCount(0);
    });
}
