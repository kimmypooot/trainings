<script setup>
/**
 * Everything that has happened to this participant, newest first.
 *
 * This is the same set of events the dashboard's activity feed draws, and it
 * used to be the screen that said least about them: fifty identically bordered
 * boxes, distinguished only by an unread tint, with the timestamp as a bare
 * "06 Sep 2026, 9:14 AM" on every row. A participant opens this page *because*
 * something happened, so it is the last place that should make them read every
 * row to find out what.
 *
 * It borrows the feed's vocabulary rather than inventing a second one — the
 * semantic icon tile per kind (activityTone.ts) and the day bands — so the two
 * screens read as one thing seen at two lengths. One
 * card per day band with a rule between rows, like every other list in the app.
 */
import { computed, onMounted, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppIcon from '@/Components/AppIcon.vue';
import { tone } from '@/activityTone';
import { csrfToken } from '@/csrfToken';

const props = defineProps({
    notifications: { type: Array, required: true },
    /** Unread across the whole table, not just this page — see the controller. */
    unread: { type: Number, default: 0 },
    /** How many rows the page holds at most, so it can say so. */
    limit: { type: Number, default: 50 },
});

const markAllRead = () => router.post('/notifications/read', {}, { preserveScroll: true });

/*
 * Opening one notification is reading it. A plain fetch rather than
 * `router.post` — see AppNotificationsPopover's own copy of this same call
 * for why: the click is already navigating to the notification's own `url`,
 * and an Inertia visit here would compete with that rather than assist it.
 */
const markRead = (notification) => {
    if (notification.read) return;

    fetch(`/notifications/${notification.id}/read`, {
        method: 'POST',
        headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
        credentials: 'same-origin',
    }).catch(() => {});
};

/*
 * The browser's Back button does not ask the server for anything.
 *
 * Inertia keeps a serialized snapshot of every page's props in
 * `history.state` and, on a popstate (the Back/Forward buttons), restores
 * that snapshot straight into the page rather than making a request — the
 * whole point being that going back is instant. Clicking a notification
 * marks it read through the plain `fetch()` above, entirely outside that
 * snapshot, so the copy Back restores still says `read: false`: correct at
 * the moment it was taken, stale the moment this page's own click mutated
 * the row it describes.
 *
 * A fresh partial reload on every mount corrects it — cheap (two small
 * fields, not the whole page) and unnoticeable on an ordinary visit, where
 * the answer it gets back is the answer already on screen.
 */
onMounted(() => {
    router.reload({ only: ['notifications', 'unread'] });
});

/*
 * All / Unread, client-side — nothing here is a server round trip, unlike
 * useFilters' callers: the whole set this chip strip narrows is already on
 * the page (at most `limit` rows), so a visit would only ask the server for
 * data it just sent.
 *
 * The Unread chip's count is taken from the rows actually on the page, not
 * from `unread` above. `unread` is the whole table's count, and it can run
 * ahead of what a chip filtering only the visible rows can ever show — a
 * participant with a long-unread notification outside the most recent
 * `limit` would see "Unread (12)" narrow the list to five, which reads as
 * seven notifications disappearing rather than as the limit the page already
 * discloses below.
 */
const filter = ref(null);

const unreadCount = computed(() => props.notifications.filter((notification) => !notification.read).length);

const filterOptions = computed(() => [{ value: 'unread', label: 'Unread', count: unreadCount.value }]);

const filtered = computed(() =>
    filter.value === 'unread' ? props.notifications.filter((notification) => !notification.read) : props.notifications
);

/*
 * Consecutive rows sharing a day band sit under one heading, exactly as they do
 * on the dashboard: the eye gets "Today" once rather than the same date stamped
 * on every row.
 *
 * Grouped by walking the list rather than by bucketing it, which keeps the
 * server's ordering intact — the bands are already contiguous because the rows
 * arrive newest first, and bucketing would quietly impose an order of its own
 * on the day that stops being true. Grouping runs over the filtered list, so
 * switching to Unread cannot leave a day heading standing over zero rows.
 */
const groups = computed(() => {
    const out = [];

    for (const notification of filtered.value) {
        const last = out.at(-1);
        const label = notification.group ?? 'Earlier';

        if (last?.label === label) {
            last.entries.push(notification);
            continue;
        }

        out.push({ label, entries: [notification] });
    }

    return out;
});

// Said only when the list is actually full. "Showing the latest 50" above six
// rows is a caveat about a limit nobody has reached.
const truncated = computed(() => props.notifications.length >= props.limit);
</script>

<template>
    <Head title="Notifications" />

    <AuthenticatedLayout title="Notifications" current="notifications">
        <div class="mx-auto max-w-7xl space-y-5">
            <div v-if="notifications.length" class="flex flex-wrap items-center justify-between gap-3">
                <AppFilterChips
                    v-model="filter"
                    :options="filterOptions"
                    aria-label="Filter notifications"
                    allow-all
                    :all-count="notifications.length"
                />

                <AppButton v-if="unread > 0" variant="ghost" size="sm" icon="check" @click="markAllRead">
                    Mark All as Read
                </AppButton>
            </div>

            <AppCard v-if="!notifications.length" :padded="false">
                <h2 class="sr-only">Your notifications</h2>
                <AppEmptyState
                    title="No notifications"
                    description="Updates about your registrations, trainings, and certificates will appear here."
                    icon="bell"
                />
            </AppCard>

            <AppCard v-else-if="!filtered.length" :padded="false">
                <h2 class="sr-only">Your notifications</h2>
                <AppEmptyState
                    title="No unread notifications"
                    description="You are caught up. Switch back to All to see your full history."
                    icon="check"
                >
                    <template #action>
                        <AppButton icon="close" @click="filter = null">Show All</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <div v-else class="space-y-5">
                <section v-for="group in groups" :key="group.label">
                    <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">{{ group.label }}</h2>

                    <ul class="divide-y divide-csc-line overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm">
                        <!--
                            The whole row is the control, on the same convention
                            as the dashboard's feed and the header bell's
                            popover. A notification with no target — one that
                            only ever announced something — renders as a plain
                            row instead of an inert link.
                        -->
                        <li v-for="notification in group.entries" :key="notification.id">
                            <!--
                                Both halves of the tint live in the conditional:
                                a static background beside a conditional one is
                                settled by the cascade, not by the template.
                            -->
                            <component
                                :is="notification.url ? Link : 'div'"
                                v-bind="notification.url ? { href: notification.url } : {}"
                                class="group flex items-start gap-3 p-4 transition-colors duration-150 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-csc-blue sm:gap-4 sm:px-5"
                                :class="[
                                    notification.read ? 'bg-white' : 'bg-info-soft',
                                    notification.url ? 'hover:bg-csc-blue-tint' : '',
                                ]"
                                @click="notification.url && markRead(notification)"
                            >
                                <!--
                                    The same chip the dashboard feed draws, from
                                    the same map. The inset ring is what the feed
                                    does not need: an unread row is itself tinted,
                                    and the blue kinds are close enough to that
                                    tint to dissolve into it without an edge.
                                -->
                                <span
                                    class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg ring-1 ring-current/10 ring-inset"
                                    :class="tone(notification.kind).node"
                                    aria-hidden="true"
                                >
                                    <AppIcon :name="tone(notification.kind).icon" />
                                </span>

                                <!--
                                    The time goes under the text on a phone. As a
                                    column of its own it left the message about
                                    half the row, broken over eight lines.
                                -->
                                <div class="min-w-0 flex-1 sm:flex sm:items-start sm:justify-between sm:gap-6">
                                    <div class="min-w-0">
                                        <h3
                                            class="flex items-start gap-2 text-sm leading-snug text-csc-blue"
                                            :class="[
                                                notification.read ? 'font-medium' : 'font-semibold',
                                                notification.url ? 'group-hover:underline' : '',
                                            ]"
                                        >
                                            <span class="min-w-0">{{ notification.title }}</span>
                                            <template v-if="!notification.read">
                                                <span
                                                    class="mt-1.5 size-2 shrink-0 rounded-full bg-csc-blue"
                                                    aria-hidden="true"
                                                />
                                                <span class="sr-only">Unread</span>
                                            </template>
                                        </h3>

                                        <p v-if="notification.body" class="mt-1 text-sm leading-relaxed text-csc-ink-muted">
                                            {{ notification.body }}
                                        </p>
                                    </div>

                                    <!--
                                        Relative inside the week and absolute
                                        beyond it, with the other form in the
                                        tooltip — the house rule, from the same
                                        FeedMoment that formats the dashboard.
                                    -->
                                    <time
                                        v-if="notification.at"
                                        :datetime="notification.at"
                                        :title="notification.at_exact"
                                        class="mt-1.5 block shrink-0 text-xs text-csc-ink-subtle sm:mt-0.5 sm:whitespace-nowrap"
                                    >
                                        {{ notification.at_label }}
                                    </time>
                                </div>

                                <AppIcon
                                    v-if="notification.url"
                                    name="chevron-right"
                                    size="sm"
                                    class="mt-0.5 shrink-0 text-csc-ink-subtle"
                                    aria-hidden="true"
                                />
                            </component>
                        </li>
                    </ul>
                </section>

                <!-- The older unread ones are named, or the bell's count looks wrong beside this list. -->
                <p v-if="truncated && filter === null" class="text-center text-xs text-csc-ink-subtle">
                    Showing your {{ limit }} most recent notifications<template v-if="unread > unreadCount">, with {{ unread - unreadCount }} older ones still unread</template>.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
