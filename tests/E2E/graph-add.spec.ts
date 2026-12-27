import { expect, test, type Page } from '@playwright/test';
import { assistantIsOff, closeKeptWindows, signIn, speak } from './support/shell';

/**
 * The graph has a button that adds to it, with its name on it. The plus and the minus over it were the zoom, and an
 * element could be added only after a node was pressed, which nothing said (tk-os-graph-add-is-hard-to-find).
 */
type Node = { id: string; label: string; self: boolean; x: number; y: number; fx?: number; fy?: number };
type Graph = { nodes: Node[]; links: { source: string; target: string }[] };
type Drawn = {
    graphData: () => Graph;
    graph2ScreenCoords: (x: number, y: number) => { x: number; y: number };
    centerAt: (x: number, y: number, ms: number) => void;
    zoom: () => number;
    onEngineStop: (stopped: () => void) => void;
};

/** The graph on screen; `?debug` hands out what draws it, for nobody else knows the places of its nodes. */
async function openGraph(page: Page): Promise<void> {
    await page.goto('/os?debug', { waitUntil: 'domcontentloaded' });
    await page.locator('.os-modebtn[data-mode="ambient"]').click();
    await page.locator('[data-act="ambient-view"][data-view="workspace"]').click();
}

/** A press on the node of this name, wherever it has come to lie: its popover opens. */
async function pick(page: Page, name: string): Promise<void> {
    await expect(async () => {
        const at = await page.evaluate((label) => {
            const graph = (window as unknown as { __wg: Drawn }).__wg;
            const node = graph.graphData().nodes.find((n) => n.label === label)!;
            [node.fx, node.fy] = [node.x, node.y]; // it stays where it is
            graph.centerAt(node.x, node.y, 0);
            const [spot, layer] = [graph.graph2ScreenCoords(node.x, node.y), document.getElementById('weave-layer')!.getBoundingClientRect()];

            return { x: spot.x + layer.left, y: spot.y + layer.top };
        }, name);
        await page.mouse.move(at.x, at.y, { steps: 3 });
        await page.mouse.click(at.x, at.y);
        await expect(page.locator('.os-nodepop__title')).toContainText(name, { timeout: 700 });
    }).toPass();
}

/** The language the account has, which need not be the one on screen. */
const stored = async (page: Page): Promise<string> => await page.evaluate(async () => (await (await fetch('/os/preferences', { headers: { Accept: 'application/json' } })).json()).locale) || 'en';

test.beforeEach(async ({ page }) => {
    await signIn(page);
    await page.goto('/os', { waitUntil: 'domcontentloaded' });
    test.skip(await assistantIsOff(page), 'the graph is a view of the assistant');
    await closeKeptWindows(page);
});

test('an element is added to the person, or to the node that is picked', async ({ page }) => {
    const add = page.locator('.os-weave-add');
    const title = page.locator('.os-nedit__title');
    const name = page.locator('#we-add-title');
    const [first, second] = ['house', 'garden'].map((what) => `E2E ${what} ${Date.now()}`);
    /** Who each of the two hangs on, as the site has it. */
    const parents = () => page.evaluate(async (labels) => {
        const { nodes, links } = await (await fetch('/os/weave/graph', { headers: { Accept: 'application/json' } })).json() as Graph;
        const named = (id: string) => nodes.filter((n) => n.id === id).map((n) => (n.self ? 'the person' : n.label));

        return labels.map((label) => links.filter((l) => l.target === nodes.find((n) => n.label === label)?.id).flatMap((l) => named(l.source)));
    }, [first, second]);

    try {
        await openGraph(page);
        await add.click();
        await expect(title).toHaveText('Add to your own node');
        await expect(name).toBeFocused();
        await name.fill(first);
        await name.press('Enter');
        await expect(title).toHaveCount(0);
        await expect.poll(parents).toEqual([['the person'], []]);

        // Its popover lies under a layer that takes every press beside it; the button adds all the same, and to this node.
        await pick(page, first);
        const at = (await add.boundingBox())!;
        await page.mouse.click(at.x + at.width / 2, at.y + at.height / 2);
        await expect(title).toHaveText(`Add to “${first}”`);
        await expect(page.locator('.os-nodepop')).toHaveCount(0);
        await name.fill(second);
        await page.locator('[data-act="weave-add-save"]').click();
        await expect(title).toHaveCount(0);
        await expect.poll(parents).toEqual([['the person'], [first]]);
    } finally {
        await page.evaluate(async (labels) => {
            const token = decodeURIComponent((document.cookie.split(/;\s*/).find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));
            const { nodes } = await (await fetch('/os/weave/graph', { headers: { Accept: 'application/json' } })).json() as Graph;
            for (const { id } of nodes.filter((n) => labels.includes(n.label))) {
                await fetch('/os/weave/node/remove', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify({ id }) });
            }
        }, [first, second]);
    }
});

