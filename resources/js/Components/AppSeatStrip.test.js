import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppSeatStrip from './AppSeatStrip.vue';

const widths = (wrapper) =>
    wrapper.findAll('[aria-hidden="true"] > span').map((segment) => segment.element.style.width);

describe('AppSeatStrip', () => {
    it('counts free registrations as seats taken', () => {
        const wrapper = mount(AppSeatStrip, { props: { free: 10, capacity: 40 } });

        expect(wrapper.text()).toContain('10 of 40 seats taken');
        expect(widths(wrapper)).toEqual(['25%']);
    });

    it('scales to the people, and says so, when walk-ins exceed the capacity', () => {
        const wrapper = mount(AppSeatStrip, { props: { paid: 15, pending: 5, capacity: 10 } });

        expect(wrapper.text()).toContain('(10 over)');
        expect(widths(wrapper)).toEqual(['75%', '25%']);
    });

    it('draws an empty strip, not a broken one, when nobody has registered', () => {
        const wrapper = mount(AppSeatStrip, { props: { capacity: null } });

        expect(wrapper.text()).toContain('0 registered, no seat limit');
        expect(widths(wrapper)).toEqual([]);
    });

    it('tells a proof waiting to be checked from nothing sent yet', () => {
        const wrapper = mount(AppSeatStrip, { props: { forVerification: 3, unpaid: 1, capacity: 8 } });

        expect(wrapper.text()).toContain('3 for verification');
        expect(wrapper.text()).toContain('1 pending');
        expect(widths(wrapper)).toEqual(['37.5%', '12.5%']);
    });
});
