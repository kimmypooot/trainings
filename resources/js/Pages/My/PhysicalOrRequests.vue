<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppHelpLink from '@/Components/AppHelpLink.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFileField from '@/Components/AppFileField.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppModal from '@/Components/AppModal.vue';
import AppStageTrack from '@/Components/AppStageTrack.vue';

const props = defineProps({
    requests: { type: Array, required: true },
    pipeline: { type: Array, required: true },
    gcash: { type: Object, required: true },
});

/*
 * The track is drawn from the request's own status. The server's `stages` are
 * read from its history, so a request with a gap there showed nothing done at
 * all beside a badge saying it had shipped. An empty list still means a
 * declined request, which has no track.
 */
const stagesFor = (request) => {
    const current = props.pipeline.findIndex((stage) => stage.value === request.status);

    return props.pipeline.map((stage, index) => ({ label: stage.label, reached: index <= current }));
};

const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

// Uploading the courier fee proof, and cancelling the request — both are the
// participant's remaining moves, and each gets its own tiny dialog.
const uploading = ref(null);
const uploadForm = useForm({ proof: null });

const startUpload = (request) => {
    uploading.value = request;
    uploadForm.reset();
    uploadForm.clearErrors();
};

const submitUpload = () =>
    uploadForm.post(`/my/physical-or/${uploading.value.id}/proof`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            uploading.value = null;
            uploadForm.reset();
        },
    });

const cancelling = ref(null);
const cancelBusy = ref(false);

const cancelRequest = (request) => {
    cancelling.value = request;
};

const confirmCancel = () => {
    cancelBusy.value = true;
    useForm().post(`/my/physical-or/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
            cancelBusy.value = false;
        },
        onFinish: () => {
            cancelBusy.value = false;
        },
    });
};
</script>

<template>
    <Head title="Official Receipts" />

    <AuthenticatedLayout title="Official Receipts" current="physical-or">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppHelpLink anchor="payments">How to ask for a printed receipt</AppHelpLink>

            <!--
                "Physical OR" is the finance office's name for this and remains
                the staff queue's label; the participant meets it as what it is,
                a request for the printed receipt. The route, the nav key and
                the request code are all unchanged.
            -->
            <AppCard v-if="!requests.length" :padded="false">
                <h2 class="sr-only">Printed receipt requests</h2>
                <AppEmptyState
                    title="You have not asked for a printed receipt"
                    description="Requests for a physical copy of your official receipt appear here. Ask from your Payments page on a verified payment."
                    icon="document"
                >
                    <template #action>
                        <AppButton href="/my/payments" icon="card">Go to Payments</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <section v-else>
                <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">Printed receipt requests</h2>
                <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                    <li v-for="request in requests" :key="request.id" class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                            <div class="min-w-0">
                                <h3 class="leading-snug font-semibold text-csc-blue">{{ request.payment.training }}</h3>
                                <p class="mt-0.5 text-sm text-csc-ink-muted">
                                    <span class="font-mono text-xs">{{ request.request_code }}</span>
                                    <template v-if="request.payment.or_number"> · OR {{ request.payment.or_number }}</template>
                                    · Courier fee ₱{{ money(request.courier_fee) }}
                                </p>
                            </div>
                            <AppBadge :status="request.status" />
                        </div>

                        <p class="mt-3 text-sm text-csc-ink">{{ request.message }}</p>

                        <p v-if="request.rejection_reason" class="mt-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
                            <span class="font-semibold">Reason:</span> {{ request.rejection_reason }}
                        </p>

                        <!-- What the courier was and when it moved: the part a waiting participant came for. -->
                        <dl
                            v-if="request.courier_name"
                            class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 rounded-lg bg-csc-blue-tint/60 px-4 py-3 text-sm lg:grid-cols-4"
                        >
                            <div>
                                <dt class="text-xs text-csc-ink-subtle">Courier</dt>
                                <dd class="mt-0.5 font-medium text-csc-ink">{{ request.courier_name }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-csc-ink-subtle">Tracking no.</dt>
                                <dd class="mt-0.5 font-mono font-semibold break-all text-csc-ink select-all">
                                    {{ request.tracking_number || '—' }}
                                </dd>
                            </div>
                            <div v-if="request.shipped_at">
                                <dt class="text-xs text-csc-ink-subtle">Shipped</dt>
                                <dd class="mt-0.5 font-medium text-csc-ink">{{ request.shipped_at }}</dd>
                            </div>
                            <div v-if="request.delivered_at">
                                <dt class="text-xs text-csc-ink-subtle">Delivered</dt>
                                <dd class="mt-0.5 font-medium text-csc-ink">{{ request.delivered_at }}</dd>
                            </div>
                        </dl>

                        <AppStageTrack
                            v-if="request.stages.length"
                            :stages="stagesFor(request)"
                            :aria-label="`Progress of ${request.request_code}`"
                            class="mt-5"
                        />

                        <div v-if="request.can_upload_proof || request.can_cancel" class="mt-5 flex flex-wrap gap-2">
                            <AppButton v-if="request.can_upload_proof" size="sm" icon="upload" @click="startUpload(request)">
                                Upload courier fee proof
                            </AppButton>
                            <AppButton v-if="request.can_cancel" size="sm" variant="ghost" icon="close" @click="cancelRequest(request)">
                                Cancel request
                            </AppButton>
                        </div>
                    </li>
                </ul>
            </section>
        </div>

        <AppModal
            :open="uploading !== null"
            title="Upload courier fee proof"
            :subtitle="uploading ? `GCash proof of the ₱${money(uploading.courier_fee)} courier fee for ${uploading.request_code}.` : undefined"
            @close="uploading = null"
        >
            <div class="rounded-lg border border-csc-line bg-csc-mist/40 p-3 text-sm text-csc-ink-muted">
                <p class="font-medium text-csc-ink">GCash</p>
                <p class="mt-1">
                    Send the courier fee to <span class="font-mono font-semibold text-csc-ink">{{ gcash.number }}</span>
                    ({{ gcash.account_name }}).
                </p>
                <p class="mt-1 text-csc-ink-subtle">{{ gcash.instructions }}</p>
            </div>

            <form class="mt-4 space-y-4" @submit.prevent="submitUpload">
                <AppFileField
                    id="physical-or-proof"
                    label="Screenshot of the GCash transaction"
                    hint="PDF, JPG or PNG, up to 5 MB."
                    accept=".pdf,.jpg,.jpeg,.png"
                    required
                    :error="uploadForm.errors.proof"
                    :progress="uploadForm.progress"
                    @change="uploadForm.proof = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="uploading = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="uploadForm.processing" icon="upload">
                        Upload proof
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <AppConfirmModal
            :open="cancelling !== null"
            title="Cancel this request?"
            :description="cancelling ? `Your request ${cancelling.request_code} will be cancelled. This cannot be undone.` : undefined"
            confirm-label="Cancel request"
            :processing="cancelBusy"
            @confirm="confirmCancel"
            @close="cancelling = null"
        />
    </AuthenticatedLayout>
</template>