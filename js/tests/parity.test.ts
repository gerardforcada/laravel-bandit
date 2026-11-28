import { describe, expect, it } from 'vitest';
import cookieCases from '../../tests/fixtures/cookie.json';
import linearCases from '../../tests/fixtures/linear.json';
import selectorCases from '../../tests/fixtures/selector.json';
import segmentCases from '../../tests/fixtures/segments.json';
import trialCases from '../../tests/fixtures/trials.json';
import { decodeAssignments, decodeTrials, encodeAssignments, featuresOf, linearSelector, segmentOf, weightedSelector } from '../src/index';
import type { Snapshot } from '../src/index';

describe('selector parity with the PHP implementation', () => {
    for (const fixture of selectorCases as Array<Record<string, unknown>>) {
        for (const [random, expected] of fixture.picks as [number, string][]) {
            it(`${fixture.name} at ${random}`, () => {
                const snapshot: Snapshot = {
                    enabled: true,
                    control: fixture.control as string,
                    segments: fixture.segments as Record<string, string[]> | undefined,
                    type: 'weights',
                    version: 1,
                    payload: fixture.payload,
                };

                expect(weightedSelector.select(snapshot, random, fixture.attributes as Record<string, unknown> | undefined)).toBe(expected);
            });
        }
    }

    it('keeps serving held variants unless they are retired', () => {
        const snapshot: Snapshot = {
            enabled: true,
            control: 'a',
            type: 'weights',
            version: 1,
            payload: { '*': { a: { weight: 1, status: 'winner' }, b: { weight: 0, status: 'retired' }, c: { weight: 0, status: 'active' } } },
        };

        expect(weightedSelector.serves(snapshot, 'a')).toBe(true);
        expect(weightedSelector.serves(snapshot, 'b')).toBe(false);
        expect(weightedSelector.serves(snapshot, 'c')).toBe(true);
        expect(weightedSelector.serves(snapshot, 'nope')).toBe(false);
        expect(weightedSelector.serves(snapshot, 'toString')).toBe(false);
    });
});

describe('cookie parity with the PHP implementation', () => {
    for (const fixture of cookieCases) {
        it(`encodes and decodes "${fixture.value}"`, () => {
            expect(encodeAssignments(fixture.assignments as Record<string, string>)).toBe(fixture.value);
            expect(decodeAssignments(fixture.value)).toEqual(fixture.assignments);
        });
    }

    it('drops anything that is not a pair', () => {
        expect(decodeAssignments('x~home.b~.~a.b.c~<script>.a')).toEqual({ home: 'b' });
        expect(decodeAssignments(null)).toEqual({});
    });
});

describe('trial cookie parity with the PHP implementation', () => {
    for (const fixture of trialCases) {
        it(`decodes "${fixture.value}"`, () => {
            expect(decodeTrials(fixture.value)).toEqual(fixture.trials);
        });
    }

    it('drops entries that are malformed', () => {
        expect(decodeTrials('hero.b~hero.b.soon~.b.5~plan.x.1800000000~plan.y')).toEqual({ plan: { variant: 'x', until: 1800000000 } });
    });
});

describe('segment parity with the PHP implementation', () => {
    for (const fixture of segmentCases) {
        it(`places ${JSON.stringify(fixture.attributes)} in "${fixture.segment}"`, () => {
            const snapshot: Snapshot = { enabled: true, control: 'a', segments: fixture.segments as Record<string, string[]>, type: 'weights', version: 1, payload: {} };

            expect(segmentOf(snapshot, fixture.attributes as Record<string, unknown>)).toBe(fixture.segment);
        });
    }

    it('places everyone together when the snapshot declares no segments or nothing is known', () => {
        const snapshot: Snapshot = { enabled: true, control: 'a', type: 'weights', version: 1, payload: {} };

        expect(segmentOf(snapshot, { device: 'mobile' })).toBe('*');
        expect(segmentOf({ ...snapshot, segments: { device: ['mobile'] } })).toBe('other');
        expect(segmentOf({ ...snapshot, segments: { toString: ['mobile'] } }, {})).toBe('other');
    });

    it('keeps a held variant by the status it has in the visitor\'s segment', () => {
        const snapshot: Snapshot = {
            enabled: true,
            control: 'a',
            segments: { device: ['mobile', 'desktop'] },
            type: 'weights',
            version: 1,
            payload: {
                '*': { a: { weight: 1, status: 'active' }, b: { weight: 0, status: 'active' } },
                mobile: { a: { weight: 0, status: 'retired' }, b: { weight: 1, status: 'active' } },
            },
        };

        expect(weightedSelector.serves(snapshot, 'a', { device: 'mobile' })).toBe(false);
        expect(weightedSelector.serves(snapshot, 'a', { device: 'desktop' })).toBe(true);
        expect(weightedSelector.serves(snapshot, 'a')).toBe(true);
    });
});

