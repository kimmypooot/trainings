import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppProcessMap from './AppProcessMap.vue';
import { PROCESS_ORDER, processMaps } from '@/processMaps';

const maps = processMaps({ region: 'Sample Region' });

describe('AppProcessMap', () => {
    it.each(PROCESS_ORDER)('draws every step of %s and lists it in the table', (id) => {
        const map = maps[id];
        const wrapper = mount(AppProcessMap, { props: { map, id } });
        const count = Object.keys(map.nodes).length;

        expect(wrapper.findAll('svg rect[rx], svg path[d^="M"][class*="stroke-csc-blue"]').length).toBeGreaterThanOrEqual(count);
        expect(wrapper.findAll('tbody tr')).toHaveLength(count);
        expect(wrapper.findAll('svg path[marker-end]')).toHaveLength(map.edges.length);
    });

    /*
     * Several maps share a guide page. Arrowheads are referenced by id, and a
     * map whose arrows pointed at another map's markers would lose them the
     * moment that other map's section was folded away.
     */
    it('keeps its arrowheads to itself', () => {
        const first = mount(AppProcessMap, { props: { map: maps.payment, id: 'one' } });
        const second = mount(AppProcessMap, { props: { map: maps.cancellation, id: 'two' } });

        const ids = (w) => w.findAll('marker').map((m) => m.attributes('id'));
        expect(ids(first).every((id) => id.startsWith('one-'))).toBe(true);
        expect(ids(second).every((id) => id.startsWith('two-'))).toBe(true);

        for (const path of second.findAll('path[marker-end]')) {
            expect(path.attributes('marker-end')).toMatch(/^url\(#two-/);
        }
    });

    it('describes itself to a screen reader and points at the table', () => {
        const wrapper = mount(AppProcessMap, { props: { map: maps.account, id: 'a' } });

        expect(wrapper.find('svg').attributes('role')).toBe('img');
        expect(wrapper.find('svg').attributes('aria-label')).toContain('Participant registration');
        expect(wrapper.find('svg').attributes('aria-label')).toContain('table below');
    });

    it('can leave the table out', () => {
        const wrapper = mount(AppProcessMap, { props: { map: maps.account, id: 'a', steps: false } });

        expect(wrapper.find('table').exists()).toBe(false);
    });
});
