<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppInput from '@/Components/AppInput.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppModal from '@/Components/AppModal.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppTabs from '@/Components/AppTabs.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
// The roster renders every participant twice — a table on a wide screen,
// stacked cards on a narrow one. These hold everything the two layouts
// must agree on, because for a while they did not: Record Payment, Cancel, the
// OR number and the evaluation count all existed only in the table.
import RosterActions from '@/Components/RosterActions.vue';
import RosterAttendance from '@/Components/RosterAttendance.vue';
import RosterPayment from '@/Components/RosterPayment.vue';
import RosterDocument from '@/Components/RosterDocument.vue';
import RosterEvaluation from '@/Components/RosterEvaluation.vue';
// Issuing a door owns its own world — a form, a clipboard, and a code that
// exists for exactly one render — none of which is roster state.
import RosterScanStations from '@/Components/RosterScanStations.vue';
import RosterEvaluationCodes from '@/Components/RosterEvaluationCodes.vue';
import RosterInviteLink from '@/Components/RosterInviteLink.vue';
import { formatDateRange } from '@/dateRange';
import { useDownload } from '@/useDownload';
import { useFilters, filteringClass } from '@/useFilters';
import AppPagination from '@/Components/AppPagination.vue';

const props = defineProps({
    training: { type: Object, required: true },
    /**
     * One page of the roster, as a serialized paginator: `data` plus the
     * counts AppPagination reads.
     *
     * The whole roster used to arrive here, which is what this shape change is
     * about — a six-hundred-person run was a payload of that size on every
     * load, every row action and, once the filters moved server-side, every
     * keystroke. Anything on this page that needs a figure for the *whole*
     * roster now reads `counts`, because the browser no longer holds enough
     * rows to work one out.
     */
    registrations: { type: Object, required: true },
    /** The filters the server applied, echoed back so the controls can seed. */
    filters: { type: Object, required: true },
    /** Chip and tile figures over the whole roster, not the page. */
    counts: { type: Object, required: true },
    /** Everyone with a dietary note. Sent whole — it is a short list. */
    restrictions: { type: Array, default: () => [] },
    /**
     * The printed sheet's rows: every participant the current filters match,
     * not the twenty-five on screen. Absent until Print is pressed — see
     * printAttendanceSheet.
     */
    printRows: { type: Array, default: null },
    summary: { type: Object, required: true },
    /** Null unless this is an invite-only run and the reader is HRD. */
    inviteUrl: { type: String, default: null },
    scopedTo: { type: String, default: null },
    attendanceStatuses: { type: Array, default: () => [] },
    supervisoryDocumentStatuses: { type: Array, default: () => [] },
    /** The certificate formats this training's mode allows. */
    certificateTypes: { type: Array, default: () => [] },
    scanLinks: { type: Array, default: () => [] },
    /** Null for roles that may not cut evaluation codes; the panel is then absent. */
    evaluationCodes: { type: Object, default: null },
    transferTargets: { type: Array, default: () => [] },
    officeBreakdown: { type: Array, default: () => [] },
    revenue: { type: Object, default: () => ({}) },
    can: { type: Object, default: () => ({}) },
    rescheduledTo: { type: Object, default: null },
    paymentMethods: { type: Array, default: () => [] },
    collectingOfficers: { type: Array, default: () => [] },
});

const page = usePage();
const errors = computed(() => Object.values(page.props.errors ?? {}));

const { downloading, start } = useDownload();

// Built once each rather than inline, so the URL a button renders and the URL
// it starts are the same string — `downloading === url` is what shows the
// spinner, and it matches on identity, not on intent.
const rosterExportUrl = (format) =>
    `/admin/exports/trainings/${props.training.id}/roster${format === 'xlsx' ? '?format=xlsx' : ''}`;

const revenueExportUrl = computed(() => `/admin/exports/trainings/${props.training.id}/revenue`);

// The run's date, as a range where it spans more than one day — read by both
// the on-screen header and the printed attendance sheet, so a sheet printed
// for day 2 or 3 of a run still shows the whole span it belongs to.
const trainingDateRange = computed(() => formatDateRange(props.training.starts_at, props.training.ends_at));

/*
 * Anything that has to be justified opens the same dialog.
 *
 * `prompt` describes what is being decided; `onConfirm` receives the reason and
 * performs it. One piece of state, so two dialogs can never be open at once.
 */
const prompt = ref(null);
const promptBusy = ref(false);

const askFor = (config) => {
    prompt.value = config;
};

const closePrompt = () => {
    prompt.value = null;
    promptBusy.value = false;
};

const confirmPrompt = (reason) => {
    promptBusy.value = true;
    prompt.value.onConfirm(reason);
};

const post = (url, payload) =>
    router.post(url, payload, {
        preserveScroll: true,
        onSuccess: closePrompt,
        onFinish: () => (promptBusy.value = false),
    });

/**
 * Completion follows the attendance record. When it falls short the server
 * refuses, so the override path is explicit and has to carry a reason.
 */
const markComplete = (registration) => {
    if (registration.can_complete) {
        post(`/admin/registrations/${registration.id}/complete`, {});

        return;
    }

    askFor({
        title: 'Complete without a full attendance record',
        description:
            `${registration.name} was recorded for ${registration.credited_days} of ` +
            `${props.training.duration_days} day(s).`,
        label: 'Reason for the override',
        hint: 'Kept on the registration so the exception stays auditable.',
        confirmLabel: 'Complete anyway',
        minLength: 10,
        onConfirm: (remarks) =>
            post(`/admin/registrations/${registration.id}/complete`, { force: true, remarks }),
    });
};

const setAttendance = (registration, day, status) => {
    if (!status) {
        return;
    }

    router.post(
        `/admin/registrations/${registration.id}/attendance`,
        { training_day: day, status },
        { preserveScroll: true }
    );
};

// Only a participant holding a place can be marked, matching AttendanceService.
// The rows on screen. Named apart from the prop because the prop is now a page
// of the roster rather than the roster, and every use of it here means the page.
const rows = computed(() => props.registrations.data);

const isMarkable = (registration) => ['approved', 'completed'].includes(registration.status);

/*
 * The four statuses as a segmented control rather than a dropdown.
 *
 * A select costs three interactions to set one value — open, find, choose —
 * and a roster of twelve people is twenty-four of them for a single day. These
 * are one click each.
 *
 * Each segment is the whole word, so the meaning survives greyscale, print and
 * colour blindness.
 */
const attendanceChoices = computed(() =>
    props.attendanceStatuses.map((option) => ({
        ...option,
        active: {
            present: 'bg-success text-white',
            late: 'bg-warning text-white',
            absent: 'bg-danger text-white',
            excused: 'bg-info text-white',
        }[option.value] ?? 'bg-csc-blue text-white',
    }))
);

// Which format to issue: to one participant, or to all of them when `registration` is null.
const issuing = ref(null);
const issueForm = useForm({ type: '' });

const issuableTypes = computed(() => {
    const allowed = issuing.value?.registration?.issuable_certificates;

    return allowed ? props.certificateTypes.filter((type) => allowed.includes(type.value)) : props.certificateTypes;
});

const chooseCertificate = (registration = null) => {
    issuing.value = { registration };
    issueForm.type = issuableTypes.value[0]?.value ?? '';
};

const issueCertificates = () => {
    const { registration } = issuing.value;

    issueForm.post(
        registration
            ? `/admin/registrations/${registration.id}/certificate`
            : `/admin/trainings/${props.training.id}/certificates`,
        // Closed either way: a refusal is shown at the top of the page.
        { preserveScroll: true, onFinish: () => (issuing.value = null) }
    );
};

const awaitingCertificates = computed(() => props.counts.awaiting_certificates);

const decide = (registration, decision) => {
    const url = `/admin/registrations/${registration.id}/review`;

    // A rejection has to carry a reason, so it is the one path that asks.
    if (decision !== 'rejected') {
        post(url, { decision, remarks: null });

        return;
    }

    askFor({
        title: 'Reject this registration',
        description: `${registration.name} will be told the registration was not approved.`,
        label: 'Reason for rejection',
        hint: 'Recorded against the registration.',
        confirmLabel: 'Reject registration',
        minLength: 10,
        onConfirm: (remarks) => post(url, { decision, remarks }),
    });
};

/**
 * Verify or reject a supervisory supporting document.
 *
 * Rejecting asks for a reason, same as a registration rejection — the
 * participant reads it when they are told to fix the file.
 */
const decideDocument = (registration, decision) => {
    const url = `/admin/registrations/${registration.id}/supervisory-document`;

    if (decision !== 'rejected') {
        post(url, { decision, remarks: null });

        return;
    }

    askFor({
        title: 'Reject this supporting document',
        description: `${registration.name}'s document will be sent back for a replacement.`,
        label: 'Reason for rejection',
        hint: 'Shown to the participant, who can then upload a corrected document.',
        confirmLabel: 'Reject document',
        minLength: 10,
        onConfirm: (remarks) => post(url, { decision, remarks }),
    });
};

/**
 * Cancel on the participant's behalf — a phoned-in withdrawal, a duplicate, a
 * confirmed no-show. Always asks: the participant loses their place on someone
 * else's say-so, so the record has to carry whose and why.
 */
const cancelRegistration = (registration) => {
    askFor({
        title: 'Cancel this registration',
        description: `${registration.name} gives up their place, and the slot is released to the next applicant.`,
        label: 'Reason for cancellation',
        hint: 'Kept on the registration. You have a few seconds to take this back.',
        confirmLabel: 'Cancel registration',
        minLength: 10,
        onConfirm: (reason) => post(`/admin/registrations/${registration.id}/cancel`, { reason }),
    });
};

// Matches RegistrationStatus::isCancellable() — the server refuses the rest,
// and cancelling on a participant's behalf is HRD's decision, not every staff
// role that can read this roster.
const isCancellable = (registration) =>
    props.can.manage_roster && ['pending', 'approved', 'waitlisted'].includes(registration.status);

/*
 * The figures under the training's name.
 *
 * Only what the filter chips further down do not already count: completed and
 * cancelled are chips, so repeating them here printed the same number twice.
 * Amber means somebody has work to do, so a zero is never amber.
 */
const figures = computed(() =>
    [
        // On a paid training the payment chips say who has not settled yet.
        !props.training.payment_required && { label: 'To approve', value: props.counts.pending, work: true },
        { label: 'Checked in today', value: props.summary.checked_in_today },
        { label: 'Food restrictions', value: props.summary.with_food_restrictions },
        // Only meaningful on a supervisory course.
        props.training.is_supervisory && {
            label: 'Documents to verify',
            value: props.summary.documents_to_review,
            work: true,
        },
        // Scoped to this office's own people, like every other figure here —
        // a chase list, not a measure of the training.
        props.training.collects_evaluations && {
            label: 'Evaluations owed',
            value: props.summary.evaluations_outstanding,
            work: true,
        },
    ].filter(Boolean)
);

// A scoped reader counts only their own office, so a share of the whole run's
// seats would read as an empty training. They get the count without the bar.
const seatShare = computed(() =>
    props.training.capacity && !props.scopedTo
        ? Math.min(100, Math.round((props.summary.active / props.training.capacity) * 100))
        : null
);

const startsOn = computed(() => props.training.starts_at.split(' '));

/* -------------------------------------------------------------------------- */
/* Filtering, search, "not checked in today", sorting                          */
/* -------------------------------------------------------------------------- */

/*
 * Seeded from what the server actually applied, not from a default.
 *
 * These used to be plain refs over a roster that was entirely in the browser.
 * Now they are a round trip, so they have to survive one: land on
 * `?status=pending`, or reload after paging, and the chips have to come up
 * showing the filter the rows in front of you were selected by.
 */
const query = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? 'all');
const onlyNotCheckedInToday = ref(Boolean(props.filters.not_checked_in));
// The supervisory-document filter, meaningful only when the training is
// supervisory and someone has actually been asked to attach a document.
const docFilter = ref(props.filters.document ?? 'all');
// And the evaluations tab's own filter — see evaluationChips.
const evalFilter = ref(props.filters.evaluation ?? 'all');

