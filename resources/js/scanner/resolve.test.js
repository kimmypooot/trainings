import { createHash } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { resolveScan } from './resolve';

const token = 'a'.repeat(40);
const roster = (extra = {}) => ({
    training: { title: 'Ethics', accepts_walk_ins: true, days: [] },
    participants: [],
    ...extra,
});

describe('a registered participant who has not paid', () => {
    it('is sent to the payment desk, not offered as a walk-in', async () => {
        const unpaid = [createHash('sha256').update(token).digest('hex')];
        const result = await resolveScan(token, roster({ unpaid }), [], { canAdmit: true });

        expect(result.verdict).toBe('unpaid');
        expect(result.admittable).toBeFalsy();
        expect(result.message).toContain('payment desk');
    });

    it('leaves a stranger, or a list saved before this existed, as not found', async () => {
        expect((await resolveScan(token, roster({ unpaid: [] }), [])).verdict).toBe('unknown');
        expect((await resolveScan(token, roster(), [], { canAdmit: true })).admittable).toBe(true);
    });
});
