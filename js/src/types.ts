export type VariantStatus = 'active' | 'retired' | 'winner';

export interface WeightEntry {
    weight: number;
    status: VariantStatus;
}

/** segment => variant => entry */
export type WeightsPayload = Record<string, Record<string, WeightEntry>>;

/** One experiment as the application publishes it. */
export interface Snapshot {
    enabled: boolean;
    control: string;
    type: string | null;
    version: number | null;
    payload: unknown;
}

/** The request-path half of a policy: chooses a variant from a snapshot. */
export interface Selector {
    /** @param random Uniform number in [0, 1). */
    select(snapshot: Snapshot, random: number): string;
    /** Whether a variant the visitor already holds may still be served. */
    serves(snapshot: Snapshot, variant: string): boolean;
}