const sortKey = ref(props.filters.sort ?? null);
const sortDir = ref(props.filters.direction ?? 'asc');

const { filtering, apply } = useFilters({
    /*
     * A function, not a string: the open tab lives in the fragment, and a visit
     * to the bare path would drop it — the address bar would then disagree with
     * the page, and a reload would land the operator back on Participants.
     */
    url: () => `/admin/trainings/${props.training.id}/roster${window.location.hash}`,
    /*
     * Only what the filters actually move. `counts` is deliberately absent: it
     * describes the whole roster and does not change when the roster is
     * narrowed, which is the entire point of a chip carrying a number.
     * `printRows` is absent for the opposite reason — it is fetched on demand,
     * and listing it here would pull the whole filtered roster back on every
     * keystroke, which is the cost this change exists to remove.
     */
    only: ['registrations', 'filters'],
    watch: [query],
    query: () => ({
        search: query.value || undefined,
        status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
        document: docFilter.value !== 'all' ? docFilter.value : undefined,
        evaluation: evalFilter.value !== 'all' ? evalFilter.value : undefined,
        not_checked_in: onlyNotCheckedInToday.value ? 1 : undefined,
        sort: sortKey.value ?? undefined,
        direction: sortKey.value ? sortDir.value : undefined,
    }),
    preserveScroll: true,
});

/*
 * The text box debounces; everything else is a click.
 *
 * `watch` above covers the search field alone. A chip or a checkbox waiting
 * 300ms to do anything reads as a missed tap, so those call this instead —
 * the distinction useFilters' `immediate` flag exists for.
 */
const applyNow = () => apply({ immediate: true });

watch([statusFilter, docFilter, evalFilter, onlyNotCheckedInToday], applyNow);

// The training day that is happening right now, if any. The "not checked in
// today" view has nothing to say on a day the training is not running.
const todayDay = computed(() => props.training.days.find((day) => day.is_today)?.day ?? null);

/*
 * Attendance is taken one day at a time.
 *
 * The column used to render a control per training day, so a five-day run put
 * five dropdowns in every row and the sheet grew taller the longer the course.
 * That laid the grid out as "one person, every day", which is the retrospective
 * case. At the venue the job is the opposite — one day, every person — so the
 * page picks a day and the rows carry a single control for it.
 *
 * Lands where the work is: today while the run is on, the last day that has
 * actually happened once it is over — which is where a correction starts — and
 * day one for a training that has not begun, since nothing else has happened
 * yet to look at.
 */
const activeDay = ref(
    todayDay.value ??
        props.training.days.filter((day) => day.is_past).at(-1)?.day ??
        props.training.days[0]?.day ??
        1
);

const activeDayLabel = computed(
    () => props.training.days.find((day) => day.day === activeDay.value)?.label ?? ''
);

/*
 * The whole per-participant grid, for fixing a day that is not the one on
 * screen. Occasional work, so it opens on demand rather than living in a column.
 *
 * Held as an id and looked up on every render rather than captured as an
 * object: marking a day reloads the props, and a captured row would keep
 * showing the state it had when the dialog opened.
 */
const correcting = ref(null);

const correctingRow = computed(
    () => rows.value.find((registration) => registration.id === correcting.value) ?? null
);

/*
 * The chip counts come from the server now.
 *
 * They always described the whole roster rather than what was on screen — a
 * chip reading "12 cancelled" is an offer to go and look at twelve people — so
 * they could not survive the page holding only twenty-five rows. The predicates
 * behind them moved to App\Support\RosterFilter, which is also what the filters
 * themselves now run through, so the count beside a chip and the rows you get
 * for pressing it cannot disagree.
 */
const statusCounts = computed(() => props.counts.status ?? {});
// Everyone on the run, whatever is filtered: `registrations.total` is only the matches.
const rosterTotal = computed(() => statusCounts.value.all ?? 0);

const notCheckedInCount = computed(() => props.counts.not_checked_in_today ?? 0);

/*
 * Chips in display order. Statuses that never occur on this roster simply read
 * as zero, which is easier to reason about than a chip vanishing mid-session.
 *
 * Each carries its own label rather than printing the enum value: the stored
 * string is `pending`, but nothing the office reads should be lowercase machine
 * vocabulary, and the badge in the row beside it already says Pending.
 * The two now agree.
 */
const statusChips = [
    // OTRS's one row of statuses. On a paid training the fee is the status —
    // RosterFilter::standing() decides it, for the counts and the rows alike.
    { value: 'pending', label: 'Pending' },
    ...(props.training.payment_required
        ? [
              { value: 'for-verification', label: 'For Verification' },
              { value: 'paid', label: 'Paid' },
              { value: 'promissory', label: 'Promissory Note' },
              // CSC employees, whose fee is waived. Most runs have none.
              ...(props.counts.status?.approved ? [{ value: 'approved', label: 'Approved' }] : []),
          ]
        : [{ value: 'not-required', label: 'Free' }]),
    { value: 'waitlisted', label: 'Waitlisted' },
    { value: 'rejected', label: 'Rejected' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'completed', label: 'Completed' },
];

/*
 * Where a participant stands on the evaluations they owe.
 *
 * The Evaluations tab needed its own vocabulary. It had been showing the
 * registration status chips, which is how it came to offer the pending chip
 * on a list headed Evaluation Responses — a phrase that reads as an evaluation
 * awaiting a verdict, when it actually meant the person's *registration* had
 * not been approved yet. Nothing in this app approves an evaluation; a form is
 * submitted or it is not.
 *
 * Three states, and they partition the roster: nothing is expected of this
 * person, something is expected and still missing, or everything expected has
 * arrived. `expected` is 0 for anyone holding no slot, which is what makes the
 * first bucket the honest home for a cancelled or rejected registration rather
 * than putting it on a chase list nobody can act on.
 *
 * The labels say submitted and not submitted, because that is the only thing
 * that ever happens to one of these forms. "Outstanding" was the word here and
 * in the office table, meaning an unsubmitted form in one place and an unpaid
 * fee in the other — a word doing two jobs is a word doing neither.
 *
 * Which state a given participant is in is decided by
 * RosterFilter::evaluationState() now, not here: the chip counts and the rows
 * a chip selects both come from the server, and the two disagreeing would be a
 * list that does not match the number on the thing you pressed to get it.
 */

// Not submitted first: it is the only one of the three anybody opens this tab
// to act on.
const evaluationChips = [
    { value: 'not-submitted', label: 'Not Submitted' },
    // "All", because a two-day run collects two forms and one of them arriving
    // is not the same as being done.
    { value: 'submitted', label: 'All Submitted' },
    { value: 'not-required', label: 'Not Required' },
];

const evaluationCounts = computed(() => props.counts.evaluation ?? {});

/** A chip list with "All" in front and each chip carrying its count. */
const counted = (chips, counts) =>
    [{ value: 'all', label: 'All' }, ...chips].map((chip) => ({ ...chip, count: counts[chip.value] ?? 0 }));

function toggleSort(key) {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortKey.value = key;
        sortDir.value = 'asc';
    }

    // Sorting one page of a roster would sort the wrong twenty-five people, so
    // the order is the server's to decide and this is a request for it.
    applyNow();
}

const sortIndicator = (key) => {
    if (sortKey.value !== key) {
        return '';
    }

    return sortDir.value === 'asc' ? ' ↑' : ' ↓';
};


/*
 * Sorting for the cards, which have no column headings to press. Same request
 * as toggleSort, always ascending: a phone needs "by name", not two directions.
 */
const cardSort = computed({
    get: () => sortKey.value ?? '',
    set: (key) => {
        sortKey.value = key || null;
        sortDir.value = 'asc';
        applyNow();
    },
});

const cardSorts = [
    { value: 'name', label: 'Name' },
    { value: 'organization', label: 'Agency' },
    { value: 'field_office', label: 'Field office' },
    { value: 'status', label: 'Status' },
];

const hasActiveFilters = computed(
    () =>
        Boolean(query.value.trim()) ||
        statusFilter.value !== 'all' ||
        onlyNotCheckedInToday.value ||
        docFilter.value !== 'all' ||
        evalFilter.value !== 'all'
);

const clearFilters = () => {
    query.value = '';
    statusFilter.value = 'all';
    onlyNotCheckedInToday.value = false;
    docFilter.value = 'all';
    evalFilter.value = 'all';

    // Several watched refs, one visit: the watchers each queue an apply and
    // useFilters clears the pending timer on every call, so they collapse
    // into the single request the last one schedules.
    applyNow();
};

// Document status chips for a supervisory training, counted over the whole
// roster for the same reason as every other chip row here.
const docStatusCounts = computed(() => props.counts.document ?? {});

const dayChips = computed(() =>
    props.training.days.map((day) => ({
        value: String(day.day),
        label: `Day ${day.day} · ${day.label}${day.is_today ? ' (today)' : ''}`,
    }))
);

/* -------------------------------------------------------------------------- */
/* Tabs                                                                        */
/* -------------------------------------------------------------------------- */

/*
 * The roster is four jobs, not one screen.
 *
 * It used to be all of them at once: the payment buttons and the attendance
 * control sat in the same row, the evaluation codes and the office split under
 * it, and an officer taking money at the desk had a day-picker in front of them
 * that had nothing to do with the task. Reading the page meant deciding which
 * half of every row to ignore. So each job gets a tab, and the roster's columns
 * follow the tab rather than all showing at once.
 *
 * The list and the filters stay shared across the tabs — it is the same twelve
 * people either way, and re-typing a search to go from paying someone to
 * marking them present would be its own annoyance.
 *
 * A tab that would be empty is absent, never disabled: a run with no experts
 * has no evaluations to chase, and a single-office run has nothing to split.
 */
const tabs = computed(() => {
    const list = [
        {
            key: 'participants',
            label: 'Participants',
            icon: 'users',
            count: rosterTotal.value,
        },
        {
            key: 'attendance',
            label: 'Attendance',
            icon: 'check-circle',
            count: props.summary.checked_in_today,
        },
    ];

    if (props.training.collects_evaluations || props.evaluationCodes) {
        list.push({
            key: 'evaluations',
            label: 'Evaluations',
            icon: 'clipboard',
            // The chase list, not the response rate — the same figure the
            // summary tile above carries.
            count: props.training.collects_evaluations
                ? props.summary.evaluations_outstanding
                : null,
        });
    }

    if (props.officeBreakdown.length > 1) {
        list.push({
            key: 'offices',
            label: 'By Field Office',
            icon: 'building',
            count: props.officeBreakdown.length,
        });
    }

    return list;
});

/*
 * The open tab lives in the URL fragment, so a reload, the back button and a
 * link pasted to a colleague all land on the section that was being worked in.
 * Validated against the tabs that actually exist — a stale `#offices` on a
 * one-office run falls back rather than rendering nothing.
 */
const tabInHash = () => {
    const key = window.location.hash.replace('#', '');

    return tabs.value.some((entry) => entry.key === key) ? key : null;
};

const tab = ref(tabInHash() ?? 'participants');

/*
 * A fragment can change without the document reloading — someone edits the
 * address bar, or follows a link to `#attendance` from this same page. Without
 * this the URL would say one section and the page would show another.
 */
const followHash = () => {
    tab.value = tabInHash() ?? tab.value;
};

onMounted(() => window.addEventListener('hashchange', followHash));
onBeforeUnmount(() => window.removeEventListener('hashchange', followHash));

watch(tab, (value) => {
    window.history.replaceState(null, '', `#${value}`);

    /*
     * A filter belonging to the tab being left is dropped rather than left
     * running invisibly. "Not checked in today" hides most of the roster and
     * its chip only exists on Attendance, so carrying it into Participants
     * would be a short list with no visible reason for being short.
     */
    if (value !== 'attendance') {
        onlyNotCheckedInToday.value = false;
    }

    if (value !== 'participants') {
        docFilter.value = 'all';
        selected.value = new Set();
    }

    if (value !== 'evaluations') {
        evalFilter.value = 'all';
    }
});

