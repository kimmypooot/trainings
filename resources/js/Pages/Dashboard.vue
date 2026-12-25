<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppHelpLink from '@/Components/AppHelpLink.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { formatDateRange } from '@/dateRange';
import { tone } from '@/activityTone';

const props = defineProps({
    summary: { type: Object, required: true },
    nextTraining: { type: Object, default: null },
    recentActivity: { type: Array, default: () => [] },
    /** Queues the participant is holding up; empty most of the time. */
    attention: { type: Array, default: () => [] },
    profile: { type: Object, required: true },
});

// Built once rather than per call: a formatter is not free to construct, and
// this one runs on every fee the page prints.
const peso = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
});

const money = (value) => peso.format(Number(value));

/*
 * The third line of an attention row: the fee, the training's dates, and
 * whatever else that queue has to add.
 *
 * The dates are the half that identifies the training. A title on its own does
 * not — this office runs the same programme several times a year, so "Records
 * Management Seminar" names four things and the schedule is what picks one
 * out. Paired through dateRange.ts rather than by hand, so a multi-day run
 * reads here exactly as it does in the catalogue and on the roster.
 *
 * The amount goes through the same peso formatter as the hero card's fee; two
 * formatters would eventually print one amount two ways on a single screen.
 * Any part may be absent, and a row with none prints no line rather than an
 * empty one.
 */
const itemMeta = (item) =>
    [
        item.amount === null || item.amount === undefined ? null : money(item.amount),
        item.starts_at ? formatDateRange(item.starts_at, item.ends_at) : null,
        item.detail,
    ]
        .filter(Boolean)
        .join(' · ');

// Fixed at mount, deliberately: a dashboard left open overnight will still say
// "Good evening" in the morning, which is a smaller cost than a timer running
// for the life of every session to correct a greeting nobody re-reads.
const greeting = computed(() => {
    const hour = new Date().getHours();
    if (hour < 12) return 'Good morning';
    if (hour < 18) return 'Good afternoon';

    return 'Good evening';
});

/*
 * The countdown to the next training, kept honest.
 *
 * The greeting above is allowed to go stale — nobody re-reads it, and a timer
 * running for the life of the session to fix a word is a bad trade. "Starts in
 * 2 days" is the opposite case: it is the one line here a participant plans
 * around, and a dashboard left open on a second monitor is exactly how it ends
 * up reading two days late.
 *
 * So it ticks — but only once a minute, only while the tab is visible, and only
 * when there is a next training to count down to. Coming back to a hidden tab
 * refreshes it immediately, which is when a stale figure would have been read.
 */
const now = ref(Date.now());
let ticker = null;

const syncClock = () => {
    if (!document.hidden) now.value = Date.now();
};

onMounted(() => {
    if (!props.nextTraining) return;

    ticker = window.setInterval(syncClock, 60_000);
    document.addEventListener('visibilitychange', syncClock);
});

onBeforeUnmount(() => {
    if (ticker) window.clearInterval(ticker);
    document.removeEventListener('visibilitychange', syncClock);
});

const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

// Largest unit first: the first one the gap clears is the one it reads in.
const units = [
    ['year', 31536000000],
    ['month', 2592000000],
    ['week', 604800000],
    ['day', 86400000],
    ['hour', 3600000],
    ['minute', 60000],
];

const schedule = computed(() => {
    if (!props.nextTraining) return null;

    const gap = new Date(props.nextTraining.starts_at).getTime() - now.value;

    if (Number.isNaN(gap)) return null;

    for (const [unit, size] of units) {
        if (Math.abs(gap) >= size) return `Starts ${relative.format(Math.round(gap / size), unit)}`;
    }

    return 'Starting now';
});

// The pass's tear-off date, from the server's own "04 Mar 2027, 8:30 AM" rather
// than a re-parse of the instant, which would follow the reader's time zone.
const passDate = computed(() => {
    const [day, month, year] = props.nextTraining.date.replace(',', '').split(' ');

    return { day, month, year };
});

const firstName = computed(() => props.profile.first_name ?? '');

