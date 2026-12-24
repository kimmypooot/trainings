<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppBrandBackdrop from '@/Components/AppBrandBackdrop.vue';
import AppIcon from '@/Components/AppIcon.vue';

defineProps({
    /**
     * Whether a signed-in user is looking at this. Passed directly by
     * EnsureSiteIsAvailable — the middleware runs before Inertia's shared props
     * are assembled, so `auth.user` is not available on this page.
     */
    authenticated: { type: Boolean, default: false },
    // The optional message the superadmin wrote on the maintenance switch.
    // Absent on a direct visit to /maintenance, and the page has its own copy.
    message: { type: String, default: null },
    /**
     * Office contact details, passed explicitly for the same reason as
     * `authenticated`: no shared props exist this early in the pipeline. The
     * default keeps a direct visit to /maintenance from rendering "undefined"
     * where an email address should be.
     */
    office: {
        type: Object,
        default: () => ({ name: 'Civil Service Commission', email: null, phone: null }),
    },
});

/**
 * Routes EnsureSiteIsAvailable deliberately leaves open. Someone landing here
 * mid-training needs to know these still work — otherwise they assume the whole
 * system is down and start phoning the office.
 */
const stillAvailable = [
    {
        icon: 'certificate',
        label: 'Certificate verification',
        description: 'Checking that a printed certificate is genuine at a venue still works.',
    },
    {
        icon: 'qr',
        label: 'Attendance station',
        description: 'The venue check-in station keeps working for the session in progress.',
    },
    {
        icon: 'envelope',
        label: 'Emailed links',
        description: 'Account verification and password reset links sent by email are unaffected.',
    },
];
</script>

<template>
    <div class="relative flex min-h-screen flex-col overflow-hidden bg-csc-blue">
        <Head title="Under Maintenance" />

        <AppBrandBackdrop priority />

        <main class="relative flex flex-1 items-center justify-center px-4 py-12 sm:px-6">
            <div class="w-full max-w-5xl overflow-hidden rounded-xl border border-white/10 bg-white shadow-xl">
                <header class="flex items-center gap-3 border-b border-csc-line bg-csc-blue-tint/60 px-6 py-3 sm:px-10">
                    <!--
                        The 256px rendition, like every other logo in the app —
                        not the 4499×4269 master. This masthead is 36px tall,
                        and the master is a quarter of a megabyte that paints
                        itself in visibly on the one page a visitor reaches
                        precisely when things are already slow.
                    -->
                    <img src="/images/csc-logo-256.png" alt="Civil Service Commission" class="h-9 w-auto shrink-0" />
                    <div class="min-w-0">
                        <p class="text-xs font-semibold tracking-wide text-csc-blue uppercase">
                            {{ office.name }}
                        </p>
                        <p class="mt-0.5 text-xs text-csc-ink-subtle">Training Information System</p>
                    </div>
                </header>

                <!-- What happened on the left, what still works on the right. -->
                <div class="grid md:grid-cols-2">
                    <div class="flex flex-col px-6 py-8 sm:px-10">
                        <!-- The icon sits above the copy on a phone, where beside it would cost a third of the line. -->
                        <div class="flex flex-col gap-4 sm:flex-row">
                            <span
                                class="flex size-14 shrink-0 items-center justify-center rounded-full bg-csc-blue-tint text-csc-blue"
                            >
                                <AppIcon name="clock" size="lg" />
                            </span>
                            <div class="min-w-0">
                                <h1 class="text-2xl font-bold tracking-tight text-csc-ink">We'll be back shortly</h1>
                                <!-- pre-line: the message is typed in a textarea, line breaks and all. -->
                                <p class="mt-2 text-base leading-relaxed whitespace-pre-line text-csc-ink-muted">{{
                                    message
                                        || 'The CSC TRAINS portal is temporarily unavailable while we carry out scheduled maintenance. Your records, registrations and certificates are safe.'
                                }}</p>
                            </div>
                        </div>

                        <div v-if="office.email || office.phone" class="mt-auto pt-8">
                            <h2 class="text-xs font-semibold tracking-wide text-csc-ink-subtle uppercase">Urgent concerns</h2>
                            <div class="mt-3 flex flex-col gap-2 text-base">
                                <!--
                                    From config/office.php, passed explicitly by
                                    EnsureSiteIsAvailable — this page renders
                                    before Inertia's shared props exist, so it
                                    cannot reach `office` the way every other
                                    page does.

                                    Both of these were hard-coded, and both were
                                    wrong: a generic mailbox and the Central
                                    Office trunkline in Quezon City, on the one
                                    page a stuck participant in Eastern Visayas
                                    actually reads.
                                -->
                                <a
                                    v-if="office.email"
                                    :href="`mailto:${office.email}`"
                                    class="inline-flex min-w-0 items-center gap-2 font-medium break-all text-csc-blue hover:underline"
                                >
                                    <AppIcon name="envelope" class="shrink-0" />
                                    {{ office.email }}
                                </a>
                                <!-- Omitted rather than guessed when unset; see config/office.php. -->
                                <a
                                    v-if="office.phone"
                                    :href="`tel:${office.phone.replace(/[^+\d]/g, '')}`"
                                    class="inline-flex min-w-0 items-center gap-2 font-medium break-all text-csc-blue hover:underline"
                                >
                                    <AppIcon name="phone" class="shrink-0" />
                                    {{ office.phone }}
                                </a>
                            </div>
                        </div>

                        <!--
                            Signed in and still seeing this: they are a participant,
                            since staff pass straight through. /login would bounce
                            them back here via the guest redirect, so offer the way
                            out instead.
                        -->
                        <div class="mt-6 border-t border-csc-line pt-5">
                            <template v-if="authenticated">
                                <p class="text-sm text-csc-ink-subtle">
                                    You're signed in, but the portal is closed to participants during maintenance.
                                </p>
                                <Link
                                    href="/logout"
                                    method="post"
                                    as="button"
                                    type="button"
                                    class="mt-2 inline-flex items-center gap-1.5 text-base font-semibold text-csc-blue hover:underline"
                                >
                                    <AppIcon name="sign-out" class="shrink-0" />
                                    Sign out
                                </Link>
                            </template>
                            <p v-else class="text-sm text-csc-ink-subtle">
                                CSC staff can
                                <Link href="/login" class="font-semibold text-csc-blue hover:underline">sign in here</Link>.
                            </p>
                        </div>
                    </div>

                    <aside
                        class="flex flex-col border-t border-csc-line bg-csc-blue-tint/50 px-6 py-8 sm:px-10 md:border-t-0 md:border-l"
                    >
                        <h2 class="text-xs font-semibold tracking-wide text-csc-ink-subtle uppercase">Still available</h2>
                        <ul class="mt-5 space-y-5">
                            <li v-for="item in stillAvailable" :key="item.label" class="flex gap-3">
                                <span
                                    class="mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-csc-blue ring-1 ring-csc-line"
                                >
                                    <AppIcon :name="item.icon" />
                                </span>
                                <div class="min-w-0">
                                    <p class="text-base font-medium text-csc-ink">{{ item.label }}</p>
                                    <p class="text-sm leading-relaxed text-csc-ink-subtle">{{ item.description }}</p>
                                </div>
                            </li>
                        </ul>
                        <p class="mt-auto pt-6 text-sm leading-relaxed text-csc-ink-subtle">
                            These stay open so a session in progress is never interrupted mid-training.
                        </p>
                    </aside>
                </div>
            </div>
        </main>

        <footer class="relative pb-6 text-center text-xs text-white/70">
            &copy; {{ new Date().getFullYear() }} {{ office.name }}
        </footer>
    </div>
</template>
