<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';

const props = defineProps({
    training: { type: Object, required: true },
    url: { type: String, required: true },
});

const copied = ref(false);
const confirming = ref(false);
const replacing = ref(false);

async function copy() {
    try {
        await navigator.clipboard.writeText(props.url);
    } catch {
        // No clipboard outside a secure context; the link is on screen to select.
        return;
    }

    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}

function replace() {
    replacing.value = true;

    router.post(`/admin/trainings/${props.training.id}/invite-link`, {}, {
        preserveScroll: true,
        onFinish: () => {
            replacing.value = false;
            confirming.value = false;
        },
    });
}
</script>

<template>
    <AppCard
        title="Invitation link"
        subtitle="Send this to the people you are inviting. Anyone who has it can register."
        class="print:hidden"
    >
        <p v-if="training.status_label !== 'Published'" class="mb-3 text-sm text-warning">
            The link works only while this training is published.
        </p>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <p class="min-w-0 flex-1 rounded-lg bg-csc-blue-tint/40 px-3 py-2 text-sm break-all text-csc-ink select-all">
                {{ url }}
            </p>
            <div class="flex shrink-0 gap-2">
                <AppButton size="sm" :icon="copied ? 'check' : 'clipboard'" @click="copy">
                    {{ copied ? 'Copied' : 'Copy link' }}
                </AppButton>
                <AppButton size="sm" variant="ghost" icon="refresh" @click="confirming = true">Replace link</AppButton>
            </div>
        </div>

        <AppConfirmModal
            :open="confirming"
            title="Replace the invitation link?"
            description="The new link is a random code; to choose its name yourself, edit the training instead. The current link stops working, so send the new one to anyone who has not registered yet. People already registered keep their slots."
            confirm-label="Replace link"
            :processing="replacing"
            @confirm="replace"
            @close="confirming = false"
        />
    </AppCard>
</template>
