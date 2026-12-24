<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppStatTile from '@/Components/AppStatTile.vue';

const props = defineProps({
    fieldOffice: { type: Object, required: true },
    stats: { type: Object, required: true },
    recent: { type: Array, required: true },
});

// Money is a currency amount, not a bare integer: thousand separators and two
// decimal places, as everywhere else in the app.
const money = (value) =>
    Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const jurisdiction = props.fieldOffice.jurisdiction.join(', ') || props.fieldOffice.province;
</script>

<template>
    <Head :title="fieldOffice.name" />

    <AuthenticatedLayout title="Field Office" current="admin-field-offices">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/field-offices"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Field Offices
            </Link>

            <AppCard>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h2 class="text-xl font-semibold tracking-tight text-csc-blue">{{ fieldOffice.name }}</h2>
                        <p class="mt-0.5 text-sm text-csc-ink-muted">
                            {{ fieldOffice.code.toUpperCase() }}, {{ fieldOffice.type_label }}
                        </p>
                        <AppBadge
                            :status="fieldOffice.is_active ? 'verified' : 'cancelled'"
                            :label="fieldOffice.is_active ? 'Active' : 'Inactive'"
                            class="mt-2"
                        />
                    </div>

                    <AppButton :href="fieldOffice.edit_url" size="sm" variant="ghost" icon="pencil">Edit Office</AppButton>
                </div>

                <dl class="mt-5 grid gap-x-8 gap-y-4 border-t border-csc-line pt-5 text-sm wrap-anywhere sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Office Head</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">
                            {{ fieldOffice.head_name ?? '—' }}
                            <span v-if="fieldOffice.head_position" class="block text-xs font-normal text-csc-ink-muted">
                                {{ fieldOffice.head_position }}
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Email</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">
                            <a v-if="fieldOffice.email" :href="`mailto:${fieldOffice.email}`" class="text-csc-blue hover:underline">
                                {{ fieldOffice.email }}
                            </a>
                            <span v-else>—</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Contact Number</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ fieldOffice.contact_number ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Primary Province</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ fieldOffice.province ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Jurisdiction</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ jurisdiction }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Address</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ fieldOffice.address ?? '—' }}</dd>
                    </div>
                    <div v-if="fieldOffice.remarks" class="sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs text-csc-ink-subtle">Remarks</dt>
                        <dd class="mt-0.5 whitespace-pre-line text-csc-ink">{{ fieldOffice.remarks }}</dd>
                    </div>
                </dl>
            </AppCard>

            <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <AppStatTile label="Participants" :value="stats.participants" icon="users" />
                <AppStatTile label="Assigned Staff" :value="stats.staff" icon="user" />
                <AppStatTile label="Registrations" :value="stats.registrations" icon="list" />
                <AppStatTile label="Fees Settled" :value="stats.settled" icon="check-circle" :tone="stats.settled > 0 ? 'success' : 'brand'" />
                <AppStatTile
                    label="Awaiting Payment"
                    :value="stats.outstanding"
                    icon="clock"
                    :tone="stats.outstanding > 0 ? 'warning' : 'brand'"
                />
                <AppStatTile
                    label="Collected"
                    :value="`₱${money(stats.collected)}`"
                    icon="card"
                    :tone="Number(stats.collected) > 0 ? 'success' : 'brand'"
                />
            </div>

            <AppCard title="Recent Registrations" :padded="recent.length > 0">
                <ul v-if="recent.length" class="divide-y divide-csc-line">
                    <li
                        v-for="registration in recent"
                        :key="registration.id"
                        class="flex flex-wrap items-center justify-between gap-3 py-3.5 first:pt-0 last:pb-0"
                    >
                        <div class="min-w-0">
                            <Link
                                :href="registration.roster_url"
                                class="text-sm font-medium text-csc-blue hover:underline"
                            >
                                {{ registration.training }}
                            </Link>
                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                {{ registration.participant }}, registered {{ registration.registered_at }}
                            </p>
                        </div>
                        <AppBadge :status="registration.status" :label="registration.status_label" />
                    </li>
                </ul>

                <AppEmptyState
                    v-else
                    title="No registrations yet"
                    description="Participants from this office have not registered for any training."
                    icon="bookmark"
                />
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>