<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';

import AppButton from '@/Components/AppButton.vue';
import AppInput from '@/Components/AppInput.vue';
import AppModal from '@/Components/AppModal.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppPagination from '@/Components/AppPagination.vue';

const props = defineProps({
    logs: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    trainings: { type: Array, default: () => [] },
    audiences: { type: Array, default: () => [] },
    audienceFilters: { type: Object, default: () => ({ sectors: [], regions: [], payments: [] }) },
    variables: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    // Arrives only on the partial reload that asks for it.
    audiencePreview: { type: Object, default: null },
});

const form = useForm({
    training_id: props.trainings[0]?.value ?? '',
    subject: '',
    message: '',
    statuses: ['approved'],
    sectors: [],
    regions: [],
    payments: [],
});

const submit = () =>
    form.post('/admin/emails', {
        preserveScroll: true,
        onSuccess: () => form.reset('subject', 'message'),
    });

/*
 * Live recipient count and preview.
 *
 * Fetched as an optional prop by partial reload rather than being worked out
 * here: the send uses the same query server-side, and a client-side estimate
 * would be a second implementation of the audience rules that drifts from it.
 * The number on screen has to be the number of emails that go out.
 */
const previewing = ref(false);

const audienceParams = computed(() => ({
    training_id: form.training_id,
    statuses: form.statuses,
    sectors: form.sectors,
    regions: form.regions,
    payments: form.payments,
    subject: form.subject,
    message: form.message,
}));

const refreshPreview = () => {
    previewing.value = true;

    router.reload({
        only: ['audiencePreview'],
        data: audienceParams.value,
        // The compose form lives in local state; without this the reload would
        // discard what the sender has typed.
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => (previewing.value = false),
    });
};

// Debounced: the sender types into subject and message, and one request per
// keystroke would hammer the endpoint for a number that barely changes.
let previewTimer;
watch(
    audienceParams,
    () => {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(refreshPreview, 400);
    },
    { deep: true }
);

onMounted(refreshPreview);

const audienceCount = computed(() => props.audiencePreview?.count ?? null);
const samples = computed(() => props.audiencePreview?.samples ?? []);

/** Drop a placeholder in at the end of the message. */
const insertVariable = (token) => {
    form.message = `${form.message}${form.message.endsWith(' ') || !form.message ? '' : ' '}${token}`;
};

const applyTemplate = (template) => {
    form.subject = template.subject;
    form.message = template.body;
};

/*
 * Send a test.
 *
 * The address is asked for rather than assumed. Signed-in staff are not always
 * the person who has to sign the copy off, and the rendering worth checking is
 * usually the one in the mail client the participants read on. The sender's own
 * address is only the default, so the common case is still two clicks.
 */
const testing = ref(false);

const testForm = useForm({
    training_id: '',
    statuses: [],
    sectors: [],
    regions: [],
    payments: [],
    subject: '',
    message: '',
    email: '',
});

const openSendTest = () => {
    // Snapshotted on open so the message that goes out is the one the sender
    // was looking at when they asked, not whatever the form holds by the time
    // they finish typing an address.
    testForm.training_id = form.training_id;
    testForm.statuses = [...form.statuses];
    testForm.sectors = [...form.sectors];
    testForm.regions = [...form.regions];
    testForm.payments = [...form.payments];
    testForm.subject = form.subject;
    testForm.message = form.message;
    testForm.email = usePage().props.auth?.user?.email ?? '';
    testForm.clearErrors();
    testing.value = true;
};

const sendTest = () =>
    testForm.post('/admin/emails/test', {
        preserveScroll: true,
        onSuccess: () => (testing.value = false),
    });

const savingTemplate = ref(false);

const templateForm = useForm({
    name: '',
    subject: '',
    body: '',
    category: 'general',
});

const openSaveTemplate = () => {
    templateForm.name = '';
    templateForm.subject = form.subject;
    templateForm.body = form.message;
    templateForm.category = 'general';
    templateForm.clearErrors();
    savingTemplate.value = true;
};

const saveTemplate = () =>
    templateForm.post('/admin/emails/templates', {
        preserveScroll: true,
        onSuccess: () => {
            savingTemplate.value = false;
            templateForm.reset();
        },
    });

