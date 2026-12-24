import { describe, expect, it } from 'vitest';
import { weekBars } from './calendarLanes';

const event = (id, flags = {}) => ({ id, title: `Run ${id}`, url: `/${id}`, is_start: false, is_end: false, ...flags });
const week = (...days) => Array.from({ length: 7 }, (_, i) => ({ events: days[i] ?? [] }));

describe('weekBars', () => {
    it('joins the days of one run into a single bar', () => {
        const [bar, ...rest] = weekBars(
            week([], [event(1, { is_start: true })], [event(1)], [event(1, { is_end: true })]),
        );

        expect(rest).toEqual([]);
        expect(bar).toMatchObject({ column: 1, span: 3, lane: 0, is_start: true, is_end: true });
    });

    it('stacks overlapping runs and reuses a lane once it is free', () => {
        const bars = weekBars(week([event(1)], [event(1), event(2)], [event(2)], [event(3)]));

        expect(bars.map(({ id, lane }) => [id, lane])).toEqual([[1, 0], [2, 1], [3, 0]]);
    });

    it('leaves a run open at the edge of the week it carries past', () => {
        const [bar] = weekBars(week([], [], [], [], [], [], [event(1, { is_start: true })]));

        expect(bar).toMatchObject({ column: 6, span: 1, is_start: true, is_end: false });
    });
});
