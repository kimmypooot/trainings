<script setup>
import { computed, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCombobox from '@/Components/AppCombobox.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';

/*
 * Adding and editing are different jobs, so the two halves of this page share
 * little but the layout.
 *
 * Adding is choosing an IMIS employee: staff are managed in IMIS, which signs
 * them in, so their name, address, office and role are read from there rather
 * than typed — the server reads them again on save and accepts only the pick.
 * The list holds only Field and Satellite Office, ORD and HRD staff who have
 * no account yet. There is no password: they sign in through IMIS.
 *
 * IMIS also decides the role: an employee it grants none cannot be added.
 *
 * Editing a linked account is switching it on or off; everything else is shown
 * read-only because IMIS owns it. Only an account IMIS does not manage keeps
 * the editable fields.
 */
const props = defineProps({
    staffUser: { type: Object, default: null },
    roles: { type: Array, required: true },
    fieldOffices: { type: Array, required: true },
    imis: { type: Object, default: () => ({ configured: false, available: false, employees: [] }) },
});

const isEdit = computed(() => props.staffUser !== null);
const linked = computed(() => Boolean(props.staffUser?.imis_linked));

const form = useForm({
    imis_user_id: '',
    name: props.staffUser?.name ?? '',
    email: props.staffUser?.email ?? '',
    role: props.staffUser?.role ?? 'admin',
    field_office_id: props.staffUser?.field_office_id ?? '',
    is_active: props.staffUser?.is_active ?? true,
    password: '',
    password_confirmation: '',
});

const picked = computed(() => props.imis.employees.find((employee) => employee.value === form.imis_user_id) ?? null);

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

const submit = () => {
    if (isEdit.value) {
        form.transform((data) => (linked.value ? { is_active: data.is_active } : data)).put(
            `/admin/users/${props.staffUser.id}`,
        );

        return;
    }

    form.transform(({ imis_user_id }) => ({ imis_user_id })).post('/admin/users');
};

const unavailableMessage = computed(() =>
    props.imis.configured
        ? 'IMIS could not be reached, so its employee list is not available right now. Try again in a moment.'
        : 'IMIS is not connected (IMIS_DIRECTORY_URL and IMIS_DIRECTORY_TOKEN are not set), so staff cannot be added here.',
);
</script>

<template>
    <Head :title="isEdit ? 'Edit Staff Account' : 'New Staff Account'" />

    <AuthenticatedLayout :title="isEdit ? 'Edit Staff Account' : 'New Staff Account'" current="admin-users">
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/admin/users"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Users &amp; Roles
            </Link>

            <AppAlert v-if="isEdit && Object.keys(form.errors).length" tone="danger">
                {{ form.errors.role ?? form.errors.is_active ?? 'Please review the highlighted fields below.' }}
            </AppAlert>

            <!-- Adding: pick the IMIS employee; everything else follows from them. -->
            <form v-if="!isEdit" class="space-y-5" novalidate @submit.prevent="submit">
                <AppAlert v-if="!imis.available" tone="warning" title="IMIS employee list unavailable">
                    {{ unavailableMessage }}
                </AppAlert>

                <AppFormSection
                    title="IMIS Employee"
                    description="Staff come from the Field and Satellite Offices, the Office of the Regional Director and the Human Resource Division."
                >
                    <AppCombobox
                        v-model="form.imis_user_id"
                        label="Employee"
                        :options="imis.employees"
                        placeholder="Type a name or office…"
                        :disabled="!imis.available || imis.employees.length === 0"
                        :hint="
                            imis.available && imis.employees.length === 0
                                ? 'Everyone eligible in IMIS already has a TRAINS account.'
                                : 'Only employees without a TRAINS account are listed.'
                        "
                        :error="form.errors.imis_user_id"
                        empty-text="No eligible IMIS employee matches."
                        required
                    />
                </AppFormSection>

                <AppFormSection v-if="picked" title="Account" description="Read from IMIS. Their next sign-in through IMIS keeps it in step.">
                    <dl class="grid gap-x-5 gap-y-4 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Full Name</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ picked.name }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Email Address</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ picked.email }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">IMIS Office</dt>
                            <dd class="mt-0.5 text-csc-ink">{{ picked.imis_office ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Position</dt>
                            <dd class="mt-0.5 text-csc-ink">{{ picked.position || '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">TRAINS Role</dt>
                            <dd class="mt-0.5">
                                <span class="rounded-full bg-csc-blue-tint px-2.5 py-1 text-xs font-semibold text-csc-blue">
                                    {{ picked.role_label ?? 'None in IMIS' }}
                                </span>
                            </dd>
                        </div>
                        <div v-if="picked.role">
                            <dt class="text-xs text-csc-ink-subtle">Scope</dt>
                            <dd class="mt-0.5 text-csc-ink">
                                {{ picked.field_office ? `${picked.field_office} only` : 'The whole region' }}
                            </dd>
                        </div>
                    </dl>

                    <AppAlert v-if="!picked.role" tone="warning" title="No TRAINS role in IMIS" class="mt-5">
                        Roles are decided in IMIS. Give this employee a role in the Training Information System there,
                        then reload this page.
                    </AppAlert>
                    <AppAlert v-else-if="!picked.usable" tone="danger" class="mt-5">
                        Their IMIS office does not match a TRAINS field office, so a Field Office account would see
                        nobody. Correct their office in IMIS first.
                    </AppAlert>
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton href="/admin/users" variant="ghost">Cancel</AppButton>
                    <AppButton
                        type="submit"
                        :loading="form.processing"
                        :disabled="!picked || !picked.usable"
                        icon="check"
                    >
                        Create Account
                    </AppButton>
                </div>
            </form>

            <!-- Editing. -->
            <form v-else class="space-y-5" novalidate @submit.prevent="submit">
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
