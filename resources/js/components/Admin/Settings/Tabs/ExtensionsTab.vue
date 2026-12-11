<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Puzzle, Search, SlidersHorizontal, WrenchIcon } from '@lucide/vue';
import { computed, ref } from 'vue';

export interface ExtensionEntry {
    id: number | null;
    name: string;
    description: string | null;
    version: string | null;
    author: string | null;
    settings_url: string | null;
    fields: number;
    custom_page: boolean;
    manage_url: string | null;
}

const props = defineProps<{ extensions: ExtensionEntry[]; disabled: number }>();

const query = ref('');
const onlyWithSettings = ref(false);

const shown = computed(() => {
    const q = query.value.trim().toLowerCase();
    return props.extensions.filter((e) => (!onlyWithSettings.value || e.settings_url)
        && (!q || `${e.name} ${e.description ?? ''}`.toLowerCase().includes(q)));
});
const withSettings = computed(() => props.extensions.filter((e) => e.settings_url).length);

// A steady colour per extension, so each card is told apart at a glance.
const TINTS = ['bg-sky-500/15 text-sky-300', 'bg-violet-500/15 text-violet-300', 'bg-emerald-500/15 text-emerald-300',
    'bg-amber-500/15 text-amber-300', 'bg-rose-500/15 text-rose-300', 'bg-cyan-500/15 text-cyan-300'];
function tint(name: string): string {
    let h = 0;
    for (const c of name) h = (h * 31 + c.charCodeAt(0)) >>> 0;
    return TINTS[h % TINTS.length];
}
function initials(name: string): string {
    return name.split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('') || '?';
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-4 flex flex-wrap items-center gap-3">
            <div class="flex-1 min-w-[200px]">
                <h3 class="text-zinc-100 text-sm font-semibold">Extension settings</h3>
                <p class="text-zinc-500 text-xs mt-0.5">
                    {{ extensions.length }} enabled · {{ withSettings }} with settings
                    <template v-if="disabled"> · {{ disabled }} installed but turned off</template>
                </p>
            </div>
            <div class="relative w-full sm:w-56">
                <Search :size="13" class="absolute left-2.5 top-1/2 -translate-y-1/2 text-zinc-600" />
                <input v-model="query" type="search" placeholder="Find an extension…" aria-label="Find an extension"
                    class="w-full rounded-lg border border-zinc-800 bg-zinc-900/60 py-1.5 pl-8 pr-3 text-xs text-zinc-100 placeholder:text-zinc-600 focus:outline-none focus:border-blue-500/50" />
            </div>
            <label class="flex items-center gap-2 text-xs text-zinc-400 cursor-pointer select-none">
                <input v-model="onlyWithSettings" type="checkbox" class="rounded border-zinc-700" />
                Only with settings
            </label>
        </div>

        <div v-if="shown.length" class="grid grid-cols-1 md:grid-cols-2 2xl:grid-cols-3 gap-3">
            <div v-for="ext in shown" :key="ext.id ?? ext.name"
                class="group flex flex-col rounded-xl border border-zinc-800/70 bg-admin-surface p-4 transition-colors hover:border-zinc-700">
                <div class="flex items-start gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-sm font-black" :class="tint(ext.name)">
                        {{ initials(ext.name) }}
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <h4 class="truncate text-sm font-semibold text-zinc-100">{{ ext.name }}</h4>
                            <span v-if="ext.version" class="shrink-0 rounded bg-zinc-800 px-1.5 py-px font-mono text-[10px] text-zinc-400">v{{ ext.version }}</span>
                        </div>
                        <p class="mt-1 line-clamp-2 text-xs leading-relaxed text-zinc-500">{{ ext.description || 'No description.' }}</p>
                    </div>
                </div>

                <div class="mt-4 flex items-center gap-2 border-t border-zinc-800/60 pt-3">
                    <span v-if="!ext.settings_url" class="text-[11px] text-zinc-600">No settings to change</span>
                    <span v-else class="flex items-center gap-1 text-[11px] text-zinc-500">
                        <SlidersHorizontal :size="11" />
                        {{ ext.custom_page ? 'Settings page' : `${ext.fields} setting(s)` }}
                    </span>

                    <Link v-if="ext.manage_url" :href="ext.manage_url"
                        class="ml-auto rounded-md px-2 py-1 text-[11px] font-medium text-zinc-500 hover:bg-zinc-800/60 hover:text-zinc-200 transition-colors">
                        Details
                    </Link>
                    <Link v-if="ext.settings_url" :href="ext.settings_url"
                        :class="ext.manage_url ? '' : 'ml-auto'"
                        class="inline-flex items-center gap-1 rounded-md bg-blue-500/10 px-2.5 py-1 text-[11px] font-semibold text-blue-400 hover:bg-blue-500/20 transition-colors">
                        Configure <ArrowRight :size="11" class="transition-transform group-hover:translate-x-0.5" />
                    </Link>
                </div>
            </div>
        </div>

        <div v-else class="bg-admin-surface border border-zinc-800/70 rounded-xl p-10 text-center">
            <component :is="extensions.length ? Search : WrenchIcon" :size="22" :stroke-width="1.5" class="mx-auto mb-2 text-zinc-700" />
            <p class="text-zinc-500 text-sm">{{ extensions.length ? 'No extension matches.' : 'No extensions are enabled.' }}</p>
        </div>

        <Link :href="route('admin.extensions.index')"
            class="inline-flex items-center gap-1.5 self-start text-xs text-zinc-500 hover:text-zinc-200 transition-colors">
            <Puzzle :size="12" /> Install, enable or update extensions
        </Link>
    </div>
</template>
