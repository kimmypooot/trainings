<script setup>
import { nextTick, onMounted, ref } from 'vue';
import AppBrandBackdrop from '@/Components/AppBrandBackdrop.vue';
import PublicLayout from '@/Layouts/PublicLayout.vue';

defineProps({
    title: { type: String, required: true },
    updated: { type: String, required: true },
});

/*
 * The index is read from the rendered headings rather than passed in, so a
 * section renamed in the document can never disagree with its entry here.
 */
const article = ref(null);
const contents = ref([]);

onMounted(async () => {
    contents.value = [...article.value.querySelectorAll('h2[id]')].map(({ id, textContent }) => ({
        id,
        title: textContent,
    }));

    // "#section-8" in a shared link: the browser looked before Vue had drawn it.
    await nextTick();
    document.getElementById(window.location.hash.slice(1))?.scrollIntoView();
});
</script>

<template>
    <PublicLayout current="legal">
        <!-- On paper the backdrop is dropped, so the white copy has to turn dark. -->
        <section class="relative overflow-hidden bg-csc-blue text-white print:bg-transparent print:text-csc-ink">
            <AppBrandBackdrop object-position="center 38%" wash="medium" />

            <div class="relative mx-auto max-w-7xl px-4 py-12 sm:px-6 sm:py-16 lg:px-8 print:px-0 print:py-0">
                <span class="flex items-center gap-2 print:hidden" aria-hidden="true">
                    <span class="inline-block h-1 w-12 bg-white" />
                    <span class="inline-block h-1 w-4 bg-csc-red" />
                </span>
                <h1 class="mt-6 text-3xl font-semibold tracking-tight text-balance sm:text-4xl">{{ title }}</h1>
                <p class="mt-3 text-sm text-white/85 print:text-csc-ink-muted">Last updated {{ updated }}</p>
            </div>
        </section>

        <div
            class="mx-auto grid max-w-7xl gap-8 px-4 py-10 sm:px-6 lg:grid-cols-[16rem_minmax(0,1fr)] lg:items-start lg:gap-16 lg:px-8 lg:py-14 print:block print:px-0 print:py-6"
        >
            <aside class="sticky top-24 hidden lg:block">
                <nav aria-labelledby="legal-contents">
                    <p id="legal-contents" class="px-3 text-xs font-semibold tracking-wide text-csc-ink-subtle uppercase">
                        On this page
                    </p>
                    <ul class="mt-3 border-l border-csc-line">
                        <li v-for="item in contents" :key="item.id">
                            <a
                                :href="`#${item.id}`"
                                class="-ml-px block border-l-2 border-transparent px-3 py-1.5 text-sm text-csc-ink-muted transition-colors hover:border-csc-blue hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-csc-blue"
                            >
                                {{ item.title }}
                            </a>
                        </li>
                    </ul>
                </nav>
            </aside>

            <!-- Folded on a phone, so the index never stands between the reader and the text. -->
            <details class="rounded-lg border border-csc-line bg-csc-blue-tint/50 lg:hidden print:hidden">
                <summary
                    class="cursor-pointer rounded-lg px-4 py-3 text-sm font-semibold text-csc-blue focus-visible:outline-2 focus-visible:outline-csc-blue"
                >
                    On this page
                </summary>
                <nav aria-label="On this page">
                    <ul class="border-t border-csc-line p-2">
                        <li v-for="item in contents" :key="item.id">
                            <a
                                :href="`#${item.id}`"
                                class="block rounded-md px-2 py-2.5 text-sm text-csc-ink-muted hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-csc-blue"
                            >
                                {{ item.title }}
                            </a>
                        </li>
                    </ul>
                </nav>
            </details>

            <article
                ref="article"
                class="max-w-2xl min-w-0 space-y-10 text-base leading-relaxed text-csc-ink print:max-w-none print:space-y-6 print:text-sm [&_a]:font-medium [&_a]:text-csc-blue [&_a]:underline [&_a]:underline-offset-4 [&_a:hover]:text-csc-blue-deep [&_h2]:mb-3 [&_h2]:text-xl [&_h2]:font-semibold [&_h2]:tracking-tight [&_h2]:text-csc-blue [&_h2]:print:break-after-avoid [&_li]:print:break-inside-avoid"
            >
                <slot />
            </article>
        </div>
    </PublicLayout>
</template>
