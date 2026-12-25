import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import RosterActions from './RosterActions.vue';

/**
 * The roster draws every participant twice — a table row on a wide screen, a
 * stacked card on a narrow one — and these two renderings had silently drifted
 * apart: the table offered Record Payment, Cancel and the OR number, and the
 * card offered none of them. A collecting officer with a phone at a venue could
 * not take a payment.
 *
 * So the assertion that matters most here is not what any single layout looks
 * like. It is that the two layouts offer the *same set of actions* for the same
 * registration — which is what `parity` below checks, across every status the
 * roster can show.
 */
const registration = (overrides = {}) => ({
    id: 1,
    name: 'Ana Reyes',
    status: 'pending',
    can_complete: true,
    certificate_number: null,
    fee_cleared: true,
    payment: { or_number: null, awaiting_review: false, method: null, settled: true, state: 'not-required' },
    ...overrides,
});

/*
 * `canManage` defaults closed in the component — a reader nobody vouched for
 * gets the read-only rendering — so most cases here opt in to the HRD view and
 * the field-office cases below turn it back off explicitly.
 */
const mountWith = (props) =>
    mount(RosterActions, { props: { registration: registration(), canManage: true, ...props } });

/** Every action this rendering offers, by its visible label. */
const actions = (wrapper) =>
    wrapper
        .findAll('button')
        .map((button) => button.text().trim())
        .sort();

/** The same registration and permissions, rendered both ways. */
const parity = (props) => ({
    row: actions(mountWith({ ...props, layout: 'row' })),
    card: actions(mountWith({ ...props, layout: 'card' })),
});

describe('RosterActions — the two layouts stay in step', () => {
    const cases = [
        ['a pending registration', { registration: registration({ status: 'pending' }) }],
        ['an approved registration', { registration: registration({ status: 'approved' }) }],
        ['an approved registration without a full attendance record', {
            registration: registration({ status: 'approved', can_complete: false }),
        }],
        ['a completed registration ready for a certificate', {
            registration: registration({ status: 'completed' }),
        }],
        ['a completed registration with an outstanding fee', {
            registration: registration({ status: 'completed', fee_cleared: false }),
        }],
        ['a completed registration already certificated', {
            registration: registration({ status: 'completed', certificate_number: 'CSC-1' }),
        }],
        ['a certificated registration with other formats left', {
            registration: registration({
                status: 'completed',
                certificate_number: 'CSC-1',
                issuable_certificates: ['appearance'],
            }),
        }],
        ['a cancelled registration', { registration: registration({ status: 'cancelled' }) }],
        ['a row that may still be cancelled', {
            registration: registration({ status: 'approved' }),
            cancellable: true,
        }],
        ['a completed row seen by a reader who may not issue certificates', {
            registration: registration({ status: 'completed' }),
            canManage: false,
        }],
    ];

    it.each(cases)('offers the same actions on a table row and on a card: %s', (_label, props) => {
        const { row, card } = parity(props);

        expect(card).toEqual(row);
    });
});

describe('RosterActions — the actions themselves', () => {
    it('offers the three review decisions while pending', () => {
        expect(actions(mountWith({ layout: 'row' }))).toEqual(['Approve', 'Reject', 'Waitlist']);
    });

    it('leaves an unpaid slot to Update status, since settling the fee approves it', () => {
        const unpaid = registration({ payment: { settled: false, state: 'unpaid' } });

        expect(actions(mountWith({ registration: unpaid, layout: 'row' }))).toEqual([]);
    });

    it('emits the decision it was clicked for', async () => {
        const wrapper = mountWith({ layout: 'row' });
        await wrapper.findAll('button')[0].trigger('click');

        const [payload] = wrapper.emitted('decide');
        expect(payload[1]).toBe('approved');
    });

    it('names the override so nobody completes a partial record by accident', () => {
        const wrapper = mountWith({
            registration: registration({ status: 'approved', can_complete: false }),
            layout: 'row',
        });

        expect(wrapper.text()).toContain('Complete (Override)');
    });

    it('replaces the certificate button with the reason when the fee is outstanding', () => {
        const wrapper = mountWith({
            registration: registration({ status: 'completed', fee_cleared: false }),
            layout: 'row',
        });

        expect(wrapper.text()).toContain('Fee outstanding');
        expect(actions(wrapper)).not.toContain('Issue Certificate');
    });

    it('offers Cancel on a phone, which the cards used not to do at all', () => {
        const wrapper = mountWith({
            registration: registration({ status: 'approved' }),
            cancellable: true,
            layout: 'card',
        });

        expect(actions(wrapper)).toContain('Cancel');
    });

    /*
     * Issuing a certificate, and every other roster decision, posts to an
     * `admin|superadmin` route. A field office reading the roster of a session
     * it ran was shown the buttons anyway, and clicking Issue Certificate got
     * an error page instead of a certificate.
     */
    it('offers no roster decisions to a reader who may not make them', () => {
        const completed = mountWith({
            registration: registration({ status: 'completed' }),
            canManage: false,
            layout: 'row',
        });
        const pending = mountWith({
            registration: registration({ status: 'pending' }),
            canManage: false,
            layout: 'row',
        });
        const approved = mountWith({
            registration: registration({ status: 'approved' }),
            canManage: false,
            layout: 'row',
        });

        expect(actions(completed)).toEqual([]);
        expect(actions(pending)).toEqual([]);
        expect(actions(approved)).toEqual([]);
    });

    it('still offers an Appearance while the fee is outstanding, to HRD only', () => {
        const unpaid = registration({
            status: 'completed',
            fee_cleared: false,
            issuable_certificates: ['appearance'],
        });

        expect(actions(mountWith({ registration: unpaid, layout: 'row' }))).toEqual(['Other formats']);
        expect(actions(mountWith({ registration: unpaid, canManage: false, layout: 'row' }))).toEqual([]);
    });

    it('offers nothing more once every format is issued', () => {
        const wrapper = mountWith({
            registration: registration({ status: 'completed', certificate_number: 'CSC-1' }),
            layout: 'row',
        });

        expect(actions(wrapper)).toEqual([]);
        expect(wrapper.text()).toBe('—');
    });
});
