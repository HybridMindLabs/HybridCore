<script setup lang="ts">
import { confirm } from '@/composables/useConfirm';
import { Head, router } from '@inertiajs/vue3';
import { Check, ChevronRight, Copy, Download, FileText, RefreshCw, Search, Trash2 } from '@lucide/vue';
import AdminLayout from '@/layouts/AdminLayout.vue';
import EmptyState from '@/components/UI/EmptyState.vue';
import PageHeader from '@/components/UI/PageHeader.vue';
import Pagination from '@/components/UI/Pagination.vue';
import { computed, ref, watch } from 'vue';

type Level = 'error' | 'warning' | 'info' | 'debug';

interface Entry {
    at: string | null;
    first_at: string | null;
    level: Level;
    message: string;
    exception: string | null;
    where: string | null;
    extension: string | null;
    reference: string | null;
    trace: string[];
    context: string;
    count: number;
    fingerprint: string;
}
interface PageLink { url: string | null; label: string; active: boolean }
interface Paginator {
    data: Entry[]; links: PageLink[]; total: number;
    current_page: number; last_page: number; per_page: number;
    from: number | null; to: number | null;
}
interface LogFile { name: string; size: number; modified_at: string }
interface Hour { hour: string; errors: number; warnings: number }

const props = defineProps<{
    files: LogFile[];
    file: string;
    truncated: boolean;
    counts: Partial<Record<Level, number>>;
    activity: Hour[];
    entries: Paginator;
    filters: { level: Level | null; search: string; group: boolean };
    canClear: boolean;
}>();

const LEVELS: { key: Level; label: string; dot: string }[] = [
    { key: 'error', label: 'Errors', dot: 'bg-red-400' },
    { key: 'warning', label: 'Warnings', dot: 'bg-amber-400' },
    { key: 'info', label: 'Info', dot: 'bg-blue-400' },
    { key: 'debug', label: 'Debug', dot: 'bg-zinc-500' },
];
const DOT = Object.fromEntries(LEVELS.map((l) => [l.key, l.dot])) as Record<Level, string>;

const total = computed(() => Object.values(props.counts).reduce((sum, n) => sum + n, 0));
const currentFile = computed(() => props.files.find((f) => f.name === props.file));

// ── Filters ──────────────────────────────────────────────────────────────────

const loading = ref(false);
const search = ref(props.filters.search);

function apply(changes: Record<string, string | null>) {
    const query: Record<string, string> = {};
    const next: Record<string, string | null> = {
        file: props.file,
        level: props.filters.level,
        search: search.value.trim() || null,
        group: props.filters.group ? null : '0',
        ...changes,
    };
    for (const [key, value] of Object.entries(next)) if (value) query[key] = value;

    router.get(route('admin.system-logs.index'), query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, (value) => {
    clearTimeout(timer);
    if (value.trim() !== props.filters.search) timer = setTimeout(() => apply({}), 350);
});

function refresh() {
    router.reload({ onStart: () => { loading.value = true; }, onFinish: () => { loading.value = false; } });
}

async function clearLog() {
    if (await confirm(`Clear ${props.file}? Every entry in it is deleted for good.`)) {
        router.post(route('admin.system-logs.clear'), { file: props.file }, { preserveScroll: true });
    }
}

// ── Last 24 hours ────────────────────────────────────────────────────────────

const peak = computed(() => Math.max(1, ...props.activity.map((h) => h.errors + h.warnings)));
const dayErrors = computed(() => props.activity.reduce((sum, h) => sum + h.errors, 0));
const dayWarnings = computed(() => props.activity.reduce((sum, h) => sum + h.warnings, 0));
const daySummary = computed(() => `${plural(dayErrors.value, 'error')} and ${plural(dayWarnings.value, 'warning')} in the last 24 hours`);

function hourLabel(iso: string): string {
    return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

// ── Entries ──────────────────────────────────────────────────────────────────

const open = ref<Set<string>>(new Set());
const copied = ref<string | null>(null);

const keyOf = (entry: Entry, index: number) => (props.filters.group ? entry.fingerprint : `${entry.at}-${index}`);

function toggle(key: string) {
    const next = new Set(open.value);
    if (next.has(key)) next.delete(key); else next.add(key);
    open.value = next;
}

async function copy(entry: Entry, key: string) {
    const text = [
        `${entry.level.toUpperCase()} ${entry.at ?? ''}`.trim(),
        entry.message,
        entry.exception,
        entry.where,
        entry.reference ? `Error code: ${entry.reference}` : null,
        entry.trace.length ? entry.trace.map((frame, i) => `#${i} ${frame}`).join('\n') : entry.context,
    ].filter(Boolean).join('\n');

    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => { copied.value = null; }, 1500);
    } catch {
        // The clipboard needs https; the text can still be selected by hand.
    }
}

function plural(n: number, word: string): string {
    return `${n.toLocaleString()} ${word}${n === 1 ? '' : 's'}`;
}

