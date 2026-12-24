import { describe, expect, it } from 'vitest';
import { niceTicks } from '@/charts';

describe('niceTicks', () => {
    it.each([1, 7, 13, 24, 65, 101, 3000, 13900])('always reaches past a peak of %i', (peak) => {
        expect(niceTicks(peak).at(-1)).toBeGreaterThanOrEqual(peak);
    });

    it('does not add an empty band above a peak that lands on a tick', () => {
        expect(niceTicks(20)).toEqual([0, 5, 10, 15, 20]);
    });
});