test('what is typed for an element stays until it is added, and it is added once', async ({ page }) => {
    /** Something that is waited for, and the word that it is here. */
    const later = () => { let come: () => void = () => {}; const here = new Promise<void>((done) => { come = done; }); return { here, come }; };
    const [graph, answer, added] = [later(), later(), later()];
    const sent: { parentId: string; title: string; description: string }[] = [];
    /** The one node beside the person's own. */
    let other = { id: 'n2', label: 'Tom' };
    let down = false;
    /** The graph's answers that are kept back, while there is such a list. */
    let late: (() => Promise<void>)[] | null = null;
    await page.route('**/os/weave/graph*', async (route) => {
        if (down) return route.fulfill({ status: 500, json: { error: 'Something went wrong' } });
        const focus = route.request().url().includes(`focus=${other.id}`) ? other : null;
        const node = { ...other, kind: 'topic', self: false, props: {} };
        // As many nodes in its world as in the whole graph: their number does not tell the page that it is gone.
        const json = focus ? { nodes: [node, { ...node, id: 'n4', label: 'A shore' }], links: [], self: 'n1', focus } : {
            nodes: [{ id: 'n1', label: 'You', kind: 'person', self: true, props: {} }, node],
            links: [{ source: 'n1', target: other.id, relation: 'part_of' }], self: 'n1', focus,
        };
        await graph.here;
        if (late) late.push(() => route.fulfill({ json })); else await route.fulfill({ json });
    });
    const labels = () => page.evaluate(() => (window as unknown as { __wg: Drawn }).__wg.graphData().nodes.map((n) => n.label));
    /** What the graph shows once an answer that was kept back has come. */
    const comes = async (answer: () => Promise<void>) => {
        const come = page.waitForEvent('requestfinished', (request) => request.url().includes('/os/weave/graph'));
        await answer();
        await come;
        await page.evaluate(() => new Promise((read) => { setTimeout(read, 50); }));

        return labels();
    };
    await page.route('**/os/weave/node/remove', async (route) => { other = { id: 'n3', label: 'The sea' }; await route.fulfill({ json: { ok: true } }); });
    await page.route('**/os/intent', async (route) => { await answer.here; await route.fulfill({ json: { decision: 'answer', message: 'Hello.', pipeline: [] } }); });
    await page.route('**/os/weave/node/add', async (route) => {
        sent.push(route.request().postDataJSON());
        if (sent.length === 1) return route.fulfill({ status: 500, json: {} });
        await added.here;
        await route.fulfill({ json: { ok: true, node: {} } });
    });
    const add = page.locator('.os-weave-add');
    const [title, name, about] = [page.locator('.os-nedit__title'), page.locator('#we-add-title'), page.locator('#we-add-desc')];
    const save = page.locator('[data-act="weave-add-save"]');

    // There is nothing yet to add it to.
    await openGraph(page);
    await expect(add).toBeDisabled();
    graph.come();
    await expect(add).toBeEnabled();

    // An answer in the chat draws the desktop anew: the form over it keeps its text, and the caret its place.
    await page.locator('#intent-input').fill('hi');
    await page.locator('#intent-input').press('Enter');
    await expect(page.locator('.os-intentbar__field')).toHaveClass(/is-busy/);
    await add.click();
    await about.fill('By the sea');
    await name.fill('A use');
    for (const _ of 'use') await name.press('ArrowLeft');
    answer.come();
    await expect(page.locator('.os-intentbar__field')).not.toHaveClass(/is-busy/);
    await page.keyboard.type('ho');
    await expect(name).toHaveValue('A house');
    // A key an input method takes for the word it is putting together is not the form's.
    for (const key of ['Enter', 'Escape']) await name.dispatchEvent('keydown', { key, keyCode: 229, isComposing: true });
    await about.press('Enter');

    // A phone's keyboard may send its Enter with the last word still open.
    await name.dispatchEvent('keydown', { key: 'Enter', keyCode: 13, isComposing: true });
    await expect(page.getByRole('alert')).toHaveText('The site answered with an error: 500.');
    await expect(name).toHaveValue('A house');
    await expect(about).toHaveValue('By the sea\n');
    await save.dblclick();
    added.come();
    await expect(title).toHaveCount(0);

    // The world of a node that was left again is not drawn, though there is nothing newer yet, nor an older graph over a newer.
    const chip = page.locator('.os-weave-focuschip');
    await pick(page, 'Tom');
    const kept: (() => Promise<void>)[] = late = [];
    await page.locator('[data-act="pop-focus"]').click();
    await chip.getByRole('button').click();
    await expect.poll(() => kept.length).toBe(2);
    expect(await comes(kept[0])).toEqual(['You', 'Tom']);
    late = null;
    other = { ...other, label: 'Tom & Ann' };
    await page.evaluate(() => window.postMessage({ type: 'os:weave-changed' }, window.location.origin));
    await expect.poll(labels).toEqual(['You', 'Tom & Ann']);
    expect(await comes(kept[1])).toEqual(['You', 'Tom & Ann']);

    // The graph that shows the world of one node alone has it picked.
    await pick(page, 'Tom & Ann');
    await page.locator('[data-act="pop-focus"]').click();
    await add.click();
    await expect(title).toHaveText('Add to “Tom & Ann”');
    await name.press('Enter'); // without a name there is nothing to add
    await expect(name).toBeFocused();
    await name.press('Escape');
    await expect(title).toHaveCount(0);

    // A graph the site cannot give now is not one without this node.
    down = true;
    const failed = page.waitForResponse((response) => response.url().includes('/os/weave/graph') && response.status() === 500);
    for (const view of ['chat', 'workspace']) await page.locator(`[data-act="ambient-view"][data-view="${view}"]`).click();
    await (await failed).finished();
    down = false;
    await add.click();
    await expect(title).toHaveText('Add to “Tom & Ann”');
    await about.press('Escape');
    await expect(chip).toContainText('Tom & Ann');

    // Removed, it leaves the whole graph, and the person as the one who is added to.
    await pick(page, 'Tom & Ann');
    await page.locator('[data-act="pop-remove"]').click();
    await expect(chip).toHaveCount(0);
    await add.click();
    await expect(title).toHaveText('Add to your own node');
    const house = { parentId: 'n1', kind: 'project', title: 'A house', description: 'By the sea', relation: 'part_of' };
    expect(sent).toEqual([house, house]);
});

