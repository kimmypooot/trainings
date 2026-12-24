<script setup>
/** Create or edit one subject matter expert. */
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

const props = defineProps({
    expert: { type: Object, default: null },
});

const isEdit = computed(() => Boolean(props.expert?.id));

/*
 * Most experts are the office's own staff, so this office is the useful
 * default — but it was typed in as Regional Office VIII, which on any other
 * deployment would seed the wrong organisation into every expert record
 * created by someone who did not think to change it. Unlike the chrome
 * elsewhere in Tier 1 this one is written to the database, so a wrong default
 * outlives the page that offered it.
 */
const form = useForm({
    name: props.expert?.name ?? '',
    position: props.expert?.position ?? '',
    organization: props.expert?.organization ?? usePage().props.office.name,
    email: props.expert?.email ?? '',
    contact_number: props.expert?.contact_number ?? '',
    expertise: props.expert?.expertise ?? '',
    is_active: props.expert?.is_active ?? true,
});

const submit = () => {
    if (isEdit.value) {
        form.put(`/admin/smes/${props.expert.id}`);

        return;
    }

    form.post('/admin/smes');
};
</script>

<template>
    <Head :title="isEdit ? 'Edit Expert' : 'New Expert'" />

    <AuthenticatedLayout :title="isEdit ? 'Edit Expert' : 'New Expert'" current="admin-smes">
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/admin/smes"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Subject Matter Experts
            </Link>

            <AppAlert v-if="Object.keys(form.errors).length" tone="danger">
                Please review the highlighted fields below.
            </AppAlert>

            <form class="space-y-5" @submit.prevent="submit">
                <AppFormSection title="Identity">
                    <div class="grid gap-5">
                        <AppInput
                            v-model="form.name"
                            label="Full Name"
                            hint="As it should appear on the participant's evaluation form."
                            :error="form.errors.name"
                            required
                        />
                        <div class="grid gap-5 sm:grid-cols-2">
                            <AppInput
                                v-model="form.position"
                                label="Position or Designation"
                                placeholder="e.g. Chief HR Specialist"
                                :error="form.errors.position"
                            />
                            <AppInput
                                v-model="form.organization"
                                label="Office or Organization"
                                :error="form.errors.organization"
                            />
                        </div>
                    </div>
                </AppFormSection>

                <AppFormSection title="Contact" description="Internal only — never shown to participants.">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput
                            v-model="form.email"
                            label="Email"
                            type="email"
                            :error="form.errors.email"
                        />
                        <AppInput
                            v-model="form.contact_number"
                            label="Contact Number"
                            :error="form.errors.contact_number"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="Background">
                    <div class="grid gap-5">
                        <AppTextarea
                            v-model="form.expertise"
                            label="Areas of Expertise"
                            :rows="2"
                            hint="What this expert is usually invited to deliver. Shown on the directory."
                            :error="form.errors.expertise"
                        />

                        <label class="flex items-start gap-3">
                            <input
                                v-model="form.is_active"
                                type="checkbox"
                                class="mt-0.5 size-4 shrink-0 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                            />
                            <span class="text-sm text-csc-ink">
                                Available for assignment
                                <span class="mt-0.5 block text-xs text-csc-ink-subtle">
                                    Unchecking hides them from the picker on new trainings. Runs they are
                                    already on, and the evaluations filed against them, are untouched.
                                </span>
                            </span>
                        </label>
                    </div>
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton href="/admin/smes" variant="ghost">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing" icon="check">
                        {{ isEdit ? 'Save Changes' : 'Add Expert' }}
                    </AppButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
