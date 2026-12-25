<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
    name: { type: String, default: '' },
    src: { type: String, default: null },
    size: {
        type: String,
        default: 'md',
        validator: (value) => ['sm', 'md', 'lg', 'xl'].includes(value),
    },
});

const sizes = { sm: 'size-8 text-xs', md: 'size-10 text-sm', lg: 'size-14 text-lg', xl: 'size-28 text-2xl' };

// A photo on record whose file is gone falls back to initials, not a broken image.
const failed = ref(false);
watch(
    () => props.src,
    () => (failed.value = false)
);

const initials = computed(() => {
    const parts = (props.name ?? '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return '?';

    return (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
});
</script>

<template>
    <span
        class="inline-flex aspect-square shrink-0 items-center justify-center overflow-hidden rounded-full border border-csc-line bg-csc-blue font-semibold text-white"
        :class="sizes[size]"
    >
        <img v-if="src && !failed" :src="src" alt="" class="size-full object-cover" @error="failed = true" />
        <template v-else>{{ initials }}</template>
    </span>
</template>
