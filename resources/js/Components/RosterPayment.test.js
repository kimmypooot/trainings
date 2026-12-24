import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import RosterPayment from './RosterPayment.vue';

/**
 * The roster's payment cell — OTRS's proof-of-payment screen, on the roster.
 *
 * Like RosterActions, it renders inside both the table and the phone cards,
 * and the thing that matters most is that the two offer the same actions for
 * the same row. The rest checks that each state says what the Field Office
 * needs and offers only what it can act on.
 */
const payment = (overrides = {}) => ({
    state: 'unpaid',
    state_label: 'Unpaid',
    settled: false,
    cleared: false,
    awaiting_review: false,
    or_number: null,
    or_date: null,
    method: null,
    amount: null,
    returned_reason: null,
    has_history: false,
    pending: null,
    ...overrides,
});

const pending = {
    id: 9,
    amount: 1500,
    method: 'Online Transfer',
    is_promissory: false,
    reference_number: 'REF-1',
    payment_date: '20 Nov 2026',
    submitted: '2 hours ago',
    proof_url: '/payments/9/proof',
};

it('offers Change status on both layouts, only when it is allowed', async () => {
    for (const layout of ['row', 'card']) {
        const paid = { state: 'paid', state_label: 'Paid', or_number: 'OR-1' };
        const wrapper = mountWith(paid, { layout, canAct: true, canOverride: true });
        await wrapper.findAll('button').find((b) => b.text() === 'Change status').trigger('click');
        expect(wrapper.emitted('override')).toHaveLength(1);
        expect(mountWith(paid, { layout, canAct: false, canOverride: true }).text()).not.toContain('Change status');
    }
});

const mountWith = (paymentOverrides, props = {}) =>
    mount(RosterPayment, {
        props: {
            registration: { id: 1, name: 'Ana Reyes', payment: payment(paymentOverrides) },
            canAct: true,
            ...props,
        },
    });

const actions = (wrapper) =>
    [...wrapper.findAll('button'), ...wrapper.findAll('a')].map((el) => el.text().trim()).sort();

describe('RosterPayment — the two layouts stay in step', () => {
    const cases = [
        ['unpaid, recordable', {}, { canRecord: true }],
        ['unpaid after a return', { returned_reason: 'Wrong amount', has_history: true }, { canRecord: true }],
        ['waiting for verification', { state: 'for-verification', state_label: 'For Verification', pending, has_history: true }, {}],
        ['paid', { state: 'paid', state_label: 'Paid', or_number: 'OR-1', has_history: true }, {}],
        ['a standing promissory note', { state: 'promissory', state_label: 'Promissory Note', has_history: true }, { canRecord: true }],
        ['read by someone who does not handle payments', { state: 'for-verification', pending }, { canAct: false }],
    ];

    it.each(cases)('offers the same actions in a row and on a card: %s', (_label, overrides, props) => {
        const row = actions(mountWith(overrides, { ...props, layout: 'row' }));
        const card = actions(mountWith(overrides, { ...props, layout: 'card' }));

        expect(card).toEqual(row);
    });
});

describe('RosterPayment — what each state offers', () => {
    it('lets the Field Office decide on a waiting proof from the row', () => {
        const wrapper = mountWith({ state: 'for-verification', state_label: 'For Verification', pending });

        expect(actions(wrapper)).toEqual(['Mark as paid', 'Return', 'View proof']);
        expect(wrapper.find('a').attributes('href')).toBe('/payments/9/proof');
    });

    it('calls accepting a promissory note what it is', () => {
        const wrapper = mountWith({
            state: 'for-verification',
            pending: { ...pending, is_promissory: true, proof_url: null },
        });

        expect(actions(wrapper)).toEqual(['Accept note', 'Return']);
    });

    it('emits the decision with the registration', async () => {
        const wrapper = mountWith({ state: 'for-verification', pending });

        await wrapper.findAll('button').find((b) => b.text() === 'Mark as paid').trigger('click');
        await wrapper.findAll('button').find((b) => b.text() === 'Return').trigger('click');

        expect(wrapper.emitted('mark-paid')[0][0].id).toBe(1);
        expect(wrapper.emitted('return')[0][0].id).toBe(1);
    });

    it('shows the OR once paid, and offers no second payment', () => {
        const wrapper = mountWith({ state: 'paid', state_label: 'Paid', or_number: 'OR-4471', or_date: '21 Nov 2026' });

        expect(wrapper.text()).toContain('OR OR-4471');
        expect(wrapper.text()).toContain('21 Nov 2026');
        expect(actions(wrapper)).not.toContain('Record payment');
    });

    it('tells the office why a payment was returned', () => {
        const wrapper = mountWith({ returned_reason: 'The slip is for another training.' });

        expect(wrapper.text()).toContain('Returned: The slip is for another training.');
    });

    it('offers nothing to act on to a reader who does not handle payments', () => {
        const wrapper = mountWith(
            { state: 'for-verification', state_label: 'For Verification', pending, has_history: true },
            { canAct: false, canRecord: true },
        );

        expect(actions(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain('For Verification');
    });

    it('offers the history only where there is some', () => {
        expect(actions(mountWith({}, { canRecord: true }))).toEqual(['Record payment']);
        expect(actions(mountWith({ has_history: true }, { canRecord: true }))).toEqual(['History', 'Record payment']);
    });
});
