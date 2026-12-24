<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import RequestQueueItem from '@/Components/RequestQueueItem.vue';
import AppCard from '@/Components/AppCard.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppTabs from '@/Components/AppTabs.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';

const props = defineProps({
    cancellations: { type: Array, required: true },
    outputs: { type: Array, required: true },
    // Per-queue { pending, total, shown }, counted in the database rather than
    // off the arrays above — see below.
    queues: { type: Object, required: true },
    scopedTo: { type: String, default: null },
});

/*
 * The tab badges count the database, not the list.
 *
 * They used to filter the arrays above, which are capped at 100 rows. Past that
 * cap the tab and the sidebar badge disagreed, and the sidebar — which counts
 * the database — was the one telling the truth. Both read the same number now.
 */
const tabs = computed(() => [
    { key: 'cancellations', label: 'Withdrawals', count: props.queues.cancellations.pending },
    { key: 'outputs', label: 'Outputs', count: props.queues.outputs.pending },
]);

const active = ref('cancellations');

/*
 * The server sends pending first, so splitting keeps its order. What is
 * waiting gets a card to decide on; what is settled is a line to look back at.
 */
const items = computed(() => props[active.value]);
const waiting = computed(() => items.value.filter((item) => item.status === 'pending'));
const decided = computed(() => items.value.filter((item) => item.status !== 'pending'));

const empty = {
    cancellations: {
        title: 'No withdrawal requests',
        description: 'Participants asking to give up a slot appear here.',
        icon: 'close',
    },
    outputs: {
        title: 'No outputs submitted',
        description: 'Post-training deliverables appear here for review.',
        icon: 'upload',
    },
};

/**
 * What a capped list is not showing, or null when it is showing everything.
 *
 * Said out loud because a list that simply stops at its hundredth row is
 * indistinguishable from one that has reached the end. Everything hidden has
 * already been decided — the server orders pending first for exactly that
 * reason — so this is history, not work, and the wording says so.
 */
function hiddenNotice(key) {
    const queue = props.queues[key];

    if (!queue || queue.total <= queue.shown) {
        return null;
    }

    return `Showing the ${queue.shown} most recent of ${queue.total}. The rest have all been decided.`;
}

/**
 * Two dialogs cover a review: the rejection asks for a reason that goes on the
 * record; the approval is decided in one glance, so its weight is carried by a
 * confirmation rather than a forced note.
 */
const prompt = ref(null);
const promptBusy = ref(false);
const confirm = ref(null);
const confirmBusy = ref(false);

const closePrompt = () => {
    prompt.value = null;
    promptBusy.value = false;
};
const closeConfirm = () => {
    confirm.value = null;
    confirmBusy.value = false;
};

const confirmPrompt = (reason) => {
    promptBusy.value = true;
    prompt.value.onConfirm(reason);
};

const confirmDecision = () => {
    confirmBusy.value = true;
    confirm.value.onConfirm();
};

const post = (url, payload) =>
    router.post(url, payload, {
        preserveScroll: true,
        onSuccess: () => {
            closePrompt();
            closeConfirm();
        },
        onFinish: () => {
            promptBusy.value = false;
            confirmBusy.value = false;
        },
    });

const rejectWithReason = (config) => {
    prompt.value = config;
};

const approveWithConfirm = (config) => {
    confirm.value = config;
};

/**
 * Approvals release capacity or commit money-adjacent decisions; each asks
 * before it fires. Rejections carry a reason.
 */
const approveCancellation = (item) => {
    approveWithConfirm({
        title: 'Release this slot?',
        description: `${item.participant} will be withdrawn from “${item.training}” and the slot offered to the next person.`,
        confirmLabel: 'Approve & Release Slot',
        onConfirm: () =>
            post(`/admin/requests/cancellations/${item.id}`, { decision: 'approved', remarks: null }),
    });
};

const rejectCancellation = (item) => {
    rejectWithReason({
        title: 'Decline this withdrawal',
        description: 'The participant keeps their slot and is shown this reason.',
        label: 'Reason for declining',
        confirmLabel: 'Decline request',
        minLength: 10,
        onConfirm: (remarks) =>
            post(`/admin/requests/cancellations/${item.id}`, { decision: 'rejected', remarks }),
    });
};

const acceptOutput = (item) => {
    approveWithConfirm({
        title: 'Accept this output?',
        description: `“${item.title}” by ${item.participant} is accepted and will let their certificate go out.`,
        confirmLabel: 'Accept output',
        onConfirm: () =>
            post(`/admin/requests/outputs/${item.id}`, { decision: 'approved', remarks: null }),
    });
};

const returnOutput = (item) => {
    rejectWithReason({
        title: 'Return this output',
        description: `${item.participant} is told what to fix and can resubmit.`,
        label: 'Reason for returning',
        confirmLabel: 'Return output',
        minLength: 10,
        onConfirm: (remarks) =>
            post(`/admin/requests/outputs/${item.id}`, { decision: 'rejected', remarks }),
    });
};
</script>

