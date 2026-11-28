// @vitest-environment node
import { afterEach, describe, expect, it, vi } from 'vitest';
import worker from '../examples/edge-worker';
import { assign, getCookie, setCookie } from '../src/index';
import { weights } from './helpers';

describe('assign', () => {
    const snapshots = {
        hero: weights({ a: 0.5, b: 0.5 }),
        plan: weights({ x: 0, y: 1 }),
        paused: weights({ p: 0, q: 1 }, { enabled: false }),
    };

    it('chooses a variant for every running experiment', () => {
        expect(assign(null, snapshots, { random: () => 0.7 })).toEqual({
            assignments: { hero: 'b', plan: 'y' },
            value: 'hero.b~plan.y',
            changed: true,
        });
    });

    it('keeps what the visitor holds and reports no change', () => {
        expect(assign('hero.a~other.z~plan.y', snapshots)).toEqual({
            assignments: { hero: 'a', other: 'z', plan: 'y' },
            value: 'hero.a~other.z~plan.y',
            changed: false,
        });
    });

    it('replaces a retired or unknown variant', () => {
        const result = assign('hero.gone~plan.x', { hero: weights({ a: 1, b: 0 }), plan: weights({ x: [0, 'retired'], y: 1 }) });

        expect(result.value).toBe('hero.a~plan.y');
        expect(result.changed).toBe(true);
    });

    it('only looks at the experiments asked for', () => {
        expect(assign(null, snapshots, { experiments: ['plan', 'nope'] }).value).toBe('plan.y');
    });

    it('chooses by the weights of the visitor\'s segment', () => {
        const segmented = {
            ...weights({ a: 1, b: 0 }),
            segments: { device: ['mobile'] },
            payload: {
                '*': { a: { weight: 1, status: 'active' }, b: { weight: 0, status: 'active' } },
                mobile: { a: { weight: 0, status: 'active' }, b: { weight: 1, status: 'active' } },
            },
        };

        expect(assign(null, { hero: segmented }, { attributes: { device: 'mobile' } }).value).toBe('hero.b');
        expect(assign(null, { hero: segmented }, { attributes: { device: 'tv' } }).value).toBe('hero.a');
        expect(assign(null, { hero: segmented }).value).toBe('hero.a');
    });

    it('leaves a switched off experiment alone', () => {
        expect(assign('paused.q', snapshots, { experiments: ['paused'] })).toMatchObject({ value: 'paused.q', changed: false });
        expect(assign(null, snapshots, { experiments: ['paused'] })).toMatchObject({ value: '', changed: false });
    });
});

describe('cookie headers', () => {
    it('reads one cookie', () => {
        expect(getCookie('a=1; bandit=hero.b~plan.y; c=3', 'bandit')).toBe('hero.b~plan.y');
        expect(getCookie('xbandit=1; bandit_vid=2', 'bandit')).toBeNull();
        expect(getCookie(null, 'bandit')).toBeNull();
        expect(getCookie('bandit=%E0%A4%A', 'bandit')).toBeNull();
    });

    it('adds or replaces one cookie', () => {
        expect(setCookie(null, 'bandit', 'hero.b')).toBe('bandit=hero.b');
        expect(setCookie('a=1; bandit=hero.a; c=3', 'bandit', 'hero.b')).toBe('a=1; c=3; bandit=hero.b');
        expect(setCookie('bandit_vid=7', 'bandit', 'hero.b')).toBe('bandit_vid=7; bandit=hero.b');
    });
});

describe('edge worker example', () => {
    afterEach(() => vi.unstubAllGlobals());

    function origin(experiments: unknown) {
        const calls: Request[] = [];

        vi.stubGlobal(
            'fetch',
            vi.fn(async (input: Request | string) => {
                if (typeof input === 'string') {
                    return experiments === null ? Promise.reject(new TypeError('down')) : Response.json({ experiments });
                }

                calls.push(input);

                return new Response('page', { headers: { 'Cache-Control': 'public, max-age=60' } });
            }),
        );

        return calls;
    }

    it('assigns a new visitor, tells the origin and sends the cookie', async () => {
        const calls = origin({ hero: weights({ a: 0, b: 1 }) });

        const response = await worker.fetch(new Request('https://example.com/', { headers: { Cookie: 'session=abc' } }));

        expect(calls[0]!.headers.get('Cookie')).toBe('session=abc; bandit=hero.b');
        expect(await response.text()).toBe('page');
        expect(response.headers.get('Set-Cookie')).toBe('bandit=hero.b; Max-Age=2592000; Path=/; SameSite=Lax; Secure');
        expect(response.headers.get('Cache-Control')).toBe('public, max-age=60');
    });

    it('passes a visitor who holds every variant straight through', async () => {
        const calls = origin({ hero: weights({ a: 0, b: 1 }) });
        const request = new Request('https://example.com/', { headers: { Cookie: 'bandit=hero.a' } });

        const response = await worker.fetch(request);

        expect(calls[0]).toBe(request);
        expect(response.headers.get('Set-Cookie')).toBeNull();
    });

    it('passes everything through when the snapshots cannot be fetched', async () => {
        const calls = origin(null);
        const request = new Request('https://example.com/');

        const response = await worker.fetch(request);

        expect(calls[0]).toBe(request);
        expect(response.headers.get('Set-Cookie')).toBeNull();
    });
});
