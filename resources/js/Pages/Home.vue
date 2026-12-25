<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { filteringClass, useFilters } from '@/useFilters';
import PublicLayout from '@/Layouts/PublicLayout.vue';
import PrivacyNoticeModal from '@/Components/PrivacyNoticeModal.vue';
import AppBrandBackdrop from '@/Components/AppBrandBackdrop.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppRibbon from '@/Components/AppRibbon.vue';
import AppSelect from '@/Components/AppSelect.vue';
import CertificateCodeForm from '@/Components/CertificateCodeForm.vue';
import HeroPhotoStack from '@/Components/HeroPhotoStack.vue';
import ProgramCard from '@/Components/ProgramCard.vue';
import ProgramDetailModal from '@/Components/ProgramDetailModal.vue';

const props = defineProps({
    stats: { type: Array, default: () => [] },
    openProgramCount: { type: Number, default: 0 },
    programs: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    filterOptions: { type: Object, default: () => ({ modes: [], categories: [], statuses: [] }) },
    meta: { type: Object, default: () => ({ current_page: 1, last_page: 1, total: 0, showing: 0 }) },
});

// Every server-shared prop this page reads comes through here.
const page = usePage();

/*
 * Absolute base for the og:* and canonical tags.
 *
 * Shared from the server (HandleInertiaRequests) rather than read off
 * window.location. The old form ran at module scope, so it was one `npm i
 * @inertiajs/server` away from throwing in Node before the page rendered — and
 * a canonical built from the browser's address bar can disagree with the one
 * the sitemap and every mailed link use, which is the whole thing a canonical
 * exists to prevent.
 */
const origin = computed(() => page.props.appUrl ?? '');

// Arrangement follows the RO VIII portal: a single centred row of official
// seals above the headline, with the CSC logo in the middle. The transparency
// and COR seals live in the footer instead.
const seals = [
    { src: '/images/bagong_pilipinas.png', alt: 'Bagong Pilipinas' },
    { src: '/images/csc-logo-256.png', alt: 'Civil Service Commission' },
    { src: '/images/lingkod_bayani.png', alt: 'Lingkod Bayani' },
];

/*
 * What an account does, in the order it happens.
 *
 * These are a real sequence: each step only becomes possible after the one
 * before it, which is why they are an ordered list on a line rather than five
 * unrelated tiles.
 *
 * All but the first need an account and so land on sign-in, and each says so.
 * A visitor tapping "Collect your certificate" would otherwise get a login form
 * with no way to have known that was coming.
 */
const steps = [
    {
        title: 'Create your profile',
        description: 'Your name, agency and position, entered once and used on every record after.',
        icon: 'user',
        href: '/register',
        requiresAccount: false,
    },
    {
        title: 'Register for a training',
        description: 'Pick a program from the calendar. Registering takes your slot.',
        icon: 'calendar',
        href: '/login',
        requiresAccount: true,
    },
    {
        title: 'Pay the fee, if there is one',
        description: 'Upload your proof of payment, or pay at your field office. Your slot stays Pending until the payment is verified.',
        icon: 'card',
        href: '/login',
        requiresAccount: true,
    },
    {
        title: 'Check in with your QR code',
        description: 'Show your personal code at the door. No sign-in sheet to queue for.',
        icon: 'qr',
        href: '/login',
        requiresAccount: true,
    },
    {
        title: 'Collect your certificate',
        description: 'Download it when it is released, with a code anyone can verify.',
        icon: 'certificate',
        href: '/login',
        requiresAccount: true,
    },
];

/*
 * The headline figures band renders only when the controller has something
 * true to say.
 *
 * There used to be a fallbackStats array here — "12,400+", "96%" and so on —
 * standing by for the case where the controller passed nothing. It was
 * unreachable (stats() always returned four rows) but it was also the wrong
 * shape of answer: invented figures sitting in the source of a government
 * portal, one refactor away from being rendered as fact. HomeController now
 * withholds any figure it cannot stand behind and may return nothing at all,
 * and an empty band is simply not drawn.
 */
const hasStats = computed(() => props.stats.length > 0);

/*
 * The hero's photographs.
 *
 * Content, so it lives here beside the seals rather than inside the component
 * that draws it — swapping a photograph should not mean opening a component
 * that owns angles and shadows.
 *
 * The alt text is written for someone who cannot see the stack, and so
 * describes what the photograph shows rather than restating "photo of
 * training". These are decorative in the strict sense — nothing here is
 * information the page states nowhere else — but a real description costs one
 * line and an empty alt on three large images tells a screen reader the hero is
 * emptier than it is.
 *
 * The class on each is its place in the stack: position, size, tilt, and
 * z-order. Later entries sit on top of earlier ones.
 */
const heroPhotos = [
    {
        src: '/images/training-01.jpg',
        alt: 'Participants at a Civil Service Commission training session',
        className: 'top-0 left-0 z-10 w-[60%] aspect-4/3 -rotate-6',
    },
    {
        src: '/images/training-02.jpg',
        alt: 'A resource speaker addressing a room of government personnel',
        className: 'top-[16%] right-0 z-20 w-[56%] aspect-3/4 rotate-5',
    },
    {
        src: '/images/training-03.jpg',
        alt: 'Certificates being awarded at the close of a training program',
        className: 'bottom-0 left-[10%] z-30 w-[62%] aspect-4/3 -rotate-2',
    },
];