<template>
    <Head title="Requests" />

    <AuthenticatedLayout title="Requests" current="admin-requests">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppAlert v-if="scopedTo" tone="info">
                Showing requests from <strong>{{ scopedTo }}</strong> only.
            </AppAlert>

            <!-- Wrapped: the strip's own negative margin would cancel the gap below it. -->
            <div>
                <AppTabs v-model="active" :tabs="tabs" variant="underline" aria-label="Request queues" />
            </div>

            <AppCard v-if="!items.length" :title="active === 'cancellations' ? 'Withdrawal Requests' : 'Submitted Outputs'" :padded="false">
                <AppEmptyState v-bind="empty[active]" />
            </AppCard>

            <template v-else>
                <section aria-labelledby="waiting-heading" class="space-y-3">
                    <h2 id="waiting-heading" class="text-base font-semibold text-csc-blue sm:text-lg">
                        Waiting for a decision
                    </h2>

                    <p
                        v-if="!waiting.length"
                        class="flex items-center gap-2 rounded-xl border border-csc-line bg-white px-5 py-4 text-sm text-csc-ink-muted shadow-sm"
                    >
                        <AppIcon name="check-circle" size="sm" class="shrink-0 text-success" />
                        Nothing is waiting. Everything below has been decided.
                    </p>

                    <ul v-else class="space-y-4">
                        <template v-if="active === 'cancellations'">
                            <RequestQueueItem
                                v-for="item in waiting"
                                :key="item.id"
                                :title="item.participant"
                                :subtitle="item.training"
                                :status="item.status"
                                :status-label="item.status_label"
                            >
                                <template #meta>Sent {{ item.submitted_at }}</template>

                                <p class="mt-4 text-xs text-csc-ink-subtle">Reason for withdrawing</p>
                                <p class="mt-0.5 text-sm leading-relaxed whitespace-pre-line text-csc-ink">{{ item.reason }}</p>

                                <template #aside>
                                    <p class="text-csc-ink-muted">
                                        Approving gives the slot to the next person. Declining keeps it.
                                    </p>
                                </template>
                                <template #actions>
                                    <AppButton size="sm" icon="check" @click="approveCancellation(item)">
                                        Approve &amp; Release Slot
                                    </AppButton>
                                    <AppButton size="sm" variant="ghost" icon="close" @click="rejectCancellation(item)">
                                        Decline
                                    </AppButton>
                                </template>
                            </RequestQueueItem>
                        </template>

                        <template v-else>
                            <RequestQueueItem
                                v-for="item in waiting"
                                :key="item.id"
                                :title="item.title"
                                :subtitle="item.participant"
                                :status="item.status"
                                :status-label="item.status_label"
                            >
                                <template #meta>{{ item.training }}, sent {{ item.submitted_at }}</template>

                                <p v-if="item.description" class="mt-4 text-sm leading-relaxed whitespace-pre-line text-csc-ink">
                                    {{ item.description }}
                                </p>

                                <template #aside>
                                    <!-- The file is what is being judged, so it sits above the decision. -->
                                    <a
                                        :href="item.download_url"
                                        class="flex items-start gap-2 rounded font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        <AppIcon name="download" size="sm" class="mt-0.5 shrink-0" />
                                        <span>
                                            {{ item.filename }}
                                            <span class="block text-xs font-normal text-csc-ink-subtle">{{ item.size }}</span>
                                        </span>
                                    </a>
                                </template>
                                <template #actions>
                                    <AppButton size="sm" icon="check" @click="acceptOutput(item)">Accept</AppButton>
                                    <AppButton size="sm" variant="ghost" icon="arrow-left" @click="returnOutput(item)">
                                        Return for Revision
                                    </AppButton>
                                </template>
                            </RequestQueueItem>
                        </template>
                    </ul>
                </section>

                <section v-if="decided.length" aria-labelledby="decided-heading" class="space-y-3">
                    <h2 id="decided-heading" class="text-base font-semibold text-csc-blue sm:text-lg">Decided</h2>

                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="item in decided"
                            :key="item.id"
                            class="flex flex-col items-start gap-2 p-4 sm:flex-row sm:justify-between sm:gap-5 sm:px-5"
                        >
                            <div class="min-w-0 text-sm wrap-anywhere">
                                <p class="font-semibold text-csc-ink">{{ item.title ?? item.participant }}</p>
                                <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                    <template v-if="item.title">{{ item.participant }}, </template>{{ item.training }}, sent
                                    {{ item.submitted_at }}
                                </p>
                                <p v-if="item.reason ?? item.description" class="mt-1.5 text-csc-ink-muted">
                                    {{ item.reason ?? item.description }}
                                </p>
                                <p v-if="item.review_remarks" class="mt-1 text-csc-ink-muted">
                                    <span class="font-medium text-csc-ink">Our reply:</span> {{ item.review_remarks }}
                                </p>
                                <a
                                    v-if="item.download_url"
                                    :href="item.download_url"
                                    class="mt-1.5 inline-flex items-start gap-1.5 rounded text-xs font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    <AppIcon name="download" size="sm" class="shrink-0" />
                                    {{ item.filename }} ({{ item.size }})
                                </a>
                            </div>
                            <AppBadge :status="item.status" :label="item.status_label" class="shrink-0" />
                        </li>
                    </ul>
                </section>

                <p v-if="hiddenNotice(active)" class="text-sm text-csc-ink-subtle">{{ hiddenNotice(active) }}</p>
            </template>
        </div>

        <AppPromptModal
            :open="prompt !== null"
            :title="prompt?.title ?? ''"
            :description="prompt?.description"
            :label="prompt?.label"
            :confirm-label="prompt?.confirmLabel"
            :min-length="prompt?.minLength ?? 1"
            :processing="promptBusy"
            @confirm="confirmPrompt"
            @close="closePrompt"
        />

        <AppConfirmModal
            :open="confirm !== null"
            :title="confirm?.title ?? ''"
            :description="confirm?.description"
            :confirm-label="confirm?.confirmLabel"
            :processing="confirmBusy"
            @confirm="confirmDecision"
            @close="closeConfirm"
        />
    </AuthenticatedLayout>
</template>
