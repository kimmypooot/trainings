<script setup>
/**
 * Who a rescheduled run stranded.
 *
 * Deliberately not a filter on the roster. The roster is read on the day of an
 * event, about attendance and certificates; this is read at a desk afterwards,
 * about money, and the two questions want different columns in front of them.
 *
 * The screen makes no decisions of its own. Every row's movability is decided
 * on the server by the same helper the transfer itself uses, so what is shown
 * here is what will happen — this page only renders the verdict.
 */
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppModal from '@/Components/AppModal.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import { dateParts, formatDateRange } from '@/dateRange';
import { useDownload } from '@/useDownload';

const props = defineProps({
    training: { type: Object, required: true },
    target: { type: Object, default: null },
    affected: { type: Array, required: true },
    summary: { type: Object, required: true },
    scopedTo: { type: String, default: null },
    transferTargets: { type: Array, default: () => [] },
});

const { downloading, start } = useDownload();

const peso = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(value ?? 0);

/* -------------------------------------------------------------------------- */
/* Fee state                                                                   */
/* -------------------------------------------------------------------------- */

/*
 * Never colour alone — each carries its own icon through AppBadge and a word.
 * "Promissory note" is spelled out rather than shortened because the entire
 * point of the distinction is that it reads as money the office does *not*
 * hold, and every abbreviation of it so far has been mistaken for money in.
 */
const feeStates = {
    paid: { status: 'verified', label: 'Paid' },
    promissory: { status: 'pending', label: 'Promissory note' },
    unpaid: { status: 'neutral', label: 'Pending' },
    free: { status: 'neutral', label: 'No fee' },
};

/** "08 Apr 2027, 8:30 AM" as the props of an AppDateTile. */
const tile = (date) => {
    const { day, month } = dateParts(date);

    return { day, month };
};

const feeState = (row) => feeStates[row.fee_state] ?? feeStates.unpaid;

/* -------------------------------------------------------------------------- */
/* Filtering                                                                   */
/* -------------------------------------------------------------------------- */

const feeFilter = ref('');

const filters = computed(() => [
    { value: '', label: 'All', count: props.summary.total },
    { value: 'paid', label: 'Paid', count: props.summary.paid },
    { value: 'promissory', label: 'Promissory', count: props.summary.promissory },
    { value: 'unpaid', label: 'Pending', count: props.summary.unpaid },
]);

const filtered = computed(() =>
    feeFilter.value ? props.affected.filter((row) => row.fee_state === feeFilter.value) : props.affected
);

/* -------------------------------------------------------------------------- */
/* Selection                                                                   */
/* -------------------------------------------------------------------------- */

const selected = ref(new Set());

// Only ever the movable ones. Offering a checkbox beside a row the server has
// already refused would be inviting a click that silently does nothing.
const selectableIds = computed(() => props.affected.filter((row) => row.movable).map((row) => row.id));

const visibleSelectable = computed(() =>
    filtered.value.filter((row) => row.movable).map((row) => row.id)
);

// A reload re-decides who is movable — someone may have taken the last seat —
// so a selection made against the old answer is dropped rather than carried.
watch(
    () => props.affected,
    () => {
        selected.value = new Set([...selected.value].filter((id) => selectableIds.value.includes(id)));
    }
);

const toggle = (id) => {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};

const allSelected = computed(
    () => visibleSelectable.value.length > 0 && visibleSelectable.value.every((id) => selected.value.has(id))
);

const toggleAll = () => {
    const next = new Set(selected.value);
    allSelected.value
        ? visibleSelectable.value.forEach((id) => next.delete(id))
        : visibleSelectable.value.forEach((id) => next.add(id));
    selected.value = next;
};

/** How much of what the office is holding walks out with this selection. */
const selectedValue = computed(() =>
    props.affected
        .filter((row) => selected.value.has(row.id) && row.fee_state === 'paid')
        .reduce((total, row) => total + (row.amount ?? 0), 0)
);

/* -------------------------------------------------------------------------- */
/* Moving them across                                                          */
/* -------------------------------------------------------------------------- */

const moving = ref(false);

// The training's date, rendered as a range where it spans more than one day —
// used both in the header and to pre-fill the reason a transfer is offered.
const trainingDateRange = computed(() => formatDateRange(props.training.starts_at, props.training.ends_at));
const targetDateRange = computed(() =>
    props.target ? formatDateRange(props.target.starts_at, props.target.ends_at) : ''
);

