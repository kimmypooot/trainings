<script setup>
/**
 * A date as a leaf off a desk calendar.
 *
 * People choose a training by when it is before anything else, so wherever
 * trainings are listed the start date leads the row in this one shape. It
 * restates a date that is printed in full beside it, so it is hidden from
 * assistive tech rather than read out twice.
 */
defineProps({
    day: { type: [String, Number], required: true },
    month: { type: String, required: true },
});
</script>

<template>
    <span
        class="block w-13 shrink-0 self-start overflow-hidden rounded-lg border border-csc-blue/20 bg-white text-center shadow-sm"
        aria-hidden="true"
    >
        <span class="block bg-csc-blue py-0.5 text-2xs font-semibold text-white">{{ month }}</span>
        <span class="block py-1.5 text-xl leading-none font-bold text-csc-blue">{{ day }}</span>
    </span>
</template>
