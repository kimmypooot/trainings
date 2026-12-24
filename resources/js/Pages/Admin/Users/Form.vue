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
 * Editing keeps the role, office and status controls a superadmin needs to
 * correct or switch off an account. Name and address stay editable for the
 * accounts IMIS does not manage; for a linked one they are rewritten from IMIS
 * at every sign-in, which the page says rather than leaving a superadmin to
 * find out.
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
        form.put(`/admin/users/${props.staffUser.id}`);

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
                {{ form.errors.role ?? 'Please review the highlighted fields below.' }}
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
                                    {{ picked.role_label ?? '—' }}
                                </span>
                                <p class="mt-1.5 text-xs text-csc-ink-subtle">
                                    {{ picked.role_granted ? 'As granted in IMIS.' : 'From their office; IMIS grants none yet.' }}
                                </p>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Scope</dt>
                            <dd class="mt-0.5 text-csc-ink">
                                {{ picked.field_office ? `${picked.field_office} only` : 'The whole region' }}
                            </dd>
                        </div>
                    </dl>

                    <AppAlert v-if="!picked.usable" tone="danger" class="mt-5">
                        Their IMIS office does not match a TRAINS field office, so a Field Office account would see
                        nobody. Correct their office in IMIS first.
                    </AppAlert>
                    <p v-else-if="!picked.role_granted" class="mt-5 text-xs leading-relaxed text-csc-ink-subtle">
                        They sign in from the IMIS portal once IMIS grants them access to the Training Information
                        System. IMIS's grant decides their role from then on.
                    </p>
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
                    This account is linked to IMIS. Its name, email, role and office are rewritten from IMIS each time
                    the person signs in, so lasting changes belong there. Deactivating it here still ends their access
                    to TRAINS.
                </AppAlert>

                <AppFormSection title="Account">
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

                <AppFormSection title="Role and Scope">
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