/*
 * Which columns this tab is about. Both layouts read this one object, so the
 * table and the cards cannot end up showing different fields — the drift the
 * shared Roster* components were pulled out to stop.
 */
const shows = computed(() => ({
    /*
     * The checkboxes exist for the bulk bar. Approve, waitlist, reject,
     * complete and move are HRD's; recording one payment for a group is the
     * Field Office's too. A reader who can apply neither is offered no
     * selection to apply it to.
     */
    select: tab.value === 'participants' && (props.can.manage_roster || props.can.record_payment),
    document: props.training.is_supervisory && tab.value === 'participants',
    // OTRS's proof-of-payment screen, on the roster: who has paid, what is
    // waiting to be checked, and the decision on the row itself.
    payment: props.training.payment_required && tab.value === 'participants',
    attendance: tab.value === 'attendance',
    evaluation: props.training.collects_evaluations && tab.value === 'evaluations',
    // Every action in the column is HRD's, so nobody else is shown an empty one.
    actions: tab.value === 'participants' && props.can.manage_roster,
}));

/*
 * Where the table gives way to cards. Participants carries the decisions, and
 * a table wider than its card pushes them out of sight, so it waits for more
 * room than the other tabs need.
 */
const layout = computed(() =>
    tab.value === 'participants'
        ? { table: 'hidden xl:block', cards: 'xl:hidden' }
        : { table: 'hidden lg:block', cards: 'lg:hidden' }
);

const rosterCardTitle = computed(() => ({
    participants: 'Participants',
    attendance: `Attendance · ${activeDayLabel.value}`,
    evaluations: 'Evaluation Responses',
}[tab.value] ?? 'Participants'));

const rosterCardSubtitle = computed(() => ({
    /*
     * The subtitle names what is actually in front of *this* reader — a
     * reader who does not handle payments sees the payment column but cannot
     * act on it, so it is not promised as something to do.
     */
    participants: props.can.record_payment && props.training.payment_required
        ? 'Registrations and payments. Check each proof and mark it paid on the row.'
        : 'Registrations and supporting documents.',
    attendance: 'Mark the day in front of you. Nothing here changes a payment.',
    evaluations: 'Who has submitted, and who still owes a form.',
}[tab.value] ?? null));

/* -------------------------------------------------------------------------- */
/* Selection                                                                   */
/* -------------------------------------------------------------------------- */

/*
 * Selection.
 *
 * Only rows a bulk action could actually apply to are selectable — a checkbox
 * beside a cancelled registration is a promise the server will refuse to keep.
 * For HRD that is a pending or approved registration; for anyone who handles
 * payments it is also a row a payment can still be recorded against.
 */
const isSelectableRow = (registration) =>
    (props.can.manage_roster && ['pending', 'approved'].includes(registration.status)) ||
    canRecordPayment(registration);

const selectable = computed(() => rows.value.filter(isSelectableRow));

const selected = ref(new Set());

// A selection is only meaningful for the rows currently on screen; when the
// roster reloads after an action, anything no longer selectable drops out.
watch(
    () => props.registrations,
    () => {
        const ids = new Set(selectable.value.map((r) => r.id));
        selected.value = new Set([...selected.value].filter((id) => ids.has(id)));
    }
);

const isSelected = (id) => selected.value.has(id);

const toggle = (id) => {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};

/*
 * Select-all acts on the rows in front of the operator, not on the whole
 * roster — approving "all" on a roster that was filtered is a scope the server
 * would reject anyway.
 *
 * That used to mean the filtered list and now means the page, which is the same
 * sentence with a smaller number in it: "in front of the operator" is
 * twenty-five people, and `selectable` is already exactly them. The alias is
 * kept because the name is what the markup below reads.
 */
const visibleSelectable = selectable;

const allSelected = computed(
    () => visibleSelectable.value.length > 0 && selected.value.size === visibleSelectable.value.length
);

const toggleAll = () => {
    selected.value = allSelected.value ? new Set() : new Set(visibleSelectable.value.map((r) => r.id));
};

const selectedRows = computed(() => rows.value.filter((r) => selected.value.has(r.id)));
const selectedPending = computed(() =>
    props.can.manage_roster ? selectedRows.value.filter((r) => r.status === 'pending').length : 0
);
// Unpaid slots are approved by settling the fee, so they are not offered here.
const selectedApprovable = computed(() =>
    props.can.manage_roster
        ? selectedRows.value.filter((r) => r.status === 'pending' && r.payment.settled).length
        : 0
);
const selectedApproved = computed(() =>
    props.can.manage_roster ? selectedRows.value.filter((r) => r.status === 'approved').length : 0
);
const selectedPayable = computed(() => selectedRows.value.filter(canRecordPayment));

const applying = ref(false);

const sendBulk = (action, remarks = null) => {
    applying.value = true;

    // Only the rows this decision applies to. A selection can now also hold
    // rows picked for a group payment — a completed participant still owing on
    // a promissory note — and those are not HRD's to approve or complete.
    const applies = action === 'completed' ? 'approved' : 'pending';

    router.post(
        `/admin/trainings/${props.training.id}/registrations/bulk`,
        { action, ids: selectedRows.value.filter((r) => r.status === applies).map((r) => r.id), remarks },
        {
            preserveScroll: true,
            onSuccess: closePrompt,
            onFinish: () => {
                applying.value = false;
                promptBusy.value = false;
            },
        }
    );
};

const applyBulk = (action) => {
    if (action !== 'rejected') {
        sendBulk(action);

        return;
    }

    const count = selectedPending.value;

    askFor({
        title: `Reject ${count} registration(s)`,
        description: 'The same reason is recorded against every one of them.',
        label: 'Reason for rejection',
        confirmLabel: `Reject ${count}`,
        minLength: 10,
        onConfirm: (remarks) => sendBulk(action, remarks),
    });
};

/*
 * Moving a selection to another run.
 *
 * Its own dialog rather than another bulk action: it needs a target training
 * as well as a reason, and the server reports back per-participant which of
 * them could not be moved.
 */
const transferring = ref(false);

const transferForm = useForm({
    target_training_id: '',
    reason: '',
    ids: [],
});

const startTransfer = () => {
    transferForm.reset();
    transferForm.clearErrors();
    transferring.value = true;
};

const submitTransfer = () => {
    transferForm.ids = selectedRows.value
        .filter((r) => ['pending', 'approved'].includes(r.status))
        .map((r) => r.id);

    transferForm.post(`/admin/trainings/${props.training.id}/registrations/transfer`, {
        preserveScroll: true,
        onSuccess: () => {
            transferring.value = false;
            selected.value = new Set();
            transferForm.reset();
        },
    });
};

/*
 * Money taken at the counter. The participant paid cash at the desk and left
 * with the receipt, so there is nothing to upload and nothing to review — the
 * officer enters what is on the OR stub and it lands verified.
 */
const paying = ref(null);

const paymentForm = useForm({
    amount: '',
    payment_method: 'cash',
    payment_date: '',
    reference_number: '',
    or_number: '',
    or_date: '',
    collecting_officer_id: '',
    remarks: '',
    prime_hrm_discount: false,
});

/*
 * The PRIME-HRM incentive, previewed for the officer. These are the same
 * figures the server computes — this is a display of the arithmetic, not the
 * source of it. The form posts only the flag; PaymentService derives what is
 * owed, so nothing here can steer the amount that is actually recorded.
 */
const PRIME_HRM_RATE = 0.2;

const money = (value) =>
    Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const primeHrm = computed(() => {
    const gross = Number(props.training.payment_amount ?? 0);
    const discount = Math.round(gross * PRIME_HRM_RATE * 100) / 100;

    return { gross, discount, net: Math.round((gross - discount) * 100) / 100 };
});

const today = () => new Date().toISOString().slice(0, 10);

const startPayment = (registration, method = 'cash') => {
    paymentForm.reset();
    paymentForm.clearErrors();
    // Pre-filled with the run's fee and today's date — the overwhelmingly
    // common case is the exact amount, handed over now.
    paymentForm.amount = props.training.payment_amount ?? '';
    paymentForm.payment_method = method;
    paymentForm.payment_date = today();
    paymentForm.or_date = today();
    paying.value = registration;
};

// Ticking the discount replaces the amount with the discounted price, and
// unticking restores the full fee. The field goes read-only while ticked — the
// figure is the office's to compute, not the officer's to type.
watch(
    () => paymentForm.prime_hrm_discount,
    (discounted) => {
        paymentForm.amount = discounted ? primeHrm.value.net : (props.training.payment_amount ?? '');
    }
);

// Whether this method has a reference number at all — not whether one is
// demanded, which nothing at this counter is. Read off the method list the
// server sent, not restated here: this was a hardcoded list of values, which
// meant adding a method left the field hidden on a rule that still wanted it.
const methodCollectsReference = computed(
    () => props.paymentMethods.find((method) => method.value === paymentForm.payment_method)
        ?.collects_reference ?? false
);
const methodIsSettlement = computed(() => paymentForm.payment_method !== 'promissory');

/*
 * Switching to a method that carries no reference — cash, a promissory note,
 * an official receipt — takes the field off the form, and anything typed into
 * it before the switch would otherwise be posted from behind the scenes. A
 * cheque number filed against a cash payment is not a typo anyone can see.
 */
watch(methodCollectsReference, (collects) => {
    if (!collects) {
        paymentForm.reference_number = '';
        paymentForm.clearErrors('reference_number');
    }
});

const submitPayment = () => {
    paymentForm.post(`/admin/registrations/${paying.value.id}/payment`, {
        preserveScroll: true,
        onSuccess: () => {
            paying.value = null;
            paymentForm.reset();
        },
    });
};

// Only where there is a fee, the viewer may post one, and the participant still
// owes it: unpaid, or holding only a promissory note — paying the note off at
// the counter is the commonest way that money arrives. A proof waiting for
// verification is decided on the row, not recorded over.
const canRecordPayment = (registration) =>
    props.can.record_payment &&
    props.training.payment_required &&
    registration.status !== 'cancelled' &&
    ['unpaid', 'promissory'].includes(registration.payment.state);

/*
 * Changing a fee the office already accepted. The server voids the old entry
 * and keeps its OR number; moving a note to paid is Record payment, above.
 */
const canOverridePayment = (registration) =>
    props.can.record_payment &&
    ['approved', 'completed', 'pending'].includes(registration.status) &&
    ['paid', 'promissory'].includes(registration.payment.state);

/*
 * One status per person on a paid training, as in OTRS. While a place is held
 * the fee is the status — settling it approves. The server picks the badge
 * (RosterFilter::badge), so every tab and screen shows the same one.
 */
const isOffTheRun = (registration) => ['cancelled', 'rejected', 'waitlisted'].includes(registration.status);
const hasFeeStatus = (registration) =>
    shows.value.payment && !isOffTheRun(registration) && registration.payment.state !== 'not-required';
// The fee's line: its receipt and history. Nothing to say for someone who owes nothing.
const showsFee = (registration) => shows.value.payment && registration.payment.state !== 'not-required';
const showsWaiver = (registration) => shows.value.payment && registration.fee_waived && !isOffTheRun(registration);

/*
 * The statuses this viewer may move a row to, each opening the form that
 * already does it. Nothing is decided here: every one posts to its own
 * endpoint, with that endpoint's rules.
 */
const finishedToo = (registration) =>
    registration.status === 'completed' && registration.badge.status !== 'completed';

const updating = ref(null);

