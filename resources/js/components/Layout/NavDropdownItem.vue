<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Link as LinkIcon } from '@lucide/vue';
import { computed } from 'vue';
import { useTheme } from '@/composables/useTheme';
import { isInternalHref } from '@/lib/navLink';
import NavBadges from './NavBadges.vue';
import type { NavLink } from './usePublicNav';

/** One link in a header dropdown: a tinted icon tile, the label, and a line about where it goes. */
const props = defineProps<{ link: NavLink; active: boolean }>();
const emit = defineEmits<{ navigate: [] }>();

const { theme } = useTheme();
const dark = computed(() => theme.value === 'dark');
const internal = computed(() => isInternalHref(props.link.href, props.link.target));

// Each group has its own colour, so the three menus are told apart at a glance.
const TILES = {
    servers: ['bg-sky-500/12 text-sky-400 ring-sky-500/20', 'bg-sky-50 text-sky-600 ring-sky-200'],
    community: ['bg-violet-500/12 text-violet-400 ring-violet-500/20', 'bg-violet-50 text-violet-600 ring-violet-200'],
    info: ['bg-amber-500/12 text-amber-400 ring-amber-500/20', 'bg-amber-50 text-amber-600 ring-amber-200'],
    none: ['bg-zinc-800 text-zinc-300 ring-zinc-700/60', 'bg-zinc-100 text-zinc-600 ring-zinc-200'],
} as const;
const tile = computed(() => TILES[props.link.tone ?? 'none'][dark.value ? 0 : 1]);
</script>

<template>
    <component :is="internal ? Link : 'a'" :href="link.href"
        :prefetch="internal ? true : undefined"
        :target="internal ? undefined : link.target"
        :rel="!internal && link.target === '_blank' ? 'noopener noreferrer' : undefined"
        :aria-current="active ? 'page' : undefined"
        class="group/item flex items-center gap-3 rounded-xl px-2.5 py-2 outline-none transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-hc-accent/50"
        :class="active
            ? (dark ? 'bg-zinc-800/80' : 'bg-zinc-100')
            : (dark ? 'hover:bg-zinc-800/60' : 'hover:bg-zinc-50')"
        @click="emit('navigate')">
        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ring-1 ring-inset transition-transform duration-200 group-hover/item:scale-105"
            :class="tile">
            <component :is="link.icon ?? LinkIcon" :size="16" :stroke-width="1.9" aria-hidden="true" />
        </span>
        <span class="min-w-0 flex-1">
            <span class="flex min-w-0 items-center gap-1.5">
                <span class="truncate text-[13px] font-semibold leading-tight"
                    :class="active ? 'text-hc-accent' : (dark ? 'text-zinc-100' : 'text-zinc-900')">{{ link.label }}</span>
                <NavBadges :live="link.live" :fresh="link.fresh" />
            </span>
            <span v-if="link.description" class="mt-0.5 block truncate text-[12px] leading-tight text-zinc-500">{{ link.description }}</span>
        </span>
        <ArrowRight :size="14" :stroke-width="2"
            class="shrink-0 -translate-x-1 opacity-0 transition-all duration-200 group-hover/item:translate-x-0 group-hover/item:opacity-100"
            :class="dark ? 'text-zinc-500' : 'text-zinc-400'" aria-hidden="true" />
    </component>
</template>
