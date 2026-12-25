<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppAvatar from '@/Components/AppAvatar.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { percent } from '@/charts';
import { useFilters, filteringClass } from '@/useFilters';
import { useDownload } from '@/useDownload';

const props = defineProps({
    participants: { type: Object, required: true },
    filters: { type: Object, required: true },
    options: { type: Object, required: true },
    stats: { type: Object, required: true },
    exportUrl: { type: String, required: true },
    can: { type: Object, required: true },
    scopedTo: { type: String, default: null },
});

const page = usePage();
const error = computed(() => page.props.errors?.participant);

/*
 * Share of the whole directory, for the captions under the tiles.
 *
 * A bare count says how many; the share says whether that is most of them or a
 * handful, which is the thing being read off a summary row. `percent()` guards
 * the empty set, so a fresh install shows 0% rather than dividing by nothing.
 */
const percentOf = (value, total) => percent(value, total, 0);

const unverified = computed(() => props.stats.total - props.stats.verified);

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const verified = ref(props.filters.verified ?? '');
const sector = ref(props.filters.sector ?? '');
const region = ref(props.filters.region ?? '');

/*
 * `stats` is deliberately not reloaded: it counts the whole office, not the
 * filtered rows, so re-fetching it on every keystroke would recompute four
 * aggregates to arrive at the same four numbers. `exportUrl` is, because the
 * download is built from these filters and must match what is on screen.
 */
const { filtering } = useFilters({
    url: '/admin/participants',
    only: ['participants', 'filters', 'exportUrl'],
    watch: [search, status, verified, sector, region],
    query: () => ({
        search: search.value || undefined,
        status: status.value || undefined,
        verified: verified.value || undefined,
        sector: sector.value || undefined,
        region: region.value || undefined,
    }),
});

const filtered = computed(() =>
    Boolean(search.value || status.value || verified.value || sector.value || region.value)
);

const clearFilters = () => {
    for (const filter of [search, status, verified, sector, region]) filter.value = '';
};

// A tile narrows the list to the people it counts; pressing it again lets go.
const toggleStatus = (value) => {
    status.value = status.value === value ? '' : value;
};

const toggleUnverified = () => {
    verified.value = verified.value === '0' ? '' : '0';
};

const pressed = 'border-csc-blue! ring-1 ring-csc-blue';

/*
 * What is out of the ordinary about an account. An active, verified, complete
 * one is nearly every row, and saying so on each of them hid the few that
 * need a call.
 */
const exceptions = (participant) => [
    ...(participant.is_active ? [] : [{ status: 'cancelled', label: 'Deactivated' }]),
    ...(participant.email_verified ? [] : [{ status: 'pending', label: 'Email unverified' }]),
    ...(participant.profile_complete ? [] : [{ status: 'processing', label: 'Profile incomplete' }]),
    ...(participant.possible_duplicate
        ? [{ status: 'pending', label: 'Possible duplicate', title: 'Another account has the same name and birthdate' }]
        : []),
];

const { downloading, start } = useDownload();

/*
 * The two account actions confirm before they fire, as v1's SweetAlert prompts
 * did. Both are reversible, but both are felt by someone else — one locks a
 * participant out, the other puts an unexpected email in their inbox — so
 * neither should happen on a mis-click in a dense table.
 */
const confirming = ref(null);
const processing = ref(false);

const ask = (action, participant) => {
    confirming.value = { action, participant };
};

/*
 * What can be done to one participant, listed once for both layouts.
 *
 * The card list used to omit View — the name above it links to the same
 * place — but it is listed here rather than special-cased, because a set that
 * differs by layout is the drift this component exists to stop.
 */
const actionsFor = (participant) => [
    { label: 'View', icon: 'eye', href: participant.url },
    // A staff account is managed in IMIS, so it is only viewed here.
    ...(props.can.manage && !participant.is_staff
        ? [
              { label: 'Edit', icon: 'pencil', href: `/admin/participants/${participant.id}/edit` },
              { label: 'Reset password', icon: 'key', onClick: () => ask('reset', participant) },
              participant.is_active
                  ? { label: 'Deactivate', icon: 'lock', tone: 'danger', onClick: () => ask('toggle', participant) }
                  : { label: 'Activate', icon: 'check', tone: 'success', onClick: () => ask('toggle', participant) },
          ]
        : []),
];

