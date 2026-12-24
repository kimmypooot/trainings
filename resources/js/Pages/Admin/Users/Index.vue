<script setup>
import { computed, ref } from 'vue';
import { Deferred, Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppInput from '@/Components/AppInput.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppSkeleton from '@/Components/AppSkeleton.vue';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    users: { type: Object, required: true },
    filters: { type: Object, required: true },
    roles: { type: Array, required: true },
    // The whole staff roll, not the filtered page — see the controller.
    summary: { type: Object, required: true },
    // HRD sees the same directory without the controls — administering the
    // accounts is superadmin's. The routes enforce it; this keeps the page
    // from offering buttons that would 403.
    canManage: { type: Boolean, default: false },
    // Deferred. Who IMIS gives a role but has not signed in; null when IMIS cannot be read.
    awaiting: { type: Array, default: undefined },
});

const page = usePage();
const error = computed(() => page.props.errors?.user);

const search = ref(props.filters.search ?? '');
const role = ref(props.filters.role ?? '');

// `roles` is the dropdown's own option list and `canManage` a role check —
// neither moves when the directory is narrowed, so neither is reloaded.
const { filtering } = useFilters({
    url: '/admin/users',
    only: ['users', 'filters'],
    watch: [search, role],
    query: () => ({
        search: search.value || undefined,
        role: role.value || undefined,
    }),
});

const filtered = computed(() => Boolean(search.value || role.value));

const clearFilters = () => {
    search.value = '';
    role.value = '';
};

// The whole list is already here, so the same two filters narrow it in place.
const awaitingShown = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return (props.awaiting ?? []).filter(
        (person) => (!role.value || person.role === role.value) && person.name.toLowerCase().includes(needle),
    );
});

const confirming = ref(null);
const processing = ref(false);

/*
 * What can be done to one staff account, listed once for both layouts.
 *
 * An account cannot deactivate itself — signing yourself out of the system
 * you administer is never the thing that was meant — so its own row offers
 * the edit alone.
 */
const actionsFor = (user) => [
    { label: 'Edit', icon: 'pencil', href: user.edit_url },
    ...(user.is_self
        ? []
        : [
              user.is_active
                  ? { label: 'Deactivate', icon: 'lock', tone: 'danger', onClick: () => (confirming.value = user) }
                  : { label: 'Activate', icon: 'check', tone: 'success', onClick: () => (confirming.value = user) },
          ]),
];

const dialog = computed(() => {
    if (!confirming.value) return null;

    const user = confirming.value;
    const who = user.name ?? user.email;

    return user.is_active
        ? {
              title: `Deactivate ${who}?`,
              description: 'They will not be able to sign in. Their role and office assignment are kept.',
              confirmLabel: 'Deactivate',
          }
        : {
              title: `Activate ${who}?`,
              description: 'They will be able to sign in again.',
              confirmLabel: 'Activate',
          };
});

