<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppModal from '@/Components/AppModal.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppSkeleton from '@/Components/AppSkeleton.vue';
import TrainingDetailSections from '@/Components/TrainingDetailSections.vue';
import TrainingRegistrationForm from '@/Components/TrainingRegistrationForm.vue';
import { formatDateRange, spansMultipleDays } from '@/dateRange';
import { registrationCardToneFor } from '@/statusTone';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    trainings: { type: Object, required: true },
    filters: { type: Object, required: true },
    filterOptions: { type: Object, required: true },
    registeredCount: { type: Number, required: true },
    chargeOptions: { type: Array, required: true },
    // Arrives only on the partial reload that asks for it: the full picture of
    // the training whose card the participant opened.
    details: { type: Object, default: null },
});

const page = usePage();

const search = ref(props.filters.search ?? '');
const mode = ref(props.filters.mode ?? '');
const category = ref(props.filters.category ?? '');
const openOnly = ref(Boolean(props.filters.open));
const sort = ref(props.filters.sort ?? '');

const modeOptions = computed(() => props.filterOptions.modes.map((option) => ({ value: option.value, label: option.label })));
const categoryOptions = computed(() =>
    props.filterOptions.categories.map((option) => ({ value: option.value, label: option.label }))
);
const sortOptions = [{ value: 'closing', label: 'Closing soon' }];

/*
 * `filterOptions` and `chargeOptions` are static enum lists and `registeredCount`
 * is the visitor's own total, so only the catalogue itself comes back.
 *
 * `details` is left out on purpose. It is loaded on demand by the card's View
 * Details, which does its own partial reload with a ?details= id; including it
 * here would send a null back on every keystroke and close an open modal.
 */
const { filtering, apply } = useFilters({
    url: '/trainings',
    only: ['trainings', 'filters'],
    query: () => ({
        search: search.value.trim() || undefined,
        mode: mode.value || undefined,
        category: category.value || undefined,
        open: openOnly.value ? 1 : undefined,
        sort: sort.value || undefined,
    }),
});

// Only the text box is debounced — a keystroke pauses while the dropdowns and
// toggle act on click, where a 300ms lag reads as a missed tap.
watch(search, () => apply());
watch([mode, category, openOnly, sort], () => apply({ immediate: true }));

const hasActiveFilters = computed(
    () => search.value.trim() !== '' || Boolean(mode.value || category.value || openOnly.value || sort.value)
);

const clearFilters = () => {
    search.value = '';
    mode.value = '';
    category.value = '';
    openOnly.value = false;
    sort.value = '';
};

const formatFee = (amount) => `PHP ${new Intl.NumberFormat('en-PH').format(Number(amount))}`;

/*
 * Detail modal.
 *
 * A card opens a modal instead of navigating to the Show page, mirroring the
 * public homepage. The full picture lives on the server in an optional
 * `details` prop, so opening a card is a partial reload of this same page that
 * asks for just that one training — no new route, no URL change, and nine full
 * descriptions never ride along with the card list. `preserveUrl` keeps the
 * address bar clean so the `details` id never leaks into pagination.
 *
 * The loader is layered so a cold click still reads as instant:
 *  - the card summary already answers most of the modal, so the grid renders
 *    the moment the dialog opens and only the long-form text waits;
 *  - hovering or focusing a card preloads its picture, so the wait is usually
 *    already over before the click;
 *  - each fetched picture is cached by id, so reopening a training never
 *    fetches again.
 */
const selected = ref(null);

// id => full picture. The server only ships the one `details` prop a reload
// asked for, so previously opened (or hover-preloaded) trainings live here.
const detailsCache = ref({});

// id => true for a training whose fetch failed and was not a mere preload.
// Without this, a genuinely failed click-initiated request left the modal
// showing its skeleton forever — indistinguishable from "still loading" —
// because the only feedback path was the same silent `onError` a hover
// preload uses on purpose. A preload failing is nothing to report (the click
// asks again); a click itself failing is the one case a participant is
// actually staring at the dialog waiting for, so it needs its own visible
// outcome and a way to retry rather than a wait that never ends.
const failedDetails = ref({});

