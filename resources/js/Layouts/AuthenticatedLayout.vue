<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppAvatar from '@/Components/AppAvatar.vue';
import AppFooter from '@/Components/AppFooter.vue';
import AppChangePasswordModal from '@/Components/AppChangePasswordModal.vue';
import AppGlobalSearch from '@/Components/AppGlobalSearch.vue';
import AppNotificationsPopover from '@/Components/AppNotificationsPopover.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppToast from '@/Components/AppToast.vue';
import AppModal from '@/Components/AppModal.vue';
import AppButton from '@/Components/AppButton.vue';
import { beginSignOut, signedOut } from '@/authSplash';

const props = defineProps({
    title: { type: String, required: true },
    current: { type: String, required: true },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? {});
// Staff take trainings too. In the participant view the shell is a participant's:
// menu, home and badges all follow this one value.
const isStaffAccount = computed(() => (user.value.role ?? 'participant') !== 'participant');
const participantView = computed(() => isStaffAccount.value && user.value.participant_view === true);
const role = computed(() => (participantView.value ? 'participant' : (user.value.role ?? 'participant')));
const switchToParticipant = () => router.post('/admin/participant-view');
const pendingActions = computed(() => page.props.pendingActions ?? {});
// Staff pass straight through maintenance mode, so without a banner it can sit
// on for days unnoticed — see HandleInertiaRequests' maintenanceMode prop.
const maintenanceMode = computed(() => page.props.maintenanceMode ?? false);

// The offices a concurrent field-office user can work as; null for everyone else.
const actingOffice = computed(() => user.value.acting_office ?? null);
const switchOffice = (id) => router.post('/admin/acting-office', { field_office_id: Number(id) });

// Everyone who is not a participant: every staff role reads the participants
// directory and the trainings catalogue, which is exactly what the header
// search reaches — see the admin group in web.php.
const isStaff = computed(() => role.value !== 'participant');

/*
 * Where "home" is for this account.
 *
 * The seal in the rail linked to /dashboard for everybody. That route is the
 * *participant* dashboard and carries no role gate — only auth, a complete
 * profile and a verified address — so it renders for staff too, showing them
 * their own zero registrations. Clicking the logo, which every user on the web
 * has learned means "take me home", put a staff member on an empty page
 * belonging to someone else's job.
 *
 * Derived from the same fact the two Dashboard nav rows already split on,
 * rather than a second copy of the rule.
 */
const homeHref = computed(() => (isStaff.value ? '/admin' : '/dashboard'));

// Every sidebar badge is a pending action fed in by key (see
// PendingActionCounter). The unread notification count is not one of them — it
// belongs to the header bell, which is the only place that link now lives.
const countFor = (item) => pendingActions.value[item.key] ?? 0;

const ALL_ROLES = [
    'participant',
    'field-office',
    'admin',
    'management',
    'superadmin',
];

/**
 * Nav is grouped by workflow — what the user is trying to get done — and
 * every item declares the roles allowed to see it, so adding staff areas
 * later is a data change here rather than a rewrite of the shell. `primary`
 * marks the items that earn a slot in the mobile tab bar.
 */
const STAFF_ROLES = ['field-office', 'admin', 'management', 'superadmin'];

/*
 * Who works a venue door. Deliberately *not* STAFF_ROLES: management is
 * excluded because it records nothing. This is the same list
 * routes/web.php puts on /admin/scanner and on /scan/{token}, and the two must
 * stay identical — a nav row for a page the role gets a 403 from is worse than
 * no row at all.
 */
const VENUE_ROLES = ['field-office', 'admin', 'superadmin'];

const navGroups = [
    {
        key: 'overview',
        label: 'Overview',
        items: [
            {
                key: 'dashboard',
                label: 'Dashboard',
                href: '/dashboard',
                primary: true,
                roles: ['participant'],
                icon: 'home',
            },
            {
                key: 'admin-dashboard',
                label: 'Dashboard',
                href: '/admin',
                primary: true,
                /*
                 * The pattern across the admin group is read-open,
                 * act-narrowed. Editing a profile, mailing a reset, releasing a
                 * certificate and converting a request are each gated; looking
                 * things up is not. A wrong comment about who may read what is
                 * how somebody ends up "fixing" a gate that was never a gap.
                 */
                roles: STAFF_ROLES,
                icon: 'home',
            },
            // Notifications is deliberately absent here: the header bell is on
            // every signed-in screen and carries the same count and the same
            // link, so a nav row for it was one more thing to read on a list
            // that already runs to twenty items for a superadmin.
        ],
    },
    {
        key: 'trainings',
        label: 'Trainings',
        items: [
            {
                key: 'trainings',
                label: 'Browse Trainings',
                href: '/trainings',
                primary: true,
                roles: ['participant'],
                icon: 'list',
            },
            {
                key: 'trainings-calendar',
                label: 'Calendar',
                href: '/trainings/calendar',
                roles: ['participant'],
                icon: 'calendar',
            },
            /*
             * Every staff role, because that is who the route already lets in.
             * `/admin/trainings` and the rosters under it sit in the outer
             * staff group in routes/web.php — "field offices and management get
             * the roster but not the pen" — but this item listed admin and
             * superadmin only, so a field office had the page and no way to
             * reach it except by typing the URL. The list that decides what a
             * role can *do* is routes/web.php; this one decides what it can
             * see, and the two disagreeing is how a screen goes missing.
             *
             * The pen is withheld on the page itself (`can.manage`), not here:
             * hiding the whole list would take the roster with it.
             */
            {
                key: 'admin-trainings',
                label: 'Manage Trainings',
                href: '/admin/trainings',
                roles: STAFF_ROLES,
                icon: 'calendar',
            },
            {
                key: 'admin-participants',
                label: 'Manage Participants',
                href: '/admin/participants',
                primary: true,
                roles: STAFF_ROLES,
                icon: 'users',
            },
            {
                key: 'registrations',
                label: 'My Registrations',
                href: '/my/registrations',
                roles: ['participant'],
                icon: 'bookmark',
            },
            {
                // Badged with the number of training days still owed an
                // evaluation — see PendingActionCounter.
                key: 'evaluations',
                label: 'Session Evaluations',
                href: '/my/evaluations',
                roles: ['participant'],
                icon: 'clipboard',
            },
            {
                key: 'admin-certificates',
                label: 'Certificates',
                href: '/admin/certificates',
                roles: STAFF_ROLES,
                icon: 'certificate',
            },
            {
                // Who has attended a Supervisory Development Course — a lookup
                // across every run, beside the certificate register for the
                // same reason: the question arrives by phone, about a person,
                // not about a training.
                key: 'admin-supervisory',
                label: 'SDC Monitoring',
                href: '/admin/supervisory-monitoring',
                roles: STAFF_ROLES,
                icon: 'shield',
            },
        ],
    },
    {
        /*
         * The venue door, and the reason this group exists at all.
         *
         * /admin/scanner had no inbound link anywhere in the application — not
         * from here, not from the roster, not from any page. A complete
         * offline-first attendance station with a service worker, a camera and
         * a sync queue was reachable only by typing the URL, which meant it was
         * reachable only by whoever had already been told about it.
         *
         * The roster's scan-station card is not that link and never was: it
         * issues shareable /station/{token} links for an unauthenticated device
         * at the door. This is the signed-in staff door to the same service.
         *
         * The page itself is deliberately chrome-less — it is a tool held at a
         * venue, not a screen inside the shell — which is a good reason for it
         * to have no sidebar *highlight* and no reason at all for it to have no
         * sidebar *row*.
         */
        key: 'attendance',
        label: 'Attendance',
        items: [
            {
                key: 'admin-scanner',
                label: 'Scan Station',
                href: '/admin/scanner',
                roles: VENUE_ROLES,
                icon: 'qr',
            },
        ],
    },
    {
        /*
         * Money and the paperwork that comes out of it.
         *
         * Certificates moved in here from Trainings, where they sat between
         * "My Registrations" and "Session Evaluations". A certificate is a
         * document you collect, not a training you browse or a task you owe,
         * and the Trainings group had grown into all three jobs at once — five
         * rows covering finding a course, enrolling on it, and what it leaves
         * behind. The label says "Documents" for the certificate row below;
         * for staff this group is unchanged. The participant's own receipt
         * request lives in Requests instead — see the note there.
         */
        key: 'payments',
        label: 'Payments & Documents',
        items: [
            {
                key: 'payments',
                label: 'Payments',
                href: '/my/payments',
                roles: ['participant'],
                icon: 'card',
            },
            {
                key: 'certificates',
                label: 'Certificates',
                href: '/my/certificates',
                primary: true,
                roles: ['participant'],
                icon: 'certificate',
            },
            {
                key: 'admin-payments',
                label: 'Payments',
                href: '/admin/payments',
                // The roles that handle money (User::collectsPayments()). This
                // used to defer to a per-account designation flag; money is a
                // matter of role alone now, so it is stated here like every
                // other item and NavigationReachTest holds it to the routes.
                roles: ['field-office', 'admin', 'superadmin'],
                icon: 'card',
            },
            {
                key: 'admin-physical-or',
                label: 'Physical OR',
                href: '/admin/physical-or',
                roles: ['admin', 'superadmin'],
                icon: 'document',
            },
        ],
    },
    {
        key: 'requests',
        label: 'Requests',
        items: [
            {
                key: 'admin-requests',
                label: 'Requests',
                href: '/admin/requests',
                primary: true,
                roles: STAFF_ROLES,
                icon: 'document',
            },
            {
                key: 'admin-agency-requests',
                label: 'Agency Requests',
                href: '/admin/agency-requests',
                roles: ['admin', 'superadmin'],
                icon: 'building',
            },
            {
                /*
                 * "Physical OR" is what the finance office calls this and what
                 * the staff queue is still labelled — but a participant cannot
                 * be expected to expand OR, and this row is the only place they
                 * meet the term. It lives here rather than under Payments &
                 * Documents because a participant experiences it as a request
                 * they file and wait on, not as a payment or a document they
                 * hold — the route, the key and the staff label are all
                 * unchanged; only the word this participant reads, and the
                 * group it sits in, are.
                 */
                key: 'physical-or',
                label: 'Official Receipts',
                href: '/my/physical-or',
                roles: ['participant'],
                icon: 'document',
            },
            {
                // Named for what it is: a formal request from an agency, with
                // letters going both ways.
                key: 'agency-requests',
                label: 'Agency Requests',
                href: '/my/agency-requests',
                roles: ['participant'],
                icon: 'document',
            },
        ],
    },
    {
        /*
         * Reading surfaces, split out of the administration pile below: both
         * report on work that already happened and neither changes anything.
         * Management reaches only this group, which is the shape of the role —
         * oversight without a control.
         */
        key: 'insights',
        label: 'Insights',
        items: [
            {
                // Management sees the results without the directory: reading
                // how a programme was received is oversight, maintaining the
                // roster of experts is HRD's job.
                key: 'admin-evaluations',
                label: 'Evaluations',
                href: '/admin/evaluations',
                roles: ['admin', 'superadmin', 'management'],
                icon: 'clipboard',
            },
            {
                key: 'admin-analytics',
                label: 'Analytics',
                href: '/admin/analytics',
                roles: STAFF_ROLES,
                icon: 'analytics',
            },
        ],
    },
    {
        /*
         * Reference data — the lists the rest of the app picks from. All three
         * are maintained rather than administered: an office, an expert and a
         * mail template are things HRD edits in the course of running
         * trainings, not decisions about who may use the system. That is the
         * line between this group and the one below it, and it is why the
         * singleton settings are not here — each one lives on the screen it
         * governs, behind that screen's own gate (see routes/web.php).
         */
        key: 'setup',
        label: 'Setup',
        items: [
            {
                key: 'admin-field-offices',
                label: 'Field Offices',
                href: '/admin/field-offices',
                roles: ['admin', 'superadmin'],
                icon: 'building',
            },
            {
                // The employer list behind the profile form's picker.
                // Reference data in the same sense a field office is,
                // and managed by the same roles.
                key: 'admin-agencies',
                label: 'Agencies',
                href: '/admin/agencies',
                roles: ['admin', 'superadmin'],
                icon: 'clipboard',
            },
            {
                key: 'admin-smes',
                label: 'Subject Matter Experts',
                href: '/admin/smes',
                roles: ['admin', 'superadmin'],
                icon: 'users',
            },
            {
                key: 'admin-emails',
                label: 'Emails',
                href: '/admin/emails',
                roles: ['admin', 'superadmin'],
                icon: 'envelope',
            },
        ],
    },
    {
        /*
         * Who may use the system, what they did, and whether the site is open
         * at all. Everything here is superadmin's except the user directory,
         * which HRD reads — so for an admin this group is a single link and
         * the rest of the old Administration list has moved to Setup.
         */
        key: 'administration',
        label: 'Administration',
        items: [
            {
                key: 'admin-users',
                label: 'Users & Roles',
                href: '/admin/users',
                // HRD reads the directory; superadmin administers it. The page
                // drops its own controls for anyone who cannot.
                roles: ['admin', 'superadmin'],
                icon: 'users',
            },
            {
                key: 'admin-activity',
                label: 'Activity Log',
                href: '/admin/activity',
                roles: ['superadmin'],
                icon: 'shield',
            },
            {
                key: 'admin-visitors',
                label: 'Site Visitors',
                href: '/admin/visitors',
                roles: ['superadmin'],
                icon: 'eye',
            },
            {
                key: 'admin-office',
                label: 'Office Details',
                href: '/admin/office',
                roles: ['superadmin'],
                icon: 'building',
            },
            {
                key: 'admin-maintenance',
                label: 'Maintenance Mode',
                href: '/admin/maintenance',
                roles: ['superadmin'],
                icon: 'settings',
            },
        ],
    },
    {
        key: 'account',
        label: 'Account',
        items: [
            {
                key: 'qr',
                label: 'My QR Code',
                href: '/my/qr',
                primary: true,
                highlight: true,
                roles: ['participant'],
                icon: 'qr',
            },
            {
                key: 'profile',
                label: 'My Profile',
                href: '/profile',
                roles: ALL_ROLES,
                icon: 'user',
            },
            {
                /*
                 * The staff guide, for everybody who is not a participant. The
                 * page shows each reader the sections their role covers, so one
                 * row serves five roles rather than five rows serving one each.
                 *
                 * Beside the participant guide rather than in Administration:
                 * it is not a thing you administer, it is the thing you read
                 * when you are unsure what you may do — which is an account
                 * question, and where the person looking for it would look.
                 */
                key: 'admin-help',
                label: 'Staff Guide',
                href: '/admin/help',
                roles: STAFF_ROLES,
                icon: 'info',
            },
            {
                /*
                 * Participants only, because the guide is written for them —
                 * staff are trained and have docs/. The route itself refuses
                 * nobody signed in, so a staff member following a link into it
                 * reads the page rather than meeting a 403: who is *offered* a
                 * thing and who is *allowed* it are different questions, and
                 * only the second one is security.
                 *
                 * Last in Account rather than first in Overview. A guide is
                 * what you reach for when something has gone wrong, so it wants
                 * to be findable rather than prominent — putting it at the top
                 * would spend the best row in the sidebar on the screen a
                 * participant should need least often.
                 */
                key: 'help',
                label: 'Help & Guide',
                href: '/help',
                roles: ['participant'],
                icon: 'info',
            },
        ],
    },
];

const visibleGroups = computed(() =>
    navGroups
        .map((group) => ({
            ...group,
            items: group.items.filter((item) => item.roles.includes(role.value)),
        }))
        .filter((group) => group.items.length)
);

const tabItems = computed(() =>
    visibleGroups.value
        .flatMap((group) => group.items)
        .filter((item) => item.primary)
        .slice(0, 4)
);

// The bar is the tabs plus the Menu button, and roles do not all have the same
// number of tabs — a fixed column count would strand staff in a one-fifth-wide
// bar with four empty cells.
const tabColumns = computed(() => `repeat(${tabItems.value.length + 1}, minmax(0, 1fr))`);

// Desktop: collapse the sidebar to an icon rail. Remembered between visits.
const STORAGE_KEY = 'csc_tims_sidebar_collapsed';
const collapsed = ref(false);

// Mobile: the same sidebar as an off-canvas drawer.
const drawerOpen = ref(false);
const accountOpen = ref(false);

// One control, two behaviours: collapse the rail on desktop, open the
// off-canvas drawer on mobile.
const toggleSidebar = () => {
    if (window.matchMedia('(min-width: 768px)').matches) {
        collapsed.value = !collapsed.value;
        localStorage.setItem(STORAGE_KEY, collapsed.value ? '1' : '0');

        return;
    }

    drawerOpen.value = !drawerOpen.value;
};

const accountRef = ref(null);

const onKeydown = (event) => {
    if (event.key === 'Escape') {
        drawerOpen.value = false;

        if (accountOpen.value) {
            accountOpen.value = false;
            // Escape should hand the keyboard back to the control that opened
            // the popover, not drop focus at the top of the document.
            accountRef.value?.querySelector('button')?.focus();
        }
    }
};

// A popover that only closes on Escape or a re-click strands itself over the
// content for anyone using a mouse.
const onPointerDown = (event) => {
    if (accountOpen.value && !accountRef.value?.contains(event.target)) {
        accountOpen.value = false;
    }
};

watch(drawerOpen, (open) => {
    document.body.style.overflow = open ? 'hidden' : '';
});

let stopNavigateListener;

onMounted(() => {
    collapsed.value = localStorage.getItem(STORAGE_KEY) === '1';
    window.addEventListener('keydown', onKeydown);
    document.addEventListener('pointerdown', onPointerDown);
    // Any navigation closes the transient surfaces.
    stopNavigateListener = router.on('navigate', () => {
        drawerOpen.value = false;
        accountOpen.value = false;
    });
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    document.removeEventListener('pointerdown', onPointerDown);
    document.body.style.overflow = '';
    stopNavigateListener?.();
});

// Sign-out is two steps on purpose: a confirm dialog, then the branded splash
// while the session request is in flight.
const confirmingSignOut = ref(false);
const changePasswordOpen = ref(false);

const openChangePassword = () => {
    accountOpen.value = false;
    changePasswordOpen.value = true;
};

const signOut = () => {
    confirmingSignOut.value = true;
};

const confirmSignOut = () => {
    confirmingSignOut.value = false;
    // The splash is app chrome, so it stays up while this whole shell is
    // replaced by the public home page — then holds out its 900ms and fades,
    // exactly as the sign-out overlay does in the system this is ported from.
    beginSignOut();
    router.post('/logout', {}, { onFinish: signedOut });
};
</script>

<template>
    <div class="app-ground min-h-screen">
        <a
            href="#main"
            class="sr-only focus:not-sr-only focus:absolute focus:top-3 focus:left-3 focus:z-(--z-skip-link) focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-csc-blue"
        >
            Skip to content
        </a>

        <!-- Backdrop for the mobile drawer -->
        <div
            v-if="drawerOpen"
            class="fixed inset-0 z-(--z-backdrop) bg-black/40 md:hidden"
            @click="drawerOpen = false"
        />

        <!--
            One sidebar serving three presentations: off-canvas drawer below md,
            icon rail when collapsed, full width when expanded.
        -->
        <aside
            id="app-sidebar"
            class="fixed inset-y-0 left-0 z-(--z-drawer) flex w-64 flex-col border-r border-white/5 bg-csc-blue bg-gradient-to-b from-csc-blue to-csc-blue-deep transition-[transform,width] duration-200 md:z-(--z-backdrop) md:translate-x-0"
            :class="[
                drawerOpen ? 'translate-x-0' : '-translate-x-full',
                collapsed ? 'md:w-16' : 'md:w-64',
            ]"
        >
            <div
                class="flex items-center gap-3 border-b border-white/10 px-5 py-5"
                :class="collapsed ? 'md:justify-center md:px-0' : ''"
            >
                <Link
                    :href="homeHref"
                    class="flex items-center gap-3 rounded focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white"
                >
                    <!--
                        The seal is a blue-and-red wordmark on transparency, so
                        on --color-csc-blue the letterforms sit on their own
                        colour and all but vanish. The white plate is what makes
                        it legible; it is not decoration, and it is why this is
                        the one white surface allowed inside the rail.
                    -->
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-white p-1.5 shadow-sm ring-1 ring-white/20">
                        <img
                            src="/images/csc-logo-256.png"
                            alt="CSC Logo"
                            class="h-full w-full object-contain"
                        />
                    </span>
                    <span v-if="!collapsed" class="leading-tight">
                        <span class="block text-sm font-bold text-white">{{ page.props.office.short_name }}</span>
                        <span class="mt-0.5 block text-xs font-medium tracking-wide text-white/60">
                            TRAINS
                        </span>
                    </span>
                    <span class="sr-only">CSC TRAINS dashboard</span>
                </Link>

                <button
                    type="button"
                    class="ml-auto inline-flex size-10 items-center justify-center rounded-lg text-white/70 transition-colors hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white md:hidden"
                    @click="drawerOpen = false"
                >
                    <span class="sr-only">Close menu</span>
                    <AppIcon name="close" />
                </button>
            </div>

            <nav class="sidebar-nav min-h-0 flex-1 space-y-4 overflow-y-auto px-3 py-4" aria-label="Main">
                <!--
                    Collapsed, the group labels go but their spacing stays, so
                    the rail would read as icons separated by unexplained holes.
                    A hairline turns the gap back into a stated boundary.
                -->
                <div
                    v-for="group in visibleGroups"
                    :key="group.key"
                    :class="collapsed ? 'md:border-t md:border-white/10 md:pt-3 md:first:border-t-0 md:first:pt-0' : ''"
                >
                    <p
                        class="mb-1 px-3 text-xs font-medium text-white/65"
                        :class="collapsed ? 'md:hidden' : ''"
                    >
                        {{ group.label }}
                    </p>

                    <div class="space-y-0.5">
                        <Link
                            v-for="item in group.items"
                            :key="item.key"
                            :href="item.href"
                            class="relative flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            :class="[
                                props.current === item.key
                                    ? 'bg-white font-semibold text-csc-blue shadow-md'
                                    : 'font-medium text-white/85 hover:bg-white/8 hover:text-white',
                                collapsed ? 'md:justify-center md:px-0' : '',
                            ]"
                            :aria-current="props.current === item.key ? 'page' : undefined"
                            :title="collapsed ? item.label : undefined"
                        >
                            <!--
                                The current page is a solid white plate, not a
                                stronger tint: against a translucent hover it
                                has to differ in kind to be found at a glance
                                in a twenty-item list.
                            -->
                            <span class="relative shrink-0">
                                <AppIcon :name="item.icon" />
                                <!-- Rail has no room for the count, so it shows a dot -->
                                <span
                                    v-if="countFor(item) && collapsed"
                                    class="absolute -top-0.5 -right-0.5 hidden size-2 rounded-full ring-2 md:block"
                                    :class="props.current === item.key ? 'bg-csc-blue ring-white' : 'bg-white ring-csc-blue'"
                                    aria-hidden="true"
                                />
                            </span>
                            <span :class="collapsed ? 'md:hidden' : ''">{{ item.label }}</span>
                            <span
                                v-if="countFor(item)"
                                class="ml-auto min-w-5 rounded-full px-1.5 py-0.5 text-center text-2xs font-semibold"
                                :class="[
                                    props.current === item.key ? 'bg-csc-blue text-white' : 'bg-white/20 text-white',
                                    collapsed ? 'md:hidden' : '',
                                ]"
                            >
                                {{ countFor(item) > 99 ? '99+' : countFor(item) }}
                            </span>
                        </Link>
                    </div>
                </div>
            </nav>

            <div class="border-t border-white/10 px-3 py-4">
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-white/85 transition-colors hover:bg-white/8 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                    :class="collapsed ? 'md:justify-center md:px-0' : ''"
                    :title="collapsed ? 'Sign out' : undefined"
                    @click="signOut"
                >
                    <AppIcon name="sign-out" class="shrink-0" />
                    <span :class="collapsed ? 'md:hidden' : ''">Sign out</span>
                </button>
            </div>
        </aside>

        <!-- Content column shifts with the sidebar width -->
        <div
            class="flex min-h-screen flex-col transition-[padding] duration-200"
            :class="collapsed ? 'md:pl-16' : 'md:pl-64'"
        >
            <header class="header-lift sticky top-0 z-(--z-header) border-b border-csc-line bg-white/95 backdrop-blur">
                <!-- Left padding stays tight so the toggle and title sit close to
                     the sidebar edge; the right side keeps normal breathing room. -->
                <div class="flex h-16 items-center justify-between gap-3 pr-4 pl-1.5 sm:pr-6 lg:pr-8">
                    <div class="flex min-w-0 items-center gap-2">
                        <!-- Collapses the rail on desktop, opens the drawer on mobile -->
                        <button
                            type="button"
                            class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg text-csc-blue transition-colors hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            :aria-expanded="drawerOpen || !collapsed"
                            aria-controls="app-sidebar"
                            @click="toggleSidebar"
                        >
                            <span class="sr-only">Toggle navigation menu</span>
                            <AppIcon name="menu" size="lg" />
                        </button>

                        <h1 class="truncate text-lg font-semibold tracking-tight text-csc-blue">{{ title }}</h1>
                    </div>

                    <!--
                        The header's dead centre, which was ~800px of nothing.
                        Staff only: a participant has a handful of screens and
                        nothing to search across, and the endpoint behind this
                        reads the directory, which is staff work.
                    -->
                    <div v-if="isStaff" class="hidden flex-1 justify-center px-4 md:flex">
                        <AppGlobalSearch />
                    </div>

                    <div class="flex items-center gap-1 sm:gap-2">
                        <!--
                            Only for a field-office user who also heads another
                            office (a concurrent Director): everything on screen
                            is scoped to the office chosen here.
                        -->
                        <div v-if="actingOffice && isStaff" class="flex items-center">
                            <label for="acting-office" class="sr-only">Working as</label>
                            <select
                                id="acting-office"
                                class="max-w-48 truncate rounded-lg border border-csc-line bg-white py-1.5 pr-8 pl-3 text-sm font-medium text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue sm:max-w-64"
                                :value="actingOffice.active"
                                @change="switchOffice($event.target.value)"
                            >
                                <option v-for="office in actingOffice.offices" :key="office.id" :value="office.id">
                                    {{ office.name }}
                                </option>
                            </select>
                        </div>

                        <!--
                            A preview popover rather than a link straight to
                            the full list — see AppNotificationsPopover for
                            why. "See previous notifications" inside it is the
                            hand-off to Notifications/Index.
                        -->
                        <AppNotificationsPopover :current="props.current" />

                        <div ref="accountRef" class="relative">
                            <button
                                type="button"
                                class="flex items-center gap-2 rounded-lg p-1.5 transition-colors hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                :aria-expanded="accountOpen"
                                aria-controls="account-popover"
                                @click="accountOpen = !accountOpen"
                            >
                                <!--
                                    Avatar and chevron only. This used to spell
                                    out the name and the role beside them, which
                                    said "who am I" three times over in ~280px —
                                    and since `name` is upper-cased for most
                                    accounts, it out-shouted the page title next
                                    to it. Both facts moved into the popover,
                                    where the email already lived.
                                -->
                                <AppAvatar :name="user.name" :src="user.avatar" size="sm" />
                                <AppIcon
                                    name="chevron-down"
                                    size="sm"
                                    class="text-csc-ink-subtle transition-transform duration-150"
                                    :class="accountOpen ? 'rotate-180' : ''"
                                />
                                <span class="sr-only">Account menu</span>
                            </button>

                            <!--
                                Deliberately not role="menu": that ARIA pattern
                                promises arrow-key roving focus and type-ahead,
                                which two links do not implement. A plain
                                popover of links keeps Tab working as expected.
                            -->
                            <div
                                v-if="accountOpen"
                                id="account-popover"
                                class="absolute right-0 z-(--z-popover) pop-in mt-2 w-64 origin-top-right overflow-hidden rounded-xl border border-csc-line bg-white shadow-lg"
                            >
                                <div class="border-b border-csc-line px-4 py-3">
                                    <p class="truncate text-sm font-semibold text-csc-ink">
                                        {{ user.name ?? user.email }}
                                    </p>
                                    <p class="mt-1 mb-1.5">
                                        <span class="rounded-full bg-csc-blue-tint px-2 py-0.5 text-2xs font-medium text-csc-blue">
                                            {{ participantView ? 'Participant view' : user.role_label }}
                                        </span>
                                    </p>
                                    <div class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                                        <p class="text-xs text-csc-ink-subtle">{{ user.email }}</p>
                                        <span
                                            v-if="user.email_verified"
                                            class="inline-flex items-center gap-1 text-2xs font-semibold text-csc-blue"
                                        >
                                            <span class="inline-flex size-3 items-center justify-center rounded-full bg-csc-blue" aria-hidden="true">
                                                <svg
                                                    class="size-1.5 text-white"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="3"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M5 13l4 4L19 7" />
                                                </svg>
                                            </span>
                                            Verified
                                        </span>
                                        <span v-else class="text-2xs font-medium text-csc-ink-subtle">
                                            Not Verified
                                        </span>
                                    </div>
                                </div>
                                <Link
                                    v-if="participantView"
                                    href="/admin"
                                    class="flex items-center gap-2.5 border-b border-csc-line px-4 py-2.5 text-sm font-medium text-csc-blue transition-colors hover:bg-csc-blue-tint"
                                >
                                    <AppIcon name="refresh" class="shrink-0" />
                                    Back to Staff View
                                </Link>
                                <button
                                    v-else-if="isStaffAccount"
                                    type="button"
                                    class="flex w-full items-center gap-2.5 border-b border-csc-line px-4 py-2.5 text-left text-sm font-medium text-csc-blue transition-colors hover:bg-csc-blue-tint"
                                    @click="switchToParticipant"
                                >
                                    <AppIcon name="refresh" class="shrink-0" />
                                    Switch to Participant
                                </button>
                                <Link
                                    href="/profile"
                                    class="flex items-center gap-2.5 px-4 py-2.5 text-sm text-csc-ink transition-colors hover:bg-csc-blue-tint"
                                >
                                    <AppIcon name="user" class="shrink-0 text-csc-ink-subtle" />
                                    My Profile
                                </Link>
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-2.5 px-4 py-2.5 text-left text-sm text-csc-ink transition-colors hover:bg-csc-blue-tint"
                                    @click="openChangePassword"
                                >
                                    <AppIcon name="lock" class="shrink-0 text-csc-ink-subtle" />
                                    <!--
                                        A Google-created account has no password
                                        to change yet — it has one to make. The
                                        label says which, so the item is never a
                                        form that can only fail.
                                    -->
                                    {{ user.has_password === false ? 'Create Password' : 'Change Password' }}
                                </button>
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-2.5 border-t border-csc-line px-4 py-2.5 text-left text-sm text-danger transition-colors hover:bg-danger-soft"
                                    @click="signOut"
                                >
                                    <AppIcon name="sign-out" class="shrink-0" />
                                    Sign out
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </header>

            <!--
                Only staff see the app while maintenance is on, so the banner is
                how they remember the public site is still down.
            -->
            <div
                v-if="maintenanceMode"
                class="border-b border-warning/25 bg-warning-soft px-4 py-2.5 sm:px-6 lg:px-8"
                role="status"
            >
                <div class="mx-auto flex w-full max-w-7xl items-center gap-2 text-sm text-warning">
                    <AppIcon name="warning" class="shrink-0" />
                    <p class="min-w-0">
                        <span class="font-semibold">Maintenance mode is on.</span>
                        You can see this because you are staff — participants and visitors get a maintenance notice instead.
                        <Link href="/admin/maintenance" class="font-semibold underline hover:opacity-80">
                            Manage
                        </Link>
                    </p>
                </div>
            </div>

            <div
                v-if="participantView"
                class="border-b border-info/25 bg-info-soft px-4 py-2.5 sm:px-6 lg:px-8 print:hidden"
                role="status"
            >
                <div class="mx-auto flex w-full max-w-7xl items-center gap-2 text-sm text-info">
                    <AppIcon name="user" class="shrink-0" />
                    <p class="min-w-0">
                        <span class="font-semibold">You are in the participant view.</span>
                        <Link href="/admin" class="ml-1 font-semibold underline hover:opacity-80">Back to staff view</Link>
                    </p>
                </div>
            </div>

            <!-- Clearance for the mobile tab bar now sits on AppFooter, which
                 is what actually ends the document. -->
            <main id="main" class="flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
                <!-- Keyed by the page component so each navigation plays the
                     fade-and-rise once; see .page-enter in app.css. -->
                <Transition name="page" appear>
                    <div :key="page.component">
                        <slot />
                    </div>
                </Transition>
            </main>

            <AppFooter />

            <AppToast />
        </div>

        <!-- Mobile tab bar: the four most-used destinations, plus the full menu -->
        <nav
            class="fixed inset-x-0 bottom-0 z-(--z-tabbar) border-t border-csc-line bg-white pb-[env(safe-area-inset-bottom)] md:hidden"
            aria-label="Primary"
        >
            <!--
                A fixed height, whatever the labels wrap to: the sticky action
                bars sit on top of this one by that number.
            -->
            <div class="grid h-(--tabbar-height)" :style="{ gridTemplateColumns: tabColumns }">
                <Link
                    v-for="item in tabItems"
                    :key="item.key"
                    :href="item.href"
                    class="relative flex flex-col items-center justify-center gap-1 px-1 py-1 text-center text-2xs leading-tight font-medium transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-csc-blue"
                    :class="
                        props.current === item.key
                            ? 'text-csc-blue before:absolute before:inset-x-5 before:top-0 before:h-0.5 before:rounded-b-full before:bg-csc-blue'
                            : 'text-csc-ink-subtle'
                    "
                    :aria-current="props.current === item.key ? 'page' : undefined"
                >
                    <span
                        v-if="item.highlight"
                        class="flex size-9 items-center justify-center rounded-full"
                        :class="props.current === item.key ? 'bg-csc-blue text-white' : 'bg-csc-blue-tint text-csc-blue'"
                    >
                        <AppIcon :name="item.icon" />
                    </span>
                    <AppIcon v-else :name="item.icon" />
                    {{ item.label }}
                </Link>

                <button
                    type="button"
                    class="flex flex-col items-center justify-center gap-1 px-1 py-1 text-center text-2xs leading-tight font-medium text-csc-ink-subtle transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-csc-blue"
                    :aria-expanded="drawerOpen"
                    aria-controls="app-sidebar"
                    @click="drawerOpen = true"
                >
                    <AppIcon name="menu" />
                    Menu
                </button>
            </div>
        </nav>

        <!-- Logout confirmation modal — centered body, no header chrome -->
        <AppModal
            :open="confirmingSignOut"
            size="sm"
            :hide-header="true"
            @close="confirmingSignOut = false"
        >
            <div class="text-center">
                <span class="mx-auto mb-4 flex size-12 items-center justify-center rounded-full bg-danger-soft text-danger">
                    <AppIcon name="sign-out" size="lg" />
                </span>
                <h3 class="text-base font-semibold tracking-tight text-csc-blue">Sign out</h3>
                <p class="mt-1 text-sm text-csc-ink-muted">Are you sure you want to sign out of your account?</p>
                <div class="mt-6 flex gap-3">
                    <AppButton variant="ghost" block @click="confirmingSignOut = false">Cancel</AppButton>
                    <AppButton variant="accent" block @click="confirmSignOut">Sign out</AppButton>
                </div>
            </div>
        </AppModal>

        <!-- Rotating the password from the account menu -->
        <AppChangePasswordModal :open="changePasswordOpen" @close="changePasswordOpen = false" />
    </div>
</template>

<style scoped>
/*
 * The sidebar scrollbar wears the sidebar: a thin, translucent-white thumb so
 * the vertical scrolling reads as part of the blue surface instead of a stray
 * OS control. Mirrors the recruitment-system sidebar treatment.
 */
.sidebar-nav {
    scrollbar-width: thin;
    scrollbar-color: color-mix(in srgb, white 20%, transparent) transparent;
}

.sidebar-nav::-webkit-scrollbar {
    width: 5px;
}

.sidebar-nav::-webkit-scrollbar-track {
    background: transparent;
}

.sidebar-nav::-webkit-scrollbar-thumb {
    background: color-mix(in srgb, white 20%, transparent);
    border-radius: 3px;
}

.sidebar-nav::-webkit-scrollbar-thumb:hover {
    background: color-mix(in srgb, white 35%, transparent);
}

</style>