/*
 * Whether the hero has a right-hand column at all.
 *
 * The photographs are files an office drops in and swaps around, so "the markup
 * lists three" and "three exist" are different claims. HeroPhotoStack reports
 * back when every one of them has failed to load, and the hero then falls back
 * to the centred single column it was before — the same rule hasStats applies
 * to the figures band: an absent thing is not drawn, and nothing is arranged
 * around the space where it would have been. A left-aligned headline with an
 * empty half beside it reads as a page that failed to load.
 */
const photosLoaded = ref(true);
const showPhotos = computed(() => heroPhotos.length > 0 && photosLoaded.value);

// The figures band sizes its grid to what actually survived the controller,
// so a withheld figure leaves no gap.
const statsColumns = computed(
    () =>
        ({
            1: 'grid-cols-1',
            2: 'grid-cols-2',
            3: 'grid-cols-2 lg:grid-cols-3',
            4: 'grid-cols-2 lg:grid-cols-4',
        })[props.stats.length] ?? 'grid-cols-2 lg:grid-cols-4'
);

// Office identity, shared from HandleInertiaRequests; the About copy names the
// operating office rather than asserting a generic "CSC" that could be any of
// seventeen.
const office = computed(() => page.props.office ?? {});

// The program whose detail modal is open, or null when closed. The card opens
// the modal instead of sending anonymous visitors straight to sign-in; the
// sign-in call-to-action lives in the modal footer.
const selected = ref(null);

/*
 * Catalogue filtering, which used to be a separate /programs page.
 *
 * It reloads '/' rather than a catalogue route, so `only` is doing real work
 * here: without it every keystroke would also re-ship the stats block and the
 * whole hero payload to repaint five cards.
 *
 * This was a hand-rolled debounce — a `let searchDebounce`, a `setTimeout` and
 * a `router.get`, the exact twelve lines `useFilters` exists to stop being
 * written a thirteenth time — and it was missing the half that matters most on
 * a phone. Nothing on screen changed between the keystroke and the response, so
 * on mobile data the grid sat there looking like a finished result that simply
 * did not match what had been typed. `filtering` goes true on the keystroke,
 * not when the request leaves, and dims the results below.
 *
 * preserveScroll matters more here than on the admin lists it was written for:
 * these results sit a full hero below the top of the page, so a scroll reset
 * would throw the visitor back to the photograph.
 */
const search = ref(props.filters.search ?? '');
const mode = ref(props.filters.mode ?? '');
const category = ref(props.filters.category ?? '');
const status = ref(props.filters.status ?? '');

const { filtering, apply } = useFilters({
    url: '/',
    only: ['programs', 'filters', 'meta'],
    preserveScroll: true,
    query: () => ({
        search: search.value.trim() || undefined,
        mode: mode.value || undefined,
        category: category.value || undefined,
        status: status.value || undefined,
    }),
});

// Only the text box is debounced — a keystroke pauses while the dropdowns act
// on click, where a 300ms lag reads as a missed tap.
watch(search, () => apply());
watch([mode, category, status], () => apply({ immediate: true }));

const hasActiveFilters = computed(
    () => search.value.trim() !== '' || Boolean(mode.value || category.value || status.value)
);

const clearFilters = () => {
    search.value = '';
    mode.value = '';
    category.value = '';
    status.value = '';
};

// Nothing on the calendar at all, as opposed to nothing matching. props.filters is
// read too: it still holds the old search while a cleared one is reloading.
const nothingScheduled = computed(
    () => !props.programs.length && !hasActiveFilters.value && !Object.values(props.filters).some(Boolean)
);

/*
 * The soonest run a visitor can still join leads the unfiltered first page.
 * Not simply the first card: that is often a run already under way.
 */
const lead = computed(() =>
    hasActiveFilters.value || props.meta.current_page > 1 ? undefined : props.programs.find((p) => p.is_registrable)
);

const ordered = computed(() =>
    lead.value ? [lead.value, ...props.programs.filter((p) => p !== lead.value)] : props.programs
);

/*
 * What people ask the office before they register. Each answer restates a rule
 * the services enforce, so a change to one of those moves the line here too.
 */
const questions = [
    {
        q: 'When is my slot really mine?',
        a: 'Registering takes the slot. If the training is free, you are approved straight away. If it has a fee, your status is Pending until the payment is verified.',
    },
    {
        q: 'How do I pay the fee?',
        a: 'Deposit it to the account shown on your Payments page, then upload a photo or scan of the proof. You can also pay in person at your field office. Some trainings accept a promissory note.',
    },
    {
        q: 'What if I can no longer attend?',
        a: 'Request a withdrawal from your registration. Your slot is held until the office reviews the request.',
    },
    {
        q: 'My name is wrong. Will it be wrong on the certificate?',
        a: 'The certificate is printed from your profile when it is released, and is not reprinted when you edit your details later. Correct your profile before the training ends.',
    },
];

