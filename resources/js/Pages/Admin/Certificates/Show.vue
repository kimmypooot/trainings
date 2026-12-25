<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import CertificateModal from '@/Components/CertificateModal.vue';


const props = defineProps({
    certificate: { type: Object, required: true },
    verifications: { type: Array, required: true },
    can: { type: Object, required: true },
});

const viewing = ref(null);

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

const times = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

const facts = computed(() => {
    const certificate = props.certificate;

    return [
        { label: 'Type', value: certificate.type },
        { label: 'Issued', value: certificate.issued_at },
        // Issued to a listed name, with no account to email.
        certificate.email
            ? { label: 'Emailed', value: certificate.email_sent_at ?? 'Not yet', note: certificate.email }
            : { label: 'Emailed', value: 'No email address', note: 'Issued from a list of names' },
        certificate.verify_url && {
            label: 'Checked by the public',
            value: times(certificate.verifications, 'time'),
            note: certificate.last_verified_at && `Last on ${certificate.last_verified_at}`,
        },
        {
            label: 'Downloaded',
            value: times(certificate.downloads, 'time'),
            note: certificate.last_downloaded_at && `Last on ${certificate.last_downloaded_at}`,
        },
    ].filter(Boolean);
});
</script>

<template>
    <Head :title="certificate.number ?? certificate.type" />

    <AuthenticatedLayout title="Certificate" current="admin-certificates">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/certificates"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Certificates
            </Link>

            <AppAlert v-if="certificate.revoked" tone="danger">
                Revoked {{ certificate.revoked.at }}<template v-if="certificate.revoked.by">
                    by {{ certificate.revoked.by }}</template>. Reason: {{ certificate.revoked.reason }}.
                <template v-if="certificate.verify_url">
                    The verify page reports this certificate as no longer valid.
                </template>
                <template v-if="certificate.email">The participant can no longer download it.</template>
            </AppAlert>
            <AppAlert v-else-if="certificate.email && !certificate.email_sent_at" tone="warning">
                This certificate has never been emailed to the participant.
            </AppAlert>

            <section
                aria-labelledby="certificate-heading"
                class="overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm lg:grid lg:grid-cols-[minmax(0,1fr)_18rem]"
            >
                <div class="min-w-0 p-5 sm:p-6 lg:p-8">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <p class="font-mono text-sm font-semibold text-csc-blue">{{ certificate.number ?? certificate.type }}</p>
                        <AppBadge v-if="certificate.revoked" status="cancelled" label="Revoked" />
                        <AppBadge v-else status="verified" label="Valid" />
                    </div>
                    <h2 id="certificate-heading" class="mt-2 text-xl font-semibold wrap-anywhere text-csc-ink sm:text-2xl">
                        {{ certificate.participant }}
                    </h2>
                    <p class="mt-1 text-csc-ink-muted">{{ certificate.training }}</p>

                    <div class="mt-5 flex flex-wrap gap-2">
                        <AppButton size="sm" icon="eye" @click="viewing = certificate">View</AppButton>
                        <AppButton :href="certificate.download_url" external size="sm" variant="ghost" icon="download">
                            Download PDF
                        </AppButton>
                        <AppButton v-if="can.resend" size="sm" variant="ghost" icon="envelope" @click="resending = true">
                            Re-send Email
                        </AppButton>
                    </div>

                    <dl class="mt-6 grid gap-x-8 gap-y-4 border-t border-csc-line pt-6 text-sm sm:grid-cols-2">
                        <div v-for="fact in facts" :key="fact.label" class="min-w-0 wrap-anywhere">
                            <dt class="text-xs text-csc-ink-subtle">{{ fact.label }}</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">
                                {{ fact.value ?? '—' }}
                                <span v-if="fact.note" class="block text-xs font-normal text-csc-ink-subtle">{{ fact.note }}</span>
                            </dd>
                        </div>
                    </dl>

                    <!-- Kept apart from the everyday actions: both change a document already in circulation. -->
                    <div v-if="can.regenerate || can.revoke" class="mt-6 border-t border-csc-line pt-6">
                        <h3 class="text-sm font-semibold text-csc-ink">Correct or withdraw</h3>
                        <p class="mt-1 text-sm text-csc-ink-subtle">
                            Regenerate after fixing a name or detail. Revoke only a certificate that should never
                            have been issued.
                        </p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <AppButton v-if="can.regenerate" size="sm" variant="ghost" icon="refresh" @click="regenerating = true">
                                Regenerate PDF
                            </AppButton>
                            <AppButton
                                v-if="can.revoke"
                                size="sm"
                                variant="ghost"
                                icon="close"
                                class="text-danger"
                                @click="revoking = true"
                            >
                                Revoke
                            </AppButton>
                        </div>
                    </div>
                </div>

                <!--
                    The same code printed on the document, so staff can hold
                    the page next to a printout and confirm they are looking
                    at the same certificate.
                -->
                <p
                    v-if="!certificate.verify_url"
                    class="border-t border-csc-line bg-csc-blue-tint/40 p-5 text-sm text-csc-ink-muted sm:p-6 lg:border-t-0 lg:border-l"
                >
                    A Certificate of Appearance has no number or QR code, so there is no public verification page for it.
                </p>
                <div
                    v-else
                    class="flex flex-col items-center gap-4 border-t border-csc-line bg-csc-blue-tint/40 p-5 sm:p-6 lg:border-t-0 lg:border-l"
                >
                    <figure class="text-center">
                        <img
                            :src="certificate.qr"
                            alt="QR code linking to this certificate's public verification page"
                            class="size-44 rounded-lg border border-csc-line bg-white p-2"
                        />
                        <figcaption class="mt-2 text-xs text-csc-ink-subtle">Printed on the certificate</figcaption>
                    </figure>
                    <AppButton size="sm" variant="ghost" :icon="copied ? 'check' : 'link'" @click="copyVerifyUrl">
                        {{ copied ? 'Copied' : 'Copy verify link' }}
                    </AppButton>
                </div>
            </section>

            <AppCard
                v-if="certificate.verify_url"
                title="Verification History"
                subtitle="Every public lookup of this certificate, newest first. Capped at the last 100."
                :padded="verifications.length > 0"
            >
                <ul v-if="verifications.length" class="divide-y divide-csc-line text-sm">
                    <li
                        v-for="hit in verifications"
                        :key="hit.id"
                        class="grid gap-x-6 gap-y-0.5 py-3 first:pt-0 last:pb-0 md:grid-cols-[11rem_9rem_minmax(0,1fr)] md:items-baseline"
                    >
                        <p class="text-csc-ink">{{ hit.verified_at }}</p>
                        <p class="font-mono text-xs wrap-anywhere text-csc-ink-muted">{{ hit.ip_address ?? 'No address' }}</p>
                        <p class="text-xs wrap-anywhere text-csc-ink-subtle">{{ hit.user_agent ?? 'Unknown browser' }}</p>
                    </li>
                </ul>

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
        <CertificateModal :certificate="viewing" @close="viewing = null" />
    </AuthenticatedLayout>
</template>
