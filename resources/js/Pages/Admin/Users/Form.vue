<script setup>
import { computed, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';

/*
 * Staff are added in IMIS and their account is made at their first sign-in, so
 * this page only edits. A linked account can be switched on or off; everything
 * else is shown read-only because IMIS owns it. Only an account IMIS does not
 * manage keeps the editable fields.
 */
const props = defineProps({
    staffUser: { type: Object, required: true },
    roles: { type: Array, required: true },
    fieldOffices: { type: Array, required: true },
});

const linked = computed(() => Boolean(props.staffUser.imis_linked));

const form = useForm({
    name: props.staffUser.name ?? '',
    email: props.staffUser.email ?? '',
    role: props.staffUser.role ?? 'admin',
    field_office_id: props.staffUser.field_office_id ?? '',
    is_active: props.staffUser.is_active ?? true,
    password: '',
    password_confirmation: '',
});

const labelOf = (options, value) => options.find((option) => option.value === value)?.label;

const linkedDetails = computed(() => [
    { label: 'Full Name', value: props.staffUser.name },
    { label: 'Email Address', value: props.staffUser.email },
    { label: 'TRAINS Role', value: labelOf(props.roles, props.staffUser.role) ?? '—' },
    {
        label: 'Scope',
        value:
            props.staffUser.role === 'field-office'
                ? (labelOf(props.fieldOffices, props.staffUser.field_office_id) ?? 'No office assigned')
                : 'The whole region',
    },
]);

const needsOffice = computed(() => form.role === 'field-office');

// Only a field-office account carries an office assignment.
watch(
    () => form.role,
    (role) => {
        if (role !== 'field-office') {
            form.field_office_id = '';
        }
    }
);

const submit = () =>
    form
        .transform((data) => (linked.value ? { is_active: data.is_active } : data))
        .put(`/admin/users/${props.staffUser.id}`);
</script>

<template>
    <Head title="Edit Staff Account" />

    <AuthenticatedLayout title="Edit Staff Account" current="admin-users">
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/admin/users"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Users &amp; Roles
            </Link>

            <AppAlert v-if="Object.keys(form.errors).length" tone="danger">
                {{ form.errors.role ?? form.errors.is_active ?? 'Please review the highlighted fields below.' }}
            </AppAlert>

            <form class="space-y-5" novalidate @submit.prevent="submit">
                <AppAlert v-if="linked" tone="info" title="Managed in IMIS">
                    Name, email, role and office come from IMIS and update each time the person signs in. Deactivating
                    the account here ends their access to TRAINS right away.
                </AppAlert>

                <AppFormSection v-if="linked" title="Account" description="Read from IMIS. Change these in IMIS.">
                    <dl class="grid gap-x-5 gap-y-4 text-sm sm:grid-cols-2">
                        <div v-for="detail in linkedDetails" :key="detail.label">
                            <dt class="text-xs text-csc-ink-subtle">{{ detail.label }}</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ detail.value }}</dd>
                        </div>
                    </dl>
                </AppFormSection>

                <AppFormSection v-if="!linked" title="Account">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput v-model="form.name" label="Full Name" :error="form.errors.name" required />
                        <AppInput
                            v-model="form.email"
                            label="Email Address"
                            type="email"
                            :error="form.errors.email"
                            required
                        />
                    </div>
                </AppFormSection>

                <AppFormSection v-if="!linked" title="Role and Scope">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppSelect
                            v-model="form.role"
                            label="Role"
                            :options="roles"
                            :error="form.errors.role"
                            required
                        />
                        <AppSelect
                            v-if="needsOffice"
                            v-model="form.field_office_id"
                            label="Field Office"
                            :options="fieldOffices"
                            hint="This account will only see participants from this office."
                            :error="form.errors.field_office_id"
                            required
                        />
                    </div>

                    <p v-if="!needsOffice" class="mt-4 text-xs leading-relaxed text-csc-ink-subtle">
                        This role sees participants across the whole region. Only a Field Office account is
                        limited to one office.
                    </p>
                </AppFormSection>

                <!-- A linked account signs in through IMIS and has no password to reset. -->
                <AppFormSection v-if="!linked" title="Reset Password" description="Leave blank to keep the current password.">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput
                            v-model="form.password"
                            label="Password"
                            type="password"
                            :error="form.errors.password"
                        />
                        <AppInput
                            v-model="form.password_confirmation"
                            label="Confirm Password"
                            type="password"
                            :error="form.errors.password_confirmation"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="Status">
                    <label class="flex items-start gap-3 text-sm text-csc-ink">
                        <input
                            v-model="form.is_active"
                            type="checkbox"
                            class="mt-0.5 size-4 shrink-0 rounded border-csc-line accent-csc-blue"
                        />
                        <span class="leading-relaxed">
                            Active — a deactivated account cannot sign in, but its records stay intact.
                        </span>
                    </label>
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton href="/admin/users" variant="ghost">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing" icon="check">
                        Save Changes
                    </AppButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
