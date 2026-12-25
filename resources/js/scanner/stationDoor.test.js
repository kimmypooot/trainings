import { createHash } from 'node:crypto';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h, nextTick } from 'vue';

const held = vi.hoisted(() => ({ scans: [], camera: null, open: null }));

vi.mock('./store', () => ({
    addScan: vi.fn(async (scan) => {
        const record = { state: 'pending', ...scan };
        held.scans.push(record);

        return record;
    }),
    getRoster: vi.fn(async () => held.roster),
    listRosters: vi.fn(async () => []),
    scansFor: vi.fn(async () => [...held.scans]),
}));
vi.mock('./sync', () => ({
    syncPending: vi.fn(async () => ({ sent: 0 })),
    SyncError: class extends Error {},
}));
vi.mock('./camera', () => ({
    beep: vi.fn(),
    buzz: vi.fn(),
    Scanner: class {
        static isSupported = () => true;
        constructor({ onResult }) {
            this.read = onResult;
            this.stop = vi.fn();
            held.camera = this;
        }
        start = () => held.open ?? Promise.resolve();
        hasTorch = () => false;
        forget() {}
    },
}));

import { useScanStation } from './station';

// Node ships its own unusable localStorage, which hides jsdom's.
vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {} });

const token = 'a'.repeat(40);
let wrapper;

async function openStation() {
    let station;
    wrapper = mount({
        setup() {
            station = useScanStation({ syncUrl: '/sync' });

            return () => h('div');
        },
    });
    await flushPromises();
    station.video.value = document.createElement('video');
    await station.activate(7);

    return station;
}

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
    vi.setSystemTime(new Date(2026, 11, 25, 17));
    held.scans = [];
    held.open = null;
    held.roster = {
        training_id: 7,
        training: {
            title: 'Ethics',
            starts_at_time: '08:00',
            late_after_minutes: 15,
            days: [
                { day: 1, date: '2026-12-25' },
                { day: 2, date: '2026-12-26' },
            ],
        },
        participants: [
            { registration_id: 1, name: 'Ana', token_hash: createHash('sha256').update(token).digest('hex') },
        ],
    };
});

afterEach(() => {
    wrapper.unmount();
    vi.useRealTimers();
});

describe('a station at a live door', () => {
    it('records somebody who was only scanned in a rehearsal', async () => {
        held.scans = [{ registration_id: 1, training_day: 1, state: 'synced', dry_run: true, scanned_at: '2026' }];
        const station = await openStation();

        expect(station.markedToday.value).toBe(0);
        expect(station.rosterRows()[0].marked).toBe(false);

        await station.startCamera();
        await held.camera.read(token);

        expect(station.verdict.value.verdict).toBe('success');
        expect(held.scans.filter((scan) => !scan.dry_run)).toHaveLength(1);

        await held.camera.read(token);
        expect(station.verdict.value.verdict).toBe('duplicate');
    });

    it('moves on to the next training day when left open overnight', async () => {
        const station = await openStation();
        await station.markByHand(station.rosterRows()[0]);
        expect(station.markedToday.value).toBe(1);

        vi.setSystemTime(new Date(2026, 11, 26, 7));
        vi.advanceTimersByTime(60000);

        expect(station.today.value.day).toBe(2);
        expect(station.rosterRows()[0].marked).toBe(false);
    });

    it('stops the camera when the viewfinder leaves the page', async () => {
        const station = await openStation();
        await station.startCamera();
        expect(station.cameraState.value).toBe('running');

        station.video.value = null;
        await nextTick();

        expect(station.cameraState.value).toBe('idle');
        expect(held.camera.stop).toHaveBeenCalled();
    });

    it('lets go of a camera that opens after the viewfinder has left', async () => {
        let allow;
        held.open = new Promise((resolve) => (allow = resolve));
        const station = await openStation();
        const starting = station.startCamera();

        station.video.value = null;
        await nextTick();
        held.camera.stop.mockClear();
        allow();
        await starting;

        expect(station.cameraState.value).toBe('idle');
        expect(held.camera.stop).toHaveBeenCalled();
    });
});