/*
 * The three dropdowns fold away on a phone, and this is why.
 *
 * One field per row below `sm` put roughly 350px of controls between the
 * section heading and the first program card — a visitor scrolled past the
 * whole apparatus for narrowing a list before being shown the list. Search
 * stays out because it is the one control someone arrives intending to use;
 * the rest open on request.
 *
 * Nothing folds at `sm` and above, where the row is two or four columns wide
 * and costs one line of the page.
 */
const filtersOpen = ref(false);

// What the fold is hiding, so a collapsed panel can still say that it is
// narrowing the list. Without it a visitor who filtered, scrolled, and came
// back sees a short catalogue and no reason for it.
const foldedFilterCount = computed(
    () => [mode.value, category.value, status.value].filter(Boolean).length
);

/*
 * Page links, built here rather than from a server-side paginator payload.
 *
 * The status filter is applied after pagination (it is derived, not a column —
 * see HomeController), so the server's own "showing x of y" would count rows
 * this page never rendered. Pages stay honest; the result line below reports
 * what is actually on screen.
 */
const pageLink = (target) => ({
    search: search.value.trim() || undefined,
    mode: mode.value || undefined,
    category: category.value || undefined,
    status: status.value || undefined,
    page: target,
});

/*
 * A window of page numbers, not all of them.
 *
 * This used to render every page in the set. At twelve cards a page a busy
 * quarter puts thirty numbered buttons on the landing page, which wraps into a
 * block of digits taller than the pagination row it belongs to and gives a
 * keyboard user thirty tab stops to cross on the way out of the section.
 *
 * The window always keeps the first and last page reachable — those are the
 * two a visitor actually aims for — plus the immediate neighbours of where
 * they are. A null in the returned list is a gap, rendered as an ellipsis
 * rather than as a button, so nothing focusable stands for "some pages".
 */
const pages = computed(() => {
    const last = props.meta.last_page;
    const current = props.meta.current_page;

    // Below the window size there is nothing to elide; showing 1…7 in full is
    // both shorter and easier to scan than any abbreviation of it.
    if (last <= 7) {
        return Array.from({ length: last }, (_, i) => i + 1);
    }

    // Not named `window`: that shadows the global inside this function, which
    // is fine today and a trap the first time someone reaches for window.* here.
    const keep = new Set([1, last, current, current - 1, current + 1]);

    // Keep the row a stable width as the visitor moves through the set:
    // at either end the window would otherwise collapse to four entries.
    if (current <= 3) [2, 3, 4].forEach((n) => keep.add(n));
    if (current >= last - 2) [last - 3, last - 2, last - 1].forEach((n) => keep.add(n));

    const shown = [...keep].filter((n) => n >= 1 && n <= last).sort((a, b) => a - b);

    return shown.flatMap((n, i) => (i > 0 && n - shown[i - 1] > 1 ? [null, n] : [n]));
});
</script>

