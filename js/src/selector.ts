import type { Attributes, Selector, Snapshot, WeightEntry, WeightsPayload } from './types.js';

const ALL = '*';
const OTHER = 'other';

/**
 * The segment a visitor with these attributes belongs to: the value of each declared
 * attribute, joined by "|", with "other" for a value that is missing, not text or not
 * declared. Exactly as the application computes it.
 */
export function segmentOf(snapshot: Snapshot, attributes: Attributes = {}): string {
    const declared = Object.entries(snapshot.segments ?? {});

    if (declared.length === 0) {
        return ALL;
    }

    return declared
        .map(([attribute, values]) => {
            const value = Object.prototype.hasOwnProperty.call(attributes, attribute) ? attributes[attribute] : undefined;

            return typeof value === 'string' && values.includes(value) ? value : OTHER;
        })
        .join('|');
}

/** The weights of the visitor's segment, or everyone's when it has none of its own. */
function entries(snapshot: Snapshot, attributes?: Attributes): Record<string, WeightEntry> {
    const payload = (snapshot.payload as WeightsPayload | null) ?? {};
    const segment = segmentOf(snapshot, attributes);

    return (Object.prototype.hasOwnProperty.call(payload, segment) ? payload[segment] : payload[ALL]) ?? {};
}

/**
 * Weighted random choice over a "weights" snapshot. Variants are walked in byte order
 * so every implementation maps the same random number to the same variant.
 */
export const weightedSelector: Selector = {
    select(snapshot, random, attributes) {
        const all = entries(snapshot, attributes);
        const names = Object.keys(all)
            .filter((name) => all[name]!.weight > 0 && all[name]!.status !== 'retired')
            .sort((a, b) => (a < b ? -1 : 1));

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

    serves(snapshot, variant, attributes) {
        const all = entries(snapshot, attributes);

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
    attributes?: Attributes,
): { variant: string; assigned: boolean } | null {
    const selector = snapshot && snapshot.type !== null ? selectors[snapshot.type] : undefined;

    if (!snapshot || !snapshot.enabled || !selector) {
        return null;
    }

    if (held !== undefined && selector.serves(snapshot, held, attributes)) {
        return { variant: held, assigned: false };
    }

    return { variant: selector.select(snapshot, random(), attributes), assigned: true };
}
