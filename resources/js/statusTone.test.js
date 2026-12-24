import { describe, expect, it } from 'vitest';
import { registrationCardToneFor, trainingStanding } from './statusTone';

describe('registrationCardToneFor', () => {
    it('is the neutral white card for an unregistered training', () => {
        expect(registrationCardToneFor(false, 'approved')).toBe('border-csc-line bg-white');
    });

    it('reads success/green for approved — the settled, good-news outcome', () => {
        expect(registrationCardToneFor(true, 'approved')).toContain('success');
    });

    it('reads success/green for completed', () => {
        expect(registrationCardToneFor(true, 'completed')).toContain('success');
    });

    it('reads warning/amber for the still-waiting statuses', () => {
        expect(registrationCardToneFor(true, 'pending')).toContain('warning');
        expect(registrationCardToneFor(true, 'waitlisted')).toContain('warning');
    });

    it('reads danger/red for a rejected or cancelled registration', () => {
        expect(registrationCardToneFor(true, 'rejected')).toContain('danger');
        expect(registrationCardToneFor(true, 'cancelled')).toContain('danger');
    });

    it('falls back to the neutral card for a status it does not recognise', () => {
        expect(registrationCardToneFor(true, 'something-new')).toBe('border-csc-line bg-white');
    });
});

describe('trainingStanding', () => {
    const run = {
        is_registered: false,
        registration_status: null,
        registration_closed: false,
        is_full: false,
        registration_not_yet_open: false,
        registration_opens_at: null,
    };

    it('puts the reader’s own registration above anything about the run', () => {
        expect(trainingStanding({ ...run, is_registered: true, registration_status: 'approved', is_full: true })).toEqual({
            status: 'approved',
        });
    });

    it('calls a run open only when nothing stops them registering', () => {
        expect(trainingStanding(run).label).toBe('Open for registration');
        expect(trainingStanding({ ...run, registration_closed: true }).label).toBe('Registration closed');
        expect(trainingStanding({ ...run, is_full: true }).label).toBe('Full');
        expect(trainingStanding({ ...run, registration_not_yet_open: true, registration_opens_at: '29 Dec 2026' }).label).toBe(
            'Opens 29 Dec 2026',
        );
    });
});
