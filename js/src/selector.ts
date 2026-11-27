import type { Selector, Snapshot, WeightEntry, WeightsPayload } from './types.js';

const ALL = '*';

function entries(snapshot: Snapshot): Record<string, WeightEntry> {
    return (snapshot.payload as WeightsPayload | null)?.[ALL] ?? {};
}

/**
 * Weighted random choice over a "weights" snapshot. Variants are walked in byte order
 * so every implementation maps the same random number to the same variant.
 */
export const weightedSelector: Selector = {
    select(snapshot, random) {
        const all = entries(snapshot);
        const names = Object.keys(all)
            .filter((name) => all[name]!.weight > 0 && all[name]!.status !== 'retired')
            .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0));

        if (names.length === 0) {
            return snapshot.control;
        }

        const total = names.reduce((sum, name) => sum + all[name]!.weight, 0);
        const target = random * total;
        let cumulative = 0;

        for (const name of names) {
            cumulative += all[name]!.weight;

            if (target < cumulative) {
                return name;
            }
        }

        return names[names.length - 1]!;
    },

    serves(snapshot, variant) {
        const all = entries(snapshot);

        return Object.prototype.hasOwnProperty.call(all, variant) && all[variant]!.status !== 'retired';
    },
};

/** Selectors by snapshot type. */
export const selectors: Record<string, Selector> = {
    weights: weightedSelector,
};

/**
 * The variant for a visitor who may already hold one. Null when the experiment is not
 * running: unknown, switched off, not learned yet, or of a type this client cannot select.
 */
export function resolve(
    snapshot: Snapshot | undefined,
    held: string | undefined,
    random: () => number,
): { variant: string; assigned: boolean } | null {
    const selector = snapshot && snapshot.type !== null ? selectors[snapshot.type] : undefined;

    if (!snapshot || !snapshot.enabled || !selector) {
        return null;
    }

    if (held !== undefined && selector.serves(snapshot, held)) {
        return { variant: held, assigned: false };
    }

    return { variant: selector.select(snapshot, random()), assigned: true };
}
