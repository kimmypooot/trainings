import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { ref } from 'vue';

/** Removing a roster happens only on the device, so no feature test can see it. */
const station = {};

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
}));
vi.mock('@/Components/Station/StationShell.vue', () => ({ default: { template: '<div><slot /></div>' } }));
vi.mock('@/Components/Station/StationViewport.vue', () => ({ default: { template: '<i />' } }));
vi.mock('@/Components/Station/StationPanels.vue', () => ({ default: { template: '<i />' } }));
vi.mock('@/scanner/station', () => ({ toneDots: {}, useScanStation: () => station }));

import Scanner from './Scanner.vue';

async function askToRemove(failed) {
    Object.assign(station, {
        roster: ref({ training: { title: 'Ethics', days: [] }, participants: [] }),
        scans: ref([{}, {}]),
        restoring: ref(false),
        today: ref(null),
        markedToday: ref(0),
        pendingCount: ref(0),
        failedCount: ref(failed),
        syncLabel: ref(''),
        syncTone: ref('success'),
        syncState: ref('idle'),
        release: vi.fn(),
    });
    const page = mount(Scanner, { props: { syncUrl: '/sync' } });
    const button = (label) => page.findAll('button').find((item) => item.text() === label);
    await button('Remove from device').trigger('click');

    return { page, button };
}

it('says when removing would delete scans the server refused', async () => {
    const { page } = await askToRemove(1);

    expect(page.text()).toContain('The server refused 1 of them');
    expect(page.text()).not.toContain('Everything has been sent');
});

it('will not remove while a scan is still waiting to be sent', async () => {
    const { page, button } = await askToRemove(0);
    expect(page.text()).toContain('Everything has been sent');

    station.pendingCount.value = 1;
    await page.vm.$nextTick();
    await button('Remove').trigger('click');

    expect(station.release).not.toHaveBeenCalled();
});
