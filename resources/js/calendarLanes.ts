/**
 * One calendar week as bars rather than cells.
 *
 * The server sends every day with the runs on it, so a three-day course
 * arrives as three events. Drawn that way it reads as three courses. This
 * joins the days of a week back into one bar per run and stacks overlapping
 * bars on separate lanes, so a run is one shape as wide as it is long.
 */
export interface CalendarEvent {
    id: number;
    title: string;
    url: string;
    is_start: boolean;
    is_end: boolean;
}

export interface CalendarBar extends CalendarEvent {
    /** 0 = Sunday. */
    column: number;
    span: number;
    lane: number;
}

export const weekBars = (week: { events: CalendarEvent[] }[]): CalendarBar[] => {
    const bars = new Map<number, CalendarBar>();

    week.forEach((day, column) =>
        day.events.forEach((event) => {
            const bar = bars.get(event.id);

            if (bar) {
                bar.span += 1;
                bar.is_end = event.is_end;
            } else {
                bars.set(event.id, { ...event, column, span: 1, lane: 0 });
            }
        }),
    );

    // Already in start order; each bar takes the first lane that is free by then.
    const laneEnds: number[] = [];

    return [...bars.values()].map((bar) => {
        const free = laneEnds.findIndex((end) => end <= bar.column);
        const lane = free === -1 ? laneEnds.length : free;
        laneEnds[lane] = bar.column + bar.span;

        return { ...bar, lane };
    });
};