const confirm = () => {
    processing.value = true;
    router.post(
        `/admin/users/${confirming.value.id}/toggle`,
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
    <Head title="Users & Roles" />

    <AuthenticatedLayout title="Users &amp; Roles" current="admin-users">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <AppStatTile label="Staff Accounts" :value="summary.total" icon="users" />
                <AppStatTile
                    label="Active"
                    :value="summary.active"
                    icon="check-circle"
                    tone="success"
                    :caption="
                        summary.total - summary.active > 0
                            ? `${summary.total - summary.active} deactivated`
                            : 'Nobody locked out'
                    "
                />
                <!--
                    Staff sign in through IMIS, so an account with no IMIS link
                    is one nobody can open. Amber while there are any.
                -->
                <AppStatTile
                    label="Not Linked to IMIS"
                    :value="summary.unlinked"
                    icon="link"
                    :tone="summary.unlinked > 0 ? 'warning' : 'success'"
                    :caption="summary.unlinked > 0 ? 'Not tied to an IMIS employee' : 'Every account is linked'"
                />
                <!--
                    An account created and never used is either an onboarding
                    that stalled or a credential sitting unclaimed. Amber while
                    there are any, because both want chasing.
                -->
                <AppStatTile
                    label="Never Signed In"
                    :value="summary.never_signed_in"
                    icon="clock"
                    :tone="summary.never_signed_in > 0 ? 'warning' : 'success'"
                    :caption="summary.never_signed_in > 0 ? 'Created but never used' : 'Every account has been used'"
                />
            </div>

            <div class="rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap lg:flex-nowrap">
                    <AppInput
                        v-model="search"
                        label=""
                        type="search"
                        placeholder="Search by name or email…"
                        aria-label="Search staff accounts"
                        class="min-w-0 flex-1 sm:min-w-56"
                    />
                    <AppSelect
                        v-model="role"
                        label=""
                        aria-label="Filter by role"
                        placeholder="All roles"
                        :options="roles"
                        class="sm:w-52"
                    />
                    <div class="flex flex-wrap gap-2">
                        <AppButton v-if="filtered" variant="ghost" icon="close" @click="clearFilters">
                            Clear filters
                        </AppButton>
                    </div>
                </div>
            </div>

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <h2 class="sr-only">Staff accounts</h2>

                <AppCard v-if="!users.data.length" :padded="false">
                    <AppEmptyState
                        :title="filtered ? 'No staff accounts match' : 'No staff accounts yet'"
                        :description="
                            filtered
                                ? 'Clear the filters to see every account.'
                                : 'Staff appear here after their first sign-in from IMIS.'
                        "
                        icon="users"
                    >
                        <template v-if="filtered" #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">
                                Clear filters
                            </AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <template v-else>
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="user in users.data"
                            :key="user.id"
                            class="grid gap-3 p-4 transition-colors duration-150 first:rounded-t-xl last:rounded-b-xl hover:bg-csc-blue-tint/40 sm:px-5 md:grid-cols-2 xl:items-center xl:gap-5 xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1.2fr)_minmax(0,1fr)_5rem]"
                            :class="user.is_active ? '' : 'bg-csc-mist'"
                        >
                            <div class="min-w-0 text-xs wrap-anywhere">
                                <p class="text-sm font-semibold text-csc-ink">
                                    {{ user.name ?? '—' }}
                                    <span v-if="user.is_self" class="text-xs font-normal text-csc-ink-subtle">(you)</span>
                                </p>
                                <p class="mt-0.5 text-csc-ink-subtle">{{ user.email }}</p>
                                <!-- An active account is the ordinary case, so only the others are flagged. -->
                                <AppBadge v-if="!user.is_active" status="cancelled" label="Deactivated" class="mt-1.5" />
                            </div>

                            <div class="min-w-0 text-xs text-csc-ink-subtle">
                                <p class="text-sm text-csc-ink">{{ user.role_label }}</p>
                                <p class="mt-0.5">{{ user.field_office ?? (user.role === 'field-office' ? 'No office assigned' : 'The whole region') }}</p>
                            </div>

                            <p class="text-xs text-csc-ink-subtle">
                                {{ user.last_login_at ? `Last sign-in ${user.last_login_at}` : 'Never signed in' }}
                            </p>

                            <template v-if="canManage">
                                <AppRowActions :actions="actionsFor(user)" class="hidden! xl:flex!" />
                                <AppRowActions
                                    :actions="actionsFor(user)"
                                    layout="card"
                                    class="border-t border-csc-line pt-3 md:col-span-2 xl:hidden!"
                                />
                            </template>
                        </li>
                    </ul>

                    <AppPagination :pagination="users" label="staff accounts" class="pt-2" />
                </template>
            </div>

            <AppCard
                title="Has access, not signed in yet"
                subtitle="Staff are added by giving them a TRAINS role in IMIS. Their account is made the first time they open TRAINS from the IMIS portal."
            >
                <Deferred data="awaiting">
                    <template #fallback>
                        <AppSkeleton variant="list" :count="3" label="Loading the IMIS list" />
                    </template>

                    <AppAlert v-if="awaiting === null" tone="warning" title="IMIS employee list unavailable">
                        IMIS could not be read just now. Staff can still sign in from the IMIS portal.
                    </AppAlert>
                    <p v-else-if="!awaitingShown.length" class="text-sm text-csc-ink-muted">
                        {{ awaiting?.length ? 'Nobody here matches the filters.' : 'Everyone with a role has signed in.' }}
                    </p>
                    <ul v-else class="divide-y divide-csc-line">
                        <li
                            v-for="person in awaitingShown"
                            :key="person.id"
                            class="grid gap-1 py-3 text-xs text-csc-ink-subtle wrap-anywhere sm:grid-cols-2 sm:gap-5"
                        >
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-csc-ink">{{ person.name }}</p>
                                <p v-if="person.problem" class="mt-0.5 font-medium text-danger">{{ person.problem }}</p>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm text-csc-ink">{{ person.role_label }}</p>
                                <p class="mt-0.5">{{ person.office ?? '—' }}</p>
                            </div>
                        </li>
                    </ul>
                </Deferred>
            </AppCard>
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
