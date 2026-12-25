<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppModal from '@/Components/AppModal.vue';

/**
 * One certificate's PDF, read without leaving the page.
 *
 * Fetched and shown from memory rather than framed by its address: every page
 * here refuses to be framed, and a missing file can say so instead of showing
 * an error page inside the dialog.
 */
const props = defineProps({
    /** `{ number, participant, view_url, download_url }`, or null when closed. */
    certificate: { type: Object, default: null },
});

defineEmits(['close']);

const pdf = ref(null);
const error = ref(null);

const clear = () => {
    if (pdf.value) URL.revokeObjectURL(pdf.value);
    pdf.value = null;
    error.value = null;
};

watch(
    () => props.certificate,
    async (certificate) => {
        clear();
        if (!certificate) return;

        try {
            const response = await fetch(certificate.view_url, { credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            const file = await response.blob();
            // Another certificate was opened, or this one closed, while it loaded.
            if (props.certificate !== certificate) return;
            pdf.value = URL.createObjectURL(file);
        } catch (failure) {
            if (props.certificate !== certificate) return;
            error.value =
                failure.message === '404'
                    ? 'There is no PDF file behind this certificate. HRD can create it again with Regenerate PDF.'
                    : 'The certificate could not be loaded. Close this and try again.';
        }
    }
);

onBeforeUnmount(clear);
</script>

<template>
    <AppModal
        :open="certificate !== null"
        size="lg"
        :title="certificate?.participant ?? ''"
        :subtitle="certificate?.number ?? certificate?.type ?? ''"
        @close="$emit('close')"
    >
        <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>
        <iframe
            v-else-if="pdf"
            :src="`${pdf}#navpanes=0&view=Fit`"
            :title="certificate?.number ? `Certificate ${certificate.number}` : certificate?.type"
            tabindex="0"
            class="h-[70dvh] w-full rounded-lg border border-csc-line"
        />
        <p v-else role="status" class="flex h-[70dvh] items-center justify-center text-sm text-csc-ink-subtle">
            Loading certificate…
        </p>

        <template #footer>
            <div class="flex justify-end gap-2">
                <AppButton size="sm" variant="ghost" @click="$emit('close')">Close</AppButton>
                <AppButton v-if="!error" :href="certificate?.download_url" external size="sm" icon="download">
                    Download PDF
                </AppButton>
            </div>
        </template>
    </AppModal>
</template>
