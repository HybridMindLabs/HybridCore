<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onMounted } from 'vue';
import { useCookieConsent } from '@/composables/useCookieConsent';
import { useLocale } from '@/composables/useLocale';
import { useTheme } from '@/composables/useTheme';

/** Statistics-cookie banner, shown only while Google Analytics is switched on. */
const { t } = useLocale();
const { theme } = useTheme();
const page = usePage();
const { open, choose, showIfUndecided } = useCookieConsent();

const enabled = computed(() => page.props.cookieConsent === true);
const dark = computed(() => theme.value === 'dark');
const hasPolicy = computed(() => ((page.props.legalPages as { slug: string }[] | undefined) ?? []).some((p) => p.slug === 'cookies'));

// The choice lives in a cookie only the browser reads, so decide after mount
// to keep the server-rendered HTML identical for everyone.
onMounted(() => {
    if (enabled.value) showIfUndecided();
});
</script>

<template>
    <section v-if="enabled && open" role="region" :aria-label="t('legal.consent_title')"
        class="fixed bottom-4 inset-x-4 sm:left-auto sm:right-6 sm:bottom-6 sm:max-w-md z-[150] rounded-2xl border p-5 shadow-2xl"
        :class="dark ? 'bg-zinc-900 border-zinc-800 text-zinc-100' : 'bg-white border-zinc-200 text-zinc-900'">
        <h2 class="text-sm font-semibold">{{ t('legal.consent_title') }}</h2>
        <p class="mt-1.5 text-[13px] leading-relaxed" :class="dark ? 'text-zinc-400' : 'text-zinc-600'">
            {{ t('legal.consent_text') }}
            <Link v-if="hasPolicy" href="/legal/cookies" class="underline underline-offset-2" :class="dark ? 'text-zinc-200' : 'text-zinc-800'">{{ t('legal.consent_policy') }}</Link>
        </p>
        <!-- Declining is exactly as easy as accepting: same size, same weight, side by side. -->
        <div class="mt-4 grid grid-cols-2 gap-2">
            <button type="button" class="rounded-xl px-4 py-2.5 text-[13px] font-semibold border transition-colors"
                :class="dark ? 'border-zinc-700 text-zinc-100 hover:bg-zinc-800' : 'border-zinc-300 text-zinc-900 hover:bg-zinc-100'"
                @click="choose('denied')">{{ t('legal.consent_reject') }}</button>
            <button type="button" class="rounded-xl px-4 py-2.5 text-[13px] font-semibold border transition-colors"
                :class="dark ? 'border-zinc-700 text-zinc-100 hover:bg-zinc-800' : 'border-zinc-300 text-zinc-900 hover:bg-zinc-100'"
                @click="choose('granted')">{{ t('legal.consent_accept') }}</button>
        </div>
    </section>
</template>
