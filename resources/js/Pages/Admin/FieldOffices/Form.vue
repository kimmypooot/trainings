<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

const props = defineProps({
    fieldOffice: { type: Object, default: null },
    types: { type: Array, required: true },
});

const isEdit = computed(() => props.fieldOffice !== null);

const form = useForm({
    code: props.fieldOffice?.code ?? '',
    name: props.fieldOffice?.name ?? '',
    type: props.fieldOffice?.type ?? 'field_office',
    province: props.fieldOffice?.province ?? '',
    jurisdiction: props.fieldOffice?.jurisdiction ?? '',
    address: props.fieldOffice?.address ?? '',
    contact_number: props.fieldOffice?.contact_number ?? '',
    email: props.fieldOffice?.email ?? '',
    head_name: props.fieldOffice?.head_name ?? '',
    head_position: props.fieldOffice?.head_position ?? '',
    is_active: props.fieldOffice?.is_active ?? true,
    remarks: props.fieldOffice?.remarks ?? '',
});

const submit = () => {
    if (isEdit.value) {
        form.put(`/admin/field-offices/${props.fieldOffice.id}`);

        return;
    }

    form.post('/admin/field-offices');
};
</script>

<template>
    <Head :title="isEdit ? 'Edit Field Office' : 'New Field Office'" />

    <AuthenticatedLayout
        :title="isEdit ? 'Edit Field Office' : 'New Field Office'"
        current="admin-field-offices"
    >
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/admin/field-offices"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Field Offices
            </Link>

            <AppAlert v-if="Object.keys(form.errors).length" tone="danger">
                Please review the highlighted fields below.
            </AppAlert>

            <form class="space-y-5" novalidate @submit.prevent="submit">
                <AppFormSection title="Office Details">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput
                            v-model="form.code"
                            label="Code"
                            hint="Short identifier, e.g. lfoi."
                            :error="form.errors.code"
                            required
                        />
                        <AppSelect
                            v-model="form.type"
                            label="Type"
                            :options="types"
                            :error="form.errors.type"
                            required
                        />

                        <div class="sm:col-span-2">
                            <AppInput v-model="form.name" label="Name" :error="form.errors.name" required />
                        </div>

                        <AppInput
                            v-model="form.province"
                            label="Primary Province"
                            :error="form.errors.province"
                            required
                        />
                        <AppInput
                            v-model="form.jurisdiction"
                            label="Jurisdiction"
                            hint="Comma-separated provinces covered."
                            :error="form.errors.jurisdiction"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="Contact">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput v-model="form.email" label="Email" type="email" :error="form.errors.email" />
                        <AppInput
                            v-model="form.contact_number"
                            label="Contact Number"
                            :error="form.errors.contact_number"
                        />
                        <div class="sm:col-span-2">
                            <AppInput v-model="form.address" label="Address" :error="form.errors.address" />
                        </div>
                        <AppInput v-model="form.head_name" label="Office Head" :error="form.errors.head_name" />
                        <AppInput
                            v-model="form.head_position"
                            label="Head Position"
                            :error="form.errors.head_position"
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
                            Active — participants can select this office on their profile. Inactive offices stay
                            on existing records but cannot be newly chosen.
                        </span>
                    </label>
                </AppFormSection>

                <AppFormSection title="Remarks">
                    <AppTextarea
                        v-model="form.remarks"
                        label="Remarks"
                        hint="Internal notes, shown on the office detail page."
                        :error="form.errors.remarks"
                        maxlength="1000"
                    />
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton href="/admin/field-offices" variant="ghost">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing" icon="check">
                        {{ isEdit ? 'Save Changes' : 'Add Office' }}
                    </AppButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
