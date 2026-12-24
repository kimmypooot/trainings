<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppIcon from '@/Components/AppIcon.vue';

defineProps({
    qr: { type: String, required: true },
    participant: { type: Object, required: true },
});

const tips = [
    { icon: 'calendar', text: 'The same code works at every CSC event you attend.' },
    { icon: 'download', text: 'It works without an internet connection once this page has loaded.' },
    { icon: 'flash', text: 'If it does not scan, turn your screen brightness up.' },
    { icon: 'lock', text: 'This code is unique to you. Do not share screenshots of it.' },
];

const confirmingReset = ref(false);
const regenerating = ref(false);

const regenerate = () => {
    regenerating.value = true;
    router.post(
        '/my/qr/regenerate',
        {},
        {
            onFinish: () => {
                regenerating.value = false;
                confirmingReset.value = false;
            },
        }
    );
};
</script>

<template>
    <Head title="My QR Code" />

    <AuthenticatedLayout title="My QR Code" current="qr">
        <div class="mx-auto grid max-w-5xl items-start gap-5 lg:grid-cols-[minmax(0,26rem)_minmax(0,1fr)]">
            <!-- The badge. First and largest: at the door this is the only thing on the page. -->
            <section class="overflow-hidden rounded-xl border border-csc-line bg-white text-center shadow-md">
                <div class="bg-csc-blue px-5 py-3 text-white">
                    <h2 class="font-semibold">Check-in code</h2>
                    <p class="text-sm text-white/85">Show this at the registration desk.</p>
                </div>

                <div class="px-4 py-5 sm:px-6">
                    <!--
                        The plate is pinned to light: `color-scheme` and
                        `forced-color-adjust` stop a browser's auto-dark or
                        high-contrast mode from inverting the code, which would
                        make it unscannable. The image carries its own quiet
                        zone and nothing is drawn over or against it.
                    -->
                    <div class="flex justify-center">
                        <div
                            class="w-full max-w-86 rounded-xl border border-csc-line bg-white p-3"
                            style="color-scheme: only light; forced-color-adjust: none"
                        >
                            <img
                                :src="qr"
                                alt="Your personal CSC TRAINS check-in QR code"
                                class="block aspect-square w-full bg-white"
                                style="forced-color-adjust: none"
                            />
                        </div>
                    </div>

                    <p class="mt-4 text-lg leading-snug font-semibold break-words text-csc-blue">{{ participant.name }}</p>
                    <p v-if="participant.position" class="mt-0.5 text-sm text-csc-ink-muted">
                        {{ participant.position }}
                    </p>
                    <p v-if="participant.organization" class="text-sm text-csc-ink-subtle">
                        {{ participant.organization }}
                    </p>

                    <!--
                        `external`, because this is a PNG: Inertia would try to
                        render it as a page. The `download` attribute falls
                        through to the anchor AppButton renders.
                    -->
                    <AppButton
                        href="/my/qr.png"
                        external
                        block
                        icon="download"
                        download="csc-trains-qr-code.png"
                        class="mt-5"
                    >
                        Save or Print My Code
                    </AppButton>
                </div>
            </section>

            <div class="space-y-5">
                <AppCard title="Using your code">
                    <ul class="space-y-3 text-sm leading-relaxed text-csc-ink-muted">
                        <li v-for="tip in tips" :key="tip.text" class="flex items-start gap-3">
                            <span
                                class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-csc-blue-tint text-csc-blue"
                                aria-hidden="true"
                            >
                                <AppIcon :name="tip.icon" size="sm" />
                            </span>
                            <span class="pt-1">{{ tip.text }}</span>
                        </li>
                    </ul>
                </AppCard>

                <AppCard title="Trouble with your code?">
                    <p class="text-sm leading-relaxed text-csc-ink-muted">
                        If someone else has a photo of your code, issue a new one. Your old code stops working
                        immediately.
                    </p>
                    <AppButton variant="ghost" size="sm" icon="refresh" class="mt-4" @click="confirmingReset = true">
                        Issue a New Code
                    </AppButton>
                </AppCard>
            </div>
        </div>

        <AppConfirmModal
            :open="confirmingReset"
            title="Replace your QR code?"
            description="Your current code will stop working straight away, including any copy you have printed. You will need to show the new one at any event you attend."
            confirm-label="Replace Code"
            :processing="regenerating"
            @confirm="regenerate"
            @close="confirmingReset = false"
        />
    </AuthenticatedLayout>
</template>
