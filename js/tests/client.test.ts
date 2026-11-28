import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Bandit } from '../src/index';
import { clearCookies, cookies, fakeBeacon, fakeFetch, tick, weights } from './helpers';

beforeEach(() => {
    clearCookies();
    document.body.innerHTML = '';
});

describe('choosing a variant', () => {
    it('uses the variant the application chose without loading anything', async () => {
        const fetch = fakeFetch({});
        const bandit = new Bandit({ assignments: { hero: 'b' }, fetch });

        expect(bandit.peek('hero')).toBe('b');
        expect(await bandit.variant('hero')).toBe('b');
        expect(fetch).not.toHaveBeenCalled();
        expect(cookies()).toEqual({});
    });

    it('fetches the snapshots once and picks by weight', async () => {
        const fetch = fakeFetch({ hero: weights({ a: 0.5, b: 0.3, c: 0.2 }), plan: weights({ x: 1, y: 0 }) });
        const bandit = new Bandit({ fetch, random: () => 0.6, endpoint: '/bandit/' });

        expect(bandit.peek('hero')).toBeUndefined();
        expect(await Promise.all([bandit.variant('hero'), bandit.variant('plan')])).toEqual(['b', 'x']);
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(String(fetch.mock.calls[0]![0])).toBe('/bandit/snapshots');
        expect(cookies().bandit).toBe('hero.b~plan.x');
    });

    it('writes cookies the application can read', async () => {
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0, b: 1 }) } });
        let written = '';
        const descriptor = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie')!;

        Object.defineProperty(document, 'cookie', {
            configurable: true,
            get: () => descriptor.get!.call(document),
            set: (value: string) => {
                written = value;
                descriptor.set!.call(document, value);
            },
        });

        expect(bandit.peek('hero')).toBe('b');
        expect(written).toBe('bandit=hero.b; Max-Age=2592000; Path=/; SameSite=Lax; Secure');

        delete (document as unknown as Record<string, unknown>).cookie;
    });

    it('keeps the variant the visitor already holds', async () => {
        document.cookie = 'bandit=hero.c~plan.x; Path=/';
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 1, b: 0, c: 0 }) } });

        expect(await bandit.variant('hero')).toBe('c');
        expect(cookies().bandit).toBe('hero.c~plan.x');
    });

    it('reassigns a visitor whose variant was retired or removed', async () => {
        document.cookie = 'bandit=hero.c~plan.gone; Path=/';
        const bandit = new Bandit({
            snapshots: { hero: weights({ a: 0, b: 1, c: [0, 'retired'] }), plan: weights({ x: 0, y: 1 }) },
        });

        expect(await bandit.variant('hero')).toBe('b');
        expect(await bandit.variant('plan')).toBe('y');
        expect(cookies().bandit).toBe('hero.b~plan.y');
    });

    it('gives the control of a disabled experiment and writes nothing', async () => {
        document.cookie = 'bandit=hero.b; Path=/';
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0, b: 1 }, { enabled: false }) } });

        expect(await bandit.variant('hero')).toBe('a');
        expect(cookies().bandit).toBe('hero.b');
    });

    it('gives the control of an experiment that has not learned yet', async () => {
        const bandit = new Bandit({ snapshots: { hero: { enabled: false, control: 'a', type: null, version: null, payload: null } } });

        expect(await bandit.variant('hero')).toBe('a');
        expect(cookies()).toEqual({});
    });

    it('chooses from a linear snapshot by the visitor\'s attributes', async () => {
        const model = (theta: number[]) => ({ theta, inverse: [[0, 0], [0, 0]], proven: true });
        const linear = {
            enabled: true,
            control: 'a',
            segments: { device: ['mobile'] },
            type: 'linear',
            version: 1,
            payload: { alpha: 1, variants: { a: model([0.3, -0.2]), b: model([0.1, 0.4]) } },
        };

        expect(new Bandit({ snapshots: { hero: linear }, attributes: { device: 'mobile' } }).peek('hero')).toBe('b');
        clearCookies();
        expect(new Bandit({ snapshots: { hero: linear }, attributes: { device: 'desktop' } }).peek('hero')).toBe('a');
        expect(cookies().bandit).toBe('hero.a');
    });

    it('gives the control for a snapshot type it cannot select from', async () => {
        const bandit = new Bandit({ snapshots: { hero: { enabled: true, control: 'a', type: 'quantum', version: 1, payload: {} } } });

        expect(await bandit.variant('hero')).toBe('a');
    });

    it('answers null for an unknown experiment', async () => {
        const bandit = new Bandit({ fetch: fakeFetch({}) });

        expect(await bandit.variant('nope')).toBeNull();
    });

    it('falls back to the held variant, or null, when the snapshots cannot be fetched', async () => {
        document.cookie = 'bandit=hero.c; Path=/';
        const bandit = new Bandit({ fetch: fakeFetch(null) });

        expect(await bandit.variant('hero')).toBe('c');
        expect(await bandit.variant('plan')).toBeNull();

        const offline = new Bandit({
            fetch: async () => {
                throw new TypeError('offline');
            },
        });

        expect(await offline.variant('plan')).toBeNull();
    });

    it('chooses by the weights of the visitor\'s segment', async () => {
        const segmented = {
            ...weights({ a: 1, b: 0 }),
            segments: { device: ['mobile', 'desktop'] },
            payload: {
                '*': { a: { weight: 1, status: 'active' }, b: { weight: 0, status: 'active' } },
                mobile: { a: { weight: 0, status: 'retired' }, b: { weight: 1, status: 'active' } },
            },
        };

        expect(new Bandit({ snapshots: { hero: segmented }, attributes: { device: 'mobile' } }).peek('hero')).toBe('b');
        clearCookies();
        expect(new Bandit({ snapshots: { hero: segmented }, attributes: { device: 'desktop' } }).peek('hero')).toBe('a');
        clearCookies();
        expect(new Bandit({ snapshots: { hero: segmented } }).peek('hero')).toBe('a');

        // Held a, which is retired for mobile visitors only.
        document.cookie = 'bandit=hero.a; Path=/';
        expect(new Bandit({ snapshots: { hero: segmented }, attributes: { device: 'mobile' } }).peek('hero')).toBe('b');
    });

    it('gives the same answer every time it is asked', async () => {
        let calls = 0;
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0.5, b: 0.5 }) }, random: () => (calls++ === 0 ? 0.9 : 0.1) });
        clearCookies();

        expect(bandit.peek('hero')).toBe('b');
        clearCookies();
        expect(bandit.peek('hero')).toBe('b');
    });

    it('follows the weights over many visitors', () => {
        const counts: Record<string, number> = { a: 0, b: 0, c: 0 };

        for (let i = 0; i < 3000; i++) {
            clearCookies();
            counts[new Bandit({ snapshots: { hero: weights({ a: 0.7, b: 0.3, c: 0 }) } }).peek('hero')!]!++;
        }

        expect(counts.c).toBe(0);
        expect(counts.a! / 3000).toBeGreaterThan(0.65);
        expect(counts.a! / 3000).toBeLessThan(0.75);
    });
});

