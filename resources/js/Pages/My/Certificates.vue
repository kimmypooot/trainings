<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import { dateParts } from '@/dateRange';

const props = defineProps({
    awaitingRelease: { type: Array, required: true },
    released: { type: Array, required: true },
});

/*
 * A released certificate is the end of the whole participant journey — the
 * training was attended, the completion credited, the document signed and
 * issued by the Commission. Rendering that as another row in a list undersells
 * it, so the released ones are cards and the pending ones stay rows. The
 * contrast is the point: it is what makes "Earned" read as an achievement
 * rather than as a filter tab.
 *
 * A withdrawn one stays on the list but is not counted as earned.
 */
const earned = computed(() => props.released.filter((certificate) => !certificate.revoked).length);

const tile = (date) => {
    const { day, month } = dateParts(date);

    return { day, month };
};
</script>

<template>
    <Head title="Certificates" />

    <AuthenticatedLayout title="Certificates" current="certificates">
        <div class="mx-auto max-w-7xl space-y-5">
            <p class="text-sm leading-relaxed text-csc-ink-muted">
                Certificates are issued by the Civil Service Commission after a training is completed. They appear
                here once released.
            </p>

            <!-- Released -->
            <section v-if="released.length">
                <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">
                    {{ earned }} {{ earned === 1 ? 'certificate' : 'certificates' }} earned
                </h2>

                <!--
                    Three across once there is room, rather than two very wide
                    ones: a certificate card has a title, a number and a button,
                    and gridding up is how that uses a wider frame.
                -->
                <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <li
                        v-for="certificate in released"
                        :key="certificate.id"
                        class="flex flex-col overflow-hidden rounded-xl border border-t-4 border-csc-line bg-white p-5 shadow-sm"
                        :class="certificate.revoked ? 'border-t-csc-line' : 'border-t-csc-blue'"
                    >
                        <div class="flex items-start gap-4">
                            <!--
                                Green rather than brand blue: the dashboard feed
                                already tiles a certificate event in the success
                                tone, and a participant should meet one colour
                                for "this is finished" wherever it appears. A
                                withdrawn one is not good news and does not wear it.
                            -->
                            <span
                                class="inline-flex size-12 shrink-0 items-center justify-center rounded-full"
                                :class="certificate.revoked ? 'bg-csc-blue-tint text-csc-ink-subtle' : 'bg-success-soft text-success'"
                                aria-hidden="true"
                            >
                                <AppIcon name="certificate" size="lg" />
                            </span>

                            <div class="min-w-0">
                                <h3 class="leading-snug font-semibold text-balance text-csc-blue">
                                    <Link
                                        :href="certificate.training_url"
                                        class="rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        {{ certificate.title }}
                                    </Link>
                                </h3>
                                <p class="mt-1 text-sm text-csc-ink-muted">
                                    {{ certificate.type }}, issued {{ certificate.issued_at }}
                                </p>
                                <AppBadge v-if="certificate.revoked" status="cancelled" label="Withdrawn" class="mt-2" />
                            </div>
                        </div>

                        <!--
                            The number is the part a participant is asked to
                            quote to an HR office, so it gets a line of its own
                            and one tap selects the whole of it.
                        -->
                        <dl v-if="certificate.number" class="mt-4 rounded-lg bg-csc-blue-tint/60 px-4 py-3">
                            <dt class="text-xs text-csc-ink-subtle">Certificate No.</dt>
                            <dd class="mt-0.5 font-mono text-base font-semibold tracking-wide break-all text-csc-ink select-all">
                                {{ certificate.number }}
                            </dd>
                        </dl>

                        <!-- mt-auto so the actions line up across a row of cards whose titles wrap to different heights -->
                        <div class="mt-auto flex flex-col gap-3 pt-5">
                            <p
                                v-if="certificate.revoked"
                                class="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger"
                            >
                                This certificate was withdrawn by the Human Resource Division and is no longer valid.
                                Contact the office if you have questions.
                            </p>
                            <!-- A plain anchor (external): this one is a file, not a page. -->
                            <AppButton v-else :href="certificate.url" external icon="download" block>
                                Download
                            </AppButton>

                            <!--
                                Verification is a genuine feature an employer
                                may be pointed at, but it is not what the
                                participant came here to do — it sits below
                                the download, quiet and still reachable.
                            -->
                            <a
                                v-if="certificate.verify_url"
                                :href="certificate.verify_url"
                                class="inline-flex items-center justify-center gap-1.5 rounded py-1 text-sm font-medium text-csc-ink-muted transition-colors hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            >
                                <AppIcon name="shield" size="sm" />
                                Public verification link
                            </a>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Completed, not yet released -->
            <section v-if="awaitingRelease.length">
                <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">Being processed</h2>
                <div class="rounded-xl border border-csc-line bg-white shadow-sm">
                    <ul class="divide-y divide-csc-line">
                        <li v-for="item in awaitingRelease" :key="item.id" class="flex gap-4 p-4 sm:p-5">
                            <AppDateTile v-bind="tile(item.completed_at)" />
                            <div class="flex min-w-0 flex-1 flex-wrap items-start justify-between gap-x-4 gap-y-2">
                                <div class="min-w-0">
                                    <h3 class="leading-snug font-semibold text-csc-blue">
                                        <Link
                                            :href="item.url"
                                            class="rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >
                                            {{ item.title }}
                                        </Link>
                                    </h3>
                                    <p class="mt-0.5 text-sm text-csc-ink-muted">Completed {{ item.completed_at }}</p>
                                </div>
                                <AppBadge status="processing" label="Awaiting release" />
                            </div>
                        </li>
                    </ul>
                    <p class="border-t border-csc-line px-4 py-3 text-sm text-csc-ink-muted sm:px-5">
                        We will notify you when a certificate is released. If you gave a promissory note, the
                        certificate is held until the fee is paid and verified.
                    </p>
                </div>
            </section>

            <AppCard v-if="!released.length && !awaitingRelease.length" :padded="false">
                <h2 class="sr-only">Your certificates</h2>
                <AppEmptyState
                    title="No certificates yet"
                    description="Complete a training and your certificate will appear here once the Commission releases it."
                    icon="certificate"
                >
                    <template #action>
                        <AppButton href="/trainings" icon="calendar">Browse Trainings</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