const statusOptions = (registration) => {
    if (!hasFeeStatus(registration)) return [];

    const { state, pending } = registration.payment;
    const options = [];

    if (props.can.record_payment && state === 'for-verification' && pending) {
        options.push(
            pending.is_promissory
                ? { label: 'Promissory Note', hint: 'Accept the note they sent. The slot is confirmed.', icon: 'check', run: startMarkPaid }
                : { label: 'Paid', hint: 'The proof is correct. Enter the OR number and date.', icon: 'check', run: startMarkPaid },
            { label: 'Return to participant', hint: 'The proof has a problem. They can correct it and send it again.', icon: 'refresh', run: returnPayment }
        );
    }

    if (canRecordPayment(registration)) {
        options.push({ label: 'Paid', hint: 'They paid at the office. Enter the OR number and date.', icon: 'check', run: (row) => startPayment(row) });

        if (state === 'unpaid' && props.training.accepts_promissory) {
            options.push({ label: 'Promissory Note', hint: 'They will pay later. The slot is confirmed.', icon: 'clock', run: (row) => startPayment(row, 'promissory') });
        }
    }

    if (canOverridePayment(registration)) {
        if (state === 'paid' && props.training.accepts_promissory) {
            options.push({ label: 'Promissory Note', hint: 'Marked Paid by mistake. The old OR is kept as voided.', icon: 'clock', run: (row) => startOverride(row, 'promissory') });
        }

        options.push({ label: 'Pending', hint: 'Marked by mistake. The old entry is kept as voided.', icon: 'refresh', run: (row) => startOverride(row, 'unpaid') });
    }

    if (isCancellable(registration)) {
        if (registration.status === 'pending') {
            options.push({ label: 'Rejected', hint: 'Not qualified for this training. Give a reason. The slot is freed.', icon: 'close', danger: true, run: (row) => decide(row, 'rejected') });
        }

        options.push({ label: 'Cancelled', hint: 'They are no longer attending. The slot is freed.', icon: 'close', danger: true, run: cancelRegistration });
    }

    return options;
};

// Close this dialog before opening the next, so focus lands in the new one.
const chooseStatus = async (option) => {
    const registration = updating.value;
    updating.value = null;
    await nextTick();
    option.run(registration);
};

const overriding = ref(null);
const overrideForm = useForm({ status: '', reason: '' });

const overrideOptions = computed(() => [
    ...(overriding.value?.payment.state === 'paid' && props.training.accepts_promissory
        ? [{ value: 'promissory', label: 'Promissory Note' }]
        : []),
    { value: 'unpaid', label: 'Pending' },
]);

const startOverride = (registration, to) => {
    overrideForm.reset();
    overrideForm.clearErrors();
    overriding.value = registration;
    overrideForm.status = to;
};

const submitOverride = () =>
    overrideForm.post(`/admin/registrations/${overriding.value.id}/payment/override`, {
        preserveScroll: true,
        onSuccess: () => {
            overriding.value = null;
        },
    });

/*
 * Deciding on a submitted proof from the row — Mark as paid or Return. Both
 * post to the payments queue's own review endpoint, so verifying here and
 * verifying there are one action: the OR number and date are required for
 * real money, and the server says so if they are missing.
 */
const markingPaid = ref(null);

const markPaidForm = useForm({
    decision: 'verified',
    or_number: '',
    or_date: '',
    remarks: '',
    prime_hrm_discount: false,
});

const startMarkPaid = (registration) => {
    markPaidForm.reset();
    markPaidForm.clearErrors();
    markPaidForm.or_date = today();
    markingPaid.value = registration;
};

const submitMarkPaid = () =>
    markPaidForm.post(`/admin/payments/${markingPaid.value.payment.pending.id}/review`, {
        preserveScroll: true,
        onSuccess: () => {
            markingPaid.value = null;
            markPaidForm.reset();
        },
    });

const returnPayment = (registration) =>
    askFor({
        title: `Return ${registration.name}'s payment`,
        description:
            'The participant sees this reason on their payments page and can correct the payment and send it again.',
        label: 'What needs correcting',
        confirmLabel: 'Return payment',
        minLength: 5,
        onConfirm: (remarks) =>
            post(`/admin/payments/${registration.payment.pending.id}/review`, { decision: 'rejected', remarks }),
    });

/*
 * One participant's payment history — OTRS's timeline. Fetched when asked for
 * rather than carried on every row, because it is opened a few times a day
 * and the roster ships twenty-five rows on every filter.
 */
const history = ref(null);

