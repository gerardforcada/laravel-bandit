import { type CookieOptions, decodeAssignments, decodeTrials, defaultCookie, encodeAssignments, readCookie, writeCookie } from './cookie.js';
import { resolve } from './selector.js';
import type { Attributes, Snapshot } from './types.js';

const VISITOR = /^[A-Za-z0-9-]{8,64}$/;

type BanditEvent =
    | { type: 'impression'; experiment: string; variant: string }
    | { type: 'reward'; goal: string; value: number };

export interface BanditOptions {
    /** Path or URL the application serves the package routes under. */
    endpoint?: string;
    /** Where the snapshots are, when the application publishes them somewhere else, such as a CDN. */
    snapshotsUrl?: string;
    /** What is known about the visitor, for experiments with segments. The same the application resolves. */
    attributes?: Attributes;
    /** Variants the application already chose for this visitor, e.g. shared as page props. */
    assignments?: Record<string, string>;
    /** Snapshots the application inlined in the page, to skip fetching them. */
    snapshots?: Record<string, Snapshot>;
    cookie?: Partial<CookieOptions>;
    /** Uniform numbers in [0, 1). */
    random?: () => number;
    fetch?: typeof fetch;
}

/**
 * Chooses variants in the browser from the published snapshots, and reports impressions
 * and rewards to the application.
 */
export class Bandit {
    private readonly endpoint: string;
    private readonly snapshotsUrl: string;
    private readonly attributes: Attributes;
    private readonly assignments: Record<string, string>;
    private readonly cookie: CookieOptions;
    private readonly random: () => number;
    private readonly fetcher: typeof fetch | undefined;
    private snapshots: Record<string, Snapshot> | null;
    private loading: Promise<void> | null = null;
    private queue: BanditEvent[] = [];
    private scheduled = false;
    private reported = new Set<string>();

    constructor(options: BanditOptions = {}) {
        this.endpoint = (options.endpoint ?? '/bandit').replace(/\/+$/, '');
        this.snapshotsUrl = options.snapshotsUrl ?? `${this.endpoint}/snapshots`;
        this.attributes = { ...options.attributes };
        this.assignments = { ...options.assignments };
        this.snapshots = options.snapshots ?? null;
        this.cookie = { ...defaultCookie, ...options.cookie };
        this.random = options.random ?? Math.random;
        this.fetcher = options.fetch ?? (typeof fetch === 'undefined' ? undefined : fetch.bind(globalThis));
    }

    /**
     * The visitor's variant. Null when the experiment is unknown or nothing could be
     * loaded, so the caller renders its default.
     */
    async variant(experiment: string): Promise<string | null> {
        if (this.assignments[experiment] === undefined) {
            await this.load();
        }

        return this.peek(experiment) ?? null;
    }

    /**
     * The visitor's variant when it can be told without waiting: the application chose
     * it, or the snapshots are already here. Undefined when they still have to load.
     */
    peek(experiment: string): string | null | undefined {
        const assigned = this.assignments[experiment];

        if (assigned !== undefined) {
            return assigned;
        }

        if (this.snapshots === null) {
            return undefined;
        }

        const chosen = this.choose(experiment);

        if (chosen !== null) {
            this.assignments[experiment] = chosen;
        }

        return chosen;
    }

    /** Fetch the snapshots once. Resolves even when they cannot be fetched. */
    load(): Promise<void> {
        if (this.snapshots !== null) {
            return Promise.resolve();
        }

        return (this.loading ??= this.fetchSnapshots().then((snapshots) => {
            this.snapshots = snapshots;
        }));
    }

    /**
     * Report that the visitor saw a variant. Each one is reported once per page, and not
     * at all while the application's cookie shows it already counted the impression.
     */
    impression(experiment: string, variant?: string | null): void {
        const shown = variant ?? this.peek(experiment);

        if (!shown || this.reported.has(`${experiment}.${shown}`)) {
            return;
        }

        const counted = decodeTrials(readCookie(this.cookie.trials))[experiment];

        if (counted && counted.variant === shown && counted.until > Date.now() / 1000) {
            return;
        }

        this.reported.add(`${experiment}.${shown}`);
        this.send({ type: 'impression', experiment, variant: shown });
    }

    /** Report that the visitor reached a goal. */
    reward(goal: string, value = 1): void {
        this.send({ type: 'reward', goal, value });
    }

    /** Report the impressions the application marked in the page. */
    track(root: ParentNode = document): void {
        for (const marker of root.querySelectorAll('[data-bandit-impression]')) {
            // The selector only matches elements that carry the attribute.
            const [experiment, variant] = marker.getAttribute('data-bandit-impression')!.split('.');

            if (experiment && variant) {
                this.impression(experiment, variant);
            }
        }
    }

    /** Send what is queued now instead of at the end of the current task. */
    flush(): void {
        this.scheduled = false;

        if (this.queue.length === 0) {
            return;
        }

        const body = JSON.stringify({ events: this.queue.splice(0) });
        const url = `${this.endpoint}/events`;

        if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function' && navigator.sendBeacon(url, body)) {
            return;
        }

        this.fetcher?.(url, { method: 'POST', body, keepalive: true, credentials: 'include' }).catch(() => {});
    }

    private choose(experiment: string): string | null {
        const snapshot = this.snapshots?.[experiment];
        const held = decodeAssignments(readCookie(this.cookie.name));
        const resolved = resolve(snapshot, held[experiment], this.random, this.attributes);

        if (resolved === null) {
            return snapshot ? snapshot.control : (held[experiment] ?? null);
        }

        if (resolved.assigned) {
            writeCookie(this.cookie.name, encodeAssignments({ ...held, [experiment]: resolved.variant }), this.cookie);
        }

        return resolved.variant;
    }

    private send(event: BanditEvent): void {
        this.visitor();
        this.queue.push(event);

        if (!this.scheduled) {
            this.scheduled = true;
            setTimeout(() => this.flush(), 0);
        }
    }

    /** The visitor id cookie, created when the application has not set one. */
    private visitor(): string {
        const current = readCookie(this.cookie.visitor);

        if (current !== null && VISITOR.test(current)) {
            return current;
        }

        const id = uuid();

        writeCookie(this.cookie.visitor, id, this.cookie);

        return id;
    }

    private async fetchSnapshots(): Promise<Record<string, Snapshot>> {
        try {
            const response = await this.fetcher!(this.snapshotsUrl, { headers: { Accept: 'application/json' } });

            if (!response.ok) {
                return {};
            }

            const body = (await response.json()) as { experiments?: Record<string, Snapshot> };

            return body.experiments && !Array.isArray(body.experiments) ? body.experiments : {};
        } catch {
            return {};
        }
    }
}

function uuid(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16));
}