const fetchDetails = (training, { silent = false } = {}) => {
    if (detailsCache.value[training.id]) return;

    // A fresh attempt — including a retry — clears any earlier failure so the
    // modal goes back to its loading state rather than showing a stale error
    // while the new request is still in flight.
    delete failedDetails.value[training.id];

    router.reload({
        only: ['details'],
        data: { details: training.id },
        preserveState: true,
        preserveScroll: true,
        preserveUrl: true,
        onError: () => {
            // A hover-preload is a courtesy, not a request the participant is
            // waiting on — if it fails (a network blip, or a stale asset
            // version after a fresh deploy, which Inertia already recovers
            // from on its own by reloading the page), there is nothing for
            // this call to do beyond not surfacing an unhandled rejection: a
            // click still opens the modal and asks again. A click-initiated
            // fetch failing is different — the modal is already open and
            // showing its skeleton, so silence here would leave it stuck
            // that way with no indication anything went wrong.
            if (!silent) failedDetails.value[training.id] = true;
        },
    });
};

// The `details` prop is the single source of truth: whatever the last partial
// reload delivered. Watching it (rather than reading the prop inside a visit
// callback) captures the picture even when a visit is cancelled in flight —
// hover, focus, and click can each fire a reload, and an interrupted visit
// never runs its onSuccess. Keying the cache by the id the server returned
// means a stale response can never masquerade as a different training.
watch(
    () => page.props.details,
    (loaded) => {
        if (!loaded?.id) return;

        detailsCache.value[loaded.id] = loaded;
        delete failedDetails.value[loaded.id];
    }
);

const closeModal = () => {
    selected.value = null;
};

const openDetails = (training) => {
    selected.value = training;
    fetchDetails(training);
};

// The failed fetch for whichever training is currently open, if any — the
// modal reads this rather than a bare boolean so a stale failure from an
// earlier training can never leak onto the one on screen now.
const detailFailed = computed(() => Boolean(selected.value && failedDetails.value[selected.value.id]));

const retryDetails = () => {
    if (selected.value) fetchDetails(selected.value);
};

// Hovering a card preloads its picture so the modal usually opens already
// full. Debounced and cancelled on leave so a slow drag across the grid does
// not fire a request per card, and skipped on touch where hover is meaningless.
let preloadTimer;
const preloadDetails = (training) => {
    if (window.matchMedia('(hover: none)').matches) return;
    clearTimeout(preloadTimer);
    preloadTimer = setTimeout(() => fetchDetails(training, { silent: true }), 150);
};

const cancelPreload = () => clearTimeout(preloadTimer);

// The card summary already answers most of the modal; the cached detail layer
// adds the long-form fields. Merging the two means the grid is complete the
// moment the dialog opens, before the fetch has landed.
const modalTraining = computed(() => {
    const summary = selected.value;
    const detail = summary ? detailsCache.value[summary.id] : null;

    return detail ? { ...summary, ...detail } : summary;
});

// True once the long-form text (description, prerequisites, venue details)
// has arrived; until then a compact skeleton sits where those sections go.
const detailLoaded = computed(() => {
    const summary = selected.value;
    return Boolean(summary && detailsCache.value[summary.id]);
});

const slotsDetail = (training) =>
    training.capacity === null
        ? 'No limit'
        : `${training.slots_remaining} of ${training.capacity} remaining`;

/*
 * How full a capped run is, 0–100. `null` for an uncapped run, which has
 * nothing to fill toward — the card renders no bar rather than a bar that
 * always reads empty.
 */
const capacityFilled = (training) => {
    if (training.capacity === null) return null;

    const taken = training.capacity - training.slots_remaining;
    return Math.max(0, Math.min(100, Math.round((taken / training.capacity) * 100)));
};

// Amber past 80% full, red once it is actually full — the same reading order
// as the text beside it ("3 slots left" vs "Full"), just visible at a glance
// across a whole grid of cards instead of read one card at a time.
const capacityTone = (training) => {
    if (training.is_full) return 'bg-danger';
    if (capacityFilled(training) >= 80) return 'bg-warning';
    return 'bg-csc-blue';
};

// A registered card is tinted by its status — see resources/js/statusTone.js
// for why "approved" reads green here specifically, distinct from the info
// tone AppBadge gives it in the footer badge on the same card.
/*
 * Where this run stands for the reader, in one badge at the head of the card.
 * It decides whether the rest of the card is worth reading, and their own
 * registration outranks anything about the run.
 */