function size(bytes: number): string {
    if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1)} MB`;
    return `${Math.ceil(bytes / 1024)} KB`;
}

function ago(iso: string | null): string {
    if (!iso) return '';
    const seconds = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;
    return `${Math.floor(seconds / 86400)} d ago`;
}

const full = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : 'No time recorded');
const shortClass = (name: string) => name.split('\\').pop();
const isVendor = (frame: string) => frame.startsWith('vendor/') || !frame.includes('.php');

const buttonClass = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-zinc-800/70 bg-zinc-900/60 text-zinc-400 text-xs font-semibold hover:text-zinc-100 hover:border-zinc-700 transition-colors disabled:opacity-50';
</script>

<template>
    <Head title="System Logs" />
    <AdminLayout title="System Logs">

        <PageHeader title="System Logs" description="What went wrong, where, and how often." :icon="FileText">
            <template #actions>
                <button type="button" :class="buttonClass" :disabled="loading" @click="refresh">
                    <RefreshCw :size="12" :stroke-width="2" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
                <a v-if="currentFile" :href="route('admin.system-logs.download', { file })" :class="buttonClass">
                    <Download :size="12" :stroke-width="2" /> Download
                </a>
                <button
                    v-if="canClear && currentFile"
                    type="button"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-red-500/25 text-red-400 text-xs font-semibold hover:bg-red-500/10 transition-colors"
                    @click="clearLog"
                >
                    <Trash2 :size="12" :stroke-width="2" /> Clear file
                </button>
            </template>
        </PageHeader>

        <!-- Last 24 hours -->
        <section class="mb-5" aria-label="Last 24 hours">
            <p class="text-sm text-zinc-400 mb-3">{{ daySummary }}</p>
            <div class="flex items-end gap-[3px] h-16 border-b border-zinc-800" role="img" :aria-label="daySummary">
                <div
                    v-for="h in activity"
                    :key="h.hour"
                    class="group flex-1 h-full flex flex-col justify-end"
                    :title="`${hourLabel(h.hour)}: ${plural(h.errors, 'error')}, ${plural(h.warnings, 'warning')}`"
                >
                    <div v-if="h.warnings" class="bg-amber-400/70 group-hover:bg-amber-400 rounded-t-sm min-h-[2px]" :style="{ height: `${(h.warnings / peak) * 100}%` }" />
                    <div v-if="h.errors" class="bg-red-400/80 group-hover:bg-red-400 min-h-[2px]" :class="h.warnings ? '' : 'rounded-t-sm'" :style="{ height: `${(h.errors / peak) * 100}%` }" />
                    <div v-if="!h.errors && !h.warnings" class="h-px bg-zinc-800 group-hover:bg-zinc-600" />
                </div>
            </div>
            <div class="flex justify-between mt-1.5 text-xs text-zinc-500">
                <span>{{ hourLabel(activity[0].hour) }}</span>
                <span>Now</span>
            </div>
        </section>

        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl overflow-hidden">

            <!-- Toolbar -->
            <div class="flex flex-wrap items-center gap-3 px-4 py-3 border-b border-zinc-800/70">
                <div class="relative flex-1 min-w-[12rem]">
                    <Search :size="13" class="absolute left-3 top-1/2 -translate-y-1/2 text-zinc-600 pointer-events-none" />
                    <input
                        v-model="search"
                        type="search"
                        aria-label="Search the log"
                        placeholder="Message, file, class or error code"
                        class="w-full bg-zinc-900/60 border border-zinc-800/70 text-zinc-100 rounded-lg pl-8 pr-3 py-1.5 text-sm placeholder:text-zinc-600 focus:outline-none focus:border-blue-500"
                    />
                </div>
                <select
                    v-if="files.length > 1"
                    :value="file"
                    aria-label="Log file"
                    class="bg-zinc-900/60 border border-zinc-800/70 text-zinc-300 rounded-lg px-2.5 py-1.5 text-sm focus:outline-none focus:border-blue-500 max-w-full"
                    @change="apply({ file: ($event.target as HTMLSelectElement).value, level: null })"
                >
                    <option v-for="f in files" :key="f.name" :value="f.name">{{ f.name }} ({{ size(f.size) }})</option>
                </select>
                <label class="inline-flex items-center gap-2 text-sm text-zinc-400 cursor-pointer">
                    <input type="checkbox" :checked="filters.group" class="accent-blue-500" @change="apply({ group: filters.group ? '0' : null })" />
                    Group repeats
                </label>
            </div>

            <!-- Levels -->
            <div class="flex flex-wrap gap-1 px-3 py-2 border-b border-zinc-800/70">
                <button
                    type="button"
                    class="px-2.5 py-1 rounded-md text-xs font-semibold transition-colors"
                    :class="!filters.level ? 'bg-zinc-800 text-zinc-100' : 'text-zinc-500 hover:text-zinc-200'"
                    :aria-pressed="!filters.level"
                    @click="apply({ level: null })"
                >
                    All <span class="text-zinc-500 tabular-nums">{{ total.toLocaleString() }}</span>
                </button>
                <button
                    v-for="l in LEVELS"
                    :key="l.key"
                    type="button"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-semibold transition-colors"
                    :class="filters.level === l.key ? 'bg-zinc-800 text-zinc-100' : 'text-zinc-500 hover:text-zinc-200'"
                    :aria-pressed="filters.level === l.key"
                    @click="apply({ level: filters.level === l.key ? null : l.key })"
                >
                    <span class="w-1.5 h-1.5 rounded-full" :class="l.dot" />
                    {{ l.label }} <span class="text-zinc-500 tabular-nums">{{ (counts[l.key] ?? 0).toLocaleString() }}</span>
                </button>
            </div>

            <EmptyState
                v-if="entries.data.length === 0"
                :icon="Check"
                :title="filters.search || filters.level ? 'Nothing matches' : 'The log is empty'"
                :description="filters.search || filters.level ? 'Change the search or show all levels.' : 'New problems will show up here.'"
            />

            <!-- Entries -->
            <ul v-else class="divide-y divide-zinc-800/50 transition-opacity" :class="loading ? 'opacity-50' : ''">
                <li v-for="(entry, i) in entries.data" :key="keyOf(entry, i)">
                    <button
                        type="button"
                        class="w-full text-left flex items-start gap-3 px-4 py-3 hover:bg-zinc-900/40 transition-colors"
                        :aria-expanded="open.has(keyOf(entry, i))"
                        @click="toggle(keyOf(entry, i))"
                    >
                        <span class="mt-[7px] w-2 h-2 rounded-full shrink-0" :class="DOT[entry.level]">
                            <span class="sr-only">{{ entry.level }}</span>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm text-zinc-200 break-words line-clamp-2">{{ entry.message }}</span>
                            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-xs text-zinc-500">
                                <span v-if="entry.exception">{{ shortClass(entry.exception) }}</span>
                                <span v-if="entry.where" class="font-mono break-all">{{ entry.where }}</span>
                                <span v-if="entry.extension" class="px-1.5 py-0.5 rounded bg-violet-500/10 text-violet-400">{{ entry.extension }}</span>
                            </span>
                        </span>
                        <span class="shrink-0 flex flex-col items-end gap-1 text-xs text-zinc-500 whitespace-nowrap">
                            <time :datetime="entry.at ?? undefined" :title="full(entry.at)">{{ ago(entry.at) }}</time>
                            <span v-if="entry.count > 1" class="font-semibold text-zinc-300 tabular-nums">{{ entry.count.toLocaleString() }} times</span>
                        </span>
                        <ChevronRight :size="14" class="mt-1 shrink-0 text-zinc-600 transition-transform" :class="open.has(keyOf(entry, i)) ? 'rotate-90' : ''" />
                    </button>

                    <div v-if="open.has(keyOf(entry, i))" class="pl-9 pr-4 pb-4">
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 mb-3 text-xs text-zinc-500">
                            <span>{{ entry.count > 1 ? 'Last' : 'At' }} <span class="text-zinc-300">{{ full(entry.at) }}</span></span>
                            <span v-if="entry.count > 1">First <span class="text-zinc-300">{{ full(entry.first_at) }}</span></span>
                            <span v-if="entry.reference">Error code <span class="text-zinc-300 font-mono select-all">{{ entry.reference }}</span></span>
                            <button type="button" class="ml-auto" :class="buttonClass" @click="copy(entry, keyOf(entry, i))">
                                <component :is="copied === keyOf(entry, i) ? Check : Copy" :size="12" :stroke-width="2" />
                                {{ copied === keyOf(entry, i) ? 'Copied' : 'Copy' }}
                            </button>
                        </div>
                        <p v-if="entry.message.length > 160" class="mb-3 text-sm text-zinc-300 whitespace-pre-wrap break-words">{{ entry.message }}</p>
                        <p v-if="entry.exception" class="mb-3 text-xs font-mono text-zinc-400 break-all">{{ entry.exception }}</p>
                        <ol v-if="entry.trace.length" class="max-h-80 overflow-auto rounded-lg bg-admin-sunken border border-zinc-800/70 py-2 text-xs font-mono leading-relaxed">
                            <li
                                v-for="(frame, n) in entry.trace"
                                :key="n"
                                class="flex gap-3 px-3 whitespace-nowrap"
                                :class="isVendor(frame) ? 'text-zinc-600' : 'text-zinc-200'"
                            >
                                <span class="w-5 shrink-0 text-right text-zinc-700 select-none">{{ n }}</span>{{ frame }}
                            </li>
                        </ol>
                        <pre v-else-if="entry.context" class="max-h-80 overflow-auto rounded-lg bg-admin-sunken border border-zinc-800/70 p-3 text-xs text-zinc-400 whitespace-pre-wrap break-all">{{ entry.context }}</pre>
                    </div>
                </li>
            </ul>

            <Pagination :paginator="entries" />
        </div>

        <p class="mt-3 text-xs text-zinc-500">
            <template v-if="currentFile">storage/logs/{{ file }}, {{ size(currentFile.size) }}.</template>
            <template v-if="truncated"> Showing the newest 5 MB. Download the file to see the rest.</template>
        </p>

    </AdminLayout>
</template>