const openHistory = async (registration) => {
    history.value = { name: registration.name, events: null, error: null };

    try {
        const response = await fetch(`/admin/registrations/${registration.id}/payment-history`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const body = await response.json();

        if (history.value) {
            history.value = { name: body.name, events: body.events, error: null };
        }
    } catch {
        if (history.value) {
            history.value = { ...history.value, events: [], error: 'The history could not be loaded. Try again.' };
        }
    }
};

const historyTone = {
    success: 'bg-success',
    danger: 'bg-danger',
    neutral: 'bg-csc-ink-subtle',
};

/*
 * One payment for several participants — an agency's LDDAP for a group, or one
 * OR issued to a delegation. The same fields as a single counter payment,
 * entered once; the server records one payment per participant under it.
 */
const groupPaying = ref(false);

const groupForm = useForm({
    ids: [],
    amount: '',
    payment_method: 'lddap',
    payment_date: '',
    reference_number: '',
    or_number: '',
    or_date: '',
    collecting_officer_id: '',
    remarks: '',
});

const groupMethodIsSettlement = computed(() => groupForm.payment_method !== 'promissory');
const groupMethodCollectsReference = computed(
    () => props.paymentMethods.find((method) => method.value === groupForm.payment_method)
        ?.collects_reference ?? false
);

const startGroupPayment = () => {
    groupForm.reset();
    groupForm.clearErrors();
    groupForm.amount = props.training.payment_amount ?? '';
    groupForm.payment_method = props.paymentMethods.some((m) => m.value === 'lddap') ? 'lddap' : 'cash';
    groupForm.payment_date = today();
    groupForm.or_date = today();
    groupPaying.value = true;
};

const submitGroupPayment = () => {
    groupForm.ids = selectedPayable.value.map((r) => r.id);

    groupForm.post(`/admin/trainings/${props.training.id}/payments/group`, {
        preserveScroll: true,
        onSuccess: () => {
            groupPaying.value = false;
            selected.value = new Set();
            groupForm.reset();
        },
    });
};

/*
 * The attendance sheet is the same page in print — the interactive chrome
 * carries the print:hidden class and the print-only section shows the sheet.
 *
 * What it prints is every participant the current filters match, which is no
 * longer what the page is holding: the roster arrives twenty-five rows at a
 * time. So Print fetches the sheet and then prints it. Carrying those rows on
 * every load to serve an action taken once or twice a session was exactly the
 * weight this page was rebuilt to shed, and printing page 3 of 24 without
 * saying so would be a worse answer than waiting a moment for the real thing.
 */
const printing = ref(false);

const printAttendanceSheet = () => {
    printing.value = true;

    router.reload({
        only: ['printRows'],
        /*
         * `window.print()` blocks, so it cannot run inside onSuccess — the
         * dialog would open before Vue had patched the new rows into the DOM
         * and the sheet would print from whatever was there before. A frame
         * later, the render has happened.
         */
        onSuccess: () => requestAnimationFrame(() => window.print()),
        onFinish: () => { printing.value = false; },
    });
};

// Evaluated once when the page loads; for a printout that is the right "now".
const printedAt = new Date().toLocaleString();
</script>

<template>
    <Head :title="`Roster — ${training.title}`" />

    <AuthenticatedLayout title="Roster" current="admin-trainings">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/trainings"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep print:hidden"
            >
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M15 6l-6 6 6 6" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                Manage Trainings
            </Link>

            <AppAlert v-for="message in errors" :key="message" tone="danger">{{ message }}</AppAlert>

            <AppAlert v-if="scopedTo" tone="info">
                Showing participants from <strong>{{ scopedTo }}</strong> only.
            </AppAlert>

            <section class="rounded-xl border border-csc-line bg-white shadow-sm print:hidden">
                <div class="flex flex-col gap-5 p-5 sm:p-6 xl:flex-row xl:items-start xl:justify-between">
                    <div class="flex min-w-0 items-start gap-4">
                        <AppDateTile :day="startsOn[0]" :month="startsOn[1]" />
                        <div class="min-w-0">
                            <h2 class="text-xl leading-tight font-semibold tracking-tight text-csc-blue sm:text-2xl">
                                {{ training.title }}
                            </h2>
                            <AppBadge v-if="training.invite_only" label="Invite only" class="mt-1.5" />
                            <p class="mt-1.5 text-sm text-csc-ink-muted">{{ trainingDateRange }}</p>
                            <p class="text-sm text-csc-ink-subtle">{{ training.venue }}</p>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2 xl:max-w-md xl:shrink-0 xl:justify-end">
                        <AppButton
                            :href="rosterExportUrl('csv')"
                            variant="ghost"
                            size="sm"
                            icon="download"
                            external
                            :loading="downloading === rosterExportUrl('csv')"
                            @click.prevent="start(rosterExportUrl('csv'))"
                        >
                            Export Roster (CSV)
                        </AppButton>
                        <AppButton
                            :href="rosterExportUrl('xlsx')"
                            variant="ghost"
                            size="sm"
                            icon="download"
                            external
                            :loading="downloading === rosterExportUrl('xlsx')"
                            @click.prevent="start(rosterExportUrl('xlsx'))"
                        >
                            Export Roster (Excel)
                        </AppButton>
                        <AppButton
                            v-if="can.manage_roster && counts.status?.completed"
                            variant="ghost"
                            size="sm"
                            icon="certificate"
                            @click="chooseCertificate()"
                        >
                            Issue Certificates
                        </AppButton>
                        <AppButton variant="ghost" size="sm" icon="print" :loading="printing" @click="printAttendanceSheet">
                            Print Attendance Sheet
                        </AppButton>
                        <!--
                            Two doors to the same workflow, and which one is offered
                            depends on whether the replacement run exists yet. Once it
                            does, the useful screen is the list of people stranded by
                            it — offering "Reschedule" again would invite a second
                            replacement nobody meant to create.
                        -->
                        <AppButton
                            v-if="can.reschedule && rescheduledTo"
                            variant="ghost"
                            size="sm"
                            icon="users"
                            :href="`/admin/trainings/${training.id}/affected`"
                        >
                            Affected Participants
                        </AppButton>
                        <AppButton
                            v-else-if="can.reschedule"
                            variant="ghost"
                            size="sm"
                            icon="calendar"
                            :href="`/admin/trainings/${training.id}/reschedule`"
                        >
                            Reschedule This Run
                        </AppButton>
                    </div>
                </div>

                <dl
                    class="grid grid-cols-2 gap-x-6 gap-y-5 border-t border-csc-line px-5 py-5 sm:grid-cols-3 sm:px-6 lg:flex lg:justify-between"
                >
                    <div class="col-span-2 flex flex-col-reverse justify-end sm:col-span-3 lg:w-64">
                        <dt class="text-xs text-csc-ink-subtle">Holding a slot</dt>
                        <dd>
                            <p class="text-2xl font-bold text-csc-blue">
                                {{ summary.active }}
                                <span v-if="seatShare !== null" class="text-sm font-medium text-csc-ink-subtle">
                                    of {{ training.capacity }} seats
                                </span>
                            </p>
                            <div
                                v-if="seatShare !== null"
                                class="my-1.5 h-1.5 overflow-hidden rounded-full bg-csc-blue-tint"
                                aria-hidden="true"
                            >
                                <div class="h-full rounded-full bg-csc-blue" :style="{ width: `${seatShare}%` }" />
                            </div>
                        </dd>
                    </div>
                    <div v-for="figure in figures" :key="figure.label" class="flex flex-col-reverse justify-end">
                        <dt class="text-xs text-csc-ink-subtle">{{ figure.label }}</dt>
                        <dd
                            class="text-2xl font-bold"
                            :class="figure.work && figure.value ? 'text-warning' : 'text-csc-blue'"
                        >
                            {{ figure.value }}
                        </dd>
                    </div>
                </dl>
            </section>

            <RosterInviteLink v-if="inviteUrl" :training="training" :url="inviteUrl" />

            <AppTabs
                v-model="tab"
                :tabs="tabs"
                variant="underline"
                aria-label="Roster sections"
                class="mb-5! print:hidden"
            />

            <AppAlert
                v-if="tab === 'participants' && awaitingCertificates && can.manage_roster"
                tone="info"
                title="Certificates ready to issue"
                class="print:hidden"
            >
                <p>
                    {{ awaitingCertificates }} completed participant(s) have no certificate yet.
                </p>
                <AppButton class="mt-3" size="sm" icon="certificate" @click="chooseCertificate()">Issue All Certificates</AppButton>
            </AppAlert>

            <!-- Catering needs this as a list, not buried per-row -->
            <AppAlert
                v-if="tab === 'participants' && restrictions.length"
                tone="warning"
                title="Food restrictions for catering"
                class="print:hidden"
            >
                <ul class="mt-1 grid gap-x-6 gap-y-1 sm:grid-cols-2 xl:grid-cols-3">
                    <li v-for="item in restrictions" :key="item.id">
                        <span class="font-medium">{{ item.name }}</span> — {{ item.food_restrictions }}
                    </li>
                </ul>
            </AppAlert>

            <!--
                A door to scan people in belongs with the day it is scanning
                for, so the station sits at the top of Attendance rather than
                four screens below a roster nobody scrolled that far down.
            -->
            <RosterScanStations v-if="tab === 'attendance'" :training="training" :scan-links="scanLinks" />

            <!--
                The same argument at the other end of a session: the poster
                people scan on their way out heads the Evaluations tab.
                Withheld entirely from roles that cannot cut a code — the prop
                arrives null for them rather than the card rendering disabled
                controls.
            -->
            <RosterEvaluationCodes
                v-if="tab === 'evaluations' && evaluationCodes"
                :training="training"
                :codes="evaluationCodes"
            />

            <AppCard
                v-if="tab !== 'offices' && !(tab === 'evaluations' && !training.collects_evaluations)"
                :title="rosterCardTitle"
                :subtitle="rosterCardSubtitle"
                :padded="rosterTotal > 0"
                class="print:hidden"
            >
                <AppEmptyState
                    v-if="!rosterTotal"
                    title="No one has registered yet"
                    description="Registrations will appear here as participants sign up."
                    icon="users"
                />

                <template v-else>
                <!--
                    Find and filter, both server-side. The roster used to ship
                    whole and narrow in the browser, which was fast until a run
                    had six hundred people on it and every load carried all of
                    them. The controls stay live while a query is out; only the
                    results dim — see filteringClass on the region below.
                -->
                <div class="space-y-4 pb-5">
                    <AppInput
                        v-model="query"
                        label=""
                        type="search"
                        :placeholder="`Find ${rosterTotal} participant(s) by name, email or agency…`"
                        aria-label="Find participants"
                        class="lg:max-w-xl"
                    />

                    <!--
                        Every strip says what it filters, in one column of its
                        own so the chips line up. Without the word in front,
                        five bare statuses on the Evaluations tab read as the
                        state of the *form* rather than of the registration.
                    -->
                    <div class="grid gap-x-4 gap-y-2 sm:grid-cols-[6rem_minmax(0,1fr)] sm:gap-y-3 sm:[&>span]:pt-1.5">
                        <template v-if="tab !== 'evaluations'">
                            <span class="text-sm font-medium text-csc-ink-subtle">Status</span>
                            <div class="flex flex-wrap gap-2">
                                <AppFilterChips
                                    v-model="statusFilter"
                                    :options="counted(statusChips, statusCounts)"
                                    size="sm"
                                    aria-label="Filter by status"
                                />
                                <button
                                    v-if="tab === 'attendance' && todayDay !== null"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    :class="
                                        onlyNotCheckedInToday
                                            ? 'bg-warning text-white shadow-sm'
                                            : 'bg-warning-soft text-warning ring-1 ring-warning/25 hover:ring-warning/60'
                                    "
                                    :aria-pressed="onlyNotCheckedInToday"
                                    @click="onlyNotCheckedInToday = !onlyNotCheckedInToday"
                                >
                                    Not checked in today
                                    <span class="text-xs font-semibold">{{ notCheckedInCount }}</span>
                                </button>
                            </div>
                        </template>

                        <!--
                            The Evaluations tab's own vocabulary. A form has been
                            submitted or it has not; nothing here is awaiting
                            anyone's approval, and nothing here is about money.
                        -->
                        <template v-else>
                            <span class="text-sm font-medium text-csc-ink-subtle">Evaluation</span>
                            <AppFilterChips
                                v-model="evalFilter"
                                :options="counted(evaluationChips, evaluationCounts)"
                                size="sm"
                                aria-label="Filter by evaluation"
                            />
                        </template>

                        <!--
                            Which day the attendance column is editing. A
                            one-day course has no choice to make.
                        -->
                        <template v-if="tab === 'attendance' && training.days.length > 1">
                            <span class="text-sm font-medium text-csc-ink-subtle">Marking</span>
                            <AppFilterChips
                                :model-value="String(activeDay)"
                                :options="dayChips"
                                size="sm"
                                aria-label="Day being marked"
                                @update:model-value="activeDay = Number($event)"
                            />
                        </template>

                        <template v-if="shows.document">
                            <span class="text-sm font-medium text-csc-ink-subtle">Document</span>
                            <AppFilterChips
                                v-model="docFilter"
                                :options="counted(supervisoryDocumentStatuses, docStatusCounts)"
                                size="sm"
                                aria-label="Filter by supporting document"
                            />
                        </template>

                    </div>
                </div>

                <AppEmptyState
                    v-if="registrations.data.length === 0"
                    title="No participants match"
                    :description="
                        hasActiveFilters
                            ? 'Try another search, or clear the filters to see the full roster.'
                            : 'The roster is empty.'
                    "
                    icon="users"
                    class="pt-6"
                >
                    <template v-if="hasActiveFilters" #action>
                        <AppButton size="sm" variant="ghost" @click="clearFilters">Clear filters</AppButton>
                    </template>
                </AppEmptyState>

                <template v-if="registrations.data.length > 0">
                <!--
                    The bulk bar sticks to the bottom of the viewport rather
                    than the top of the table: on a long roster the selection is
                    made while scrolled well past any header.

                    Below md it has to clear the mobile tab bar, which is fixed
                    to the bottom at 3.5rem plus the safe-area inset; at md that
                    bar is gone and this one can sit flush.
                -->
                <div
                    v-if="shows.select && selected.size"
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) -mx-5 flex flex-wrap items-center gap-3 border-t border-csc-line bg-white/95 px-5 py-3 backdrop-blur sm:-mx-6 sm:px-6 md:bottom-0 print:hidden"
                >
                    <p class="text-sm font-medium text-csc-ink" role="status">
                        {{ selected.size }} selected
                    </p>

                    <button
                        type="button"
                        class="rounded text-xs font-medium text-csc-ink-subtle underline hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                        @click="selected = new Set()"
                    >
                        Clear
                    </button>

                    <div class="ml-auto flex flex-wrap gap-2">
                        <AppButton
                            v-if="selectedApprovable"
                            size="sm"
                            variant="ghost"
                            :loading="applying"
                            @click="applyBulk('approved')"
                        >
                            Approve {{ selectedApprovable }}
                        </AppButton>
                        <AppButton
                            v-if="selectedPending"
                            size="sm"
                            variant="ghost"
                            :loading="applying"
                            @click="applyBulk('waitlisted')"
                        >
                            Waitlist {{ selectedPending }}
                        </AppButton>
                        <AppButton
                            v-if="selectedPending"
                            size="sm"
                            variant="ghost"
                            :loading="applying"
                            @click="applyBulk('rejected')"
                        >
                            Reject {{ selectedPending }}
                        </AppButton>
                        <AppButton
                            v-if="selectedApproved"
                            size="sm"
                            :loading="applying"
                            @click="applyBulk('completed')"
                        >
                            Mark {{ selectedApproved }} Complete
                        </AppButton>
                        <AppButton
                            v-if="can.manage_roster && transferTargets.length"
                            size="sm"
                            variant="ghost"
                            icon="calendar"
                            @click="startTransfer"
                        >
                            Move to Another Training
                        </AppButton>
                        <!--
                            One receipt for the group — an agency's LDDAP, or
                            one OR for a delegation. Counts only the rows that
                            still owe, so the number is what will be recorded.
                        -->
                        <AppButton
                            v-if="selectedPayable.length"
                            size="sm"
                            icon="card"
                            @click="startGroupPayment"
                        >
                            Record Payment for {{ selectedPayable.length }}
                        </AppButton>
                    </div>
                </div>

                <div
                    class="-mx-5 overflow-x-auto sm:-mx-6 print:hidden"
                    :class="[layout.table, filteringClass(filtering)]"
                    :aria-busy="filtering"
                >
                    <!--
                        Cells break long words and align to the top, so the
                        table always fits its card: a wide agency used to push
                        the decisions off the right-hand edge.
                    -->
                    <table
                        class="data-table w-full text-left text-sm [&_:where(th,td)]:px-4 [&_td]:py-4 [&_td]:align-top [&_td]:wrap-anywhere"
                    >
                        <thead class="border-y border-csc-line bg-csc-blue-tint/60 text-xs uppercase">
                            <tr>
                                <th v-if="shows.select" scope="col" class="w-10 py-3">
                                    <input
                                        type="checkbox"
                                        class="size-4 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        :checked="allSelected"
                                        :indeterminate="selected.size > 0 && !allSelected"
                                        :disabled="!visibleSelectable.length"
                                        :aria-label="allSelected ? 'Clear selection' : 'Select all actionable participants'"
                                        @change="toggleAll"
                                    />
                                </th>
                                <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        @click="toggleSort('name')"
                                    >
                                        Participant{{ sortIndicator('name') }}
                                    </button>
                                </th>
                                <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        @click="toggleSort('organization')"
                                    >
                                        Agency{{ sortIndicator('organization') }}
                                    </button>
                                    <span aria-hidden="true"> / </span>
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        @click="toggleSort('field_office')"
                                    >
                                        Field Office{{ sortIndicator('field_office') }}
                                    </button>
                                </th>
                                <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        @click="toggleSort('status')"
                                    >
                                        Status{{ sortIndicator('status') }}
                                    </button>
                                    <template v-if="shows.document">
                                        <span aria-hidden="true"> / </span>
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                            @click="toggleSort('supervisory_document.status_label')"
                                        >
                                            Document{{ sortIndicator('supervisory_document.status_label') }}
                                        </button>
                                    </template>
                                </th>
                                <th v-if="shows.attendance" scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                    Attendance
                                    <span
                                        v-if="training.days.length > 1"
                                        class="ml-1 font-normal text-csc-ink-subtle normal-case"
                                    >
                                        · {{ activeDayLabel }}
                                    </span>
                                </th>
                                <!--
                                    Only where there is a panel to evaluate. A
                                    run with no experts assigned has nothing to
                                    chase, and a column of dashes reads as a
                                    fault rather than as "not applicable".
                                -->
                                <th
                                    v-if="shows.evaluation"
                                    scope="col"
                                    class="py-3 font-semibold text-csc-ink-muted"
                                >
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-0.5 uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        @click="toggleSort('evaluation.submitted')"
                                    >
                                        Evaluation{{ sortIndicator('evaluation.submitted') }}
                                    </button>
                                </th>
                                <th
                                    v-if="shows.actions"
                                    scope="col"
                                    class="py-3 text-right font-semibold text-csc-ink-muted"
                                >
                                    Action
                                </th>
                            </tr>
                        </thead>
                        <!--
                             A decision that moves a participant out of the current
                             status filter takes the row off the list, and the whole
                             point of the undo window is that this was a thing that
                             just happened and can still be caught. A row that simply
                             blinks out of existence does not read that way; one that
                             fades and slides does, and it lands in the same beat as
                             the Undo toast. Rows that stay are keyed by id, so
                             nothing animates on an ordinary re-sort or re-filter
                             beyond closing the gap the departed row left.
                        -->
                        <TransitionGroup tag="tbody" name="roster-row" class="divide-y divide-csc-line">
                            <tr
                                v-for="registration in registrations.data"
                                :key="registration.id"
                                :class="isSelected(registration.id) ? 'bg-csc-blue-tint/50' : ''"
                            >
                                <td v-if="shows.select" class="w-10">
                                    <input
                                        v-if="isSelectableRow(registration)"
                                        type="checkbox"
                                        class="size-4 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        :checked="isSelected(registration.id)"
                                        :aria-label="`Select ${registration.name}`"
                                        @change="toggle(registration.id)"
                                    />
                                </td>
                                <td>
                                    <p class="font-medium text-csc-ink">{{ registration.name }}</p>
                                    <!-- An address too long for the column breaks at its @, not mid-word. -->
                                    <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                        {{ registration.email.split('@')[0] }}<wbr />@{{ registration.email.split('@')[1] }}
                                    </p>
                                </td>
                                <td class="text-csc-ink-muted">
                                    {{ registration.organization ?? '—' }}
                                    <p v-if="registration.position" class="mt-0.5 text-xs text-csc-ink-subtle">
                                        {{ registration.position }}
                                    </p>
                                    <p v-if="registration.field_office" class="mt-1 text-xs text-csc-ink-subtle">
                                        {{ registration.field_office }}
                                    </p>
                                </td>
                                <td>
                                    <div class="flex flex-wrap gap-1">
                                        <AppBadge v-bind="registration.badge" />
                                        <AppBadge v-if="finishedToo(registration)" status="completed" />
                                    </div>
                                    <p v-if="showsWaiver(registration)" class="mt-1.5 text-xs text-csc-ink-muted">
                                        CSC employee, no fee to pay
                                    </p>
                                    <RosterPayment
                                        v-if="showsFee(registration)"
                                        class="mt-1.5"
                                        :registration="registration"
                                        layout="row"
                                        :can-act="can.record_payment"
                                        :can-update="statusOptions(registration).length > 0"
                                        @update="updating = $event"
                                        @history="openHistory"
                                    />
                                    <p
                                        v-if="registration.certificate_number"
                                        class="mt-1 font-mono text-2xs text-csc-ink-subtle"
                                    >
                                        <span class="sr-only">Certificate </span>{{ registration.certificate_number }}
                                    </p>
                                    <p
                                        v-if="registration.review_remarks"
                                        class="mt-1 max-w-48 text-xs text-csc-ink-subtle"
                                    >
                                        {{ registration.review_remarks }}
                                    </p>
                                    <div v-if="shows.document && registration.supervisory_document" class="mt-3">
                                        <RosterDocument
                                            :document="registration.supervisory_document"
                                            :name="registration.name"
                                            layout="row"
                                            @decide="(decision) => decideDocument(registration, decision)"
                                        />
                                    </div>
                                </td>
                                <td v-if="shows.attendance" class="w-80">
                                    <RosterAttendance
                                        :registration="registration"
                                        :day="activeDay"
                                        :day-label="activeDayLabel"
                                        :choices="attendanceChoices"
                                        :duration-days="training.duration_days"
                                        :markable="isMarkable(registration)"
                                        @set="setAttendance"
                                        @correct="correcting = $event"
                                    />
                                </td>
                                <td v-if="shows.evaluation">
                                    <RosterEvaluation :evaluation="registration.evaluation" layout="row" />
                                </td>
                                <td v-if="shows.actions" class="w-48">
                                    <RosterActions
                                        :registration="registration"
                                        layout="row"
                                        :can-manage="can.manage_roster"
                                        :cancellable="isCancellable(registration) && !hasFeeStatus(registration)"
                                        @decide="decide"
                                        @complete="markComplete"
                                        @issue="chooseCertificate"
                                        @cancel="cancelRegistration"
                                    />
                                </td>
                            </tr>
                        </TransitionGroup>
                    </table>
                </div>

                <!--
                    Mobile: the same participants as stacked cards — and the
                    word "same" is load-bearing. Both layouts render the shared
                    Roster* components, so an action added to one is an action
                    in both. They had already drifted apart once.
                -->
                <div class="mb-3 flex items-end justify-between gap-4 print:hidden" :class="layout.cards">
                    <label
                        v-if="shows.select && visibleSelectable.length"
                        class="flex items-center gap-2 py-2.5 text-sm text-csc-ink"
                    >
                        <input
                            type="checkbox"
                            class="size-4 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            :checked="allSelected"
                            :indeterminate="selected.size > 0 && !allSelected"
                            @change="toggleAll"
                        />
                        Select all
                    </label>
                    <AppSelect
                        v-model="cardSort"
                        label=""
                        :options="cardSorts"
                        placeholder="Sort by…"
                        aria-label="Sort participants"
                        class="ml-auto w-44"
                    />
                </div>
                <TransitionGroup
                    tag="ul"
                    name="roster-row"
                    class="grid gap-3 lg:grid-cols-2 print:hidden"
                    :class="[layout.cards, filteringClass(filtering)]"
                    :aria-busy="filtering"
                >
                    <li
                        v-for="registration in registrations.data"
                        :key="registration.id"
                        class="rounded-xl border border-csc-line bg-white p-4"
                        :class="isSelected(registration.id) ? 'border-csc-blue/50 bg-csc-blue-tint/30' : ''"
                    >
                        <div class="flex items-start gap-3">
                            <input
                                v-if="shows.select && isSelectableRow(registration)"
                                type="checkbox"
                                class="mt-0.5 size-4 rounded border-csc-line text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                :checked="isSelected(registration.id)"
                                :aria-label="`Select ${registration.name}`"
                                @change="toggle(registration.id)"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-start justify-between gap-2">
                                    <p class="text-sm font-semibold text-csc-ink">{{ registration.name }}</p>
                                    <div class="flex flex-wrap justify-end gap-1">
                                        <AppBadge v-bind="registration.badge" />
                                        <AppBadge v-if="finishedToo(registration)" status="completed" />
                                    </div>
                                </div>
                                <p v-if="showsWaiver(registration)" class="mt-0.5 text-xs text-csc-ink-muted">
                                    CSC employee, no fee to pay
                                </p>
                                <p class="mt-0.5 text-xs text-csc-ink-subtle">{{ registration.email }}</p>
                                <p class="mt-1 text-xs text-csc-ink-muted">
                                    {{ registration.organization ?? '—' }}
                                    <template v-if="registration.position"> · {{ registration.position }}</template>
                                </p>
                                <p v-if="registration.field_office" class="text-xs text-csc-ink-subtle">
                                    {{ registration.field_office }}
                                </p>

                                <p
                                    v-if="registration.certificate_number"
                                    class="mt-1 font-mono text-2xs text-csc-ink-subtle"
                                >
                                    <span class="sr-only">Certificate </span>{{ registration.certificate_number }}
                                </p>

                                <div v-if="shows.document && registration.supervisory_document" class="mt-2">
                                    <RosterDocument
                                        :document="registration.supervisory_document"
                                        :name="registration.name"
                                        layout="card"
                                        @decide="(decision) => decideDocument(registration, decision)"
                                    />
                                </div>

                                <p v-if="registration.review_remarks" class="mt-1 text-xs text-csc-ink-subtle">
                                    {{ registration.review_remarks }}
                                </p>

                                <div v-if="shows.evaluation" class="mt-2">
                                    <RosterEvaluation :evaluation="registration.evaluation" layout="card" />
                                </div>
                            </div>
                        </div>

                        <div v-if="showsFee(registration)" class="mt-3 border-t border-csc-line pt-3">
                            <RosterPayment
                                :registration="registration"
                                layout="card"
                                :can-act="can.record_payment"
                                :can-update="statusOptions(registration).length > 0"
                                @update="updating = $event"
                                @history="openHistory"
                            />
                        </div>

                        <div v-if="shows.attendance && isMarkable(registration)" class="mt-3 border-t border-csc-line pt-3">
                            <p class="mb-1.5 text-xs font-medium text-csc-ink-subtle">
                                Attendance · {{ activeDayLabel }}
                            </p>
                            <RosterAttendance
                                :registration="registration"
                                :day="activeDay"
                                :day-label="activeDayLabel"
                                :choices="attendanceChoices"
                                :duration-days="training.duration_days"
                                markable
                                @set="setAttendance"
                                @correct="correcting = $event"
                            />
                        </div>

                        <div v-if="shows.actions" class="mt-3 border-t border-csc-line pt-3">
                            <RosterActions
                                :registration="registration"
                                layout="card"
                                :can-manage="can.manage_roster"
                                :cancellable="isCancellable(registration) && !hasFeeStatus(registration)"
                                @decide="decide"
                                @complete="markComplete"
                                @issue="chooseCertificate"
                                @cancel="cancelRegistration"
                            />
                        </div>
                    </li>
                </TransitionGroup>

                <!--
                    Below both layouts, so it reads as the end of one list
                    rather than the end of each. preserve-scroll keeps the
                    operator where they were: the control is at the bottom of a
                    long table and jumping to the top to read the next page is
                    a scroll back down every time.
                -->
                <AppPagination
                    :pagination="registrations"
                    label="participants"
                    preserve-scroll
                    class="mt-4 print:hidden"
                />
                </template>
                </template>
            </AppCard>

            <!--
                What this run earned. Every figure is summed from the payment
                rows, each of which froze its own gross and discount when it was
                taken — so repricing the course later cannot restate what was
                collected.
            -->
            <AppCard
                v-if="tab === 'participants' && training.payment_required && can.record_payment"
                title="Revenue"
                subtitle="Verified payments only. A pending upload is a claim, not money."
                collapsible
                remember-as="roster.revenue"
                class="print:hidden"
            >
                <template #action>
                    <AppButton
                        :href="revenueExportUrl"
                        external
                        size="sm"
                        variant="ghost"
                        icon="download"
                        :loading="downloading === revenueExportUrl"
                        @click.prevent="start(revenueExportUrl)"
                    >
                        Export
                    </AppButton>
                </template>

                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <div>
                        <p class="text-xs text-csc-ink-subtle">Assessed</p>
                        <p class="mt-0.5 text-lg font-semibold text-csc-ink">₱{{ money(revenue.gross ?? 0) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-csc-ink-subtle">PRIME-HRM Discount</p>
                        <p class="mt-0.5 text-lg font-semibold text-warning">
                            − ₱{{ money(revenue.discount ?? 0) }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-csc-ink-subtle">Collected</p>
                        <p class="mt-0.5 text-lg font-semibold text-csc-blue">
                            ₱{{ money(revenue.collected ?? 0) }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-csc-ink-subtle">On Promissory Note</p>
                        <p class="mt-0.5 text-lg font-semibold text-csc-ink-muted">
                            ₱{{ money(revenue.promissory ?? 0) }}
                        </p>
                        <p v-if="revenue.promissory_count" class="text-2xs text-csc-ink-subtle">
                            {{ revenue.promissory_count }} outstanding
                        </p>
                    </div>
                </div>

                <!-- Which participants, by name — the question the office asks. -->
                <div v-if="revenue.discounted?.length" class="mt-5 border-t border-csc-line pt-4">
                    <p class="text-xs font-semibold text-csc-ink">
                        PRIME-HRM discount granted to {{ revenue.discounted_count }} participant(s)
                    </p>
                    <div class="mt-2 overflow-x-auto">
                        <table class="data-table w-full text-left text-sm">
                            <thead class="border-b border-csc-line text-xs uppercase">
                                <tr>
                                    <th scope="col" class="py-2 pr-4 font-semibold text-csc-ink-muted">Participant</th>
                                    <th scope="col" class="py-2 pr-4 font-semibold text-csc-ink-muted">OR No.</th>
                                    <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                        Full Fee
                                    </th>
                                    <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                        Discount
                                    </th>
                                    <th scope="col" class="py-2 text-right font-semibold text-csc-ink-muted">Paid</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-csc-line">
                                <tr v-for="row in revenue.discounted" :key="row.id">
                                    <td class="py-2.5 pr-4 text-csc-ink-muted">{{ row.participant }}</td>
                                    <td class="py-2.5 pr-4 font-mono text-xs text-csc-ink-subtle">
                                        {{ row.or_number ?? '—' }}
                                    </td>
                                    <td class="py-2.5 pr-4 text-right text-csc-ink-muted">₱{{ money(row.gross) }}</td>
                                    <td class="py-2.5 pr-4 text-right font-medium text-warning">
                                        − ₱{{ money(row.discount) }}
                                    </td>
                                    <td class="py-2.5 text-right font-medium text-csc-ink">₱{{ money(row.net) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </AppCard>

            <!--
                Who is coming, by field office, and what each still owes. The
                office that recruited a participant is the one HRD chases for an
                outstanding fee, so the split is what makes chasing possible.
            -->
            <!--
                Its own tab, because it answers a different question from the
                roster: not "who is coming" but "which office do we chase". It
                opens expanded — a tab someone deliberately clicked has nothing
                left to fold away.
            -->
            <AppCard
                v-if="tab === 'offices' && officeBreakdown.length > 1"
                title="By Field Office"
                subtitle="Participants counts everyone still holding a place; withdrawals have their own column. The office that recruited a participant is the one HRD chases for a fee still owing."
                class="print:hidden"
            >
                <div class="overflow-x-auto">
                    <table class="data-table w-full text-left text-sm">
                        <thead class="border-b border-csc-line text-xs uppercase">
                            <tr>
                                <th scope="col" class="py-2 pr-4 font-semibold text-csc-ink-muted">Field Office</th>
                                <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                    Participants
                                </th>
                                <!-- Where the office's own work is: a decision
                                     nobody has taken, and the places it gave
                                     back. -->
                                <th
                                    v-if="!training.payment_required"
                                    scope="col"
                                    class="py-2 pr-4 text-right font-semibold text-csc-ink-muted"
                                >
                                    Pending
                                </th>
                                <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                    Cancelled
                                </th>
                                <!-- No fee to have paid. Without this column the
                                     whole office read as Paid on a free run,
                                     which is a bill it was never sent. -->
                                <th
                                    v-if="!training.payment_required"
                                    scope="col"
                                    class="py-2 pr-4 text-right font-semibold text-csc-ink-muted"
                                >
                                    Free
                                </th>
                                <template v-else>
                                    <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                        Paid
                                    </th>
                                    <!-- Money promised but not received. Kept as
                                         its own column, as v1 had it: folded into
                                         Paid it reads as an office that owes
                                         nothing. -->
                                    <th scope="col" class="py-2 pr-4 text-right font-semibold text-csc-ink-muted">
                                        On Note
                                    </th>
                                    <!-- Was "Outstanding", which in this office
                                         also means a pending request. This column
                                         has only ever been about money. -->
                                    <th scope="col" class="py-2 text-right font-semibold text-csc-ink-muted">
                                        Pending
                                    </th>
                                </template>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-csc-line">
                            <tr v-for="office in officeBreakdown" :key="office.label">
                                <td class="py-2.5 pr-4 text-csc-ink-muted">{{ office.label }}</td>
                                <td class="py-2.5 pr-4 text-right font-medium text-csc-ink">{{ office.count }}</td>
                                <td
                                    v-if="!training.payment_required"
                                    class="py-2.5 pr-4 text-right font-medium"
                                    :class="office.pending ? 'text-warning' : 'text-csc-ink-subtle'"
                                >
                                    {{ office.pending }}
                                </td>
                                <td
                                    class="py-2.5 pr-4 text-right font-medium"
                                    :class="office.cancelled ? 'text-danger' : 'text-csc-ink-subtle'"
                                >
                                    {{ office.cancelled }}
                                </td>
                                <td
                                    v-if="!training.payment_required"
                                    class="py-2.5 pr-4 text-right text-csc-ink-muted"
                                >
                                    {{ office.free }}
                                </td>
                                <template v-else>
                                    <td class="py-2.5 pr-4 text-right text-csc-ink-muted">{{ office.settled }}</td>
                                    <td
                                        class="py-2.5 pr-4 text-right font-medium"
                                        :class="office.promissory ? 'text-info' : 'text-csc-ink-subtle'"
                                    >
                                        {{ office.promissory }}
                                    </td>
                                    <td
                                        class="py-2.5 text-right font-medium"
                                        :class="office.unpaid ? 'text-warning' : 'text-csc-ink-subtle'"
                                    >
                                        {{ office.unpaid }}
                                    </td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </AppCard>

            <!--
                The printed attendance sheet. Everything interactive above is
                print:hidden; this section only exists in the @media print
                rendering and reflects the filters currently applied.

                Its rows are `printRows`, not the page: the sheet is the whole
                filtered roster, and the screen is twenty-five of it. The prop
                is absent until Print fetches it, so this renders as an empty
                table on a page nobody is printing — which is what it should be.
            -->
            <section class="hidden print:block">
                <!-- A div: app.css hides every <header> in print, and took this title with it. -->
                <div class="mb-6 text-center">
                    <p class="text-sm font-semibold">
                        Republic of the Philippines · Civil Service Commission · Regional Office
                    </p>
                    <h1 class="mt-2 text-xl font-bold">{{ training.title }}</h1>
                    <p class="mt-1 text-sm">
                        {{ trainingDateRange }} · {{ training.venue }} · {{ training.status_label }}
                    </p>
                </div>

                <table class="w-full border-collapse text-xs">
                    <thead>
                        <tr>
                            <th scope="col" class="border border-black px-2 py-1.5 text-left font-semibold">#</th>
                            <th scope="col" class="border border-black px-2 py-1.5 text-left font-semibold">Participant</th>
                            <th scope="col" class="border border-black px-2 py-1.5 text-left font-semibold">Agency</th>
                            <th scope="col" class="border border-black px-2 py-1.5 text-left font-semibold">Field Office</th>
                            <th
                                v-for="day in training.days"
                                :key="day.day"
                                scope="col"
                                class="border border-black px-2 py-1.5 text-center font-semibold"
                            >
                                {{ day.label }}
                            </th>
                            <th scope="col" class="border border-black px-2 py-1.5 text-left font-semibold">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(registration, index) in printRows ?? []" :key="registration.id">
                            <td class="border border-black px-2 py-1.5">{{ index + 1 }}</td>
                            <td class="border border-black px-2 py-1.5">{{ registration.name }}</td>
                            <td class="border border-black px-2 py-1.5">{{ registration.organization ?? '—' }}</td>
                            <td class="border border-black px-2 py-1.5">{{ registration.field_office ?? '—' }}</td>
                            <td
                                v-for="day in training.days"
                                :key="day.day"
                                class="border border-black px-2 py-1.5 text-center"
                            >
                                {{ registration.attendance[day.day] ?? '—' }}
                            </td>
                            <td class="border border-black px-2 py-1.5">{{ registration.status_label }}</td>
                        </tr>
                    </tbody>
                </table>

                <p class="mt-4 text-right text-[10px]">Printed {{ printedAt }}</p>
            </section>
        </div>

        <AppPromptModal
            :open="prompt !== null"
            :title="prompt?.title ?? ''"
            :description="prompt?.description"
            :label="prompt?.label"
            :hint="prompt?.hint"
            :confirm-label="prompt?.confirmLabel"
            :min-length="prompt?.minLength ?? 1"
            :processing="promptBusy"
            @confirm="confirmPrompt"
            @close="closePrompt"
        />

        <AppModal
            :open="transferring"
            title="Move to another training"
            :subtitle="`${selected.size} participant(s) selected. Their registration date, attendance and any payment move with them.`"
            @close="transferring = false"
        >
            <form class="space-y-4" @submit.prevent="submitTransfer">
                <AppSelect
                    v-model="transferForm.target_training_id"
                    label="Move to"
                    :options="transferTargets"
                    placeholder="Choose a training"
                    :error="transferForm.errors.target_training_id"
                    required
                />

                <AppTextarea
                    v-model="transferForm.reason"
                    label="Why are they being moved?"
                    hint="Shown to every participant in the notification they receive."
                    :error="transferForm.errors.reason"
                    required
                />

                <p v-if="transferForm.errors.ids" class="text-xs font-medium text-danger">
                    {{ transferForm.errors.ids }}
                </p>
                <p v-if="transferForm.errors.transfer" class="text-xs font-medium text-danger">
                    {{ transferForm.errors.transfer }}
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="transferring = false">Cancel</AppButton>
                    <AppButton type="submit" :loading="transferForm.processing">
                        Move {{ selected.size }} Participant(s)
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!--
            The full day-by-day grid for one participant. This is the axis the
            column used to be laid out on — one person, every day — kept for the
            case it actually serves: correcting a day that has already passed.
        -->
        <AppModal
            :open="correctingRow !== null"
            title="Attendance across every day"
            :subtitle="
                correctingRow
                    ? `${correctingRow.name} — ${correctingRow.credited_days} of ${training.duration_days} days credited.`
                    : ''
            "
            @close="correcting = null"
        >
            <ul v-if="correctingRow" class="divide-y divide-csc-line">
                <li
                    v-for="day in training.days"
                    :key="day.day"
                    class="flex flex-wrap items-center justify-between gap-3 py-3"
                >
                    <div>
                        <p class="text-sm font-medium text-csc-ink">
                            Day {{ day.day }}
                            <span class="ml-1 text-xs font-normal text-csc-ink-subtle">{{ day.label }}</span>
                        </p>
                        <p v-if="day.is_today" class="text-2xs font-semibold text-csc-blue uppercase">Today</p>
                    </div>

                    <RosterAttendance
                        :registration="correctingRow"
                        :day="day.day"
                        :day-label="day.label"
                        :choices="attendanceChoices"
                        :duration-days="1"
                        markable
                        class="w-full sm:w-72"
                        @set="setAttendance"
                    />
                </li>
            </ul>

            <template #footer>
                <AppButton size="sm" variant="ghost" @click="correcting = null">Done</AppButton>
            </template>
        </AppModal>

        <AppModal
            :open="paying !== null"
            title="Record a payment"
            :subtitle="
                paying
                    ? `Money taken over the counter from ${paying.name}. This is verified on entry — there is nothing further to review.`
                    : ''
            "
            @close="paying = null"
        >
            <form class="space-y-4" @submit.prevent="submitPayment">
                <!--
                    The PRIME-HRM incentive. Ticking it hands the arithmetic to
                    the server; the breakdown below is a preview of what will be
                    recorded, not the figure that gets posted.
                -->
                <div class="rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3">
                    <label class="flex items-start gap-3 text-sm text-csc-ink">
                        <input
                            v-model="paymentForm.prime_hrm_discount"
                            type="checkbox"
                            class="mt-0.5 size-4 shrink-0 rounded border-csc-line accent-csc-blue"
                        />
                        <span class="leading-relaxed">
                            PRIME-HRM 20% discount — the participant's agency is accredited and the
                            incentive applies to this fee.
                        </span>
                    </label>

                    <dl
                        v-if="paymentForm.prime_hrm_discount"
                        class="mt-3 space-y-1 border-t border-csc-line pt-3 text-xs"
                    >
                        <div class="flex justify-between">
                            <dt class="text-csc-ink-subtle">Full fee</dt>
                            <dd class="font-medium text-csc-ink">₱{{ money(primeHrm.gross) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-csc-ink-subtle">Discount (20%)</dt>
                            <dd class="font-medium text-warning">− ₱{{ money(primeHrm.discount) }}</dd>
                        </div>
                        <div class="flex justify-between border-t border-csc-line pt-1">
                            <dt class="font-medium text-csc-ink">Payable</dt>
                            <dd class="font-semibold text-csc-blue">₱{{ money(primeHrm.net) }}</dd>
                        </div>
                    </dl>

                    <p v-if="paymentForm.errors.prime_hrm_discount" class="mt-2 text-xs font-medium text-danger">
                        {{ paymentForm.errors.prime_hrm_discount }}
                    </p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="paymentForm.amount"
                        label="Amount"
                        type="number"
                        step="0.01"
                        min="0.01"
                        :readonly="paymentForm.prime_hrm_discount"
                        :hint="paymentForm.prime_hrm_discount ? 'Set by the discount.' : null"
                        :error="paymentForm.errors.amount"
                        required
                    />
                    <AppSelect
                        v-model="paymentForm.payment_method"
                        label="Payment Method"
                        :options="paymentMethods"
                        :error="paymentForm.errors.payment_method"
                        required
                    />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="paymentForm.payment_date"
                        label="Date Received"
                        type="date"
                        :error="paymentForm.errors.payment_date"
                        required
                    />
                    <!--
                        Optional: the OR beside it is this counter's receipt.
                        The transfer or cheque number is finance's cross-
                        reference and is often still on paper held by the
                        agency, so it is recorded when the officer has it.
                    -->
                    <AppInput
                        v-if="methodCollectsReference"
                        v-model="paymentForm.reference_number"
                        label="Reference Number (optional)"
                        hint="The transfer or cheque number, if you have it."
                        :error="paymentForm.errors.reference_number"
                    />
                </div>

                <!--
                    A promissory note has no receipt, because no money arrived.
                    Hiding the OR block rather than disabling it keeps the form
                    honest about what is being recorded.
                -->
                <div v-if="methodIsSettlement" class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="paymentForm.or_number"
                        label="OR Number"
                        hint="What finance reconciles on."
                        :error="paymentForm.errors.or_number"
                        required
                    />
                    <AppInput
                        v-model="paymentForm.or_date"
                        label="OR Date"
                        type="date"
                        :error="paymentForm.errors.or_date"
                        required
                    />
                </div>

                <AppSelect
                    v-if="methodIsSettlement"
                    v-model="paymentForm.collecting_officer_id"
                    label="Collecting Officer"
                    :options="collectingOfficers"
                    placeholder="You — the officer recording this"
                    hint="Only change this when entering money another office collected."
                    :error="paymentForm.errors.collecting_officer_id"
                />

                <AppTextarea
                    v-model="paymentForm.remarks"
                    label="Remarks"
                    :rows="2"
                    hint="Optional. Kept on the payment record."
                    :error="paymentForm.errors.remarks"
                />

                <p v-if="paymentForm.errors.payment" class="text-xs font-medium text-danger">
                    {{ paymentForm.errors.payment }}
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="paying = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="paymentForm.processing">Record Payment</AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="overriding !== null"
            title="Change payment status"
            :subtitle="overriding ? `${overriding.name}, currently ${overriding.payment.state_label}` : ''"
            @close="overriding = null"
        >
            <form class="space-y-4" @submit.prevent="submitOverride">
                <AppAlert v-if="overriding?.payment.or_number" tone="warning">
                    OR {{ overriding.payment.or_number }} will be marked as voided and stop counting as collected.
                    It stays in the payment history.
                </AppAlert>
                <AppSelect
                    v-model="overrideForm.status"
                    label="New status"
                    :options="overrideOptions"
                    :error="overrideForm.errors.status"
                    required
                />
                <AppTextarea
                    v-model="overrideForm.reason"
                    label="Reason"
                    :rows="2"
                    hint="Kept in the payment history. The participant can see it."
                    :error="overrideForm.errors.reason"
                    required
                />
                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="overriding = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="overrideForm.processing">Change status</AppButton>
                </div>
            </form>
        </AppModal>

        <!--
            Mark as paid, on the row. The same decision as the payments queue's
            Verify, posted to the same endpoint: the OR number and date are
            required for real money and not asked for on a promissory note.
        -->
        <AppModal
            :open="markingPaid !== null"
            :title="markingPaid?.payment.pending?.is_promissory ? 'Accept the promissory note' : 'Mark as paid'"
            :subtitle="
                markingPaid?.payment.pending
                    ? `${markingPaid.name} sent ₱${money(markingPaid.payment.pending.amount)} by ${markingPaid.payment.pending.method}, dated ${markingPaid.payment.pending.payment_date}.`
                    : ''
            "
            @close="markingPaid = null"
        >
            <form v-if="markingPaid" class="space-y-4" @submit.prevent="submitMarkPaid">
                <a
                    v-if="markingPaid.payment.pending?.proof_url"
                    :href="markingPaid.payment.pending.proof_url"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                >
                    Open the proof in a new tab
                </a>

                <div v-if="!markingPaid.payment.pending?.is_promissory" class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="markPaidForm.or_number"
                        label="OR Number"
                        hint="From the official receipt issued for this payment."
                        :error="markPaidForm.errors.or_number"
                        required
                    />
                    <AppInput
                        v-model="markPaidForm.or_date"
                        label="OR Date"
                        type="date"
                        :error="markPaidForm.errors.or_date"
                        required
                    />
                </div>
                <p v-else class="rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3 text-sm text-csc-ink-muted">
                    A promissory note has no official receipt yet. Record the payment when the participant
                    actually pays.
                </p>

                <label
                    v-if="!markingPaid.payment.pending?.is_promissory"
                    class="flex items-start gap-3 rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3 text-sm text-csc-ink"
                >
                    <input
                        v-model="markPaidForm.prime_hrm_discount"
                        type="checkbox"
                        class="mt-0.5 size-4 shrink-0 rounded border-csc-line accent-csc-blue"
                    />
                    <span class="leading-relaxed">
                        Paid under the PRIME-HRM 20% discount — this is the discounted fee, not the full one.
                    </span>
                </label>
                <p v-if="markPaidForm.errors.prime_hrm_discount" class="text-xs font-medium text-danger">
                    {{ markPaidForm.errors.prime_hrm_discount }}
                </p>

                <AppTextarea
                    v-model="markPaidForm.remarks"
                    label="Remarks"
                    :rows="2"
                    hint="Optional. Kept on the payment record."
                    :error="markPaidForm.errors.remarks"
                />

                <p v-if="markPaidForm.errors.payment" class="text-xs font-medium text-danger">
                    {{ markPaidForm.errors.payment }}
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="markingPaid = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="markPaidForm.processing">
                        {{ markingPaid.payment.pending?.is_promissory ? 'Accept Note' : 'Mark as Paid' }}
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!-- OTRS's Update window: one place to choose what the status becomes. -->
        <AppModal
            :open="updating !== null"
            title="Update status"
            :subtitle="updating ? `${updating.name} is now ${updating.payment.state_label}.` : ''"
            @close="updating = null"
        >
            <ul v-if="updating" class="space-y-2">
                <li v-for="option in statusOptions(updating)" :key="option.label">
                    <button
                        type="button"
                        class="flex w-full items-start gap-3 rounded-lg border border-csc-line bg-white px-4 py-3 text-left transition-colors duration-150 hover:border-csc-blue hover:bg-csc-blue-tint/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                        @click="chooseStatus(option)"
                    >
                        <AppIcon
                            :name="option.icon"
                            size="sm"
                            class="mt-0.5 shrink-0"
                            :class="option.danger ? 'text-danger' : 'text-csc-blue'"
                        />
                        <span>
                            <span class="block text-sm font-semibold" :class="option.danger ? 'text-danger' : 'text-csc-ink'">
                                {{ option.label }}
                            </span>
                            <span class="block text-xs text-csc-ink-subtle">{{ option.hint }}</span>
                        </span>
                    </button>
                </li>
            </ul>
        </AppModal>

        <!-- One participant's payment history, oldest first. -->
        <AppModal
            :open="history !== null"
            title="Payment history"
            :subtitle="history?.name ?? ''"
            @close="history = null"
        >
            <p v-if="history && history.events === null" class="py-6 text-center text-sm text-csc-ink-subtle">
                Loading…
            </p>
            <p v-else-if="history?.error" class="text-sm text-danger">{{ history.error }}</p>
            <p v-else-if="history && history.events.length === 0" class="text-sm text-csc-ink-subtle">
                Nothing has been recorded against this participant's fee yet.
            </p>
            <ol v-else-if="history" class="space-y-4">
                <li v-for="(event, index) in history.events" :key="index" class="flex gap-3">
                    <span
                        class="mt-1.5 size-2.5 shrink-0 rounded-full"
                        :class="historyTone[event.tone] ?? historyTone.neutral"
                        aria-hidden="true"
                    />
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-csc-ink">{{ event.label }}</p>
                        <p class="text-xs text-csc-ink-subtle">
                            {{ event.at }}<template v-if="event.by"> · {{ event.by }}</template>
                        </p>
                        <p v-if="event.detail" class="mt-0.5 text-xs text-csc-ink-muted">{{ event.detail }}</p>
                    </div>
                </li>
            </ol>

            <template #footer>
                <AppButton size="sm" variant="ghost" @click="history = null">Close</AppButton>
            </template>
        </AppModal>

        <!--
            One payment for the selected group. Each participant still gets
            their own payment record under it; anyone already paid or with a
            proof waiting is skipped and named in the message afterwards.
        -->
        <AppModal
            :open="groupPaying"
            :title="`Record one payment for ${selectedPayable.length} participant(s)`"
            subtitle="For an agency paying for a group in one LDDAP or one receipt. Each participant is recorded as paid under the same OR."
            @close="groupPaying = false"
        >
            <form class="space-y-4" @submit.prevent="submitGroupPayment">
                <ul class="max-h-32 overflow-y-auto rounded-lg border border-csc-line bg-csc-blue-tint/30 px-3 py-2 text-xs text-csc-ink-muted">
                    <li v-for="row in selectedPayable" :key="row.id">{{ row.name }}</li>
                </ul>

                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="groupForm.amount"
                        label="Amount per participant"
                        type="number"
                        step="0.01"
                        min="0.01"
                        :hint="`Total ₱${money(Number(groupForm.amount || 0) * selectedPayable.length)}`"
                        :error="groupForm.errors.amount"
                        required
                    />
                    <AppSelect
                        v-model="groupForm.payment_method"
                        label="Payment Method"
                        :options="paymentMethods"
                        :error="groupForm.errors.payment_method"
                        required
                    />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="groupForm.payment_date"
                        label="Date Received"
                        type="date"
                        :error="groupForm.errors.payment_date"
                        required
                    />
                    <AppInput
                        v-if="groupMethodCollectsReference"
                        v-model="groupForm.reference_number"
                        label="Reference Number (optional)"
                        hint="The LDDAP, transfer or cheque number."
                        :error="groupForm.errors.reference_number"
                    />
                </div>

                <div v-if="groupMethodIsSettlement" class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="groupForm.or_number"
                        label="OR Number"
                        hint="The one receipt covering the group."
                        :error="groupForm.errors.or_number"
                        required
                    />
                    <AppInput
                        v-model="groupForm.or_date"
                        label="OR Date"
                        type="date"
                        :error="groupForm.errors.or_date"
                        required
                    />
                </div>

                <AppSelect
                    v-if="groupMethodIsSettlement"
                    v-model="groupForm.collecting_officer_id"
                    label="Collecting Officer"
                    :options="collectingOfficers"
                    placeholder="You — the officer recording this"
                    :error="groupForm.errors.collecting_officer_id"
                />

                <AppTextarea
                    v-model="groupForm.remarks"
                    label="Remarks"
                    :rows="2"
                    hint="Optional. Kept on each participant's payment."
                    :error="groupForm.errors.remarks"
                />

                <p class="text-xs text-csc-ink-subtle">
                    PRIME-HRM discounts are per participant — record those individually.
                </p>

                <p v-if="groupForm.errors.ids" class="text-xs font-medium text-danger">{{ groupForm.errors.ids }}</p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="groupPaying = false">Cancel</AppButton>
                    <AppButton type="submit" :loading="groupForm.processing">
                        Record {{ selectedPayable.length }} Payment(s)
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="issuing !== null"
            :title="issuing?.registration ? 'Issue a certificate' : 'Issue certificates to everyone'"
            :subtitle="issuing?.registration?.name ?? 'Completed participants who do not have this format yet'"
            @close="issuing = null"
        >
            <form class="space-y-5" @submit.prevent="issueCertificates">
                <AppSelect v-model="issueForm.type" label="Certificate" :options="issuableTypes" required />
                <p class="text-xs text-csc-ink-subtle">
                    A Certificate of Appearance only confirms attendance and can be issued before the fee is paid.
                    <template v-if="training.mode === 'online'">
                        This is an online training, so the signatory's e-signature is added from IMIS.
                    </template>
                </p>
                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="issuing = null">Cancel</AppButton>
                    <AppButton type="submit" icon="certificate" :loading="issueForm.processing" :disabled="!issueForm.type">
                        Issue
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
