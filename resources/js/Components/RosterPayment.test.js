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
    state_label: 'Pending',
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

it('offers one Update status button on both layouts, only when it is allowed', async () => {
    for (const layout of ['row', 'card']) {
        const paid = { state: 'paid', state_label: 'Paid', or_number: 'OR-1' };
        const wrapper = mountWith(paid, { layout, canUpdate: true });
        await wrapper.findAll('button').find((b) => b.text() === 'Update status').trigger('click');
        expect(wrapper.emitted('update')[0][0].id).toBe(1);
        expect(mountWith(paid, { layout, canUpdate: false }).text()).not.toContain('Update status');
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
        ['unpaid', {}, { canUpdate: true }],
        ['unpaid after a return', { returned_reason: 'Wrong amount', has_history: true }, { canUpdate: true }],
        ['waiting for verification', { state: 'for-verification', state_label: 'For Verification', pending, has_history: true }, { canUpdate: true }],
        ['paid', { state: 'paid', state_label: 'Paid', or_number: 'OR-1', has_history: true }, {}],
        ['a standing promissory note', { state: 'promissory', state_label: 'Promissory Note', has_history: true }, { canUpdate: true }],
        ['read by someone who does not handle payments', { state: 'for-verification', pending }, { canAct: false }],
    ];

    it.each(cases)('offers the same actions in a row and on a card: %s', (_label, overrides, props) => {
        const row = actions(mountWith(overrides, { ...props, layout: 'row' }));
        const card = actions(mountWith(overrides, { ...props, layout: 'card' }));

        expect(card).toEqual(row);
    });
});

describe('RosterPayment — what each state offers', () => {
    it('shows the proof beside the button that decides on it', () => {
        const wrapper = mountWith(
            { state: 'for-verification', state_label: 'For Verification', pending },
            { canUpdate: true },
        );

        expect(actions(wrapper)).toEqual(['Update status', 'View proof']);
        expect(wrapper.find('a').attributes('href')).toBe('/payments/9/proof');
    });

    it('shows the OR once paid', () => {
        const wrapper = mountWith({ state: 'paid', state_label: 'Paid', or_number: 'OR-4471', or_date: '21 Nov 2026' });

        expect(wrapper.text()).toContain('OR OR-4471');
        expect(wrapper.text()).toContain('21 Nov 2026');
    });

    it('tells the office why a payment was returned', () => {
        const wrapper = mountWith({ returned_reason: 'The slip is for another training.' });

        expect(wrapper.text()).toContain('Returned: The slip is for another training.');
    });

    it('offers nothing to act on to a reader who does not handle payments', () => {
        const wrapper = mountWith(
            { state: 'for-verification', state_label: 'For Verification', pending, has_history: true },
            { canAct: false },
        );

        expect(actions(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain('₱1,500.00');
    });

    it('offers the history only where there is some', () => {
        expect(actions(mountWith())).toEqual([]);
        expect(actions(mountWith({ has_history: true }))).toEqual(['History']);
    });
});
