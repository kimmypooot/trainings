<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

const props = defineProps({
    maintenance: {
        type: Object,
        required: true,
        default: () => ({ enabled: false, message: null, updated_by: null, updated_at: null }),
    },
});

const enabled = computed(() => props.maintenance.enabled);

const form = useForm({
    enabled: props.maintenance.enabled,
    message: props.maintenance.message ?? '',
});

// Turning the switch on is disruptive and immediate — every non-superadmin
// visitor is held on the maintenance page from the next request, so the
// superadmin confirms before it flips.
const confirmingEnable = ref(false);

const submit = () => {
    if (enabled.value) {
        form.enabled = false;
        form.post('/admin/maintenance', { preserveScroll: true });
        return;
    }

    confirmingEnable.value = true;
};

const confirmEnable = () => {
    form.enabled = true;
    confirmingEnable.value = false;
    form.post('/admin/maintenance', { preserveScroll: true });
};
</script>

<template>
    <Head title="Maintenance Mode" />

    <AuthenticatedLayout title="Maintenance Mode" current="admin-maintenance">
        <div class="mx-auto max-w-4xl space-y-5">
            <AppAlert
                v-if="enabled"
                tone="danger"
                title="The site is in maintenance"
            >
                Visitors and participants now see the maintenance page. CSC staff keep working,
                including this screen, so the switch can be turned back off at any time.
            </AppAlert>

            <AppCard>
                <div class="flex items-center gap-4">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full"
                        :class="enabled ? 'bg-danger-soft text-danger' : 'bg-success-soft text-success'"
                    >
                        <AppIcon :name="enabled ? 'lock' : 'check'" size="lg" />
                    </span>
                    <div>
                        <h2 class="text-lg font-semibold tracking-tight" :class="enabled ? 'text-danger' : 'text-csc-blue'">
                            {{ enabled ? 'The site is under maintenance' : 'The site is live' }}
                        </h2>
                        <p v-if="maintenance.updated_by" class="mt-0.5 text-xs text-csc-ink-subtle">
                            Last changed by {{ maintenance.updated_by }}{{ maintenance.updated_at ? ` on ${maintenance.updated_at}` : '' }}
                        </p>
                    </div>
                </div>

                <form class="mt-5 space-y-5 border-t border-csc-line pt-5" novalidate @submit.prevent="submit">
                    <AppTextarea
                        v-model="form.message"
                        label="Message shown on the maintenance page"
                        hint="Optional. What visitors will read while the site is down."
                        placeholder="We are carrying out scheduled maintenance. Please check back shortly."
                        :rows="3"
                        maxlength="500"
                        :error="form.errors.message"
                    />

                    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-csc-line pt-5">
                        <p v-if="form.errors.enabled" class="mr-auto text-xs font-medium text-danger">
                            {{ form.errors.enabled }}
                        </p>
                        <AppButton
                            v-if="enabled"
                            type="submit"
                            icon="check"
                            :loading="form.processing"
                        >
                            Bring the site back online
                        </AppButton>
                        <AppButton
                            v-else
                            type="submit"
                            variant="accent"
                            icon="lock"
                            :loading="form.processing"
                        >
                            Enter maintenance mode
                        </AppButton>
                    </div>
                </form>
            </AppCard>

            <!-- What the switch does, split the way the question is asked: who loses the site, who keeps it. -->
            <AppCard title="While maintenance mode is on">
                <dl class="grid gap-5 text-sm leading-relaxed sm:grid-cols-2 sm:gap-8">
                    <div>
                        <dt class="font-semibold text-csc-ink">Replaced by the notice</dt>
                        <dd class="mt-1 text-csc-ink-muted">The public pages and the participant portal.</dd>
                    </div>
                    <div>
                        <dt class="font-semibold text-csc-ink">Still open</dt>
                        <dd class="mt-1 text-csc-ink-muted">
                            Everything CSC staff use. Sign-in, emailed verification and reset links, certificate
                            verification, and the venue attendance station stay open to everyone.
                        </dd>
                    </div>
                </dl>
                <p class="mt-5 border-t border-csc-line pt-4 text-sm text-csc-ink-muted">
                    Staff see a banner across the app for as long as it is on, so it is not left on by accident.
                </p>
            </AppCard>
        </div>

        <AppConfirmModal
            :open="confirmingEnable"
            title="Enter maintenance mode?"
            description="The public site and the participant portal will immediately show the maintenance notice for everyone except CSC staff. Confirm only when the site really needs to go down."
            confirm-label="Enter maintenance mode"
            :processing="form.processing"
            @confirm="confirmEnable"
            @close="confirmingEnable = false"
        />
    </AuthenticatedLayout>
</template>