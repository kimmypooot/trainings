<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppStatTile from '@/Components/AppStatTile.vue';

const props = defineProps({
    certificate: { type: Object, required: true },
    verifications: { type: Array, required: true },
    can: { type: Object, required: true },
});

const resending = ref(false);
const processing = ref(false);

const resend = () => {
    processing.value = true;
    router.post(
        `/admin/certificates/${props.certificate.id}/resend`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
                resending.value = false;
            },
        }
    );
};

const regenerating = ref(false);
const regenerateProcessing = ref(false);

const regenerate = () => {
    regenerateProcessing.value = true;
    router.post(
        `/admin/certificates/${props.certificate.id}/regenerate`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                regenerateProcessing.value = false;
                regenerating.value = false;
            },
        }
    );
};

/*
 * Withdrawing the certificate. Final — see CertificateService::revoke() — so
 * it asks for the reason the trail will carry, and says what changes.
 */
const revoking = ref(false);
const revokeProcessing = ref(false);

const revoke = (reason) => {
    revokeProcessing.value = true;
    router.post(
        `/admin/certificates/${props.certificate.id}/revoke`,
        { reason },
        {
            preserveScroll: true,
            onSuccess: () => (revoking.value = false),
            onFinish: () => (revokeProcessing.value = false),
        }
    );
};

const copied = ref(false);
const copyVerifyUrl = async () => {
    await navigator.clipboard.writeText(props.certificate.verify_url);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
};

const details = [
    ['Participant', 'participant'],
    ['Email', 'email'],
    ['Training', 'training'],
    ['Issued', 'issued_at'],
    ['Emailed', 'email_sent_at'],
    ['Last Verified', 'last_verified_at'],
    ['Last Downloaded', 'last_downloaded_at'],
];
</script>