describe('cookies', () => {
    it('ignores a cookie that cannot be decoded', async () => {
        document.cookie = 'bandit=%E0%A4%A; Path=/';
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0, b: 1 }) } });

        expect(await bandit.variant('hero')).toBe('b');
    });

    it('writes the configured domain, path, lifetime and policy', () => {
        const written: string[] = [];
        const descriptor = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie')!;

        Object.defineProperty(document, 'cookie', {
            configurable: true,
            get: () => descriptor.get!.call(document),
            set: (value: string) => written.push(value),
        });

        new Bandit({
            snapshots: { hero: weights({ a: 0, b: 1 }) },
            cookie: { name: 'ab', domain: 'shop.test', path: '/app', lifetime: 1, sameSite: 'strict' },
        }).peek('hero');

        delete (document as unknown as Record<string, unknown>).cookie;

        expect(written).toEqual(['ab=hero.b; Max-Age=86400; Path=/app; SameSite=Strict; Domain=shop.test; Secure']);
    });

    it('reads the cookies under their configured names', async () => {
        document.cookie = 'ab=hero.a; Path=/';
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0, b: 1 }) }, cookie: { name: 'ab' } });

        expect(await bandit.variant('hero')).toBe('a');
    });

    it('creates a visitor id without crypto.randomUUID', async () => {
        fakeBeacon();
        const original = crypto.randomUUID;

        Object.defineProperty(crypto, 'randomUUID', { configurable: true, value: undefined });
        new Bandit().reward('signup');
        Object.defineProperty(crypto, 'randomUUID', { configurable: true, value: original });
        await tick();

        expect(cookies().bandit_vid).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/);
    });

    it('replaces a visitor id that is not valid', async () => {
        fakeBeacon();
        document.cookie = 'bandit_vid=short; Path=/';

        new Bandit().reward('signup');
        await tick();

        expect(cookies().bandit_vid).toMatch(/^[0-9a-f-]{36}$/);
    });
});