const form = useForm({
    target_training_id: props.target?.id ?? '',
    reason: props.target
        ? `“${props.training.title}” on ${trainingDateRange.value} was rescheduled.`
        : '',
    ids: [],
});

const startMove = () => {
    form.clearErrors();
    form.ids = [...selected.value];
    form.target_training_id = props.target?.id ?? form.target_training_id;
    moving.value = true;
};

const submitMove = () => {
    form.ids = [...selected.value];
    form.post(`/admin/trainings/${props.training.id}/registrations/transfer`, {
        preserveScroll: true,
        onSuccess: () => {
            moving.value = false;
            selected.value = new Set();
        },
    });
};

/** Weigh the same roster against a different candidate date. */
const compareAgainst = (id) => {
    router.get(
        `/admin/trainings/${props.training.id}/affected`,
        id ? { target: id } : {},
        { preserveScroll: true, preserveState: true }
    );
};

const exportUrl = computed(() => {
    const query = props.target ? `?target=${props.target.id}` : '';

    return `/admin/exports/trainings/${props.training.id}/affected${query}`;
});
</script>

<template>
    <Head :title="`Affected Participants — ${training.title}`" />

    <AuthenticatedLayout title="Affected Participants" current="admin-trainings">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Link
                    :href="`/admin/trainings/${training.id}/roster`"
                    class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-csc-ink-muted hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue print:hidden"
                >
                    <AppIcon name="chevron-left" size="sm" />
                    Back to Roster
                </Link>
                <AppButton
                    variant="ghost"
                    size="sm"
                    icon="download"
                    :href="exportUrl"
                    external
                    :loading="downloading === exportUrl"
                    class="print:hidden"
                    @click.prevent="start(exportUrl)"
                >
                    Export
                </AppButton>
            </div>

            <!--
                The hazard worth interrupting for: a run still published while
                its replacement is on offer keeps taking registrations for dates
                that will not happen, and every one of them lands on this list a
                day later.
            -->
            <AppAlert v-if="training.still_open" tone="warning" title="This run is still accepting registrations">
                It is published, so participants can still sign up for the old dates. Close or cancel
                it once everyone has been moved.
            </AppAlert>

            <AppAlert v-if="scopedTo" tone="info">
                Showing <strong>{{ scopedTo }}</strong> participants only.
            </AppAlert>

            <!-- The move itself: the schedule they are on, and the one they are going to. -->
            <AppCard allow-overflow>
                <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] lg:gap-8">
                    <section aria-labelledby="old-schedule">
                        <h2 id="old-schedule" class="text-sm font-semibold text-csc-ink-muted">Original schedule</h2>
                        <div class="mt-3 flex gap-4">
                            <AppDateTile v-bind="tile(training.starts_at)" />
                            <div class="min-w-0">
                                <p class="leading-snug font-semibold text-csc-ink">{{ training.title }}</p>
                                <p class="mt-1 text-xs text-csc-ink-muted">{{ trainingDateRange }}</p>
                                <p v-if="training.venue" class="mt-0.5 flex items-start gap-1 text-xs text-csc-ink-subtle">
                                    <AppIcon name="map-pin" size="sm" class="shrink-0" />
                                    {{ training.venue }}
                                </p>
                            </div>
                        </div>
                    </section>

                    <span
                        class="grid size-10 rotate-90 place-items-center justify-self-start rounded-full bg-csc-blue text-white lg:rotate-0 lg:self-center"
                        aria-hidden="true"
                    >
                        <AppIcon name="arrow-forward" size="sm" />
                    </span>

                    <section aria-labelledby="new-schedule">
                        <h2 id="new-schedule" class="text-sm font-semibold text-csc-ink-muted">New schedule</h2>
                        <div v-if="target" class="mt-3 flex gap-4">
                            <AppDateTile v-bind="tile(target.starts_at)" />
                            <div class="min-w-0">
                                <p class="leading-snug font-semibold text-csc-ink">{{ target.title }}</p>
                                <p class="mt-1 text-xs text-csc-ink-muted">{{ targetDateRange }}</p>
                                <p v-if="target.venue" class="mt-0.5 flex items-start gap-1 text-xs text-csc-ink-subtle">
                                    <AppIcon name="map-pin" size="sm" class="shrink-0" />
                                    {{ target.venue }}
                                </p>
                            </div>
                        </div>
                        <AppSelect
                            :model-value="target?.id ?? ''"
                            label="Move them to"
                            :options="transferTargets"
                            placeholder="Choose a training"
                            class="mt-3 print:hidden"
                            @update:model-value="compareAgainst"
                        />
                    </section>
                </div>

                <!--
                    Both of these are consequences of rules enforced in the
                    service, surfaced here because this is where the decision
                    is actually made rather than where it fails.
                -->
                <AppAlert
                    v-if="target && !target.accepts_transfers"
                    tone="danger"
                    title="Nobody can be moved onto this run yet"
                    class="mt-5"
                >
                    It is {{ target.status_label.toLowerCase() }}. Publish it first — a transfer
                    onto a run participants cannot see would strand them a second time.
                </AppAlert>
                <AppAlert
                    v-else-if="target && target.fee_difference !== 0"
                    tone="warning"
                    title="The fee is different on the new run"
                    class="mt-5"
                >
                    {{ peso(Math.abs(target.fee_difference)) }}
                    {{ target.fee_difference > 0 ? 'more' : 'less' }} per participant. The
                    difference is recorded against each transfer for finance to collect or
                    refund; it is not adjusted automatically.
                </AppAlert>
            </AppCard>

            <!-- A free run has no money to follow anybody, so it gets no money tiles. -->
            <div class="grid grid-cols-2 gap-3" :class="training.payment_required ? 'lg:grid-cols-4' : ''">
                <AppStatTile label="Affected" :value="summary.total" icon="users" caption="Holding or waiting on a slot" />
                <AppStatTile
                    label="Can Be Moved"
                    :value="target ? summary.movable : '—'"
                    icon="arrow-forward"
                    :caption="target ? `${summary.blocked} cannot` : 'Choose a new schedule first'"
                />
                <template v-if="training.payment_required">
                    <AppStatTile
                        label="Collected"
                        :value="peso(summary.collected)"
                        icon="card"
                        :tone="summary.collected > 0 ? 'success' : 'brand'"
                        :caption="`${summary.paid} paid`"
                    />
                    <AppStatTile
                        label="On Promissory Notes"
                        :value="peso(summary.promised)"
                        icon="document"
                        :tone="summary.promised > 0 ? 'warning' : 'brand'"
                        :caption="`${summary.promissory} promised, not received`"
                    />
                </template>
            </div>

            <AppFilterChips
                v-if="training.payment_required && affected.length"
                v-model="feeFilter"
                :options="filters"
                aria-label="Filter by fee"
                class="print:hidden"
            />

            <AppCard :padded="false" allow-overflow>
                <AppEmptyState
                    v-if="!filtered.length"
                    icon="users"
                    title="Nobody to move"
                    :description="
                        affected.length
                            ? 'No affected participant matches this filter.'
                            : 'This run has no registrations holding or waiting on a slot.'
                    "
                />

                <template v-else>
                    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-csc-line px-4 py-3 sm:px-5">
                        <label
                            v-if="target && visibleSelectable.length"
                            class="flex min-h-9 cursor-pointer items-center gap-3 text-sm font-medium text-csc-ink print:hidden"
                        >
                            <input
                                type="checkbox"
                                class="size-4 accent-csc-blue"
                                :checked="allSelected"
                                :indeterminate="selected.size > 0 && !allSelected"
                                @change="toggleAll"
                            />
                            Select all who can be moved ({{ visibleSelectable.length }})
                        </label>
                        <p class="text-xs text-csc-ink-subtle">
                            In order of registration.
                            <template v-if="target">Seats on the new run are offered in this order.</template>
                        </p>
                    </div>

                    <!-- One list at every width: the row stacks on a phone instead of scrolling sideways. -->
                    <ul class="divide-y divide-csc-line">
                        <li
                            v-for="row in filtered"
                            :key="row.id"
                            class="flex gap-3 px-4 py-4 transition-colors duration-150 sm:px-5"
                            :class="selected.has(row.id) ? 'bg-csc-blue-tint' : ''"
                        >
                            <!-- Nobody the server has refused gets a box; the gap keeps the names in line. -->
                            <span v-if="target" class="w-4 shrink-0 pt-0.5 print:hidden">
                                <input
                                    v-if="row.movable"
                                    :id="`move-${row.id}`"
                                    type="checkbox"
                                    class="size-4 cursor-pointer accent-csc-blue"
                                    :checked="selected.has(row.id)"
                                    :aria-label="`Select ${row.name}`"
                                    @change="toggle(row.id)"
                                />
                            </span>

                            <div class="grid min-w-0 flex-1 grid-cols-2 gap-3 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)] xl:gap-6">
                                <div class="col-span-2 min-w-0 xl:col-span-1">
                                    <component
                                        :is="target && row.movable ? 'label' : 'p'"
                                        :for="target && row.movable ? `move-${row.id}` : undefined"
                                        class="font-semibold text-csc-ink"
                                        :class="target && row.movable ? 'cursor-pointer' : ''"
                                    >
                                        {{ row.name }}
                                    </component>
                                    <p class="text-xs break-words text-csc-ink-muted">{{ row.email }}</p>
                                    <p v-if="row.office" class="mt-0.5 flex items-start gap-1 text-xs text-csc-ink-subtle">
                                        <AppIcon name="building" size="sm" class="shrink-0" />
                                        {{ row.office }}
                                    </p>
                                </div>

                                <div>
                                    <AppBadge :status="row.status" :label="row.status_label" />
                                    <p class="mt-1 text-xs text-csc-ink-subtle">Registered {{ row.registered_at }}</p>
                                </div>

                                <div>
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <AppBadge v-bind="feeState(row)" />
                                        <span v-if="row.amount !== null" class="text-sm font-semibold text-csc-ink tabular-nums">
                                            {{ peso(row.amount) }}
                                        </span>
                                    </div>
                                    <p v-if="row.or_number" class="mt-1 text-xs text-csc-ink-subtle">OR {{ row.or_number }}</p>
                                </div>

                                <p
                                    v-if="target"
                                    class="col-span-2 flex items-start gap-1.5 text-xs xl:col-span-1 xl:pt-1"
                                    :class="row.movable ? 'font-semibold text-success' : 'text-csc-ink-muted'"
                                >
                                    <AppIcon :name="row.movable ? 'check-circle' : 'lock'" size="sm" class="shrink-0" />
                                    <span>{{ row.movable ? 'Can be moved' : `Cannot be moved: ${row.blocker}` }}</span>
                                </p>
                            </div>
                        </li>
                    </ul>

                    <!-- After the list, so it stays in reach for the whole length of it. -->
                    <div
                        v-if="selected.size"
                        class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex flex-wrap items-center gap-x-4 gap-y-2 rounded-b-xl border-t border-csc-line bg-white px-4 py-3 shadow-[0_-6px_16px_-10px_rgb(0_0_0/0.25)] sm:px-5 md:bottom-0 print:hidden"
                    >
                        <p class="text-sm font-medium text-csc-ink" role="status">
                            {{ selected.size }} selected
                            <span v-if="selectedValue" class="block text-xs font-normal text-csc-ink-muted">
                                {{ peso(selectedValue) }} collected moves with them
                            </span>
                        </p>
                        <div class="ml-auto flex flex-wrap gap-2">
                            <AppButton variant="ghost" size="sm" @click="selected = new Set()">Clear</AppButton>
                            <AppButton size="sm" icon="calendar" :disabled="!target?.accepts_transfers" @click="startMove">
                                Move {{ selected.size }} to the New Schedule
                            </AppButton>
                        </div>
                    </div>
                </template>
            </AppCard>
        </div>

        <AppModal
            :open="moving"
            title="Move to the new schedule"
            :subtitle="`${selected.size} participant(s). Their registration date, attendance and any payment move with them.`"
            @close="moving = false"
        >
            <form class="space-y-4" @submit.prevent="submitMove">
                <AppSelect
                    v-model="form.target_training_id"
                    label="Move to"
                    :options="transferTargets"
                    placeholder="Choose a training"
                    :error="form.errors.target_training_id"
                    required
                />

                <AppTextarea
                    v-model="form.reason"
                    label="Why are they being moved?"
                    hint="Shown to every participant in the notification they receive."
                    :error="form.errors.reason"
                    required
                />

                <p v-if="form.errors.ids" class="text-xs font-medium text-danger">
                    {{ form.errors.ids }}
                </p>
                <p v-if="form.errors.transfer" class="text-xs font-medium text-danger">
                    {{ form.errors.transfer }}
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="moving = false">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing">
                        Move {{ selected.size }} Participant(s)
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
