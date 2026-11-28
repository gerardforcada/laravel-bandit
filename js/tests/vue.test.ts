import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { Bandit } from '../src/index';
import { createBandit, Experiment, useVariant } from '../src/vue';
import { clearCookies, fakeBeacon, fakeFetch, tick, weights } from './helpers';

function mount(bandit: Bandit, render: () => unknown): HTMLElement {
    const root = document.createElement('div');

    document.body.appendChild(root);
    createApp({ render }).use(createBandit(bandit)).mount(root);

    return root;
}

const slots = { a: () => 'AAA', b: () => 'BBB', default: () => 'DEFAULT' };

/** Let Vue run its watchers, then let the client send what they queued. */
async function settle(): Promise<void> {
    await tick();
    await nextTick();
    await tick();
}

beforeEach(() => {
    clearCookies();
    document.body.innerHTML = '';
});

// Nothing a test queued may reach the beacon of the next one.
afterEach(settle);

describe('Experiment component', () => {
    it('renders the variant the application chose straight away and reports it', async () => {
        const sent = fakeBeacon();
        const root = mount(new Bandit({ assignments: { hero: 'b' } }), () => h(Experiment, { name: 'hero' }, slots));

        expect(root.textContent).toBe('BBB');
        await settle();
        expect(sent[0]!.events).toEqual([{ type: 'impression', experiment: 'hero', variant: 'b' }]);
    });

    it('renders the default slot until the snapshots arrive, then the variant', async () => {
        const sent = fakeBeacon();
        const bandit = new Bandit({ fetch: fakeFetch({ hero: weights({ a: 0, b: 1 }) }) });
        const root = mount(bandit, () => h(Experiment, { name: 'hero' }, { a: slots.a, b: slots.b }));

        expect(root.textContent).toBe('');
        await settle();

        expect(root.textContent).toBe('BBB');
        expect(sent).toHaveLength(1);
    });

    it('renders the default slot for a variant without one and for an unknown experiment', async () => {
        const sent = fakeBeacon();
        const bandit = new Bandit({ assignments: { hero: 'c' }, snapshots: {} });
        const root = mount(bandit, () => [h(Experiment, { name: 'hero' }, slots), h(Experiment, { name: 'nope' }, slots)]);

        expect(root.textContent).toBe('DEFAULTDEFAULT');
        await settle();
        expect(sent[0]!.events).toEqual([{ type: 'impression', experiment: 'hero', variant: 'c' }]);
    });

    it('passes the variant to the slot', () => {
        const root = mount(new Bandit({ assignments: { hero: 'b' } }), () =>
            h(Experiment, { name: 'hero' }, { default: ({ variant }: { variant: string }) => `variant ${variant}` }),
        );

        expect(root.textContent).toBe('variant b');
    });

    it('reports one impression however many times it renders', async () => {
        const sent = fakeBeacon();
        const bandit = new Bandit({ assignments: { hero: 'b' } });

        mount(bandit, () => [h(Experiment, { name: 'hero' }, slots), h(Experiment, { name: 'hero' }, slots)]);
        await settle();

        expect(sent).toHaveLength(1);
        expect(sent[0]!.events).toHaveLength(1);
    });
});

describe('plugin', () => {
    it('creates the client from options', () => {
        const root = document.createElement('div');

        createApp({ render: () => h(Experiment, { name: 'hero' }, slots) })
            .use(createBandit({ assignments: { hero: 'a' } }))
            .mount(root);

        expect(root.textContent).toBe('AAA');
    });

    it('creates a client with the defaults when given nothing', () => {
        const root = document.createElement('div');
        const fetch = vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({ experiments: {} }));

        createApp({ render: () => h(Experiment, { name: 'hero' }, slots) })
            .use(createBandit())
            .mount(root);

        expect(root.textContent).toBe('DEFAULT');
        fetch.mockRestore();
    });

    it('renders nothing without a matching or default slot', () => {
        const root = mount(new Bandit({ assignments: { hero: 'c' } }), () => h(Experiment, { name: 'hero' }, { a: slots.a }));

        expect(root.textContent).toBe('');
    });
});

describe('useVariant', () => {
    it('is null until the snapshots arrive', async () => {
        const bandit = new Bandit({ fetch: fakeFetch({ hero: weights({ a: 0, b: 1 }) }) });
        const root = mount(bandit, () =>
            h({
                setup() {
                    const variant = useVariant('hero');

                    return () => `[${variant.value}]`;
                },
            }),
        );

        expect(root.textContent).toBe('[null]');
        await settle();
        expect(root.textContent).toBe('[b]');
    });

    it('throws without the plugin', () => {
        const root = document.createElement('div');
        const app = createApp({ setup: () => () => useVariant('hero').value });
        let error: unknown;

        app.config.errorHandler = (caught) => (error = caught);
        app.mount(root);

        expect(String(error)).toContain('Install the bandit plugin');
    });
});