describe('loading snapshots', () => {
    it('treats a response without an experiments object as empty', async () => {
        const list = new Bandit({ fetch: async () => Response.json({ experiments: [] }) });
        const missing = new Bandit({ fetch: async () => Response.json({}) });

        expect(await list.variant('hero')).toBeNull();
        expect(await missing.variant('hero')).toBeNull();
    });

    it('fetches the snapshots from where they are published', async () => {
        fakeBeacon();
        const calls: string[] = [];
        const bandit = new Bandit({
            snapshotsUrl: 'https://cdn.shop.test/bandit/snapshots.json',
            fetch: async (url) => {
                calls.push(String(url));

                return Response.json({ experiments: { hero: weights({ a: 0, b: 1 }) } });
            },
        });

        expect(await bandit.variant('hero')).toBe('b');
        expect(calls).toEqual(['https://cdn.shop.test/bandit/snapshots.json']);
    });

    it('resolves at once when the snapshots are already here', async () => {
        const fetch = fakeFetch({});
        const bandit = new Bandit({ snapshots: {}, fetch });

        await bandit.load();

        expect(fetch).not.toHaveBeenCalled();
    });

    it('uses the browser fetch by default', async () => {
        const spy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({ experiments: { hero: weights({ a: 0, b: 1 }) } }));

        expect(await new Bandit().variant('hero')).toBe('b');
        expect(String(spy.mock.calls[0]![0])).toBe('/bandit/snapshots');

        spy.mockRestore();
    });
});

describe('reporting', () => {
    it('batches events into one beacon and creates the visitor id', async () => {
        const sent = fakeBeacon();
        const bandit = new Bandit({ assignments: { hero: 'b' } });

        bandit.impression('hero');
        bandit.impression('hero');
        bandit.reward('signup');
        bandit.reward('purchase', 49.5);

        expect(sent).toEqual([]);
        await tick();

        expect(sent).toEqual([
            {
                url: '/bandit/events',
                events: [
                    { type: 'impression', experiment: 'hero', variant: 'b' },
                    { type: 'reward', goal: 'signup', value: 1 },
                    { type: 'reward', goal: 'purchase', value: 49.5 },
                ],
            },
        ]);
        expect(cookies().bandit_vid).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('keeps the visitor id the application set', async () => {
        fakeBeacon();
        document.cookie = 'bandit_vid=7b0e6a52-0b0e-4c59-9f1c-2f6f6f0c1a11; Path=/';

        new Bandit().reward('signup');
        await tick();

        expect(cookies().bandit_vid).toBe('7b0e6a52-0b0e-4c59-9f1c-2f6f6f0c1a11');
    });

    it('reports nothing while the application says the impression is counted', async () => {
        const sent = fakeBeacon();
        const soon = Math.floor(Date.now() / 1000) + 600;
        document.cookie = `bandit_seen=hero.b.${soon}~plan.x.1~video.a.${soon}; Path=/`;
        const bandit = new Bandit({ assignments: { hero: 'b', plan: 'x', video: 'c' } });

        bandit.impression('hero');
        bandit.impression('plan');
        bandit.impression('video');
        await tick();

        // hero is covered; plan's trial has ended; video is covered for another variant.
        expect(sent[0]!.events).toEqual([
            { type: 'impression', experiment: 'plan', variant: 'x' },
            { type: 'impression', experiment: 'video', variant: 'c' },
        ]);
    });

    it('reports nothing for an experiment without a variant', async () => {
        const sent = fakeBeacon();
        const bandit = new Bandit({ snapshots: {} });

        bandit.impression('nope');
        await tick();

        expect(sent).toEqual([]);
    });

    it('reports the impressions marked in the page', async () => {
        const sent = fakeBeacon();
        document.body.innerHTML = `
            <template data-bandit-impression="hero.b"></template><p>BBB</p>
            <template data-bandit-impression="plan.x"></template>
            <template data-bandit-impression="broken"></template>
            <template data-bandit-impression="hero.b"></template>`;

        new Bandit().track();
        await tick();

        expect(sent[0]!.events).toEqual([
            { type: 'impression', experiment: 'hero', variant: 'b' },
            { type: 'impression', experiment: 'plan', variant: 'x' },
        ]);
    });

    it('falls back to fetch when the beacon is refused', async () => {
        fakeBeacon(false);
        const fetch = fakeFetch({});
        const bandit = new Bandit({ fetch, endpoint: 'https://shop.test/bandit' });

        bandit.reward('signup');
        bandit.flush();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(String(fetch.mock.calls[0]![0])).toBe('https://shop.test/bandit/events');
        expect(fetch.mock.calls[0]![1]).toMatchObject({ method: 'POST', keepalive: true, body: '{"events":[{"type":"reward","goal":"signup","value":1}]}' });
    });
});
