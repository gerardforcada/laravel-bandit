import { decodeAssignments, encodeAssignments } from './cookie.js';
import { resolve } from './selector.js';
import type { Attributes, Snapshot } from './types.js';

export interface EdgeAssignment {
    /** experiment => variant, including what the visitor already held. */
    assignments: Record<string, string>;
    /** Value of the assignment cookie. */
    value: string;
    /** Whether a variant was chosen, so the visitor has to be sent the cookie. */
    changed: boolean;
}

/**
 * Chooses a variant for every running experiment the visitor holds none for, the way the
 * application would. For code that runs in front of a cache and cannot use a browser's
 * cookies: an edge worker, a proxy, a server-side renderer.
 *
 * @param held Value of the assignment cookie the request brought.
 */
export function assign(
    held: string | null | undefined,
    snapshots: Record<string, Snapshot>,
    options: { experiments?: string[]; random?: () => number; attributes?: Attributes } = {},
): EdgeAssignment {
    const assignments = decodeAssignments(held);
    const random = options.random ?? Math.random;
    let changed = false;

    for (const experiment of options.experiments ?? Object.keys(snapshots)) {
        const resolved = resolve(snapshots[experiment], assignments[experiment], random, options.attributes);

        if (resolved?.assigned) {
            assignments[experiment] = resolved.variant;
            changed = true;
        }
    }

    return { assignments, value: encodeAssignments(assignments), changed };
}

/** Read one cookie from a Cookie request header. */
export function getCookie(header: string | null | undefined, name: string): string | null {
    for (const part of (header ?? '').split(/;\s*/)) {
        const index = part.indexOf('=');

        if (index > 0 && part.slice(0, index) === name) {
            try {
                return decodeURIComponent(part.slice(index + 1));
            } catch {
                return null;
            }
        }
    }

    return null;
}

/** A Cookie request header with one cookie added or replaced. */
export function setCookie(header: string | null | undefined, name: string, value: string): string {
    const others = (header ?? '').split(/;\s*/).filter((part) => part !== '' && part.slice(0, part.indexOf('=')) !== name);

    return [...others, `${name}=${encodeURIComponent(value)}`].join('; ');
}
