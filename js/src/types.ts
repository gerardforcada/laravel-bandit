export type VariantStatus = 'active' | 'retired' | 'winner';

export interface WeightEntry {
    weight: number;
    status: VariantStatus;
}

/** segment => variant => entry */
export type WeightsPayload = Record<string, Record<string, WeightEntry>>;

/** What is known about a visitor: attribute => value, for example { device: 'mobile' }. */
export type Attributes = Record<string, unknown>;

/** One variant's model in a "linear" snapshot. */
export interface LinearModel {
    theta: number[];
    inverse: number[][];
    /** Whether the variant has been seen enough for its model to be trusted. */
    proven: boolean;
}

export interface LinearPayload {
    alpha?: number;
    variants?: Record<string, LinearModel>;
}

/** One experiment as the application publishes it. */
export interface Snapshot {
    enabled: boolean;
    control: string;
    /** Visitor attributes that split the results, each with the values it is told apart by. */
    segments?: Record<string, string[]>;
    type: string | null;
    version: number | null;
    payload: unknown;
}

/** The request-path half of a policy: chooses a variant from a snapshot. */
export interface Selector {
    /** @param random Uniform number in [0, 1). */
    select(snapshot: Snapshot, random: number, attributes?: Attributes): string;
    /** Whether a variant the visitor already holds may still be served. */
    serves(snapshot: Snapshot, variant: string, attributes?: Attributes): boolean;
}
