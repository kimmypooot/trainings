import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppStageTrack from './AppStageTrack.vue';

const track = (reached) =>
    mount(AppStageTrack, {
        props: {
            ariaLabel: 'Refund progress',
            stages: ['For Review', 'Processing', 'Refunded'].map((label, i) => ({ label, reached: i < reached })),
        },
    });

describe('AppStageTrack', () => {
    it('marks the furthest stage reached as current and the ones before it as done', () => {
        const wrapper = track(2);

        expect(wrapper.find('[aria-current="step"]').text()).toBe('Processing');
        expect(wrapper.findAll('li')[0].text()).toContain('(done)');
        expect(wrapper.findAll('li')[2].text()).toBe('Refunded');
    });

    it('treats the last stage as finished rather than still in progress', () => {
        const wrapper = track(3);

        expect(wrapper.find('[aria-current="step"]').exists()).toBe(false);
        expect(wrapper.findAll('li')[2].text()).toContain('(done)');
    });
});
