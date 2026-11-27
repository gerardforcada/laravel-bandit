import { vi } from 'vitest';
import type { Snapshot } from '../src/index';

export function weights(entries: Record<string, number | [number, 'active' | 'retired' | 'winner']>, overrides: Partial<Snapshot> = {}): Snapshot {
    const payload: Record<string, { weight: number; status: string }> = {};

    for (const [variant, entry] of Object.entries(entries)) {
        payload[variant] = Array.isArray(entry) ? { weight: entry[0], status: entry[1] } : { weight: entry, status: 'active' };
    }

    return { enabled: true, control: Object.keys(entries)[0]!, type: 'weights', version: 1, payload: { '*': payload }, ...overrides };
}

export function clearCookies(): void {
    for (const part of document.cookie.split('; ')) {
        const name = part.split('=')[0];

        if (name) {
            document.cookie = `${name}=; Max-Age=0; Path=/`;
        }
    }
}

export function cookies(): Record<string, string> {
    return Object.fromEntries(
        document.cookie
            .split('; ')
            .filter(Boolean)
            .map((part) => [part.slice(0, part.indexOf('=')), decodeURIComponent(part.slice(part.indexOf('=') + 1))]),
    );
}

/** A fetch that serves these snapshots and records every call. */
export function fakeFetch(experiments: Record<string, Snapshot> | null) {
    return vi.fn(async (url: string | URL | Request, init?: RequestInit) => {
        if (String(url).endsWith('/snapshots')) {
            return experiments === null
                ? new Response('boom', { status: 500 })
                : new Response(JSON.stringify({ experiments }), { status: 200, headers: { 'Content-Type': 'application/json' } });
        }

        return new Response(null, { status: 204 });
    });
}

/** Replace navigator.sendBeacon and return the parsed bodies it receives. */
export function fakeBeacon(accept = true): { url: string; events: unknown[] }[] {
    const sent: { url: string; events: unknown[] }[] = [];

    Object.defineProperty(navigator, 'sendBeacon', {
        configurable: true,
        value: (url: string, body: string) => {
            if (accept) {
                sent.push({ url, events: JSON.parse(body).events });
            }

            return accept;
        },
    });

    return sent;
}

export const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