const dialog = computed(() => {
    if (!confirming.value) return null;

    const { action, participant } = confirming.value;
    const who = participant.name ?? participant.email;

    if (action === 'reset') {
        return {
            title: 'Send a password reset link?',
            description: `${who} will receive a single-use link at ${participant.email}. Their current password keeps working until they use it.`,
            confirmLabel: 'Send reset link',
        };
    }

    return participant.is_active
        ? {
              title: `Deactivate ${who}?`,
              description:
                  'They will not be able to sign in. Existing registrations and certificates are left as they are.',
              confirmLabel: 'Deactivate',
          }
        : {
              title: `Activate ${who}?`,
              description: 'They will be able to sign in again.',
              confirmLabel: 'Activate',
          };
});

const confirm = () => {
    const { action, participant } = confirming.value;
    const url =
        action === 'reset'
            ? `/admin/participants/${participant.id}/password-reset`
            : `/admin/participants/${participant.id}/toggle`;

    processing.value = true;
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
                confirming.value = null;
            },
        }
    );
};
</script>

<template>
    <Head title="Manage Participants" />

    <AuthenticatedLayout title="Manage Participants" current="admin-participants">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>

            <AppAlert v-if="scopedTo" tone="info">
                Showing participants assigned to <strong>{{ scopedTo }}</strong> only.
            </AppAlert>

            <!--
                The tiles are the way into the list they count. Tone carries
                meaning, never decoration: "Deactivated" is neutral, an
                administrative state rather than a problem, while an unverified
                address is a participant who cannot be reached.
            -->
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <AppStatTile label="Total Participants" :value="stats.total" icon="users" />
                <AppStatTile
                    label="Active Accounts"
                    :value="stats.active"
                    icon="check-circle"
                    :tone="stats.active > 0 ? 'success' : 'brand'"
                    :caption="`${percentOf(stats.active, stats.total)} of the directory`"
                    action
                    :aria-pressed="status === 'active'"
                    :class="status === 'active' ? pressed : ''"
                    @click="toggleStatus('active')"
                />
                <AppStatTile
                    label="Unverified Emails"
                    :value="unverified"
                    icon="envelope"
                    :tone="unverified > 0 ? 'warning' : 'brand'"
                    :caption="unverified > 0 ? 'May not receive our notices' : 'All addresses confirmed'"
                    action
                    :aria-pressed="verified === '0'"
                    :class="verified === '0' ? pressed : ''"
                    @click="toggleUnverified"
                />
                <AppStatTile
                    label="Deactivated"
                    :value="stats.deactivated"
                    icon="lock"
                    caption="Cannot sign in"
                    action
                    :aria-pressed="status === 'inactive'"
                    :class="status === 'inactive' ? pressed : ''"
                    @click="toggleStatus('inactive')"
                />
            </div>

            <div class="space-y-3 rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row">
                    <AppInput
                        v-model="search"
                        label=""
                        type="search"
                        placeholder="Search by name, email, agency, or mobile…"
                        aria-label="Search participants"
                        class="min-w-0 flex-1"
                    />
                    <div class="flex gap-2">
                        <AppButton v-if="filtered" variant="ghost" icon="close" @click="clearFilters">
                            Clear filters
                        </AppButton>
                        <!-- external: a streamed download, which Inertia's XHR layer cannot follow. -->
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
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <AppSelect
                        v-model="status"
                        label=""
                        aria-label="Filter by account status"
                        placeholder="All statuses"
                        :options="[{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Deactivated' }]"
                    />
                    <AppSelect
                        v-model="verified"
                        label=""
                        aria-label="Filter by email verification"
                        placeholder="All verifications"
                        :options="[{ value: '1', label: 'Email verified' }, { value: '0', label: 'Email unverified' }]"
                    />
                    <AppSelect
                        v-model="sector"
                        label=""
                        aria-label="Filter by sector"
                        placeholder="All sectors"
                        :options="options.sectors"
                    />
                    <AppSelect
                        v-model="region"
                        label=""
                        aria-label="Filter by region"
                        placeholder="All regions"
                        :options="options.regions"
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
                <AppCard v-if="!participants.data.length" :padded="false">
                    <AppEmptyState
                        title="No participants found"
                        description="Clear the filters, or wait for participants to register an account."
                        icon="users"
                    >
                        <template v-if="filtered" #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">Clear filters</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <template v-else>
                    <!--
                        One list at every width. The actions are the exception:
                        icons with tooltips where there is a pointer, labelled
                        buttons where there is not, from the same array.
                    -->
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="participant in participants.data"
                            :key="participant.id"
                            class="grid gap-3 p-4 transition-colors duration-150 first:rounded-t-xl last:rounded-b-xl hover:bg-csc-blue-tint/40 sm:px-5 md:grid-cols-2 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1.2fr)_5.5rem_auto] lg:items-center lg:gap-5"
                            :class="participant.is_active ? '' : 'bg-csc-mist'"
                        >
                            <div class="flex min-w-0 gap-3">
                                <AppAvatar :name="participant.full_name || participant.email" :src="participant.avatar" />
                                <div class="min-w-0">
                                    <Link
                                        :href="participant.url"
                                        class="text-sm font-semibold break-words text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        {{ participant.name ?? participant.email }}
                                    </Link>
                                    <p class="mt-0.5 text-xs break-all text-csc-ink-muted">{{ participant.email }}</p>
                                    <p v-if="participant.mobile" class="mt-0.5 text-xs text-csc-ink-subtle">
                                        {{ participant.mobile }}
                                    </p>
                                    <div v-if="exceptions(participant).length" class="mt-1.5 flex flex-wrap gap-1.5">
                                        <AppBadge
                                            v-for="exception in exceptions(participant)"
                                            :key="exception.label"
                                            v-bind="exception"
                                        />
                                    </div>
                                </div>
                            </div>

                            <div class="min-w-0 text-xs text-csc-ink-subtle">
                                <p class="text-sm text-csc-ink">{{ participant.organization ?? 'No agency on file' }}</p>
                                <p v-if="participant.position" class="mt-0.5">
                                    {{ participant.position }}<template v-if="participant.salary_grade">, {{ participant.salary_grade }}</template>
                                </p>
                                <p v-if="participant.sector || participant.region" class="mt-0.5">
                                    {{ [participant.sector, participant.region].filter(Boolean).join(', ') }}
                                </p>
                                <p v-if="participant.field_office" class="mt-0.5 flex items-start gap-1 text-csc-ink-muted">
                                    <AppIcon name="building" size="sm" class="shrink-0" />
                                    {{ participant.field_office }}
                                </p>
                            </div>

                            <p class="text-xs text-csc-ink-subtle">
                                <span class="text-sm font-semibold text-csc-ink tabular-nums">{{ participant.registrations }}</span>
                                training{{ participant.registrations === 1 ? '' : 's' }}<span class="lg:hidden">, </span>
                                <span class="lg:block">{{ participant.settled_registrations }} settled</span>
                            </p>

                            <AppRowActions :actions="actionsFor(participant)" class="hidden! lg:flex!" />
                            <AppRowActions
                                :actions="actionsFor(participant)"
                                layout="card"
                                class="border-t border-csc-line pt-3 md:col-span-2 lg:hidden!"
                            />
                        </li>
                    </ul>

                    <AppPagination :pagination="participants" label="participants" class="pt-2" />
                </template>
            </div>
        </div>

        <AppConfirmModal
            v-if="dialog"
            :open="Boolean(confirming)"
            :title="dialog.title"
            :description="dialog.description"
            :confirm-label="dialog.confirmLabel"
            :processing="processing"
            @confirm="confirm"
            @close="confirming = null"
        />
    </AuthenticatedLayout>
</template>
