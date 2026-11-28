import { describe, expect, it } from 'vitest';
import cookieCases from '../../tests/fixtures/cookie.json';
import selectorCases from '../../tests/fixtures/selector.json';
import trialCases from '../../tests/fixtures/trials.json';
import { decodeAssignments, decodeTrials, encodeAssignments, weightedSelector } from '../src/index';
import type { Snapshot } from '../src/index';

describe('selector parity with the PHP implementation', () => {
    for (const fixture of selectorCases) {
        for (const [random, expected] of fixture.picks as [number, string][]) {
            it(`${fixture.name} at ${random}`, () => {
                const snapshot: Snapshot = { enabled: true, control: fixture.control, type: 'weights', version: 1, payload: fixture.payload };

                expect(weightedSelector.select(snapshot, random)).toBe(expected);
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
