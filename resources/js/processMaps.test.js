import { describe, expect, it } from 'vitest';
import { GRID, PROCESS_ORDER, boxOf, processMaps, routeOf } from './processMaps';

/**
 * The process maps are a grid laid out by hand, and a grid laid out by hand
 * fails silently: a box placed on top of another, or an arrow routed straight
 * through a box it has nothing to do with, still renders — it just tells the
 * reader something false about who hands work to whom. These are the checks a
 * reviewer would otherwise have to do by eye on every map after every edit.
 */
const maps = processMaps({ region: 'Sample Region' });

const cases = PROCESS_ORDER.map((id) => [id, maps[id]]);

/** Does an axis-aligned segment pass through the inside of a box? */
const crosses = ([x1, y1], [x2, y2], box) => {
    const inset = 2;
    const [left, right, top, bottom] = [box.left + inset, box.right - inset, box.top + inset, box.bottom - inset];

    if (y1 === y2) {
        return y1 > top && y1 < bottom && Math.max(x1, x2) > left && Math.min(x1, x2) < right;
    }

    return x1 > left && x1 < right && Math.max(y1, y2) > top && Math.min(y1, y2) < bottom;
};

describe('process maps', () => {
    it('lists every map it defines, in order', () => {
        expect(Object.keys(maps).sort()).toEqual([...PROCESS_ORDER].sort());
    });

    it.each(cases)('%s: every arrow joins two steps that exist', (_id, map) => {
        for (const edge of map.edges) {
            expect(map.nodes[edge.from], `${edge.from}`).toBeDefined();
            expect(map.nodes[edge.to], `${edge.to}`).toBeDefined();
        }
    });

    it.each(cases)('%s: no two steps share a cell, and every step fits the drawing', (_id, map) => {
        const cells = new Set();

        for (const [key, node] of Object.entries(map.nodes)) {
            const cell = `${node.c}:${node.l}`;
            expect(cells.has(cell), `${key} sits on ${cell}, which is taken`).toBe(false);
            cells.add(cell);

            const box = boxOf(node);
            expect(node.l).toBeLessThan(map.lanes.length);
            expect(box.left).toBeGreaterThan(GRID.LABEL_W);
            expect(box.right).toBeLessThanOrEqual(GRID.WIDTH);
        }
    });

    it.each(cases)('%s: every label fits inside its box', (_id, map) => {
        for (const [key, node] of Object.entries(map.nodes)) {
            expect(node.lines.length, key).toBeLessThanOrEqual(2);
            // About 7px a character at the map's label size against a 136px
            // box (a diamond is narrower, so it gets fewer).
            const limit = node.kind === 'diamond' ? 9 : 19;
            for (const line of node.lines) {
                expect(line.length, `${key}: "${line}"`).toBeLessThanOrEqual(limit);
            }
        }
    });

    it.each(cases)('%s: no arrow runs through a step it does not join', (_id, map) => {
        for (const edge of map.edges) {
            const { points } = routeOf(map, edge);

            for (let i = 1; i < points.length; i++) {
                const [a, b] = [points[i - 1], points[i]];
                // Only straight runs — a diagonal is a routing mistake of its own.
                expect(a[0] === b[0] || a[1] === b[1], `${edge.from}→${edge.to} has a diagonal`).toBe(true);

                for (const [key, node] of Object.entries(map.nodes)) {
                    if (key === edge.from || key === edge.to) {
                        continue;
                    }
                    expect(crosses(a, b, boxOf(node)), `${edge.from}→${edge.to} runs through ${key}`).toBe(false);
                }
            }
        }
    });

    it.each(cases)('%s: every step has the words its table row needs', (_id, map) => {
        for (const [key, node] of Object.entries(map.nodes)) {
            expect(node.what, key).toBeTruthy();
        }
    });

    it('names the region it is given rather than one written in', () => {
        const elsewhere = processMaps({ region: 'Central Visayas' });

        expect(elsewhere['physical-or'].summary).toContain('Central Visayas');
        expect(JSON.stringify(elsewhere['physical-or'].lanes)).toContain('Central Visayas');
    });
});
