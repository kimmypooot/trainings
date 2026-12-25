<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppAvatar from '@/Components/AppAvatar.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { dateParts, formatDateRange } from '@/dateRange';

const props = defineProps({
    participant: { type: Object, required: true },
    trainingStats: { type: Object, required: true },
    registrations: { type: Array, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const error = computed(() => page.props.errors?.participant);

const personal = [
    ['Date of Birth', 'date_of_birth'],
    ['Sex', 'sex'],
    ['Civil Status', 'civil_status'],
    ['Person with Disability', 'is_pwd'],
];

const employment = [
    ['Position Title', 'position_title'],
    ['Salary Grade', 'salary_grade'],
    ['Agency', 'organization_name'],
    ['Sector', 'sector'],
    ['Region', 'region'],
    ['Province', 'province'],
    ['City / Municipality', 'city_municipality'],
    ['CSC Field Office', 'csc_field_office'],
    ['Position Level', 'position_level'],
    ['Nature of Appointment', 'employment_status'],
    ['Agency Address', 'organization_address'],
];

// How this participant gets in. Worth naming rather than assuming a password:
// a Google-only account has none, and the reset link would land them on a form
// they cannot use — which is why the server refuses it.
const signInMethod = computed(() => {
    if (props.participant.has_password && props.participant.has_google) return 'Password and Google';

    return props.participant.has_google ? 'Google only' : 'Password';
});

const tile = (date) => {
    const { day, month } = dateParts(date);

    return { day, month };
};

const confirming = ref(null);
const processing = ref(false);

const dialog = computed(() => {
    if (!confirming.value) return null;

    const who = props.participant.name ?? props.participant.email;

    if (confirming.value === 'reset') {
        return {
            title: 'Send a password reset link?',
            description: `${who} will receive a single-use link at ${props.participant.email}. Their current password keeps working until they use it.`,
            confirmLabel: 'Send reset link',
        };
    }

    return props.participant.is_active
        ? {
              title: `Deactivate ${who}?`,
              description:
                  'They will not be able to sign in. Existing registrations and certificates are left as they are.',
              confirmLabel: 'Deactivate',
          }
        : {
              title: `Activate ${who}?`,
              description: 'They will be able to sign in again.',
              confirmLabel: 'Activate',
          };
});

const confirm = () => {
    const url =
        confirming.value === 'reset'
            ? `/admin/participants/${props.participant.id}/password-reset`
            : `/admin/participants/${props.participant.id}/toggle`;

    processing.value = true;
    router.post(
        url,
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
    <Head :title="participant.name ?? participant.email" />

    <AuthenticatedLayout title="Participant" current="admin-participants">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/participants"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Manage Participants
            </Link>

            <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>

            <!--
                Who they are on the left, what they have done on the right. The
                left half stays in view: every question asked over the phone
                starts with confirming whose record is open.
            -->
            <div class="grid items-start gap-5 xl:grid-cols-[19rem_minmax(0,1fr)]">
                <AppCard class="xl:sticky xl:top-20">
                    <div class="flex items-center gap-4 xl:flex-col xl:items-start">
                        <AppAvatar :name="participant.name ?? participant.email" :src="participant.avatar" size="lg" />
                        <div class="min-w-0">
                            <h2 class="text-lg leading-snug font-semibold break-words text-csc-blue">
                                {{ participant.name ?? participant.email }}
                            </h2>
                            <p v-if="participant.profile?.position_title" class="mt-0.5 text-xs text-csc-ink-muted">
                                {{ participant.profile.position_title }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-3 flex flex-wrap gap-1.5">
                        <AppBadge
                            :status="participant.is_active ? 'verified' : 'cancelled'"
                            :label="participant.is_active ? 'Active' : 'Deactivated'"
                        />
                        <AppBadge
                            :status="participant.email_verified ? 'verified' : 'pending'"
                            :label="participant.email_verified ? 'Email verified' : 'Email unverified'"
                        />
                    </div>

                    <ul class="mt-4 space-y-2 text-sm">
                        <li class="flex items-start gap-2">
                            <AppIcon name="envelope" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                            <a :href="`mailto:${participant.email}`" class="min-w-0 break-all text-csc-blue hover:underline">{{ participant.email }}</a>
                        </li>
                        <li v-if="participant.profile?.mobile_number" class="flex items-start gap-2">
                            <AppIcon name="phone" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                            <a :href="`tel:${participant.profile.mobile_number}`" class="text-csc-blue hover:underline">{{ participant.profile.mobile_number }}</a>
                        </li>
                    </ul>

                    <dl class="mt-4 grid gap-3 border-t border-csc-line pt-4 text-sm grid-cols-2 sm:grid-cols-3 xl:grid-cols-1">
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Signs in with</dt>
                            <dd class="font-medium text-csc-ink">{{ signInMethod }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Last sign-in</dt>
                            <dd class="font-medium text-csc-ink">{{ participant.last_login_at ?? 'Never' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Account created</dt>
                            <dd class="font-medium text-csc-ink">{{ participant.joined_at ?? '—' }}</dd>
                        </div>
                    </dl>

                    <div v-if="can.manage" class="mt-4 flex flex-wrap gap-2 border-t border-csc-line pt-4 xl:flex-col">
                        <AppButton :href="participant.edit_url" size="sm" icon="pencil">Edit Profile</AppButton>
                        <AppButton size="sm" variant="ghost" icon="key" @click="confirming = 'reset'">
                            Reset Password
                        </AppButton>
                        <AppButton
                            size="sm"
                            variant="ghost"
                            :icon="participant.is_active ? 'lock' : 'check'"
                            @click="confirming = 'toggle'"
                        >
                            {{ participant.is_active ? 'Deactivate' : 'Activate' }}
                        </AppButton>
                    </div>
                </AppCard>

                <div class="min-w-0 space-y-5">
                    <AppAlert v-if="!participant.profile_complete" tone="warning">
                        This participant has not completed their profile yet.
                    </AppAlert>

                    <AppAlert v-if="participant.profile?.food_restrictions" tone="warning" title="Food restrictions">
                        {{ participant.profile.food_restrictions }}
                    </AppAlert>

                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <AppStatTile label="Total Registrations" :value="trainingStats.total" icon="list" />
                        <AppStatTile
                            label="Fees Settled"
                            :value="trainingStats.settled"
                            icon="check-circle"
                            :tone="trainingStats.settled > 0 ? 'success' : 'brand'"
                        />
                        <AppStatTile
                            label="Awaiting Payment"
                            :value="trainingStats.awaiting_payment"
                            icon="clock"
                            :tone="trainingStats.awaiting_payment > 0 ? 'warning' : 'brand'"
                        />
                        <AppStatTile label="Promissory Notes" :value="trainingStats.promissory" icon="document" />
                    </div>

                    <AppCard title="Training History" :padded="registrations.length > 0">
                        <!--
                            The whole record as a file, for when a participant asks what
                            they have attended or an agency asks what CSC has delivered
                            to its staff. Offered only when there is something to export.
                        -->
                        <template v-if="registrations.length" #action>
                            <AppButton
                                :href="participant.history_export_url"
                                external
                                size="sm"
                                variant="ghost"
                                icon="download"
                            >
                                Export History
                            </AppButton>
                        </template>

                        <ul v-if="registrations.length" class="divide-y divide-csc-line">
                            <li v-for="registration in registrations" :key="registration.id" class="flex gap-4 py-4 first:pt-0 last:pb-0">
                                <AppDateTile v-bind="tile(registration.starts_at)" />
                                <div class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                    <div class="min-w-0">
                                        <Link
                                            :href="registration.roster_url"
                                            class="text-sm font-semibold text-csc-blue hover:underline"
                                        >
                                            {{ registration.title }}
                                        </Link>
                                        <p class="mt-0.5 text-xs text-csc-ink-muted">
                                            {{ formatDateRange(registration.starts_at, registration.ends_at) }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                            Registered {{ registration.registered_at }}
                                        </p>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5">
                                        <!-- One status, as on the roster. A finished course is said beside the fee. -->
                                        <AppBadge v-bind="registration.badge" />
                                        <AppBadge
                                            v-if="registration.status === 'completed' && registration.badge.status !== 'completed'"
                                            status="completed"
                                        />
                                    </div>
                                </div>
                            </li>
                        </ul>

                        <AppEmptyState
                            v-else
                            title="No training history"
                            description="This participant has not registered for any training yet."
                            icon="bookmark"
                        />
                    </AppCard>

                    <template v-if="participant.profile">
                        <AppCard
                            v-for="section in [
                                { title: 'Employment Details', fields: employment },
                                { title: 'Personal Information', fields: personal },
                            ]"
                            :key="section.title"
                            :title="section.title"
                        >
                            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 text-sm lg:grid-cols-3">
                                <div v-for="[label, key] in section.fields" :key="key" class="min-w-0">
                                    <dt class="text-xs text-csc-ink-subtle">{{ label }}</dt>
                                    <dd class="mt-0.5 font-medium break-words text-csc-ink">{{ participant.profile[key] ?? '—' }}</dd>
                                </div>
                            </dl>
                        </AppCard>
                    </template>
                </div>
            </div>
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
