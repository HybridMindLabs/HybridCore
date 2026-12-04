<script setup lang="ts">
import { useLocale } from '@/composables/useLocale';

/**
 * The live hints on a header link: players online (a green count) and
 * something new (an accent dot). Compact in the bar, spelled out in menus.
 */
defineProps<{ live?: number | null; fresh?: boolean; compact?: boolean }>();
const { t } = useLocale();
</script>

<template>
    <span v-if="live || fresh" class="inline-flex items-center gap-1">
        <span v-if="live" class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-500/12 px-1.5 py-px text-[10px] font-bold tabular-nums text-emerald-500"
            :title="t('navigation.live_count', { count: live })">
            <span class="relative flex h-1.5 w-1.5" aria-hidden="true">
                <span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-60 motion-safe:animate-ping" />
                <span class="relative inline-flex h-1.5 w-1.5 rounded-full bg-emerald-500" />
            </span>
            {{ compact ? live : t('navigation.live_count', { count: live }) }}
        </span>
        <span v-if="fresh && compact" class="h-1.5 w-1.5 shrink-0 rounded-full bg-hc-accent" :title="t('navigation.fresh')" />
        <span v-else-if="fresh" class="inline-flex shrink-0 rounded-full bg-hc-accent/15 px-1.5 py-px text-[10px] font-bold uppercase tracking-wide text-hc-accent">
            {{ t('navigation.fresh') }}
        </span>
    </span>
</template>
