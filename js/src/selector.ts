import type { Attributes, LinearModel, LinearPayload, Selector, Snapshot, WeightEntry, WeightsPayload } from './types.js';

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

/**
 * A visitor's attributes as numbers: a constant 1, then for each declared value of each
 * attribute a 1 when the visitor has it and a 0 when not. Exactly as the application
 * encodes them.
 */
export function featuresOf(snapshot: Snapshot, attributes: Attributes = {}): number[] {
    const features = [1];

    for (const [attribute, values] of Object.entries(snapshot.segments ?? {})) {
        const value = Object.prototype.hasOwnProperty.call(attributes, attribute) ? attributes[attribute] : undefined;

        for (const declared of values) {
            features.push(value === declared ? 1 : 0);
        }
    }

    return features;
}

const dot = (a: number[], b: number[]): number => a.reduce((sum, value, index) => sum + value * b[index]!, 0);

/** The models that fit the snapshot's declaration: one number per feature, and a square matrix of them. */
function models(snapshot: Snapshot, size: number): Record<string, LinearModel> {
    const variants = (snapshot.payload as LinearPayload | null)?.variants ?? {};
    const fitting: Record<string, LinearModel> = {};

    for (const name of Object.keys(variants)) {
        const model = variants[name]!;

        if (model.theta?.length === size && model.inverse?.length === size) {
            fitting[name] = model;
        }
    }

    return fitting;
}

/**
 * Chooses from a "linear" snapshot: the variant whose model expects the most of this
 * visitor, counting what it does not know yet in its favour. Each variant not seen
 * enough yet gets an even share of the visitors instead.
 */
export const linearSelector: Selector = {
    select(snapshot, random, attributes) {
        const features = featuresOf(snapshot, attributes);
        const fitting = models(snapshot, features.length);
        const names = Object.keys(fitting).sort((a, b) => (a < b ? -1 : 1));

        if (names.length === 0) {
            return snapshot.control;
        }

        const unproven = names.filter((name) => !fitting[name]!.proven);
        const pick = Math.floor(random * names.length);

        if (pick < unproven.length) {
            return unproven[pick]!;
        }

        const alpha = (snapshot.payload as LinearPayload).alpha ?? 1;
        let best: string | null = null;
        let bestScore = -Infinity;

        for (const name of names) {
            const model = fitting[name]!;

            if (!model.proven) {
                continue;
            }

            const uncertainty = Math.max(dot(features, model.inverse.map((row) => dot(row, features))), 0);
            const score = dot(model.theta, features) + alpha * Math.sqrt(uncertainty);

            if (score > bestScore) {
                best = name;
                bestScore = score;
            }
        }

        return best ?? unproven[unproven.length - 1]!;
    },

    serves(snapshot, variant) {
        const variants = (snapshot.payload as LinearPayload | null)?.variants ?? {};

        return Object.prototype.hasOwnProperty.call(variants, variant);
    },
};

/** Selectors by snapshot type. */
export const selectors: Record<string, Selector> = {
    weights: weightedSelector,
    linear: linearSelector,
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
