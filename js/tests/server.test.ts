// @vitest-environment node
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Bandit, weightedSelector } from '../src/index';
import { readCookie, writeCookie, defaultCookie } from '../src/cookie';
import { weights } from './helpers';

// Outside a browser there is no document, and there may be no fetch, navigator or crypto.
describe('without a browser', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('reads no cookie and writes none', () => {
        expect(readCookie('bandit')).toBeNull();
        expect(() => writeCookie('bandit', 'hero.b', defaultCookie)).not.toThrow();
    });

    it('still chooses from snapshots it was given', () => {
        const bandit = new Bandit({ snapshots: { hero: weights({ a: 0, b: 1 }) } });

        expect(bandit.peek('hero')).toBe('b');
    });

    it('answers null when there is no fetch to load the snapshots with', async () => {
        vi.stubGlobal('fetch', undefined);

        expect(await new Bandit().variant('hero')).toBeNull();
    });

    it('drops events quietly when there is nothing to send them with', () => {
        vi.stubGlobal('fetch', undefined);
        vi.stubGlobal('navigator', undefined);
        const bandit = new Bandit({ assignments: { hero: 'b' } });

        bandit.impression('hero');

        expect(() => bandit.flush()).not.toThrow();
    });

    it('sends events with fetch when there is no beacon', () => {
        vi.stubGlobal('navigator', {});
        const fetch = vi.fn(async () => new Response(null, { status: 204 }));
        const bandit = new Bandit({ fetch });

        bandit.reward('signup');
        bandit.flush();

        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('ignores a failing fetch when sending events', async () => {
        vi.stubGlobal('navigator', undefined);
        const bandit = new Bandit({ fetch: vi.fn(async () => Promise.reject(new TypeError('offline'))) });

        bandit.reward('signup');
        bandit.flush();

        await new Promise((resolve) => setTimeout(resolve, 0));
    });
});

describe('weighted selector edge cases', () => {
    it('gives the control when the snapshot has no payload', () => {
        const snapshot = { enabled: true, control: 'a', type: 'weights', version: 1, payload: null };

        expect(weightedSelector.select(snapshot, 0.5)).toBe('a');
        expect(weightedSelector.serves(snapshot, 'a')).toBe(false);
    });
});
