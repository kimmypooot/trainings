<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppBadge from '@/Components/AppBadge.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import CertificateModal from '@/Components/CertificateModal.vue';
import { useFilters, filteringClass } from '@/useFilters';
import { useDownload } from '@/useDownload';

const props = defineProps({
    certificates: { type: Object, required: true },
    filters: { type: Object, required: true },
    stats: { type: Object, required: true },
    trainings: { type: Array, default: () => [] },
    years: { type: Array, default: () => [] },
    can: { type: Object, required: true },
    scopedTo: { type: String, default: null },
    exportUrl: { type: String, required: true },
    zipUrl: { type: String, required: true },
    types: { type: Array, required: true },
    /** Title of the batch the list is narrowed to, when it is. */
    batchTitle: { type: String, default: null },
});

const page = usePage();
const error = computed(() => page.props.errors?.certificate);

const search = ref(props.filters.search ?? '');
const training = ref(props.filters.training ?? '');
const type = ref(props.filters.type ?? '');
const batch = ref(props.filters.batch ?? '');
const emailed = ref(props.filters.emailed ?? '');
const year = ref(props.filters.year ?? '');

/*
 * `stats`, `trainings` and `years` describe the whole register — the filter
 * dropdowns are built from them, so narrowing must not narrow the options you
 * would use to widen again. `exportUrl` and `zipUrl` do move with the filters:
 * a download is meant to be the rows on screen.
 */
const { filtering } = useFilters({
    url: '/admin/certificates',
    only: ['certificates', 'filters', 'exportUrl', 'zipUrl', 'batchTitle'],
    watch: [search, training, type, batch, emailed, year],
    query: () => ({
        search: search.value || undefined,
        training: training.value || undefined,
        type: type.value || undefined,
        batch: batch.value || undefined,
        emailed: emailed.value || undefined,
        year: year.value || undefined,
    }),
});

const filters = [search, training, type, batch, emailed, year];
const filtered = computed(() => filters.some((filter) => filter.value));

const clearFilters = () => {
    for (const filter of filters) filter.value = '';
};

// The tile narrows the list to the certificates it counts; pressing it again lets go.
const toggleNotEmailed = () => {
    emailed.value = emailed.value === '0' ? '' : '0';
};

const { downloading, start } = useDownload();

/*
 * Re-sending confirms first. It is not destructive, but it puts mail in
 * someone's inbox on a click, and a certificate arriving twice reads as an
 * error on CSC's part.
 */
const resending = ref(null);
const processing = ref(false);

const resend = () => {
    processing.value = true;
    router.post(
        `/admin/certificates/${resending.value.id}/resend`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
                resending.value = null;
            },
        }
    );
};

/*
 * Regenerating overwrites the stored PDF in place — same number, same
 * verification code, fresh render from the certificate's current data. It
 * confirms first for the same reason a re-send does: it is not something to
 * undo, and it is meant for a deliberate correction (a name fixed on the
 * profile, a template fix that should reach an issued document), not a
 * routine click.
 */
const regenerating = ref(null);
const regenerateProcessing = ref(false);

const regenerate = () => {
    regenerateProcessing.value = true;
    router.post(
        `/admin/certificates/${regenerating.value.id}/regenerate`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                regenerateProcessing.value = false;
                regenerating.value = null;
            },
        }
    );
};

/*
 * Ticked rows, for doing one thing to several certificates. The page on screen
 * only; a revoked certificate takes no bulk action, so it cannot be ticked.
 */
const selectable = computed(() => props.certificates.data.filter((certificate) => !certificate.revoked));
const selected = ref(new Set());
const selectedRows = computed(() => selectable.value.filter(({ id }) => selected.value.has(id)));
const selectedEmailable = computed(() => selectedRows.value.filter(({ email }) => email));
const allSelected = computed(
    () => selectable.value.length > 0 && selectedRows.value.length === selectable.value.length
);

// Rows that leave the screen leave the selection.
watch(selectable, () => {
    selected.value = new Set(selectedRows.value.map(({ id }) => id));
});

const toggle = (id) => {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};
const toggleAll = () => {
    selected.value = new Set(allSelected.value ? [] : selectable.value.map(({ id }) => id));
};

const selectedZipUrl = computed(
    () => `/admin/certificates/zip?${selectedRows.value.map(({ id }) => `ids[]=${id}`).join('&')}`
);

// 'resend' or 'regenerate' while its confirmation is open.
const bulkAction = ref(null);
const bulkProcessing = ref(false);
const bulkRows = computed(() => (bulkAction.value === 'resend' ? selectedEmailable.value : selectedRows.value));
const plural = (rows) => `${rows.length} certificate${rows.length === 1 ? '' : 's'}`;