describe('linear selector parity with the PHP implementation', () => {
    for (const fixture of linearCases as Array<Record<string, unknown>>) {
        for (const [attributes, random, expected] of fixture.picks as [Record<string, unknown>, number, string][]) {
            it(`${fixture.name}: ${JSON.stringify(attributes)} at ${random}`, () => {
                const snapshot: Snapshot = {
                    enabled: true,
                    control: fixture.control as string,
                    segments: fixture.segments as Record<string, string[]>,
                    type: 'linear',
                    version: 1,
                    payload: fixture.payload,
                };

                expect(linearSelector.select(snapshot, random, attributes)).toBe(expected);
            });
        }
    }

    const snapshot: Snapshot = {
        enabled: true,
        control: 'a',
        segments: { device: ['mobile', 'desktop'], country: ['es'] },
        type: 'linear',
        version: 1,
        payload: { variants: { a: { theta: [0.5, 0, 0, 0], inverse: [[0, 0, 0, 0], [0, 0, 0, 0], [0, 0, 0, 0], [0, 0, 0, 0]], proven: true } } },
    };

    it('encodes attributes like the application', () => {
        expect(featuresOf(snapshot, { device: 'desktop', country: 'es' })).toEqual([1, 0, 1, 1]);
        expect(featuresOf(snapshot, { device: 'mobile', country: 'fr' })).toEqual([1, 1, 0, 0]);
        expect(featuresOf(snapshot, { device: 'other', country: 5 })).toEqual([1, 0, 0, 0]);
        expect(featuresOf(snapshot)).toEqual([1, 0, 0, 0]);
        expect(featuresOf({ ...snapshot, segments: undefined }, { device: 'mobile' })).toEqual([1]);
        expect(featuresOf({ ...snapshot, segments: { toString: ['mobile'] } }, {})).toEqual([1, 0]);
    });

    it('keeps serving a held variant while the snapshot has a model for it', () => {
        expect(linearSelector.serves(snapshot, 'a')).toBe(true);
        expect(linearSelector.serves(snapshot, 'b')).toBe(false);
        expect(linearSelector.serves(snapshot, 'toString')).toBe(false);
        expect(linearSelector.serves({ ...snapshot, payload: null }, 'a')).toBe(false);
        expect(linearSelector.serves({ ...snapshot, payload: {} }, 'a')).toBe(false);
    });

    it('gives the control for a snapshot without models, and ignores malformed ones', () => {
        expect(linearSelector.select({ ...snapshot, payload: null }, 0.5)).toBe('a');
        expect(linearSelector.select({ ...snapshot, payload: {} }, 0.5)).toBe('a');
        expect(linearSelector.select({ ...snapshot, payload: { variants: { b: { proven: true } } } }, 0.5)).toBe('a');
        expect(linearSelector.select({ ...snapshot, payload: { variants: { b: { theta: [1, 2, 3, 4], proven: true } } } }, 0.5)).toBe('a');
    });

    it('uses an exploration weight of one when the snapshot names none', () => {
        const uncertain: Snapshot = {
            enabled: true,
            control: 'a',
            type: 'linear',
            version: 1,
            payload: {
                variants: {
                    a: { theta: [0.5], inverse: [[0]], proven: true },
                    b: { theta: [0.2], inverse: [[0.16]], proven: true },
                },
            },
        };

        expect(linearSelector.select(uncertain, 0.5)).toBe('b');
    });
});