<template>
    <Head :title="certificate.number" />

    <AuthenticatedLayout title="Certificate" current="admin-certificates">
        <div class="mx-auto max-w-4xl space-y-5">
            <Link
                href="/admin/certificates"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M15 6l-6 6 6 6" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                Certificates
            </Link>

            <AppCard>
                <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <p class="font-mono text-sm font-semibold text-csc-blue">{{ certificate.number }}</p>
                        <p class="mt-1 text-lg font-semibold text-csc-ink">{{ certificate.participant }}</p>
                        <p class="mt-0.5 text-sm text-csc-ink-muted">{{ certificate.training }}</p>

                        <div class="mt-4 flex flex-wrap gap-2">
                            <AppButton :href="certificate.view_url" external new-tab size="sm" variant="ghost" icon="eye">
                                View
                            </AppButton>
                            <AppButton :href="certificate.download_url" external size="sm" variant="ghost" icon="download">
                                Download PDF
                            </AppButton>
                            <AppButton size="sm" variant="ghost" @click="copyVerifyUrl">
                                {{ copied ? 'Copied' : 'Copy verify link' }}
                            </AppButton>
                            <AppButton v-if="can.resend" size="sm" variant="ghost" icon="envelope" @click="resending = true">
                                Re-send Email
                            </AppButton>
                            <AppButton
                                v-if="can.regenerate"
                                size="sm"
                                variant="ghost"
                                icon="refresh"
                                @click="regenerating = true"
                            >
                                Regenerate PDF
                            </AppButton>
                            <AppButton
                                v-if="can.revoke"
                                size="sm"
                                variant="ghost"
                                class="text-danger"
                                @click="revoking = true"
                            >
                                Revoke
                            </AppButton>
                        </div>

                        <AppAlert v-if="certificate.revoked" tone="danger" class="mt-4">
                            Revoked {{ certificate.revoked.at }}<template v-if="certificate.revoked.by">
                                by {{ certificate.revoked.by }}</template>. Reason: {{ certificate.revoked.reason }}.
                            The verify page reports this certificate as no longer valid, and the participant can
                            no longer download it.
                        </AppAlert>
                    </div>

                    <!--
                        The same code printed on the document, so staff can hold
                        the page next to a printout and confirm they are looking
                        at the same certificate.
                    -->
                    <figure class="shrink-0 text-center">
                        <img
                            :src="certificate.qr"
                            alt="QR code linking to this certificate's public verification page"
                            class="size-40 rounded-lg border border-csc-line bg-white p-2"
                        />
                        <figcaption class="mt-2 text-2xs text-csc-ink-subtle">Printed on the certificate</figcaption>
                    </figure>
                </div>
            </AppCard>

            <AppAlert v-if="!certificate.email_sent_at" tone="warning">
                This certificate has never been emailed to the participant.
            </AppAlert>

            <div class="grid grid-cols-2 gap-3">
                <AppStatTile label="Public Verifications" :value="certificate.verifications" icon="shield" />
                <AppStatTile label="Downloads" :value="certificate.downloads" icon="download" />
            </div>

            <AppCard title="Certificate Details">
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div v-for="[label, key] in details" :key="key">
                        <dt class="text-csc-ink-subtle">{{ label }}</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ certificate[key] ?? '—' }}</dd>
                    </div>
                </dl>
            </AppCard>

            <AppCard
                title="Verification History"
                subtitle="Every public lookup of this certificate, newest first. Capped at the last 100."
                :padded="verifications.length > 0"
            >
                <div v-if="verifications.length" class="overflow-x-auto">
                    <table class="data-table w-full text-left text-sm">
                        <thead class="border-b border-csc-line text-xs uppercase">
                            <tr>
                                <th scope="col" class="py-2 pr-4 font-semibold text-csc-ink-muted">When</th>
                                <th scope="col" class="py-2 pr-4 font-semibold text-csc-ink-muted">From</th>
                                <th scope="col" class="py-2 font-semibold text-csc-ink-muted">Client</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-csc-line">
                            <tr v-for="hit in verifications" :key="hit.id">
                                <td class="py-2.5 pr-4 whitespace-nowrap text-csc-ink-muted">{{ hit.verified_at }}</td>
                                <td class="py-2.5 pr-4 font-mono text-xs text-csc-ink-muted">
                                    {{ hit.ip_address ?? '—' }}
                                </td>
                                <td class="max-w-md truncate py-2.5 text-xs text-csc-ink-subtle" :title="hit.user_agent">
                                    {{ hit.user_agent ?? '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <AppEmptyState
                    v-else
                    title="Never verified"
                    description="Nobody has looked this certificate up through the public verification page yet."
                    icon="qr"
                />
            </AppCard>
        </div>

        <AppConfirmModal
            :open="resending"
            title="Re-send this certificate?"
            :description="`${certificate.participant} will receive the certificate email again at ${certificate.email}. The document itself is not re-issued — the same PDF is linked.`"
            confirm-label="Re-send email"
            :processing="processing"
            @confirm="resend"
            @close="resending = false"
        />

        <AppConfirmModal
            :open="regenerating"
            title="Regenerate this certificate's PDF?"
            :description="`A fresh PDF for ${certificate.participant} replaces the one currently stored, from the certificate's current data. The certificate number and verification link stay the same — anyone already holding the old file has an out-of-date copy.`"
            confirm-label="Regenerate PDF"
            :processing="regenerateProcessing"
            @confirm="regenerate"
            @close="regenerating = false"
        />

        <AppPromptModal
            :open="revoking"
            title="Revoke this certificate?"
            :description="`For a certificate that should never have been issued to ${certificate.participant}. The record is kept, but the verify page will say it is no longer valid and the participant can no longer download it. This cannot be undone — to correct a misspelled name, regenerate the PDF instead.`"
            label="Reason (kept on the record, not shown publicly)"
            confirm-label="Revoke certificate"
            :min-length="5"
            :processing="revokeProcessing"
            @confirm="revoke"
            @close="revoking = false"
        />
    </AuthenticatedLayout>
</template>
