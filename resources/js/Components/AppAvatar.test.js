import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppAvatar from './AppAvatar.vue';

describe('AppAvatar', () => {
    it('shows initials when there is no photo', () => {
        expect(mount(AppAvatar, { props: { name: 'Juan D. Cruz' } }).text()).toBe('JC');
    });

    it('falls back to initials when the photo cannot load, and tries a new one', async () => {
        const wrapper = mount(AppAvatar, { props: { name: 'Juan Cruz', src: '/gone.jpg' } });
        await wrapper.find('img').trigger('error');

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.text()).toBe('JC');

        await wrapper.setProps({ src: '/new.jpg' });
        expect(wrapper.find('img').attributes('src')).toBe('/new.jpg');
    });
});
