import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { h } from 'vue';

const stored = vi.hoisted(() => ({ roster: null }));

vi.mock('./store', () => ({
    addScan: vi.fn(),
    deleteRoster: vi.fn(),
    deleteTestScans: vi.fn(),
    getRoster: vi.fn(async () => stored.roster),
    listRosters: vi.fn(async () => []),
    retryFailed: vi.fn(),
    saveRoster: vi.fn(async (id, bundle) => {
        stored.roster = { training_id: id, ...bundle };
    }),
    scansFor: vi.fn(async () => []),
}));
vi.mock('./sync', () => ({
    csrfToken: vi.fn(),
    downloadRoster: vi.fn(async () => ({
        partial: true,
        training: { id: 7 },
        participants: [{ registration_id: 2 }],
        unpaid: [],
    })),
    syncPending: vi.fn(async () => ({ sent: 0 })),
    SyncError: class extends Error {},
}));

import { downloadRoster } from './sync';
import { useScanStation } from './station';

// Node ships its own unusable localStorage, which hides jsdom's.
vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {} });

describe('Sync now', () => {
    it('brings in somebody who has just paid, but not after every scan', async () => {
        stored.roster = { training_id: 7, training: { id: 7 }, participants: [{ registration_id: 1 }], unpaid: ['x'] };
        let station;
        mount({
            setup() {
                station = useScanStation({ syncUrl: '/sync', rosterUrlFor: (id) => `/roster/${id}` });
                return () => h('div');
            },
        });
        await station.activate(7);

        await station.sync({ quiet: true });
        expect(downloadRoster).not.toHaveBeenCalled();

        await station.sync();
        await flushPromises();
        expect(downloadRoster).toHaveBeenCalledWith('/roster/7', expect.anything());
        expect(station.roster.value.participants.map((row) => row.registration_id)).toEqual([1, 2]);
        expect(station.roster.value.unpaid).toEqual([]);
        expect(station.syncMessage.value).toContain('up to date');
    });
});