// Greet by name when we have one; "Good morning," trailing a comma into nothing
// reads worse than the greeting on its own.
const greetingLine = computed(() =>
    firstName.value ? `${greeting.value}, ${firstName.value}` : greeting.value
);

const statusLine = computed(() => {
    const { pending, registered, completed, certificates } = props.summary;

    // Pending counts as upcoming here because it counts as upcoming in the hero
    // card — the backend treats a pending registration as the next training, so
    // saying "nothing upcoming" above it would contradict the card.
    const upcoming = pending + registered;

    if (!upcoming && !certificates) {
        /*
         * Nothing ahead, nothing to collect — but that is two different people.
         * The "get started" line was going to the participant with eleven
         * completed trainings and no certificate released yet, which reads as
         * the app having forgotten them. Only somebody with no history at all
         * is actually starting.
         */
        return completed
            ? `You have nothing upcoming. ${completed} completed training${completed === 1 ? '' : 's'} so far — browse the catalogue for what is next.`
            : 'You have no upcoming trainings yet. Browse the catalogue to get started.';
    }

    const parts = [];
    if (upcoming) parts.push(`${upcoming} upcoming training${upcoming === 1 ? '' : 's'}`);
    if (certificates) parts.push(`${certificates} certificate${certificates === 1 ? '' : 's'} ready`);

    const sentence = `You have ${parts.join(' and ')}.`;

    return pending ? `${sentence} ${pending} ${pending === 1 ? 'is' : 'are'} pending payment.` : sentence;
});

const quickActions = [
    {
        label: 'Browse Trainings',
        description: 'Find a program',
        href: '/trainings',
        icon: 'list',
    },
    {
        label: 'My QR Code',
        description: 'For event check-in',
        href: '/my/qr',
        icon: 'qr',
    },
    {
        label: 'Certificates',
        description: 'View and download',
        href: '/my/certificates',
        icon: 'certificate',
    },
    {
        label: 'My Profile',
        description: 'Keep details current',
        href: '/profile',
        icon: 'user',
    },
];

/*
 * How each kind of event reads on the feed — the icon and the chip tone — is in
 * activityTone.ts, because the notifications page draws the same events and two
 * copies of the map would eventually show one event in two colours.
 */
// Consecutive entries sharing a day band sit under one heading, so the eye gets
// "Today" once rather than the same date stamped on every row.
const activityGroups = computed(() => {
    const groups = [];

    for (const entry of props.recentActivity) {
        const last = groups.at(-1);

        if (last?.label === entry.group) {
            last.entries.push(entry);
            continue;
        }

        groups.push({ label: entry.group, entries: [entry] });
    }

    return groups;
});

/*
 * The counts, as handles on the lists behind them.
 *
 * Labelled "Approved" rather than "Registered": the count excludes pending
 * registrations, and the badge vocabulary elsewhere already says "Approved".
 *
 * Each carries the status it counts through to the list, so a number lands on
 * the rows it was counting rather than on an undifferentiated page the reader
 * then has to scan for them.
 *
 * All four, always. Pending used to take Certificates' slot whenever there was
 * one to chase, which meant the row changed shape between visits and the
 * participant most likely to hold certificates — an active one, mid-cycle — was
 * the one who lost the link to them. A tile reading zero still says something
 * true, and a row that stays put can be aimed at without reading it first.
 */
const stats = computed(() => [
    {
        label: 'Pending',
        value: props.summary.pending,
        href: '/my/registrations?status=pending',
        icon: 'clock',
        // Amber only when there is something to wait for. A standing amber
        // tile reading zero teaches the participant to stop reading the row.
        tone: props.summary.pending > 0 ? 'warning' : 'brand',
        caption: props.summary.pending > 0 ? 'Confirmed once the fee is settled' : 'None waiting on a fee',
    },
    {
        label: 'Approved',
        value: props.summary.registered,
        href: '/my/registrations?status=approved',
        icon: 'check-circle',
        caption: 'Your slot is confirmed',
    },
    {
        label: 'Completed',
        value: props.summary.completed,
        href: '/my/registrations?status=completed',
        icon: 'bookmark',
        caption: 'Trainings you have finished',
    },
    {
        label: 'Certificates',
        value: props.summary.certificates,
        href: '/my/certificates',
        icon: 'certificate',
        // The one figure here that is unambiguously good news, so it is the
        // one that gets the green. Nothing else on the row is a verdict.
        tone: props.summary.certificates > 0 ? 'success' : 'brand',
        caption: props.summary.certificates > 0 ? 'Ready to download' : 'None released yet',
    },
]);
</script>