test('the button is seen by its name and is apart from the zoom, on a wide screen and on a phone, in both languages', async ({ page }) => {
    type Box = { x: number; y: number; width: number; height: number };
    const box = async (what: string): Promise<Box> => (await page.locator(what).boundingBox())!;
    const apart = (a: Box, b: Box) => a.x + a.width <= b.x || b.x + b.width <= a.x || a.y + a.height <= b.y || b.y + b.height <= a.y;
    const zoom = () => page.evaluate(() => (window as unknown as { __wg: Drawn }).__wg.zoom());
    const words = { en: ['Add element', 'Zoom in', 'Zoom out'], uk: ['Додати елемент', 'Наблизити', 'Віддалити'] };
    const found = await stored(page);

    try {
        for (const [language, [adds, closer, farther]] of Object.entries(words)) {
            await speak(page, language);
            for (const [width, height] of [[1280, 800], [375, 667]]) {
                const where = `${language}, ${width} wide`;
                await page.setViewportSize({ width, height });
                await openGraph(page);
                const add = page.getByRole('button', { name: adds, exact: true });
                await expect(add).toBeEnabled();
                const [button, zooms, views, hint] = await Promise.all(['.os-weave-add', '.os-weave-ctrls', '.os-ambview', '.os-weave-hint'].map(box));
                expect([apart(button, zooms), apart(button, hint), apart(zooms, views)], where).toEqual([true, true, true]);
                expect([button.x >= 0, button.x + button.width <= width], where).toEqual([true, true]);

                // Magnifiers, not a bare plus and a minus: the one makes the graph larger, the other smaller again.
                await page.evaluate(() => (window as unknown as { __wg: Drawn }).__wg.onEngineStop(() => {}));
                const before = await zoom();
                await page.getByRole('button', { name: closer }).and(page.locator(':has(.lucide-zoom-in)')).click();
                await expect.poll(zoom, where).toBeCloseTo(before * 1.4, 2);
                await page.getByRole('button', { name: farther }).and(page.locator(':has(.lucide-zoom-out)')).click();
                await expect.poll(zoom, where).toBeCloseTo(before, 2);
            }
        }
    } finally {
        await speak(page, found);
    }
});

test('the graph has a word for a person without a name, and their own form does not take it for one', async ({ page }) => {
    const found = await stored(page);
    await page.route('**/os/weave/graph*', (route) => route.fulfill({ json: {
        nodes: [{ id: 'n1', label: 'Ви', kind: 'person', self: true, nameless: true, props: { role: 'Gardener' } }, { id: 'n2', label: 'Tom', kind: 'topic', self: false, props: {} }],
        links: [{ source: 'n1', target: 'n2', relation: 'part_of' }], self: 'n1', focus: null,
    } }));

    try {
        await speak(page, 'uk');
        await expect(page.locator('html')).toHaveAttribute('lang', 'uk');
        await openGraph(page);
        await pick(page, 'Ви');
        await expect(page.locator('.os-nodepop__sub')).toHaveText('тема: 1');
        await page.locator('[data-act="pop-edit"]').click();
        await expect(page.locator('.os-nedit__title')).toHaveText('Ви');
        await expect(page.locator('#we-role')).toHaveValue('Gardener');
        await expect(page.locator('#we-name')).toHaveValue('');
        await expect(page.locator('#we-name')).toHaveAttribute('placeholder', 'Ваше ім’я');
    } finally {
        await speak(page, found);
    }
});