const deleteTemplate = (template) =>
    router.delete(`/admin/emails/templates/${template.id}`, { preserveScroll: true });
</script>

<template>
    <Head title="Emails" />

    <AuthenticatedLayout title="Emails" current="admin-emails">
        <div class="mx-auto max-w-7xl space-y-5">
            <p class="text-sm leading-relaxed text-csc-ink-muted">
                Send an announcement to the participants of a training, by email and as an in-app notification.
            </p>

            <div
                class="grid items-start gap-5"
                :class="samples.length || templates.length ? 'xl:grid-cols-[minmax(0,1fr)_24rem]' : ''"
            >
            <form class="min-w-0 space-y-5" novalidate @submit.prevent="submit">
                <AppCard title="Who receives it">
                    <div class="grid gap-5">
                    <AppSelect
                        v-model="form.training_id"
                        label="Training"
                        required
                        :options="trainings"
                        :error="form.errors.training_id"
                    />

                    <fieldset>
                        <legend class="mb-1.5 text-sm font-medium text-csc-ink">Send to</legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <label
                                v-for="audience in audiences"
                                :key="audience.value"
                                class="flex items-center gap-2 text-sm text-csc-ink"
                            >
                                <input
                                    v-model="form.statuses"
                                    type="checkbox"
                                    :value="audience.value"
                                    class="size-4 shrink-0 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                />
                                {{ audience.label }}
                            </label>
                        </div>
                        <p v-if="form.errors.statuses" class="mt-1.5 text-xs font-medium text-danger">
                            {{ form.errors.statuses }}
                        </p>
                    </fieldset>

                    <!--
                        Payment, as OTRS addressed it: the meeting link to Paid
                        and Promissory Note only, a reminder to Pending. The same
                        four states the roster shows, so "Pending" here is the
                        same people as the roster's Pending chip.
                    -->
                    <fieldset v-if="audienceFilters.payments?.length">
                        <legend class="mb-1.5 text-sm font-medium text-csc-ink">
                            Payment <span class="font-normal text-csc-ink-subtle">(everyone, if none picked)</span>
                        </legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <label
                                v-for="state in audienceFilters.payments"
                                :key="state.value"
                                class="flex items-center gap-2 text-sm text-csc-ink"
                            >
                                <input
                                    v-model="form.payments"
                                    type="checkbox"
                                    :value="state.value"
                                    class="size-4 shrink-0 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                />
                                {{ state.label }}
                            </label>
                        </div>
                        <p v-if="form.errors['payments.0']" class="mt-1.5 text-xs font-medium text-danger">
                            {{ form.errors['payments.0'] }}
                        </p>
                    </fieldset>

                    <!--
                        Sector and region narrow the audience further. Both are
                        drawn from the profiles that exist, so an option is
                        never offered that would send to nobody.
                    -->
                    <div v-if="audienceFilters.sectors.length || audienceFilters.regions.length" class="grid gap-5 sm:grid-cols-2">
                        <fieldset v-if="audienceFilters.sectors.length">
                            <legend class="mb-1.5 text-sm font-medium text-csc-ink">
                                Sector <span class="font-normal text-csc-ink-subtle">(all, if none picked)</span>
                            </legend>
                            <div class="max-h-32 space-y-1.5 overflow-y-auto rounded-lg border border-csc-line p-3">
                                <label
                                    v-for="sector in audienceFilters.sectors"
                                    :key="sector.value"
                                    class="flex items-center gap-2 text-sm text-csc-ink"
                                >
                                    <input
                                        v-model="form.sectors"
                                        type="checkbox"
                                        :value="sector.value"
                                        class="size-4 shrink-0 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                    />
                                    {{ sector.label }}
                                </label>
                            </div>
                        </fieldset>

                        <fieldset v-if="audienceFilters.regions.length">
                            <legend class="mb-1.5 text-sm font-medium text-csc-ink">
                                Region <span class="font-normal text-csc-ink-subtle">(all, if none picked)</span>
                            </legend>
                            <div class="max-h-32 space-y-1.5 overflow-y-auto rounded-lg border border-csc-line p-3">
                                <label
                                    v-for="region in audienceFilters.regions"
                                    :key="region.value"
                                    class="flex items-center gap-2 text-sm text-csc-ink"
                                >
                                    <input
                                        v-model="form.regions"
                                        type="checkbox"
                                        :value="region.value"
                                        class="size-4 shrink-0 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                    />
                                    {{ region.label }}
                                </label>
                            </div>
                        </fieldset>
                    </div>

                    <p v-if="form.errors.audience" class="text-xs font-medium text-danger">
                        {{ form.errors.audience }}
                    </p>
                    </div>
                </AppCard>

                <AppCard title="Message">
                    <div class="grid gap-5">
                    <AppInput
                        v-model="form.subject"
                        label="Subject"
                        :error="form.errors.subject"
                        required
                    />

                    <div>
                        <AppTextarea
                            v-model="form.message"
                            label="Message"
                            :rows="6"
                            :error="form.errors.message"
                            required
                        />

                        <!--
                            Placeholders come from the server's own list, so the
                            screen can never offer one the sender does not
                            replace — in v1 those were two hand-kept lists, and
                            unreplaced tokens went out to participants.
                        -->
                        <div class="mt-2">
                            <p class="mb-1.5 text-xs font-medium text-csc-ink-muted">
                                Insert a placeholder. Each is filled in per recipient.
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <button
                                    v-for="variable in variables"
                                    :key="variable.token"
                                    type="button"
                                    class="rounded border border-csc-line px-2 py-1 font-mono text-xs text-csc-blue transition-colors hover:border-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    :title="variable.description"
                                    @click="insertVariable(variable.token)"
                                >
                                    {{ variable.token }}
                                </button>
                            </div>
                        </div>
                        <AppButton type="button" size="sm" variant="ghost" class="mt-4" @click="openSaveTemplate">
                            Save as Template
                        </AppButton>
                    </div>

                    </div>
                </AppCard>

                <!--
                    How many this actually reaches, straight from the send query,
                    kept beside the button that sends it however far down the
                    message the sender has scrolled. Not pinned on a phone, where
                    two lines of it would cover the message being written.
                -->
                <div
                    class="z-(--z-tabbar) flex flex-wrap items-center justify-end gap-x-3 gap-y-2 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:px-6 md:sticky md:bottom-3 md:shadow-lg"
                >
                    <p
                        role="status"
                        class="mr-auto text-sm"
                        :class="!previewing && audienceCount === 0 ? 'font-semibold text-warning' : 'text-csc-ink-muted'"
                    >
                        <template v-if="previewing">Counting recipients…</template>
                        <template v-else-if="audienceCount === null">Adjust the filters to see the audience.</template>
                        <template v-else-if="audienceCount === 0">Nobody matches, so nothing would be sent.</template>
                        <template v-else>
                            Reaches
                            <strong class="font-semibold text-csc-ink tabular-nums">{{ audienceCount }}</strong>
                            participant{{ audienceCount === 1 ? '' : 's' }}
                        </template>
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <AppButton type="button" variant="ghost" @click="openSendTest">Send Test</AppButton>
                        <AppButton
                            type="submit"
                            :loading="form.processing"
                            :disabled="audienceCount === 0"
                            icon="envelope"
                        >
                            Queue Announcement
                        </AppButton>
                    </div>
                </div>
            </form>

            <aside v-if="samples.length || templates.length" class="min-w-0 space-y-5" aria-label="Preview and templates">
            <!-- What the first few recipients will actually receive. -->
            <AppCard v-if="samples.length" title="Preview" subtitle="As the first few recipients will read it.">
                <ul class="space-y-4">
                    <li
                        v-for="sample in samples"
                        :key="sample.email"
                        class="border-t border-csc-line pt-4 text-sm wrap-anywhere first:border-0 first:pt-0"
                    >
                        <p class="text-xs text-csc-ink-subtle">To {{ sample.name }} &lt;{{ sample.email }}&gt;</p>
                        <p v-if="sample.subject" class="mt-1 font-semibold text-csc-ink">{{ sample.subject }}</p>
                        <p v-if="sample.body" class="mt-1 whitespace-pre-line text-csc-ink-muted">{{ sample.body }}</p>
                        <p v-if="!sample.subject && !sample.body" class="mt-1 text-csc-ink-subtle">
                            The message appears here as it is written.
                        </p>
                    </li>
                </ul>
            </AppCard>

            <AppCard
                v-if="templates.length"
                title="Templates"
                subtitle="Load one into the message, then adjust before sending."
            >
                <ul class="divide-y divide-csc-line">
                    <li
                        v-for="template in templates"
                        :key="template.id"
                        class="flex flex-wrap items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                    >
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-csc-ink">
                                {{ template.name }}
                                <span class="ml-1 text-xs font-normal text-csc-ink-subtle">
                                    {{ template.category }}
                                </span>
                            </p>
                            <p class="truncate text-xs text-csc-ink-subtle">{{ template.subject }}</p>
                        </div>
                        <div class="flex shrink-0 gap-2">
                            <AppButton size="sm" variant="ghost" @click="applyTemplate(template)">
                                Use
                            </AppButton>
                            <AppButton
                                v-if="!template.is_system"
                                size="sm"
                                variant="ghost"
                                icon="close"
                                @click="deleteTemplate(template)"
                            >
                                Delete
                            </AppButton>
                        </div>
                    </li>
                </ul>
            </AppCard>

            </aside>
            </div>

            <section aria-labelledby="sent-mail-heading" class="space-y-3">
                <h2 id="sent-mail-heading" class="text-base font-semibold text-csc-blue sm:text-lg">Sent Mail</h2>

                <AppCard v-if="!logs.data.length" :padded="false">
                    <AppEmptyState
                        title="Nothing sent yet"
                        description="Outbound mail is recorded here automatically."
                        icon="envelope"
                    />
                </AppCard>

                <template v-else>
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="log in logs.data"
                            :key="log.id"
                            class="grid gap-1 px-4 py-3 text-xs wrap-anywhere text-csc-ink-subtle sm:px-5 md:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_10rem] md:items-center md:gap-5"
                        >
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-csc-ink">{{ log.recipient_name ?? log.recipient_email }}</p>
                                <p v-if="log.recipient_name" class="mt-0.5">{{ log.recipient_email }}</p>
                            </div>
                            <p class="min-w-0 text-sm text-csc-ink-muted">{{ log.subject }}</p>
                            <div class="md:text-right">
                                <!-- Sent is every ordinary row; only something else is flagged. -->
                                <AppBadge v-if="log.status !== 'sent'" status="pending" :label="log.status" />
                                <p>{{ log.sent_at ?? 'No date recorded' }}</p>
                            </div>
                        </li>
                    </ul>

                    <AppPagination :pagination="logs" label="emails" class="pt-2" />
                </template>
            </section>
        </div>

        <AppModal
            :open="testing"
            title="Send a test"
            subtitle="One copy of the message as drafted, to any address you name."
            @close="testing = false"
        >
            <form class="space-y-4" @submit.prevent="sendTest">
                <AppInput
                    v-model="testForm.email"
                    type="email"
                    label="Send to"
                    hint="The subject arrives prefixed with [TEST]. Nobody else is emailed."
                    :error="testForm.errors.email"
                    autocomplete="email"
                    required
                />

                <p v-if="testForm.errors.subject || testForm.errors.message" class="text-xs font-medium text-danger">
                    {{ testForm.errors.subject || testForm.errors.message }}
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="testing = false">Cancel</AppButton>
                    <AppButton type="submit" icon="envelope" :loading="testForm.processing">
                        Send test
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="savingTemplate"
            title="Save as template"
            subtitle="Keeps the subject and message as written, placeholders included."
            @close="savingTemplate = false"
        >
            <form class="space-y-4" @submit.prevent="saveTemplate">
                <AppInput
                    v-model="templateForm.name"
                    label="Template name"
                    hint="How it will appear in the list — “Payment reminder”, “Venue change”."
                    :error="templateForm.errors.name"
                    required
                />

                <AppSelect
                    v-model="templateForm.category"
                    label="Category"
                    :options="categories.map((c) => ({ value: c, label: c }))"
                    :error="templateForm.errors.category"
                    required
                />

                <AppInput
                    v-model="templateForm.subject"
                    label="Subject"
                    :error="templateForm.errors.subject"
                    required
                />

                <AppTextarea
                    v-model="templateForm.body"
                    label="Message"
                    :rows="6"
                    :error="templateForm.errors.body"
                    required
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="savingTemplate = false">
                        Cancel
                    </AppButton>
                    <AppButton type="submit" :loading="templateForm.processing">
                        Save template
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