<template>
    <Head title="Dashboard" />

    <AuthenticatedLayout title="Dashboard" current="dashboard">
        <div class="mx-auto max-w-7xl space-y-5">
            <!-- 1. Greeting + state -->
            <div>
                <h2 class="text-xl font-semibold tracking-tight text-csc-blue sm:text-2xl">
                    {{ greetingLine }}
                </h2>
                <p class="mt-1.5 text-sm leading-relaxed text-csc-ink-muted">{{ statusLine }}</p>

                <!--
                    Under the status line rather than beside the greeting: this
                    is for the participant on their first visit, and it should be
                    findable without competing with the sentence that tells a
                    returning one what is waiting.
                -->
                <AppHelpLink anchor="getting-started" class="mt-2">
                    New here? How CSC TRAINS works
                </AppHelpLink>
            </div>

            <!-- 2. Action required — rendered only when something is genuinely pending -->
            <AppAlert
                v-if="!profile.organization || !profile.position"
                tone="warning"
                title="Your profile is missing employment details"
            >
                Complete your profile so your certificates carry the correct agency and position.
                <template #action>
                    <AppButton href="/profile" size="sm" variant="ghost">Review</AppButton>
                </template>
            </AppAlert>

            <!--
                What is owed and what is next, side by side once there is room.
                The queue is first in the markup and first on screen at every
                width, so tabbing through the page follows the eye.
            -->
            <div class="grid gap-5" :class="attention.length ? 'lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]' : ''">
            <!--
                2b. What the participant owes.

                The feed below says what happened; this says what has not. It
                renders only when a queue actually has something in it, so the
                common case is that this block is absent entirely — which is
                what keeps it worth reading when it is not.
            -->
            <AppCard v-if="attention.length" title="Needs your attention" class="lg:self-start">
                <ul class="space-y-2">
                    <li v-for="item in attention" :key="item.key">
                        <Link
                            :href="item.href"
                            class="group flex items-start gap-3 rounded-lg border border-warning/25 bg-warning-soft/60 px-3.5 py-3 transition-colors duration-150 hover:border-warning/60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                        >
                            <span
                                class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-white text-warning"
                            >
                                <AppIcon :name="item.icon" size="sm" />
                            </span>

                            <!--
                                Three lines, in the order the question is asked:
                                what is needed, what it is about, and the figures
                                that decide whether it can be dealt with now.
                                The subject is titled and truncated — a training
                                name is exactly the sort of string that runs long,
                                and wrapping it to three lines would bury the next
                                row.
                            -->
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-csc-ink">{{ item.label }}</span>
                                <span
                                    v-if="item.subject"
                                    :title="item.subject"
                                    class="mt-0.5 block truncate text-sm text-csc-ink-muted"
                                >
                                    {{ item.subject }}
                                </span>
                                <span v-if="itemMeta(item)" class="mt-0.5 block text-xs text-csc-ink-subtle">
                                    {{ itemMeta(item) }}
                                </span>
                            </span>

                            <AppIcon
                                name="chevron-right"
                                size="sm"
                                class="mt-1.5 shrink-0 text-csc-ink-subtle transition-colors group-hover:text-csc-blue"
                            />
                        </Link>
                    </li>
                </ul>
            </AppCard>

            <div class="min-w-0 space-y-5">
            <!--
                3. Next training, as the pass that gets you into it: the date on
                the stub, the particulars on the ticket.
            -->
            <section v-if="nextTraining" class="training-pass-wrap" aria-labelledby="next-training">
                <div class="training-pass overflow-hidden rounded-2xl bg-csc-blue text-white sm:grid sm:grid-cols-[10rem_minmax(0,1fr)]">
                    <!-- The stub restates the date printed in full beside it. -->
                    <div
                        class="flex h-24 items-center justify-center gap-3 border-b-2 border-dashed border-white/30 bg-csc-blue-deep sm:h-auto sm:flex-col sm:gap-1 sm:border-r-2 sm:border-b-0"
                        aria-hidden="true"
                    >
                        <span class="text-6xl leading-none font-bold tracking-tighter sm:text-7xl">{{ passDate.day }}</span>
                        <span class="leading-tight sm:text-center">
                            <span class="block text-xl font-semibold">{{ passDate.month }}</span>
                            <span class="block text-sm text-white/70">{{ passDate.year }}</span>
                        </span>
                    </div>

                    <div class="min-w-0 p-5 sm:p-6">
                        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-white/75">{{ schedule }}</p>
                                <h2 id="next-training" class="mt-0.5 text-xl leading-snug font-semibold text-balance">
                                    {{ nextTraining.title }}
                                </h2>
                            </div>
                            <AppBadge :status="nextTraining.status" />
                        </div>

                        <dl class="mt-5 grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
                            <div>
                                <dt class="text-white/65">Venue</dt>
                                <dd class="mt-0.5 font-medium">{{ nextTraining.venue }}</dd>
                            </div>
                            <div>
                                <dt class="text-white/65">Schedule</dt>
                                <dd class="mt-0.5 font-medium">
                                    <!-- The countdown above is prose, so the instant it
                                         was computed from is published here instead. -->
                                    <time :datetime="nextTraining.starts_at">{{ nextTraining.date }}</time>
                                </dd>
                                <dd v-if="nextTraining.ends_at" class="mt-0.5 text-xs text-white/65">
                                    Ends {{ nextTraining.ends_at }}
                                </dd>
                            </div>
                            <div v-if="nextTraining.mode_label">
                                <dt class="text-white/65">Mode</dt>
                                <dd class="mt-0.5 font-medium">{{ nextTraining.mode_label }}</dd>
                            </div>
                            <div v-if="nextTraining.payment_amount !== null">
                                <dt class="text-white/65">Training fee</dt>
                                <!-- A figure alone reads as a receipt or a bill
                                     depending on who is looking, so it says which. -->
                                <dd class="mt-0.5 font-medium">
                                    {{ money(nextTraining.payment_amount) }}
                                    <span class="block text-xs font-normal" :class="nextTraining.fee_settled ? 'text-white/65' : ''">
                                        {{ nextTraining.fee_settled ? 'Settled' : 'Not yet settled' }}
                                    </span>
                                </dd>
                            </div>
                        </dl>

                        <div class="mt-6 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center print:hidden">
                            <AppButton :href="nextTraining.url" size="sm" on-dark icon="arrow-forward">View Details</AppButton>
                            <!--
                                Withheld on a pending registration: a QR the scanner
                                will refuse is worse than no button, because the
                                participant only finds out at the door.
                            -->
                            <AppButton v-if="nextTraining.can_check_in" href="/my/qr" size="sm" variant="ghost" on-dark icon="qr">
                                Show QR Code
                            </AppButton>
                            <!-- A plain anchor, not a Link: Inertia would try to
                                 render the .ics as a page. -->
                            <AppButton :href="nextTraining.calendar_url" external size="sm" variant="ghost" on-dark icon="calendar">
                                Add to Calendar
                            </AppButton>
                        </div>

                        <!--
                            Said rather than merely omitted. Quick Actions links to
                            the same code unconditionally, so silence here would
                            leave a pending participant to find out at the door.
                        -->
                        <p v-if="!nextTraining.can_check_in" class="mt-3 text-xs text-white/75">
                            Your check-in code opens this training once the registration is approved.
                        </p>
                    </div>
                </div>
            </section>

            <AppCard v-else :padded="false">
                <AppEmptyState
                    title="No upcoming trainings"
                    description="When you register for a training, it will appear here with its schedule, venue, and check-in code."
                    icon="calendar"
                >
                    <template #action>
                        <AppButton href="/trainings" size="md" icon="calendar">Browse Trainings</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <!--
                4. Quick actions

                A section with an h2, like the cards above and below it: these are
                peers in the page, and the heading was an h3 sitting between two
                h2s — a level the outline skips over. The tiles are a list for the
                same reason the attention queue and the activity feed are: a
                screen reader gets "4 items" before it starts reading them.
            -->
            <section aria-labelledby="quick-actions-heading">
                <h2
                    id="quick-actions-heading"
                    class="mb-3 text-base font-semibold tracking-tight text-csc-blue"
                >
                    Quick actions
                </h2>
                <ul class="grid grid-cols-2 gap-3" :class="attention.length ? '' : 'lg:grid-cols-4'">
                    <li v-for="action in quickActions" :key="action.href">
                        <Link
                            :href="action.href"
                            class="group flex h-full items-center gap-3 rounded-xl border border-csc-line bg-white p-4 shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-csc-blue/40 hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                        >
                            <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-csc-blue-tint text-csc-blue transition-colors duration-200 group-hover:bg-csc-blue group-hover:text-white">
                                <AppIcon :name="action.icon" />
                            </span>
                            <span class="block min-w-0">
                                <span class="block text-sm font-semibold text-csc-ink">{{ action.label }}</span>
                                <span class="mt-0.5 block text-xs text-csc-ink-subtle">{{ action.description }}</span>
                            </span>
                        </Link>
                    </li>
                </ul>
            </section>
            </div>
            </div>

            <!-- 5. Recent activity -->
            <AppCard title="Recent Activity" :padded="recentActivity.length > 0">
                <template v-if="recentActivity.length" #action>
                    <AppButton href="/notifications" size="sm" variant="ghost">View All</AppButton>
                </template>

                <!--
                    Two abreast, unboxed: the coloured icon already separates
                    one event from the next, and a border round each made a
                    history read as eight more things to act on.
                -->
                <div v-if="recentActivity.length" class="space-y-8">
                    <section v-for="group in activityGroups" :key="group.label">
                        <h3 class="mb-3 text-sm font-medium text-csc-ink-subtle">
                            {{ group.label }}
                        </h3>

                        <ul class="-mx-3 grid gap-x-4 gap-y-1 sm:grid-cols-2">
                            <li v-for="entry in group.entries" :key="entry.id">
                                <Link
                                    :href="entry.url"
                                    class="group flex h-full items-start gap-4 rounded-xl p-3 transition-colors duration-150 hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    <span
                                        class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg"
                                        :class="tone(entry.kind).node"
                                    >
                                        <AppIcon :name="tone(entry.kind).icon" />
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="block truncate text-sm leading-5 font-semibold text-csc-ink transition-colors group-hover:text-csc-blue"
                                        >
                                            {{ entry.title }}
                                        </span>
                                        <!--
                                            Titled, because a training name is
                                            exactly the sort of long string
                                            truncate eats without recourse.
                                        -->
                                        <span
                                            :title="entry.subject"
                                            class="mt-0.5 block truncate text-sm leading-5 text-csc-ink-muted"
                                        >
                                            {{ entry.subject }}
                                        </span>
                                        <time
                                            v-if="entry.at"
                                            :datetime="entry.at"
                                            :title="entry.at_exact"
                                            class="mt-2 block text-xs leading-4 text-csc-ink-subtle"
                                        >
                                            {{ entry.at_label }}
                                        </time>
                                    </span>
                                </Link>
                            </li>
                        </ul>
                    </section>
                </div>

                <AppEmptyState
                    v-else
                    title="Nothing here yet"
                    description="Registrations, approvals, completions, and certificates will appear here as they happen."
                    icon="clock"
                />
            </AppCard>

            <!-- 6. Summary counts — navigational, deliberately last -->
            <!--
                Two abreast on a phone, four once there is a row for them. The
                tile stacks its icon above the figure when it is this narrow, so
                both columns hold at 320px.
            -->
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <AppStatTile
                    v-for="stat in stats"
                    :key="stat.label"
                    :label="stat.label"
                    :value="stat.value"
                    :href="stat.href"
                    :icon="stat.icon"
                    :tone="stat.tone ?? 'brand'"
                    :caption="stat.caption"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
