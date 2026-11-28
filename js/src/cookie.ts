const PAIR = /^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/;

/**
 * Encodes assignments as "experiment.variant~experiment.variant", sorted by experiment,
 * exactly as the application does.
 */
export function encodeAssignments(assignments: Record<string, string>): string {
    return Object.keys(assignments)
        .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))
        .map((experiment) => `${experiment}.${assignments[experiment]}`)
        .join('~');
}

export function decodeAssignments(value: string | null | undefined): Record<string, string> {
    const assignments: Record<string, string> = {};

    for (const pair of (value ?? '').split('~')) {
        const match = PAIR.exec(pair);

        if (match) {
            assignments[match[1]!] = match[2]!;
        }
    }

    return assignments;
}

const TRIAL = /^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([0-9]{1,12})$/;

/**
 * Decodes the trials the application says the visitor has open, by experiment. `until`
 * is the unix time the trial stops taking rewards.
 */
export function decodeTrials(value: string | null | undefined): Record<string, { variant: string; until: number }> {
    const trials: Record<string, { variant: string; until: number }> = {};

    for (const entry of (value ?? '').split('~')) {
        const match = TRIAL.exec(entry);

        if (match) {
            trials[match[1]!] = { variant: match[2]!, until: Number(match[3]) };
        }
    }

    return trials;
}

export interface CookieOptions {
    /** Cookie holding the assignments. */
    name: string;
    /** Cookie holding the visitor id. */
    visitor: string;
    /** Cookie in which the application notes the impressions it already counted. */
    trials: string;
    /** Days the cookies live. */
    lifetime: number;
    path: string;
    domain: string | null;
    sameSite: 'lax' | 'strict' | 'none';
}

export const defaultCookie: CookieOptions = {
    name: 'bandit',
    visitor: 'bandit_vid',
    trials: 'bandit_seen',
    lifetime: 30,
    path: '/',
    domain: null,
    sameSite: 'lax',
};

export function readCookie(name: string): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    for (const part of document.cookie.split('; ')) {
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

export function writeCookie(name: string, value: string, options: CookieOptions): void {
    if (typeof document === 'undefined') {
        return;
    }

    const parts = [
        `${name}=${encodeURIComponent(value)}`,
        `Max-Age=${Math.round(options.lifetime * 86400)}`,
        `Path=${options.path}`,
        `SameSite=${options.sameSite[0]!.toUpperCase()}${options.sameSite.slice(1)}`,
    ];

    if (options.domain) {
        parts.push(`Domain=${options.domain}`);
    }

    if (typeof location !== 'undefined' && location.protocol === 'https:') {
        parts.push('Secure');
    }

    document.cookie = parts.join('; ');
}
