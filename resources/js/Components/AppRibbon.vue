<script setup>
/**
 * The ribbon from the Commission's seal: a pale band over a red one, sweeping
 * across the foot of a photograph and handing over to the page beneath.
 *
 * It replaces a grey wave that could have closed any site's hero. The swoosh is
 * the one shape in this app's own mark, so it is the one flourish the public
 * pages get. It unfurls once, on load, and never moves again.
 *
 * `surface` is the fill class of whatever comes next on the page, so the
 * ribbon lands on it without a seam. Omit it where the ribbon floats on a panel
 * with nothing underneath, as on the sign-in screen.
 */
defineProps({
    surface: { type: String, default: null },
});

// One S-curve, described by six heights, so every edge of the ribbon is the
// same sweep at a different offset and the bands taper instead of crossing.
const along = ([a, b, c, d, e, f]) => `M0 ${a}C260 ${b} 520 ${c} 760 ${d}S1230 ${e} 1440 ${f}`;
const back = ([a, b, c, d, e, f]) => `L1440 ${f}C1230 ${e} 1000 ${2 * d - c} 760 ${d}S260 ${b} 0 ${a}Z`;
const band = (top, bottom) => along(top) + back(bottom);

const pale = band([96, 6, 34, 84, 134, 14], [106, 26, 58, 104, 152, 28]);
const red = band([112, 38, 66, 110, 158, 38], [120, 60, 86, 126, 174, 62]);
const ground = `${along([126, 72, 96, 134, 182, 78])}V200H0Z`;
</script>

<template>
    <svg
        class="pointer-events-none block w-full print:hidden"
        viewBox="0 0 1440 200"
        preserveAspectRatio="none"
        aria-hidden="true"
    >
        <path :d="pale" class="wipe-in fill-white/30" style="--wipe: 1.3s; --delay: 0.1s" />
        <path :d="red" class="wipe-in fill-csc-red" style="--wipe: 1.3s; --delay: 0.25s" />
        <path v-if="surface" :d="ground" :class="surface" />
    </svg>
</template>
