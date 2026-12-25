<script setup>
import { computed, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

const props = defineProps({
    batches: { type: Object, required: true },
    types: { type: Array, required: true },
    modes: { type: Array, required: true },
    curricula: { type: Array, required: true },
    maxNames: { type: Number, required: true },
});

const form = useForm({
    type: 'completion',
    title: '',
    category: '',
    venue: '',
    mode: 'face_to_face',
    starts_at: '',
    ends_at: '',
    training_hours: '',
    signatory_name: '',
    names: '',
});

const typeOptions = computed(() =>
    props.types.filter((type) => form.mode === 'face_to_face' || !type.faceToFaceOnly)
);

// Leaving face-to-face takes the merged formats away, chosen one included.
watch(typeOptions, (options) => {
    if (!options.some((type) => type.value === form.type)) form.type = 'completion';
});

const nameCount = computed(() => form.names.split(/\r?\n/).filter((line) => line.trim()).length);
const signedByDirector = computed(() => ['completion', 'merged'].includes(form.type));

const submit = () =>
    form.post('/admin/certificates/batches', {
        preserveScroll: 'errors',
        onSuccess: () => form.reset(),
    });

const actionsFor = (batch) => [
    { label: 'See certificates', icon: 'eye', href: batch.register_url },
    ...(batch.waiting < batch.certificates
        ? [{ label: 'Download PDFs (ZIP)', icon: 'download', href: batch.zip_url, external: true }]
        : []),
    ...(batch.waiting
        ? [
              {
                  label: 'Prepare missing PDFs',
                  icon: 'refresh',
                  onClick: () =>
                      router.post(`/admin/certificates/batches/${batch.id}/retry`, {}, { preserveScroll: true }),
              },
          ]
        : []),
];
</script>

<template>
    <Head title="Issue to a List of Names" />

    <AuthenticatedLayout title="Issue to a List of Names" current="admin-certificates">
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/admin/certificates"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Certificates
            </Link>

            <p class="text-sm leading-relaxed text-csc-ink-muted">
                For an agency's own training or an activity whose participants did not register here. For a training
                in this system, issue from its roster instead.
            </p>

            <AppAlert v-if="form.errors.certificate" tone="danger">{{ form.errors.certificate }}</AppAlert>

            <form class="space-y-5" @submit.prevent="submit">
                <AppFormSection title="Training or activity" description="Printed on every certificate in this list.">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="form.title" label="Title" :error="form.errors.title" required class="sm:col-span-2" />
                        <AppSelect v-model="form.mode" label="Mode" :options="modes" :error="form.errors.mode" required />
                        <AppInput
                            v-model="form.venue"
                            :label="form.mode === 'online' ? 'Platform' : 'Venue'"
                            :hint="form.mode === 'online' ? 'For example, Zoom.' : null"
                            :error="form.errors.venue"
                            required
                        />
                        <AppInput v-model="form.starts_at" label="First Day" type="date" :error="form.errors.starts_at" required />
                        <AppInput
                            v-model="form.ends_at"
                            label="Last Day"
                            type="date"
                            hint="The certificate is dated on this day."
                            :error="form.errors.ends_at"
                            required
                        />
                        <AppInput
                            v-model="form.training_hours"
                            label="Training Hours"
                            type="number"
                            min="1"
                            max="999"
                            hint="Leave blank to print no hours."
                            :error="form.errors.training_hours"
                        />
                        <AppSelect
                            v-model="form.category"
                            label="Curriculum"
                            hint="Printed with the training hours."
                            placeholder="None"
                            :options="curricula"
                            :error="form.errors.category"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="Certificate" description="The combined formats are for face-to-face trainings.">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="form.type" label="Type" :options="typeOptions" :error="form.errors.type" required />
                        <AppInput
                            v-if="signedByDirector"
                            v-model="form.signatory_name"
                            label="Signatory (optional)"
                            hint="Leave blank for the signatory in Office Details."
                            :error="form.errors.signatory_name"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection
                    title="Names"
                    description="One person per line. Paste from a spreadsheet, or separate the columns with a vertical bar."
                >
                    <AppTextarea
                        v-model="form.names"
                        label="Participants"
                        :rows="10"
                        placeholder="Juan D. Dela Cruz | Administrative Officer IV | Department of Education"
                        :hint="`Name, position, agency. Only the name is required. ${nameCount} of up to ${maxNames} listed.`"
                        :error="form.errors.names"
                        required
                    />
                </AppFormSection>

                <div class="flex justify-end">
                    <AppButton type="submit" icon="certificate" :loading="form.processing" :disabled="!nameCount">
                        Issue {{ nameCount || '' }} certificate{{ nameCount === 1 ? '' : 's' }}
                    </AppButton>
                </div>
            </form>

            <section class="space-y-3">
                <h2 class="text-sm font-semibold text-csc-ink-muted">Issued lists</h2>

                <AppCard v-if="!batches.data.length" :padded="false">
                    <AppEmptyState
                        title="No lists issued yet"
                        description="Certificates issued to a list of names appear here."
                        icon="certificate"
                    />
                </AppCard>

                <ul v-else class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                    <li
                        v-for="batch in batches.data"
                        :key="batch.id"
                        class="flex flex-col gap-3 p-4 sm:px-5 md:flex-row md:items-center md:justify-between"
                    >
                        <div class="min-w-0 text-xs wrap-anywhere text-csc-ink-subtle">
                            <p class="text-sm font-semibold text-csc-ink">{{ batch.title }}</p>
                            <p class="mt-0.5">{{ batch.certificates }} × {{ batch.type }}, {{ batch.dates }}, {{ batch.venue }}</p>
                            <p class="mt-0.5">
                                Issued {{ batch.issued_at }}<template v-if="batch.issued_by"> by {{ batch.issued_by }}</template>
                            </p>
                            <AppBadge
                                v-if="batch.waiting"
                                status="processing"
                                :label="`${batch.waiting} PDF${batch.waiting === 1 ? '' : 's'} being prepared`"
                                class="mt-1.5"
                            />
                        </div>
                        <AppRowActions :actions="actionsFor(batch)" layout="card" class="shrink-0" />
                    </li>
                </ul>

                <AppPagination :pagination="batches" label="lists" preserve-scroll />
            </section>
        </div>
    </AuthenticatedLayout>
</template>