const applyBulk = () => {
    bulkProcessing.value = true;
    router.post(
        '/admin/certificates/bulk',
        { action: bulkAction.value, ids: bulkRows.value.map(({ id }) => id) },
        {
            preserveScroll: true,
            // Kept when something stopped it, so the rest can be tried again.
            onSuccess: () => (selected.value = new Set()),
            onFinish: () => {
                bulkProcessing.value = false;
                bulkAction.value = null;
            },
        }
    );
};

const viewing = ref(null);

const copied = ref(null);
const copyVerifyUrl = async (certificate) => {
    await navigator.clipboard.writeText(certificate.verify_url);
    copied.value = certificate.id;
    setTimeout(() => (copied.value = null), 2000);
};

/*
 * What can be done with one certificate, listed once for both layouts — the
 * card list had been missing the verify link entirely.
 *
 * Copying confirms itself by swapping icon, tone and label together for two
 * seconds. Nothing else on screen changes when a link reaches the clipboard,
 * so the control has to be the receipt.
 */
const actionsFor = (certificate) => [
    // Over this page, not navigated to — the point is confirming what a
    // caller is looking at without losing the register underneath it.
    { label: 'View', icon: 'eye', onClick: () => (viewing.value = certificate) },
    // A file response, not an Inertia visit.
    { label: 'Download', icon: 'download', href: certificate.download_url, external: true },
    // An Appearance has no public page to link to.
    ...(certificate.verify_url
        ? [
              copied.value === certificate.id
                  ? { label: 'Copied', icon: 'check', tone: 'success', onClick: () => copyVerifyUrl(certificate) }
                  : { label: 'Copy verify link', icon: 'link', onClick: () => copyVerifyUrl(certificate) },
          ]
        : []),
    ...(props.can.resend && !certificate.revoked && certificate.email
        ? [{ label: 'Re-send', icon: 'envelope', onClick: () => (resending.value = certificate) }]
        : []),
    ...(props.can.regenerate && !certificate.revoked
        ? [{ label: 'Regenerate PDF', icon: 'refresh', onClick: () => (regenerating.value = certificate) }]
        : []),
];
</script>

