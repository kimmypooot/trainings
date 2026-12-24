<script setup>
import { computed, useAttrs, useId } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    label: { type: String, required: true },
    type: { type: String, default: 'text' },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    autocomplete: { type: String, default: null },
    placeholder: { type: String, default: null },
    required: { type: Boolean, default: false },
    // Profile records are kept in uppercase; transforms as the user types.
    uppercase: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

// Anything not declared above (min, max, step, inputmode…) belongs on the
// control, not on the wrapper div it would otherwise land on — a `min` silently
// applied to a <div> is a constraint the browser never enforces.
defineOptions({ inheritAttrs: false });

/*
 * class/style are the one exception: a caller placing this field in a grid or
 * flex row (`class="xl:col-span-2"`) means the *wrapper*, since that is the
 * grid/flex item — not the <input> two levels down, where it would silently
 * do nothing. Split them out of $attrs so the rest still reaches the control.
 */
const attrs = useAttrs();
const rootClass = computed(() => attrs.class);
const rootStyle = computed(() => attrs.style);
const controlAttrs = computed(() => {
    const { class: _class, style: _style, ...rest } = attrs;

    return rest;
});

const onInput = (event) => {
    const value = props.uppercase ? event.target.value.toUpperCase() : event.target.value;

    // Keep the field in step when the transform changes what was typed.
    if (event.target.value !== value) {
        event.target.value = value;
    }

    emit('update:modelValue', value);
};

const uid = useId();
const inputId = `field-${uid}`;
const errorId = `${inputId}-error`;
const hintId = `${inputId}-hint`;

const describedBy = computed(() => {
    const ids = [];
    if (props.hint) ids.push(hintId);
    if (props.error) ids.push(errorId);

    return ids.length ? ids.join(' ') : undefined;
});
</script>

<template>
    <div :class="rootClass" :style="rootStyle">
        <!--
            An empty label is how a dense filter toolbar opts out of the visible
            caption — the placeholder and an aria-label passed through $attrs
            carry the meaning instead. Rendering an empty <label> anyway would
            still associate with the input and blank out its accessible name for
            a screen reader, so the element is dropped entirely rather than
            left invisible. Mirrors AppSelect's placeholder handling below.
        -->
        <label v-if="label" :for="inputId" class="mb-1.5 block text-sm font-medium text-csc-ink">
            {{ label }}
            <span v-if="required" class="text-danger" aria-hidden="true">*</span>
        </label>

        <div class="relative">
            <!--
                The disabled trio in the class list matches AppSelect's exactly.
                A disabled input that looks identical to an editable one is
                worse than no affordance: the reader types, nothing happens, and
                nothing on screen says why. `disabled` itself arrives through
                controlAttrs rather than as a declared prop.

                `text-base sm:text-sm` is not a sizing preference: iOS Safari
                zooms the page in when a focused control's text is under 16px,
                and it does not zoom back out on blur. On the sign-in form that
                means tapping the email field leaves the visitor on a page they
                now have to pinch to escape — before they have typed anything.
                16px below `sm`, the design's 14px from `sm` up, where no phone
                is doing that. Same two classes in AppSelect and AppTextarea.
            -->
            <input
                v-bind="controlAttrs"
                :id="inputId"
                :type="type"
                :value="modelValue"
                :autocomplete="autocomplete"
                :placeholder="placeholder"
                :required="required"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="describedBy"
                class="w-full rounded-lg border bg-white px-4 py-2.5 text-base text-csc-ink transition duration-150 placeholder:text-csc-ink-placeholder focus:ring-4 focus:outline-2 focus:-outline-offset-1 disabled:cursor-not-allowed disabled:bg-csc-blue-tint/50 disabled:text-csc-ink-subtle sm:text-sm"
                :class="[
                    error
                        ? 'border-danger focus:ring-danger/12 focus:outline-danger'
                        : 'border-csc-line hover:border-csc-blue/40 focus:border-csc-blue focus:ring-csc-blue/12 focus:outline-csc-blue',
                    $slots.affix ? 'pr-12' : '',
                    uppercase ? 'uppercase placeholder:normal-case' : '',
                ]"
                @input="onInput"
            />

            <div v-if="$slots.affix" class="absolute inset-y-0 right-0 flex items-center pr-2">
                <slot name="affix" />
            </div>
        </div>

        <p v-if="hint && !error" :id="hintId" class="mt-1.5 text-xs text-csc-ink-subtle">
            {{ hint }}
        </p>
        <p v-if="error" :id="errorId" class="mt-1.5 text-xs font-medium text-danger">
            {{ error }}
        </p>
    </div>
</template>
