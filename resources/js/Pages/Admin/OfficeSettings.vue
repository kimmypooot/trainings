<script setup>
/**
 * The office's own identity — what this deployment calls itself.
 *
 * These were .env settings, so changing the office telephone number needed
 * server access and a config:cache clear. That is a clerical fact behind a
 * developer, which is the wrong way round; this codebase ships one copy per
 * regional office and every one of them has a different answer.
 *
 * The form is deliberately ordered by consequence: the fields that only affect
 * what a reader sees come first, and the two that change behaviour — the region
 * the office serves, and the certificate number prefix — are separated out
 * below with their own warnings.
 */
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';

const props = defineProps({
    office: { type: Object, required: true },
    regions: { type: Array, default: () => [] },
    certificatePrefixLocked: { type: Boolean, default: false },
    updated: { type: Object, default: null },
});

const form = useForm({
    name: props.office.name ?? '',
    short_name: props.office.short_name ?? '',
    region: props.office.region ?? '',
    psgc_region: props.office.psgc_region ?? '',
    address: props.office.address ?? '',
    phone: props.office.phone ?? '',
    email: props.office.email ?? '',
    certificate_prefix: props.office.certificate_prefix ?? '',
    default_signatory_name: props.office.default_signatory_name ?? '',
    default_signatory_title: props.office.default_signatory_title ?? '',
    hrd_signatory_name: props.office.hrd_signatory_name ?? '',
    hrd_signatory_title: props.office.hrd_signatory_title ?? '',
});

// Shown beside the region picker so the consequence of changing it is on the
// screen rather than in the documentation.
const regionChanged = computed(
    () => form.psgc_region !== (props.office.psgc_region ?? '')
);

const submit = () => form.post('/admin/office', { preserveScroll: true });
</script>

<template>
    <Head title="Office Details" />

    <AuthenticatedLayout title="Office Details" current="admin-office">
        <div class="mx-auto max-w-6xl space-y-5">
            <AppAlert tone="info" title="This is how the system introduces itself">
                These details appear in the site footer, in every email sent from here, on the
                maintenance notice, and on issued certificates. A certificate is created once and
                kept, so the office named on one cannot be corrected afterwards — set these before
                releasing any.
            </AppAlert>

            <p class="text-sm text-csc-ink-subtle">
                <template v-if="updated?.by">Last changed by {{ updated.by }} on {{ updated.at }}.</template>
                <template v-else>Not changed yet — these are the details the system was installed with.</template>
            </p>

            <form class="space-y-5" @submit.prevent="submit">
                <AppFormSection title="Name and contact">
                    <div class="space-y-4">
                        <AppInput
                            v-model="form.name"
                            label="Official name"
                            required
                            hint="The full name, as it should read on a certificate."
                            :error="form.errors.name"
                        />

                        <AppInput
                            v-model="form.short_name"
                            label="Short name"
                            required
                            hint="Used where the full name will not fit — the sidebar and the certificate signature line."
                            :error="form.errors.short_name"
                        />

                        <AppInput
                            v-model="form.region"
                            label="Region, as written"
                            hint="The plain name, for reading rather than matching. Shown in the footer and on certificates."
                            :error="form.errors.region"
                        />

                        <AppInput
                            v-model="form.address"
                            label="Address"
                            :error="form.errors.address"
                        />

                        <div class="grid gap-4 sm:grid-cols-2">
                            <AppInput
                                v-model="form.phone"
                                label="Telephone"
                                hint="Left blank, no number is shown at all."
                                :error="form.errors.phone"
                            />

                            <AppInput
                                v-model="form.email"
                                type="email"
                                label="Email"
                                hint="The address participants are told to write to."
                                :error="form.errors.email"
                            />
                        </div>
                    </div>
                </AppFormSection>

                <AppFormSection title="What this office covers">
                    <AppSelect
                        v-model="form.psgc_region"
                        label="Region served"
                        required
                        :options="regions"
                        placeholder="Choose a region…"
                        hint="Chosen from the official list so it matches the regions on participants' profiles."
                        :error="form.errors.psgc_region"
                    />

                    <AppAlert v-if="regionChanged" tone="warning" class="mt-4">
                        Changing this changes who counts as being outside the region. Participants
                        outside it may ask for their official receipt to be posted to them; those
                        inside are expected to collect it. Existing requests are unaffected.
                    </AppAlert>
                </AppFormSection>

                <AppFormSection title="Certificate numbering">
                    <AppInput
                        v-model="form.certificate_prefix"
                        label="Certificate number prefix"
                        required
                        :disabled="certificatePrefixLocked"
                        :hint="
                            certificatePrefixLocked
                                ? undefined
                                : 'Printed on every certificate — a prefix of CERT gives CERT-2026-00042.'
                        "
                        :error="form.errors.certificate_prefix"
                    />

                    <AppAlert v-if="certificatePrefixLocked" tone="info" class="mt-4">
                        This is fixed now that certificates have been issued. Changing it would
                        leave a permanent break in the numbering, and numbers already given out
                        have to keep matching the printed copies.
                    </AppAlert>
                </AppFormSection>

                <AppFormSection
                    title="Certificate signatories"
                    description="The Director signs a Certificate of Completion, unless the training's own form names someone else. The HRD chief signs a Certification and a Certificate of Appearance. On online trainings their e-signature is printed too, taken from IMIS, so each name here must match the head of that office in IMIS."
                >
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput
                            v-model="form.default_signatory_name"
                            label="Signatory's name"
                            hint="Printed on the signature line — typically the Director."
                            :error="form.errors.default_signatory_name"
                        />

                        <AppInput
                            v-model="form.default_signatory_title"
                            label="Signatory's title"
                            hint="Printed beneath the name, e.g. &quot;Director IV&quot;."
                            :error="form.errors.default_signatory_title"
                        />

                        <AppInput
                            v-model="form.hrd_signatory_name"
                            label="HRD chief's name"
                            hint="Printed on a Certification and a Certificate of Appearance."
                            :error="form.errors.hrd_signatory_name"
                        />

                        <AppInput
                            v-model="form.hrd_signatory_title"
                            label="HRD chief's title"
                            hint="Printed beneath the name, above “Human Resource Division”."
                            :error="form.errors.hrd_signatory_title"
                        />
                    </div>
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton type="submit" icon="check" :loading="form.processing" class="shrink-0">
                        Save office details
                    </AppButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