<template>
    <Head title="Certificates" />

    <AuthenticatedLayout title="Certificates" current="admin-certificates">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>

            <AppAlert v-if="scopedTo" tone="info">
                Showing certificates for participants of <strong>{{ scopedTo }}</strong> only.
            </AppAlert>

            <AppAlert v-if="batchTitle" tone="info">
                Showing the certificates issued from a list of names for <strong>{{ batchTitle }}</strong>.
            </AppAlert>

            <div v-if="can.issueBatches" class="flex justify-end">
                <AppButton href="/admin/certificates/batches" icon="users">Issue to a list of names</AppButton>
            </div>

            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <AppStatTile label="Issued" :value="stats.total" icon="certificate" />
                <AppStatTile label="Issued This Year" :value="stats.this_year" icon="calendar" />
                <!--
                    The one figure on this row that is work rather than record,
                    so it is the one allowed to change colour: amber while
                    anything is undelivered, green once nothing is.
                -->
                <AppStatTile
                    label="Not Yet Emailed"
                    :value="stats.not_emailed"
                    icon="envelope"
                    :tone="stats.not_emailed > 0 ? 'warning' : 'success'"
                    :caption="stats.not_emailed > 0 ? 'Waiting to be sent' : 'Every certificate delivered'"
                    action
                    :aria-pressed="emailed === '0'"
                    :class="emailed === '0' ? 'border-csc-blue! ring-1 ring-csc-blue' : ''"
                    @click="toggleNotEmailed"
                />
                <AppStatTile
                    label="Public Verifications"
                    :value="stats.verifications"
                    icon="shield"
                    caption="Lookups on the public checker"
                />
            </div>

            <div class="space-y-3 rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row">
                    <AppInput
                        v-model="search"
                        label=""
                        type="search"
                        placeholder="Search by number, participant, or training…"
                        aria-label="Search certificates"
                        class="min-w-0 flex-1"
                    />
                    <div class="flex gap-2">
                        <AppButton v-if="filtered" variant="ghost" icon="close" @click="clearFilters">
                            Clear filters
                        </AppButton>
                        <AppButton
                            :href="exportUrl"
                            external
                            variant="ghost"
                            icon="download"
                            :loading="downloading === exportUrl"
                            @click.prevent="start(exportUrl)"
                        >
                            Export
                        </AppButton>
                        <!-- Every PDF in the list below, up to the server's limit, for printing as a set. -->
                        <AppButton
                            :href="zipUrl"
                            external
                            variant="ghost"
                            icon="download"
                            :loading="downloading === zipUrl"
                            @click.prevent="start(zipUrl)"
                        >
                            PDFs (ZIP)
                        </AppButton>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <AppSelect
                        v-model="training"
                        label=""
                        aria-label="Filter by training"
                        placeholder="All trainings"
                        :options="trainings"
                    />
                    <AppSelect
                        v-model="type"
                        label=""
                        aria-label="Filter by certificate type"
                        placeholder="All types"
                        :options="types"
                    />
                    <AppSelect
                        v-model="emailed"
                        label=""
                        aria-label="Filter by delivery"
                        placeholder="Emailed or not"
                        :options="[{ value: '1', label: 'Emailed' }, { value: '0', label: 'Not yet emailed' }]"
                    />
                    <AppSelect
                        v-model="year"
                        label=""
                        aria-label="Filter by issue year"
                        placeholder="All years"
                        :options="years"
                    />
                </div>
            </div>

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <h2 class="sr-only">Certificates</h2>

                <AppCard v-if="!certificates.data.length" :padded="false">
                    <AppEmptyState
                        :title="filtered ? 'No certificates match' : 'No certificates issued yet'"
                        :description="
                            filtered
                                ? 'Clear the filters to see the whole register.'
                                : 'Certificates appear here once they are issued from a training\'s roster.'
                        "
                        icon="certificate"
                    >
                        <template v-if="filtered" #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">Clear filters</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <template v-else>
                    <label v-if="selectable.length" class="flex w-fit items-center gap-3 px-4 text-sm text-csc-ink sm:px-5">
                        <input
                            type="checkbox"
                            class="size-4 shrink-0 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            :checked="allSelected"
                            :indeterminate="selectedRows.length > 0 && !allSelected"
                            @change="toggleAll"
                        />
                        Select all on this page
                    </label>

                    <!--
                        One list at every width, the actions excepted: icons with
                        tooltips where there is a pointer, labelled buttons where
                        there is not, from the same array.
                    -->
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="certificate in certificates.data"
                            :key="certificate.id"
                            class="grid gap-3 p-4 transition-colors duration-150 first:rounded-t-xl last:rounded-b-xl hover:bg-csc-blue-tint/40 sm:px-5 md:grid-cols-2 xl:grid-cols-[minmax(0,1.1fr)_minmax(0,1.2fr)_minmax(0,0.9fr)_auto] xl:items-center xl:gap-5"
                            :class="certificate.revoked ? 'bg-csc-mist' : selected.has(certificate.id) ? 'bg-csc-blue-tint/50' : ''"
                        >
                            <div class="flex min-w-0 items-start gap-3">
                                <input
                                    type="checkbox"
                                    class="mt-0.5 size-4 shrink-0 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue disabled:opacity-40"
                                    :checked="selected.has(certificate.id)"
                                    :disabled="certificate.revoked"
                                    :aria-label="`Select ${certificate.participant}, ${certificate.number ?? certificate.type}`"
                                    @change="toggle(certificate.id)"
                                />
                                <div class="min-w-0 text-xs wrap-anywhere">
                                    <Link
                                        :href="`/admin/certificates/${certificate.id}`"
                                        class="rounded text-sm font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        {{ certificate.participant }}
                                    </Link>
                                    <p class="mt-0.5 text-csc-ink-subtle">
                                        {{ certificate.email ?? 'Issued from a list of names' }}
                                    </p>
                                    <!-- Emailed and valid is nearly every row, so only the exceptions are flagged. -->
                                    <div
                                        v-if="certificate.revoked || (certificate.email && !certificate.email_sent_at)"
                                        class="mt-1.5 flex flex-wrap gap-1.5"
                                    >
                                        <AppBadge v-if="certificate.revoked" status="cancelled" label="Revoked" />
                                        <AppBadge
                                            v-if="certificate.email && !certificate.email_sent_at"
                                            status="pending"
                                            label="Not yet emailed"
                                        />
                                    </div>
                                </div>
                            </div>

                            <div class="min-w-0 text-xs wrap-anywhere text-csc-ink-subtle">
                                <p class="text-sm text-csc-ink">{{ certificate.training }}</p>
                                <p class="mt-0.5">
                                    {{ certificate.type }}<template v-if="certificate.number">,
                                    <span class="font-mono text-csc-ink-muted">{{ certificate.number }}</span></template>,
                                    issued {{ certificate.issued_at }}
                                </p>
                                <p v-if="certificate.email_sent_at" class="mt-0.5">Emailed {{ certificate.email_sent_at }}</p>
                            </div>

                            <div class="min-w-0 text-xs text-csc-ink-subtle">
                                <p>
                                    <span class="text-sm font-semibold text-csc-ink tabular-nums">{{ certificate.verifications }}</span>
                                    verification{{ certificate.verifications === 1 ? '' : 's' }}<template v-if="certificate.last_verified_at">, last
                                    {{ certificate.last_verified_at }}</template>
                                </p>
                                <p class="mt-0.5">
                                    <span class="text-sm font-semibold text-csc-ink tabular-nums">{{ certificate.downloads }}</span>
                                    download{{ certificate.downloads === 1 ? '' : 's' }}
                                </p>
                            </div>

                            <AppRowActions :actions="actionsFor(certificate)" class="hidden! xl:flex!" />
                            <AppRowActions
                                :actions="actionsFor(certificate)"
                                layout="card"
                                class="border-t border-csc-line pt-3 md:col-span-2 xl:hidden!"
                            />
                        </li>
                    </ul>

                    <!-- Sticks to the bottom, above the mobile tab bar, as the roster's does. -->
                    <div
                        v-if="selectedRows.length"
                        class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex flex-wrap items-center gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:px-5 md:bottom-0 print:hidden"
                    >
                        <p class="text-sm font-medium text-csc-ink" role="status">{{ selectedRows.length }} selected</p>
                        <button
                            type="button"
                            class="rounded text-xs font-medium text-csc-ink-subtle underline hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            @click="selected = new Set()"
                        >
                            Clear
                        </button>
                        <div class="ml-auto flex flex-wrap gap-2">
                            <AppButton
                                :href="selectedZipUrl"
                                external
                                size="sm"
                                variant="ghost"
                                icon="download"
                                :loading="downloading === selectedZipUrl"
                                @click.prevent="start(selectedZipUrl)"
                            >
                                Download {{ selectedRows.length }} (ZIP)
                            </AppButton>
                            <AppButton
                                v-if="can.resend && selectedEmailable.length"
                                size="sm"
                                variant="ghost"
                                icon="envelope"
                                @click="bulkAction = 'resend'"
                            >
                                Re-send {{ selectedEmailable.length }}
                            </AppButton>
                            <AppButton
                                v-if="can.regenerate"
                                size="sm"
                                variant="ghost"
                                icon="refresh"
                                @click="bulkAction = 'regenerate'"
                            >
                                Regenerate {{ selectedRows.length }}
                            </AppButton>
                        </div>
                    </div>

                    <AppPagination :pagination="certificates" label="certificates" class="pt-2" />
                </template>
            </div>
        </div>

        <CertificateModal :certificate="viewing" @close="viewing = null" />

        <AppConfirmModal
            :open="resending !== null"
            title="Re-send this certificate?"
            :description="
                resending
                    ? `${resending.participant} will receive the certificate email again at ${resending.email}. The document itself is not re-issued — the same PDF is linked.`
                    : ''
            "
            confirm-label="Re-send email"
            :processing="processing"
            @confirm="resend"
            @close="resending = null"
        />

        <AppConfirmModal
            :open="regenerating !== null"
            title="Regenerate this certificate's PDF?"
            :description="
                regenerating
                    ? `A fresh PDF for ${regenerating.participant} replaces the one currently stored, from the certificate's current data. The certificate number and verification link stay the same — anyone already holding the old file has an out-of-date copy.`
                    : ''
            "
            confirm-label="Regenerate PDF"
            :processing="regenerateProcessing"
            @confirm="regenerate"
            @close="regenerating = null"
        />

        <AppConfirmModal
            :open="bulkAction !== null"
            :title="`${bulkAction === 'resend' ? 'Re-send' : 'Regenerate'} ${plural(bulkRows)}?`"
            :description="
                bulkAction === 'resend'
                    ? 'Each participant receives the certificate email again. The documents themselves are not re-issued.'
                    : 'Fresh PDFs replace the ones currently stored, from each certificate\'s current data. Numbers and verification links stay the same. Anyone already holding an old file has an out-of-date copy.'
            "
            :confirm-label="bulkAction === 'resend' ? 'Re-send emails' : 'Regenerate PDFs'"
            :processing="bulkProcessing"
            @confirm="applyBulk"
            @close="bulkAction = null"
        />
    </AuthenticatedLayout>
</template>