<template>
    <Head title="Home">
        <meta
            name="description"
            content="Browse and register for training programs offered by the Civil Service Commission, keep your certificates in one place, and check in to events with your own QR code."
        />
        <meta
            property="og:site_name"
            :content="`${office.short_name} Training Information System`"
        />
        <meta property="og:type" content="website" />
        <meta property="og:title" :content="`${office.short_name} Training Information System`" />
        <meta
            property="og:description"
            content="Browse and register for training programs offered by the Civil Service Commission, keep your certificates in one place, and check in to events with your own QR code."
        />
        <meta property="og:url" :content="origin + '/'" />
        <!--
            The facade photograph, not the logo. og:image was the 512px square
            seal, which every platform renders as a small thumbnail beside the
            text — the least prominent card a link can get, on the channel where
            a regional office actually reaches people. The building is a real
            landscape image and reads as a place, which is what a preview is
            for. Dimensions are declared so a crawler can lay the card out
            before it has finished downloading it.

            It is 4:3, so it will be cropped to fit the 1.91:1 card. A
            purpose-made 1200x630 image is still the better answer here.
        -->
        <meta property="og:image" :content="origin + '/images/cscbg_facade.jpeg'" />
        <meta property="og:image:width" content="1920" />
        <meta property="og:image:height" content="1440" />
        <meta property="og:image:alt" :content="`The ${office.name} building`" />
        <meta name="twitter:card" content="summary_large_image" />
        <link rel="canonical" :href="origin + '/'" />
    </Head>

    <PrivacyNoticeModal />

    <PublicLayout current="home">
        <!-- Hero -->
        <section class="relative flex min-h-svh flex-col overflow-hidden text-white">
            <!--
                The facade and its gradient wash, shared with the verification
                screens. `priority` marks it as this page's LCP element — it is
                the largest paint on the site, and the preload in
                app.blade.php is aimed at it.
            -->
            <AppBrandBackdrop priority />

            <!--
                flex-1 pushes the ribbon to the very bottom so the hero reads as
                one full viewport page. The copy is top-aligned (justify-start)
                with only a small pad so it clears the sticky header comfortably;
                the generous top padding that used to sit here pushed the block
                back toward the middle on short viewports, so it now hugs the
                upper portion instead.

                It is max-w-7xl in the two-column case, matching every section
                below it. The hero was the one band on the page with its own
                width, so the headline started a hundred pixels inboard of
                "Programs we are offering" — a misalignment invisible on either
                screen alone but read as drift while scrolling between them. The
                single-column fallback stays narrower on purpose: centred copy
                needs a short measure, not a full-width one.
            -->
            <div
                class="relative mx-auto flex w-full flex-1 flex-col justify-start px-4 pt-14 pb-24 sm:px-6 sm:pt-20 sm:pb-28 lg:px-8"
                :class="showPhotos ? 'max-w-7xl' : 'max-w-4xl'"
            >
                <!--
                    One column or two, decided by whether the photographs are
                    actually there. The copy only goes left-aligned in the
                    two-column case: left-aligned text under centred seals with
                    nothing to its right is just misaligned.
                -->
                <div
                    class="grid items-center gap-10"
                    :class="showPhotos ? 'lg:grid-cols-[minmax(0,1fr)_minmax(0,26rem)] lg:gap-14' : ''"
                >
                    <div :class="showPhotos ? 'text-center lg:text-left' : 'text-center'">
                        <!-- Official seals -->
                        <div
                            class="mb-8 flex flex-wrap items-center justify-center gap-4 sm:gap-6"
                            :class="showPhotos ? 'lg:justify-start' : ''"
                        >
                            <img
                                v-for="seal in seals"
                                :key="seal.src"
                                :src="seal.src"
                                :alt="seal.alt"
                                decoding="async"
                                class="h-12 w-auto drop-shadow-md sm:h-16"
                            />
                        </div>

                        <h1 class="text-3xl leading-tight font-bold tracking-tight text-balance sm:text-5xl lg:text-6xl">
                            {{ office.short_name }} Training Information
                            System
                        </h1>

                        <p
                            class="mx-auto mt-6 max-w-xl text-base leading-relaxed text-pretty text-white/85 sm:text-lg"
                            :class="showPhotos ? 'lg:mx-0' : ''"
                        >
                            Create your account to register for training programs offered by the Commission, keep
                            your certificates in one place, and check in to events with your own QR code.
                        </p>

                        <div
                            class="mt-10 flex flex-col justify-center gap-3 sm:flex-row"
                            :class="showPhotos ? 'lg:justify-start' : ''"
                        >
                            <AppButton href="/register" size="lg" on-dark>Create your account</AppButton>
                            <!--
                                Points at #upcoming, not #programs. "Learn More" next to
                                "Create your account" is asking what is on offer, and
                                #programs is the feature grid — the anchor used to skip
                                the actual programs entirely.
                            -->
                            <AppButton href="/#upcoming" variant="ghost" size="lg" on-dark>
                                See our programs
                            </AppButton>
                        </div>

                        <!--
                            The hero's one live fact, and the reason the
                            photographs are allowed to take the whole right-hand
                            column: without this line a visitor cannot tell from
                            the first screen whether there is anything to
                            register for, and has to scroll a full viewport to
                            find out. It is withheld rather than shown as a zero
                            — "0 programs open" under a button saying "create
                            your account" is an argument against doing so.
                        -->
                        <p
                            v-if="openProgramCount > 0"
                            class="mt-6 flex items-center justify-center gap-2.5 text-sm text-white/85"
                            :class="showPhotos ? 'lg:justify-start' : ''"
                        >
                            <span class="relative flex size-2.5" aria-hidden="true">
                                <span class="absolute inline-flex size-full animate-ping rounded-full bg-white/60" />
                                <span class="relative inline-flex size-2.5 rounded-full bg-white" />
                            </span>
                            <Link
                                href="/#upcoming"
                                class="font-semibold text-white underline underline-offset-4 hover:text-white/85 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            >
                                {{ openProgramCount }}
                                {{ openProgramCount === 1 ? 'program' : 'programs' }} open for registration
                            </Link>
                        </p>
                    </div>

                    <!--
                        The photographs come last in the DOM, so on a phone they
                        sit below the call to action rather than pushing it under
                        the fold — the stacking order is the accessibility
                        decision here, not the column order.

                        And below `lg` they are not drawn at all. The stack is
                        `aspect-4/5 w-full max-w-sm`, so on any phone wider than
                        384px it is a 480px block — half a viewport of
                        decoration between the call to action and the ribbon, on
                        the screen with the least room for it. It exists to be
                        the right-hand column of a two-column composition, and
                        below `lg` there is no such composition: the grid
                        collapses and the stack becomes a tall thing in the
                        middle of the page.

                        Hidden in CSS rather than v-if'd, and the two halves of
                        that are deliberate: `hidden` keeps `showPhotos` (and so
                        the two-column classes, which are all `lg:`-prefixed)
                        answering the same question it always did, and the
                        images' own `loading="lazy"` means a display:none
                        ancestor never intersects the viewport, so a phone does
                        not download three photographs it will not show.
                    -->
                    <HeroPhotoStack
                        v-if="showPhotos"
                        class="hidden lg:block"
                        :photos="heroPhotos"
                        @empty="photosLoaded = false"
                    />
                </div>
            </div>

            <!-- The seal's ribbon, handing over to the calendar below -->
            <AppRibbon surface="fill-white" class="relative -mt-20 -mb-px h-28 sm:h-44" />
        </section>

        <!--
            Programs on offer.

            The section renders unconditionally, empty state and all. It used to
            be v-if'd away on an empty list, which quietly turned the header's
            "Programs" link (/#upcoming) into a dead anchor on exactly the days
            a visitor most needed to be told there was nothing scheduled.
        -->
        <section id="upcoming" class="bg-white py-14 sm:py-20 lg:py-24">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <h2 class="text-3xl font-semibold tracking-tight text-balance text-csc-blue sm:text-4xl">
                        Programs we are offering
                    </h2>
                    <p v-if="!nothingScheduled" class="mt-4 text-base leading-relaxed text-pretty text-csc-ink-muted">
                        Every program on the Regional Office calendar, including those whose registration has
                        not opened yet and those already full. Each card shows where it stands.
                    </p>
                </div>

                <!-- Filters -->
                <div v-if="!nothingScheduled" class="mt-8 rounded-2xl bg-csc-blue-tint p-5 sm:mt-10 sm:p-6">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <AppInput
                            v-model="search"
                            label="Search"
                            type="search"
                            placeholder="Title, code, or venue"
                        />

                        <!--
                            The fold, phones only. See foldedFilterCount.

                            `contents` rather than a wrapper with its own
                            layout: the three selects have to stay direct
                            children of the grid at `sm` and above, or they lose
                            the two- and four-column row and stack again — which
                            is the exact thing being fixed. Below `sm` the
                            wrapper is `hidden` when closed, and `display:
                            contents` is what lets one element be both.

                            Only the dynamic class sets a display; a static
                            `contents` alongside a conditional `hidden` would
                            leave two display utilities from the same Tailwind
                            layer fighting, and which one wins is decided by
                            stylesheet order rather than by anything readable
                            here.
                        -->
                        <button
                            type="button"
                            class="flex w-full items-center justify-between gap-2 rounded-lg border border-csc-line bg-white px-4 py-3 text-sm font-semibold text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue sm:hidden"
                            :aria-expanded="filtersOpen"
                            aria-controls="catalogue-filters"
                            @click="filtersOpen = !filtersOpen"
                        >
                            <span class="flex items-center gap-2">
                                <!--
                                    "More filters", not the three field names.
                                    Spelled out it wraps to two lines at 320px,
                                    and the search box directly above it is a
                                    filter too — so naming only these three
                                    implies the box above is something else.
                                -->
                                More filters
                                <span
                                    v-if="foldedFilterCount"
                                    class="inline-flex size-5 items-center justify-center rounded-full bg-csc-blue text-2xs font-semibold text-white"
                                >
                                    {{ foldedFilterCount }}
                                </span>
                            </span>
                            <AppIcon
                                name="chevron-down"
                                size="sm"
                                class="shrink-0 transition-transform duration-200"
                                :class="filtersOpen ? 'rotate-180' : ''"
                            />
                        </button>

                        <div
                            id="catalogue-filters"
                            :class="filtersOpen ? 'contents' : 'hidden sm:contents'"
                        >
                            <AppSelect
                                v-model="status"
                                label="Registration"
                                :options="filterOptions.statuses"
                                placeholder="Any status"
                            />
                            <AppSelect
                                v-model="category"
                                label="Curriculum"
                                :options="filterOptions.categories"
                                placeholder="Any curriculum"
                            />
                            <AppSelect
                                v-model="mode"
                                label="Mode"
                                :options="filterOptions.modes"
                                placeholder="Any mode"
                            />
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                        <!--
                            Counts what is on screen, not what the query matched:
                            the status filter runs after pagination, so the two
                            can differ and only the former is checkable by eye.
                        -->
                        <p class="text-sm text-csc-ink-muted" role="status" aria-live="polite">
                            Showing <span class="font-semibold text-csc-ink">{{ meta.showing }}</span>
                            {{ meta.showing === 1 ? 'program' : 'programs' }}
                            <template v-if="meta.last_page > 1">
                                · page {{ meta.current_page }} of {{ meta.last_page }}
                            </template>
                        </p>
                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            class="text-sm font-semibold text-csc-blue underline underline-offset-4 hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            @click="clearFilters"
                        >
                            Clear filters
                        </button>
                    </div>
                </div>

                <!--
                    Results.

                    `aria-busy` and the dim go on the results region and never on
                    the controls, which stay live — the house rule from
                    useFilters. Dimmed rather than swapped for a skeleton
                    because a filtered visit is a *narrowing* of what is already
                    on screen: the cards showing are the best available
                    approximation of the cards arriving, and blanking them loses
                    the reader's place for nothing.
                -->
                <div
                    v-if="programs.length"
                    class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-3"
                    :class="filteringClass(filtering)"
                    :aria-busy="filtering"
                >
                    <ProgramCard
                        v-for="program in ordered"
                        :key="program.id"
                        :program="program"
                        :lead="program === lead"
                        @open="selected = $event"
                    />
                </div>

                <!--
                    Two different empty states, because they need two different
                    answers: a filter that matched nothing wants the filters
                    cleared, an empty calendar wants an account so we can write
                    when the next batch opens. Nothing scheduled is a real,
                    ordinary state for a regional training calendar (between
                    quarters, after a batch closes), and saying so plainly is
                    more use to a visitor than an absent section.
                -->
                <div
                    v-else-if="!nothingScheduled"
                    class="mx-auto mt-10 max-w-xl rounded-2xl border border-csc-line bg-csc-blue-tint px-6 py-10 text-center sm:px-8 sm:py-12"
                    :class="filteringClass(filtering)"
                    :aria-busy="filtering"
                >
                    <span class="mx-auto inline-flex size-12 items-center justify-center rounded-full bg-white">
                        <svg class="size-6 text-csc-blue" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M8 7V3m8 4V3M3 11h18M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2Z" />
                        </svg>
                    </span>

                        <h3 class="mt-5 text-lg font-semibold text-csc-blue">No programs match those filters</h3>
                        <p class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-csc-ink-muted">
                            Try widening your search, or clear the filters to see the whole calendar.
                        </p>
                        <div class="mt-6">
                            <AppButton @click="clearFilters">Clear filters</AppButton>
                        </div>
                </div>

                <!--
                    Promises only what an account does. Nothing mails visitors
                    when a program is published, so this must not say it will.
                -->
                <div
                    v-else
                    class="mt-10 grid items-center gap-8 rounded-2xl bg-csc-blue-tint p-6 sm:p-10 lg:grid-cols-[minmax(0,1fr)_minmax(0,24rem)] lg:gap-16"
                >
                    <div>
                        <h3 class="text-2xl font-semibold text-balance text-csc-blue">No programs scheduled right now</h3>
                        <p class="mt-3 max-w-prose text-base leading-relaxed text-pretty text-csc-ink-muted">
                            New programs appear on this page as soon as the Regional Office schedules them. Slots go
                            to whoever registers first, so it helps to have your profile ready.
                        </p>
                        <div class="mt-6 flex flex-wrap gap-3">
                            <AppButton href="/register">Create your account</AppButton>
                            <AppButton href="/#contact" variant="ghost">Ask the office</AppButton>
                        </div>
                    </div>

                    <!-- A blank calendar page, drawn: the date tile's shape with nothing on it yet. -->
                    <div class="mx-auto hidden w-full max-w-sm overflow-hidden rounded-2xl bg-white shadow-lg lg:block" aria-hidden="true">
                        <div class="flex h-12 items-center justify-around bg-csc-blue px-10">
                            <span class="size-3 rounded-full bg-white/60" />
                            <span class="size-3 rounded-full bg-white/60" />
                        </div>
                        <div class="grid grid-cols-7 gap-2 p-5">
                            <span
                                v-for="n in 28"
                                :key="n"
                                class="aspect-square rounded-md"
                                :class="n === 18 ? 'border-2 border-dashed border-csc-red' : 'bg-csc-blue-tint'"
                            />
                        </div>
                    </div>
                </div>

                <!--
                    Pagination.

                    Two shapes for one control. The numbered window is a
                    pointer affordance: up to nine 36px-tall targets, which on a
                    390px screen wraps into two rows of digits and asks a thumb
                    to hit a control well under the 44px minimum. Below `sm` the
                    numbers are hidden — not removed, so nothing about the
                    windowing logic changes — and what remains is the pair of
                    controls a phone is actually aiming for, with a plain
                    statement of where they are between them.

                    `py-3` below `sm` is what carries every one of these to
                    44px; the desktop row keeps its tighter `py-2`.
                -->
                <nav
                    v-if="meta.last_page > 1"
                    class="mt-10 flex flex-wrap items-center justify-center gap-2 sm:mt-12"
                    aria-label="Pagination"
                >
                    <Link
                        v-if="meta.current_page > 1"
                        href="/"
                        :data="pageLink(meta.current_page - 1)"
                        :only="['programs', 'filters', 'meta']"
                        preserve-scroll
                        class="rounded-lg border border-csc-line px-4 py-3 text-sm font-semibold text-csc-blue hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue sm:py-2"
                    >
                        Previous
                    </Link>

                    <!--
                        Phones only, and aria-hidden: the same fact is already
                        announced by the "Showing … page x of y" status line
                        above the results, and a screen reader does not need it
                        twice with the page's controls in between.
                    -->
                    <span class="px-2 text-sm text-csc-ink-muted sm:hidden" aria-hidden="true">
                        Page {{ meta.current_page }} of {{ meta.last_page }}
                    </span>

                    <div class="hidden flex-wrap items-center justify-center gap-2 sm:flex">
                        <template v-for="(n, i) in pages" :key="n ?? `gap-${i}`">
                            <!-- A gap in the window. Not focusable, not a control. -->
                            <span v-if="n === null" class="px-2 text-sm text-csc-ink-subtle" aria-hidden="true">…</span>
                            <Link
                                v-else
                                href="/"
                                :data="pageLink(n)"
                                :only="['programs', 'filters', 'meta']"
                                preserve-scroll
                                class="rounded-lg border px-4 py-2 text-sm font-semibold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                :class="
                                    n === meta.current_page
                                        ? 'border-csc-blue bg-csc-blue text-white'
                                        : 'border-csc-line text-csc-blue hover:bg-csc-blue-tint'
                                "
                                :aria-current="n === meta.current_page ? 'page' : undefined"
                                :aria-label="`Page ${n}`"
                            >
                                {{ n }}
                            </Link>
                        </template>
                    </div>

                    <Link
                        v-if="meta.current_page < meta.last_page"
                        href="/"
                        :data="pageLink(meta.current_page + 1)"
                        :only="['programs', 'filters', 'meta']"
                        preserve-scroll
                        class="rounded-lg border border-csc-line px-4 py-3 text-sm font-semibold text-csc-blue hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue sm:py-2"
                    >
                        Next
                    </Link>
                </nav>
            </div>
        </section>

        <!-- The full catalogue view for anonymous visitors. -->
        <ProgramDetailModal :program="selected" @close="selected = null" />

        <!--
            Features.

            The id was "programs", which no longer described anything on this
            section and was actively misdirecting: the header nav, the footer
            quick links and the hero button all point at #upcoming (the actual
            catalogue), so /#programs was the one address that still resolved
            here — to a grid of feature tiles — for anyone holding an old
            bookmark. Renamed to what it is.
        -->
        <section id="features" class="bg-csc-blue-tint py-14 sm:py-20 lg:py-24">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="max-w-3xl">
                    <h2 class="text-3xl font-semibold tracking-tight text-balance text-csc-blue sm:text-4xl">
                        From sign-up to certificate, in one account
                    </h2>
                    <p class="mt-4 text-base leading-relaxed text-pretty text-csc-ink-muted">
                        One account carries you through every CSC training you attend.
                    </p>
                </div>

                <div class="relative mt-12 sm:mt-16">
                    <!--
                        The line the steps sit on. Only where they are in one
                        row: in two columns it would join step two to step three
                        across a line break, which is not a path anyone can read.
                    -->
                    <span
                        class="journey-line absolute top-7 right-[calc(20%-1.5rem)] left-0 hidden h-0.5 bg-csc-blue/25 lg:block"
                        aria-hidden="true"
                    />

                    <ol class="grid gap-x-8 gap-y-10 sm:grid-cols-2 lg:grid-cols-5">
                        <li v-for="step in steps" :key="step.title" class="relative">
                            <Link
                                :href="step.href"
                                class="group flex gap-5 rounded-xl focus-visible:outline-2 focus-visible:outline-offset-8 focus-visible:outline-csc-blue sm:block"
                            >
                                <span
                                    class="grid size-14 shrink-0 place-items-center rounded-full bg-csc-blue text-white shadow-md ring-8 ring-csc-blue-tint transition-colors duration-200 group-hover:bg-csc-red-ink"
                                >
                                    <AppIcon :name="step.icon" size="lg" />
                                </span>

                                <div class="sm:mt-6">
                                    <h3 class="text-lg font-semibold text-csc-blue underline-offset-4 group-hover:underline">
                                        {{ step.title }}
                                    </h3>
                                    <p class="mt-2 text-sm leading-relaxed text-pretty text-csc-ink-muted">
                                        {{ step.description }}
                                    </p>
                                    <!--
                                        Visible at rest, not on hover: a
                                        precondition a visitor only discovers
                                        after clicking has not been disclosed.
                                    -->
                                    <span
                                        v-if="step.requiresAccount"
                                        class="mt-3 inline-flex items-center gap-1.5 text-xs font-medium text-csc-ink-subtle"
                                    >
                                        <AppIcon name="lock" size="sm" />
                                        Sign in required
                                    </span>
                                </div>
                            </Link>
                        </li>
                    </ol>
                </div>
            </div>
        </section>

        <!--
            About.

            The header's "About" link used to land on the figures band alone —
            four numbers, no sentence, nothing that answers what TRAINS is, who
            runs it, or who may register. That is the question an About link is
            asked, and it is a question a government service is expected to
            answer in plain words on the page rather than in a policy PDF.

            The section also has to exist unconditionally, for the same reason
            #upcoming does: the figures below it are now withheld when there is
            nothing true to report, and if the anchor lived on them, /#about
            would go dead on exactly the deployments that have the least other
            context to offer.
        -->
        <section id="about" class="bg-white py-14 sm:py-20 lg:py-24">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="grid items-center gap-12 lg:grid-cols-[minmax(0,1fr)_minmax(0,27rem)] lg:gap-20">
                <div class="max-w-3xl">
                    <h2 class="text-3xl font-semibold tracking-tight text-balance text-csc-blue sm:text-4xl">
                        The Commission’s training records, in one place
                    </h2>
                    <div class="mt-6 space-y-4 text-base leading-relaxed text-pretty text-csc-ink-muted">
                        <p>
                            The Training Information System is operated by the
                            <span class="font-semibold text-csc-ink">{{ office.name }}</span>
                            to publish its training calendar, take registrations, record attendance, and issue
                            the certificates that follow. It replaces the paper nomination forms and spreadsheets
                            that used to carry the same work.
                        </p>
                        <p>
                            Registration is open to personnel of national government agencies, local government
                            units, state universities and colleges, and government-owned corporations within
                            {{ office.region }}, as well as to CSC personnel. Some programs carry a fee and some
                            are limited to supervisory levels — each program page states which.
                        </p>
                        <p>
                            Every certificate issued here carries a verification code. Anyone can
                            <Link href="/verify" class="font-semibold text-csc-blue underline underline-offset-4 hover:text-csc-blue-deep">
                                check a code</Link>
                            against our records — so an employer or an auditor can confirm a certificate without
                            going through this office.
                        </p>
                    </div>

                    <div class="mt-8 flex flex-wrap gap-3">
                        <AppButton href="/#upcoming" variant="ghost">See the training calendar</AppButton>
                        <AppButton href="/#contact" variant="ghost">Contact the office</AppButton>
                    </div>
                </div>

                <!--
                    A drawing of a certificate, plainly a drawing: bars for the
                    body copy and no name, number or signature on it, so nobody
                    can take it for a record. What it is for is the form.
                -->
                <div class="relative mx-auto w-full max-w-md">
                    <div class="overflow-hidden rounded-2xl border border-csc-line bg-white shadow-xl">
                        <div class="relative h-24 bg-csc-blue">
                            <AppRibbon surface="fill-white" class="absolute inset-x-0 -bottom-px h-16" />
                        </div>
                        <div class="px-8 pb-8 text-center">
                            <img
                                src="/images/csc-logo-256.png"
                                alt=""
                                loading="lazy"
                                class="mx-auto h-16 w-auto"
                            />
                            <div class="mt-6 space-y-3" aria-hidden="true">
                                <span class="mx-auto block h-3 w-3/5 rounded-full bg-csc-blue/25" />
                                <span class="mx-auto block h-2 w-4/5 rounded-full bg-csc-line" />
                                <span class="mx-auto block h-2 w-2/3 rounded-full bg-csc-line" />
                            </div>
                            <div class="mt-7 text-left">
                                <h3 class="mb-4 font-semibold text-csc-blue">Holding a certificate? Check it here.</h3>
                                <CertificateCodeForm />
                            </div>
                        </div>
                    </div>
                </div>
                </div>
            </div>
        </section>

        <!--
            Headline figures. Withheld entirely when HomeController has nothing
            it can stand behind — see hasStats. The column count follows the
            number of figures that survived, so three figures do not sit in a
            four-column grid with a hole where the fourth would be.
        -->
        <section v-if="hasStats" class="bg-csc-blue py-10 sm:py-14">
            <div
                class="mx-auto grid max-w-7xl gap-8 px-4 sm:px-6 lg:px-8"
                :class="statsColumns"
            >
                <div v-for="stat in stats" :key="stat.label" class="text-center">
                    <p class="text-3xl font-semibold tracking-tight text-white sm:text-4xl">{{ stat.figure }}</p>
                    <p class="mt-2 text-sm text-white/75">{{ stat.label }}</p>
                </div>
            </div>
        </section>

        <section id="questions" class="bg-white py-14 sm:py-20 lg:py-24">
            <div class="mx-auto grid max-w-7xl gap-8 px-4 sm:px-6 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)] lg:gap-20 lg:px-8">
                <div>
                    <h2 class="text-3xl font-semibold tracking-tight text-balance text-csc-blue sm:text-4xl">
                        Before you register
                    </h2>
                    <p class="mt-4 text-base leading-relaxed text-pretty text-csc-ink-muted">
                        Something else?
                        <a href="/#contact" class="font-semibold text-csc-blue underline underline-offset-4 hover:text-csc-blue-deep">Ask the office</a>.
                    </p>
                </div>

                <div class="divide-y divide-csc-line border-y border-csc-line">
                    <details v-for="item in questions" :key="item.q" class="group">
                        <summary
                            class="flex cursor-pointer list-none items-center justify-between gap-6 rounded-lg py-5 text-lg font-semibold text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue [&::-webkit-details-marker]:hidden"
                        >
                            {{ item.q }}
                            <AppIcon
                                name="chevron-down"
                                class="shrink-0 transition-transform duration-200 group-open:rotate-180"
                            />
                        </summary>
                        <p class="max-w-prose pb-6 text-base leading-relaxed text-pretty text-csc-ink-muted">
                            {{ item.a }}
                        </p>
                    </details>
                </div>
            </div>
        </section>

        <!--
            CTA.

            Every band on this page steps its vertical padding up with the
            viewport rather than carrying the desktop value everywhere. At a
            flat py-20 the five sections spent roughly 800px of a phone on
            nothing — the one screen where scroll is most expensive paying the
            most for air.
        -->
        <section class="bg-csc-blue-tint py-14 sm:py-20">
            <div class="mx-auto max-w-3xl px-4 text-center sm:px-6 lg:px-8">
                <h2 class="text-3xl font-semibold tracking-tight text-balance text-csc-blue sm:text-4xl">
                    Ready to sign up for your next training?
                </h2>
                <p class="mx-auto mt-4 max-w-xl text-base leading-relaxed text-pretty text-csc-ink-muted">
                    Register an account to browse programs offered by the CSC, reserve your slot, and keep every
                    certificate you earn.
                </p>
                <div class="mt-8">
                    <AppButton href="/register" variant="accent" size="lg">Create your account</AppButton>
                </div>
            </div>
        </section>
    </PublicLayout>
</template>
