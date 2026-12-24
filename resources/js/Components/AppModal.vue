<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import AppIcon from '@/Components/AppIcon.vue';

/**
 * The general-purpose dialog.
 *
 * PrivacyNoticeModal stays separate on purpose: consent has no decline path, so
 * it must not close on Escape or a backdrop click. This one does both, which is
 * the right behaviour for everything else.
 *
 * It centres at every width. Below `sm` it used to dock to the bottom edge as a
 * sheet — a fine pattern for a long form, and the wrong one for what this
 * component is mostly used for: short confirmations, where the question lands
 * under the reader's thumb instead of under their eye and reads as a page that
 * failed to lay out rather than as a dialog. The height cap is in `dvh` and the
 * body scrolls inside it, so a tall dialog on a short phone still fits without
 * the dock; `overflow-y-auto` on the backdrop is the fallback for the case that
 * cannot fit — a header and footer taller than the viewport — so the buttons
 * stay reachable rather than being clipped off both ends by `items-center`.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    title: { type: String, default: null },
    subtitle: { type: String, default: null },
    // Confirm-style dialogs (sign out, delete) own their copy in the body and
    // shouldn't show the header bar with its close button — there is nothing
    // to dismiss except the choice itself.
    hideHeader: { type: Boolean, default: false },
    /*
     * Let a child draw outside the body.
     *
     * The body scrolls by default, which is right for a long form and wrong
     * for a modal whose whole content is a combobox: the results list is
     * positioned against the field, so a clipping ancestor cuts it off after
     * the first row and scrolls the dialog instead of floating over it.
     *
     * Only for a dialog whose content is short enough not to need scrolling —
     * it gives up the body's own scrollbar. The backdrop still scrolls, so an
     * over-tall one is reachable rather than trapped.
     */
    allowOverflow: { type: Boolean, default: false },
    size: {
        type: String,
        default: 'md', // sm | md | lg
        validator: (value) => ['sm', 'md', 'lg'].includes(value),
    },
});

const emit = defineEmits(['close']);

const titleId = useId();
const dialogRef = ref(null);
const bodyRef = ref(null);

// A body that scrolls with nothing in it to Tab to could not be read by keyboard.
const bodyNeedsFocus = ref(false);

let lastFocused = null;

const widths = { sm: 'max-w-sm', md: 'max-w-lg', lg: 'max-w-3xl' };
const width = computed(() => widths[props.size]);

const focusables = () =>
    dialogRef.value
        ? [
              ...dialogRef.value.querySelectorAll(
                  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
              ),
          ].filter((el) => el.offsetParent !== null)
        : [];

const close = () => emit('close');

const onKeydown = (event) => {
    if (event.key === 'Escape') {
        event.preventDefault();
        close();

        return;
    }

    if (event.key !== 'Tab') return;

    const items = focusables();
    if (!items.length) {
        // Nothing focusable yet (the body is still loading) — keep focus on the
        // dialog rather than letting Tab escape to the page underneath.
        event.preventDefault();

        return;
    }

    const first = items[0];
    const last = items[items.length - 1];

    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
};

const release = () => {
    window.removeEventListener('keydown', onKeydown);
    document.body.style.overflow = '';
};

watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            lastFocused = document.activeElement;
            document.body.style.overflow = 'hidden';
            window.addEventListener('keydown', onKeydown);

            await nextTick();
            (focusables()[0] ?? dialogRef.value)?.focus();

            const body = bodyRef.value;
            bodyNeedsFocus.value =
                !!body && body.scrollHeight > body.clientHeight && !focusables().some((el) => body.contains(el));

            return;
        }

        release();
        // Returning focus to the trigger is what makes a modal navigable by
        // keyboard — without it, focus falls back to the top of the document.
        lastFocused?.focus?.();
    }
);

onBeforeUnmount(release);
</script>

<template>
    <Teleport to="body">
        <!--
            A sheet from the bottom edge on a phone, where the thumb already is
            and the panel can use the full width; a centred dialog from `sm` up.
            The motion is `.modal-*` in app.css.
        -->
        <Transition name="modal">
            <div
                v-if="open"
                class="fixed inset-0 z-(--z-modal) flex items-end justify-center overflow-y-auto bg-csc-blue-deep/60 pt-8 backdrop-blur-xs sm:items-center sm:p-4"
                @click.self="close"
            >
                <div
                    ref="dialogRef"
                    role="dialog"
                    aria-modal="true"
                    :aria-labelledby="title ? titleId : undefined"
                    tabindex="-1"
                    class="modal-panel mt-auto flex w-full flex-col rounded-t-2xl bg-white pb-[env(safe-area-inset-bottom)] shadow-2xl focus:outline-none sm:my-auto sm:rounded-2xl sm:pb-0"
                    :class="[width, allowOverflow ? '' : 'max-h-[calc(100dvh-2rem)] overflow-hidden']"
                >
                    <!-- Plain divs: Vue teleports this to the body, where a header or footer element is a page landmark. -->
                    <div
                        v-if="!hideHeader"
                        class="flex shrink-0 items-start justify-between gap-4 border-b border-csc-line px-5 py-4 sm:px-6"
                    >
                        <div class="min-w-0">
                            <h2 :id="titleId" class="text-base font-semibold tracking-tight text-csc-blue sm:text-lg">
                                {{ title }}
                            </h2>
                            <p v-if="subtitle" class="mt-1 text-sm text-csc-ink-subtle">{{ subtitle }}</p>
                        </div>

                        <button
                            type="button"
                            class="-m-1.5 shrink-0 rounded-lg p-1.5 text-csc-ink-subtle transition-colors hover:bg-csc-blue-tint hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            aria-label="Close dialog"
                            @click="close"
                        >
                            <AppIcon name="close" />
                        </button>
                    </div>

                    <div
                        ref="bodyRef"
                        :tabindex="bodyNeedsFocus ? 0 : undefined"
                        class="flex-1 px-5 py-4 sm:px-6 sm:py-5"
                        :class="allowOverflow ? '' : 'overflow-y-auto'"
                    >
                        <slot />
                    </div>

                    <div
                        v-if="$slots.footer"
                        class="shrink-0 border-t border-csc-line bg-csc-blue-tint/50 px-5 py-4 sm:px-6"
                    >
                        <slot name="footer" />
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