const standing = (training) => {
    if (training.is_registered) return { status: training.registration_status };
    if (training.registration_closed) return { status: 'neutral', label: 'Registration closed' };
    if (training.is_full) return { status: 'rejected', label: 'Full' };
    if (training.registration_not_yet_open) return { status: 'pending', label: `Opens ${training.registration_opens_at}` };

    return { status: 'verified', label: 'Open for registration' };
};

const cardTone = (training) => registrationCardToneFor(training.is_registered, training.registration_status);
</script>

<template>
    <Head title="Trainings" />

    <AuthenticatedLayout title="Trainings" current="trainings">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                <p class="text-sm leading-relaxed text-csc-ink-muted">
                    Programs offered by the Civil Service Commission. Slots are taken on a first-come basis.
                </p>
                <Link
                    v-if="registeredCount > 0"
                    href="/my/registrations"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                >
                    <AppIcon name="bookmark" size="sm" />
                    You are registered for {{ registeredCount }} upcoming training{{ registeredCount === 1 ? '' : 's' }}
                </Link>
            </div>

            <!-- Search + filters -->
            <div class="rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-[minmax(0,1fr)_10rem_14rem_10rem]">
                    <AppInput
                        v-model="search"
                        type="search"
                        label="Search"
                        placeholder="Title, code, or venue…"
                        class="col-span-2 lg:col-span-3 xl:col-span-1"
                    />
                    <AppSelect v-model="mode" label="Mode" :options="modeOptions" placeholder="All modes" />
                    <AppSelect
                        v-model="category"
                        label="Category"
                        :options="categoryOptions"
                        placeholder="All categories"
                        class="max-lg:order-last max-lg:col-span-2"
                    />
                    <AppSelect v-model="sort" label="Sort by" :options="sortOptions" placeholder="Start date" />
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                    <label class="flex min-h-9 cursor-pointer items-center gap-2 text-sm font-medium text-csc-ink-muted">
                        <input
                            v-model="openOnly"
                            type="checkbox"
                            class="size-4 shrink-0 rounded border-csc-line accent-csc-blue"
                        />
                        Open for registration only
                    </label>
                    <AppButton v-if="hasActiveFilters" variant="ghost" size="sm" icon="close" @click="clearFilters">
                        Clear filters
                    </AppButton>
                </div>
            </div>

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <div v-if="trainings.data.length" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <article
                        v-for="training in trainings.data"
                        :key="training.id"
                        class="group relative flex cursor-pointer flex-col overflow-hidden rounded-xl border shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-csc-blue/30 hover:shadow-md"
                        :class="[cardTone(training), training.is_registered ? 'border-t-4' : '']"
                        @mouseenter="preloadDetails(training)"
                        @mouseleave="cancelPreload"
                        @focusin="preloadDetails(training)"
                    >
                        <div class="flex flex-1 flex-col p-5">
                            <div class="flex flex-wrap gap-1.5">
                                <AppBadge v-bind="standing(training)" />
                                <AppBadge v-if="training.is_supervisory" status="supervisory" />
                            </div>

                            <div class="mt-4 flex gap-4">
                                <AppDateTile :day="training.day" :month="training.month" />
                                <div class="min-w-0">
                                    <!-- The stretched overlay makes the whole card the
                                         target, so the card holds one button, not two. -->
                                    <h2 class="leading-snug font-semibold text-balance">
                                        <button
                                            type="button"
                                            class="text-left text-csc-blue group-hover:underline after:absolute after:inset-0 after:rounded-xl focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-csc-blue"
                                            @click="openDetails(training)"
                                        >
                                            {{ training.title }}
                                        </button>
                                    </h2>
                                    <p class="mt-1 text-sm text-csc-ink-muted">
                                        {{ formatDateRange(training.starts_at, training.ends_at) }}
                                    </p>
                                </div>
                            </div>

                            <ul class="mt-4 space-y-2 text-sm text-csc-ink-muted">
                                <li class="flex items-start gap-2">
                                    <AppIcon name="map-pin" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    {{ training.venue }}
                                </li>
                                <li class="flex items-start gap-2">
                                    <AppIcon name="clock" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    <span>
                                        {{ training.mode_label }}<template v-if="training.duration_days">, {{ training.duration_days }} {{ training.duration_days === 1 ? 'day' : 'days' }}</template>
                                    </span>
                                </li>
                                <li class="flex items-start gap-2">
                                    <AppIcon name="users" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    <span class="flex-1">
                                        <template v-if="training.capacity === null">No seat limit</template>
                                        <template v-else>{{ training.slots_remaining }} of {{ training.capacity }} seats left</template>
                                        <!-- Decorative: the figure beside it is the accessible reading. -->
                                        <span
                                            v-if="training.capacity !== null"
                                            class="mt-2 block h-1.5 overflow-hidden rounded-full bg-csc-blue-tint"
                                            aria-hidden="true"
                                        >
                                            <span
                                                class="wipe-in block h-full rounded-full"
                                                :class="capacityTone(training)"
                                                :style="{ width: `${capacityFilled(training)}%` }"
                                            />
                                        </span>
                                    </span>
                                </li>
                            </ul>
                        </div>

                        <div class="flex items-center justify-between gap-3 border-t border-csc-line px-5 py-3.5 text-sm">
                            <span v-if="training.payment_amount" class="text-base font-semibold text-csc-ink">
                                {{ formatFee(training.payment_amount) }}
                            </span>
                            <span v-else class="text-base font-semibold text-success">Free</span>
                            <span class="inline-flex items-center gap-1.5 font-semibold text-csc-blue" aria-hidden="true">
                                View details
                                <AppIcon
                                    name="arrow-forward"
                                    size="sm"
                                    class="transition-transform duration-200 group-hover:translate-x-1"
                                />
                            </span>
                        </div>
                    </article>
                </div>

                <AppPagination v-if="trainings.data.length" :pagination="trainings" label="trainings" class="pt-1" />

                <!-- Filtered search that came up empty deserves its own message -->
                <AppCard v-else-if="hasActiveFilters" :padded="false">
                    <AppEmptyState
                        title="No trainings match your search"
                        description="Try a different keyword, or clear the filters to see everything coming up."
                        icon="calendar"
                    >
                        <template #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">Clear filters</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <AppCard v-else :padded="false">
                    <AppEmptyState
                        title="No trainings available right now"
                        description="When the Commission publishes a new program, it will appear here."
                        icon="calendar"
                    />
                </AppCard>
            </div>

            <!-- Training detail modal: View Details opens this instead of a page. -->
            <AppModal
                :open="selected !== null"
                :title="selected?.title"
                :subtitle="selected ? `${selected.mode_label} · Starts ${selected.starts_at}` : null"
                size="lg"
                @close="closeModal"
            >
                <template v-if="modalTraining">
                    <dl class="grid gap-x-6 gap-y-5 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="calendar" size="sm" />
                                Date
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">
                                {{ modalTraining.starts_at }}
                                <template v-if="spansMultipleDays(modalTraining.starts_at, modalTraining.ends_at)">
                                    <span class="text-csc-ink-subtle">– {{ modalTraining.ends_at }}</span>
                                </template>
                            </dd>
                        </div>
                        <div>
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="map-pin" size="sm" />
                                Venue
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ modalTraining.venue }}</dd>
                        </div>
                        <div>
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="info" size="sm" />
                                Mode
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ modalTraining.mode_label }}</dd>
                        </div>
                        <div v-if="modalTraining.payment_required">
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="card" size="sm" />
                                Fee
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ formatFee(modalTraining.payment_amount) }}</dd>
                        </div>
                        <div v-if="modalTraining.category">
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="tag" size="sm" />
                                Curriculum
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ modalTraining.category }}</dd>
                        </div>
                        <div>
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="users" size="sm" />
                                Available slots
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ slotsDetail(modalTraining) }}</dd>
                            <div
                                v-if="modalTraining.capacity !== null"
                                class="mt-1.5 h-1.5 max-w-48 overflow-hidden rounded-full bg-csc-blue-tint"
                                role="progressbar"
                                :aria-label="slotsDetail(modalTraining)"
                                :aria-valuenow="capacityFilled(modalTraining)"
                                aria-valuemin="0"
                                aria-valuemax="100"
                            >
                                <div
                                    class="h-full rounded-full transition-all duration-300"
                                    :class="capacityTone(modalTraining)"
                                    :style="{ width: `${capacityFilled(modalTraining)}%` }"
                                />
                            </div>
                        </div>
                        <div v-if="modalTraining.duration_days">
                            <dt class="flex items-center gap-1.5 text-csc-ink-subtle">
                                <AppIcon name="clock" size="sm" />
                                Duration
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">
                                {{ modalTraining.duration_days }} day{{ modalTraining.duration_days === 1 ? '' : 's' }}
                            </dd>
                        </div>
                        <div v-if="modalTraining.registration_not_yet_open && modalTraining.registration_opens_at">
                            <dt class="text-csc-ink-subtle">Registration opens</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ modalTraining.registration_opens_at }}</dd>
                        </div>
                        <div v-if="modalTraining.registration_closes_at">
                            <dt class="text-csc-ink-subtle">Registration closes</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ modalTraining.registration_closes_at }}</dd>
                        </div>
                        <div v-if="modalTraining.is_registered" class="sm:col-span-2">
                            <dt class="text-csc-ink-subtle">Your registration</dt>
                            <dd class="mt-1">
                                <AppBadge :status="modalTraining.registration_status" />
                            </dd>
                        </div>
                    </dl>

                    <!-- The long-form text rides in with the fetched detail;
                         until it lands, a compact skeleton holds the shape
                         below the grid that was already instant. -->
                    <TrainingDetailSections
                        v-if="detailLoaded"
                        :training="modalTraining"
                        class="mt-6"
                    />

                    <!--
                        A failed fetch gets its own state rather than sitting
                        under the skeleton forever — the loading placeholder
                        and "this did not work" look the same to a screen
                        reader and to anyone who glances away and back, so the
                        two must not share one rendering.
                    -->
                    <div
                        v-else-if="detailFailed"
                        class="mt-6 flex flex-col items-center gap-3 border-t border-csc-line pt-5 text-center"
                    >
                        <p class="flex items-center gap-1.5 text-sm font-medium text-danger">
                            <AppIcon name="warning" size="sm" />
                            Could not load the rest of this training's details.
                        </p>
                        <AppButton variant="ghost" size="sm" icon="refresh" @click="retryDetails">
                            Try again
                        </AppButton>
                    </div>

                    <div v-else class="mt-6 border-t border-csc-line pt-5">
                        <AppSkeleton variant="text" :count="3" label="Loading training details" />
                    </div>
                </template>

                <template v-if="modalTraining" #footer>
                    <AppButton v-if="modalTraining.is_registered" :href="modalTraining.url" size="lg" block>
                        View your registration
                    </AppButton>
                    <p v-else-if="modalTraining.registration_closed" class="text-sm font-medium text-csc-ink-subtle">
                        Registration for this training has closed.
                    </p>
                    <p v-else-if="modalTraining.is_full" class="text-sm font-medium text-danger">
                        This training is full.
                    </p>
                    <p v-else-if="modalTraining.registration_not_yet_open" class="text-sm font-medium text-csc-ink-muted">
                        Registration opens {{ modalTraining.registration_opens_at }}.
                    </p>
                    <!--
                        The form itself, not a link to the page that has it.
                        Sending the participant to Trainings/Show from here
                        meant reading the same details twice before reaching a
                        single short form. It appears only once the detail
                        payload has landed, because eligibility travels with it
                        and a form that does not yet know whether to ask for a
                        supporting document must not be offered.
                    -->
                    <!--
                        Its own scroll, because AppModal's footer is shrink-0
                        inside an overflow-hidden dialog: on a short viewport
                        (a phone held sideways) the questions are taller than
                        the space left over, and without this the Submit button
                        is clipped off the bottom with no way to reach it.
                    -->
                    <div v-else-if="detailLoaded" class="max-h-[60vh] overflow-y-auto">
                        <TrainingRegistrationForm
                            :training="modalTraining"
                            :eligibility="modalTraining.eligibility"
                            :charge-options="chargeOptions"
                            @registered="closeModal"
                        />
                    </div>
                </template>
            </AppModal>
        </div>
    </AuthenticatedLayout>
</template>