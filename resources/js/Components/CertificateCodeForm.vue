<script setup>
import { useForm } from '@inertiajs/vue3';
import AppButton from '@/Components/AppButton.vue';
import AppInput from '@/Components/AppInput.vue';

/** Type a certificate's code, get its record. On the home page and /verify. */
defineProps({
    autofocus: { type: Boolean, default: false },
});

const form = useForm({ code: '' });

// A wrong code comes back to this same page, so the visitor stays where they were typing.
const submit = () => form.post('/verify', { preserveScroll: 'errors' });
</script>

<template>
    <form novalidate @submit.prevent="submit">
        <!--
            Monospaced and letter-spaced, because this field is filled by
            transcribing characters off paper rather than by typing a word. In a
            proportional face 1/l and 0/O are a guess, and a mistyped character
            is the single likeliest reason a genuine certificate fails to verify.
        -->
        <AppInput
            v-model="form.code"
            label="Verification code"
            hint="Printed at the foot of the certificate, directly beneath the QR code."
            placeholder="3f9a2c7b8e1d4a6f"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            class="[&_input]:font-mono [&_input]:tracking-[0.15em]"
            :error="form.errors.code"
            required
            :autofocus="autofocus"
        />

        <AppButton type="submit" size="lg" block class="mt-5" :loading="form.processing" icon="arrow-forward">
            {{ form.processing ? 'Checking…' : 'Verify certificate' }}
        </AppButton>
    </form>
</template>
