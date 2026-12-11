<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Download, History, RotateCcw, Upload } from '@lucide/vue';
import { ref } from 'vue';
import { confirm } from '@/composables/useConfirm';

export interface SettingsChange { from: string | null; to: string | null; masked: boolean }
export interface HistoryEntry { id: number; by: string; at: string | null; changes: Record<string, SettingsChange> }

defineProps<{ history: HistoryEntry[] }>();

function when(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : '';
}

function show(value: string | null): string {
    if (value === null) return 'default';
    if (value === '') return 'empty';
    return value.length > 60 ? `${value.slice(0, 57)}…` : value;
}

const reverting = ref<number | null>(null);

async function revert(entry: HistoryEntry) {
    const count = Object.values(entry.changes).filter((c) => !c.masked).length;
    if (!await confirm(`Put back the ${count} value(s) this save changed? Your password may be asked for.`)) return;
    reverting.value = entry.id;
    router.post(route('admin.settings.revert', entry.id), {}, {
        preserveScroll: true,
        onFinish: () => (reverting.value = null),
    });
}

const importForm = useForm<{ file: File | null }>({ file: null });
const fileInput = ref<HTMLInputElement | null>(null);

async function onFile(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    if (await confirm(`Import settings from "${file.name}"? Secrets in the file are ignored, and the import can be reverted from this list.`)) {
        importForm.file = file;
        importForm.post(route('admin.settings.import'), { preserveScroll: true, forceFormData: true, onFinish: () => importForm.reset() });
    }
    if (fileInput.value) fileInput.value.value = '';
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-wrap items-center gap-3">
            <div class="flex-1 min-w-[220px]">
                <h3 class="text-zinc-100 text-sm font-semibold">Export &amp; import</h3>
                <p class="text-zinc-600 text-xs mt-0.5">Move settings between installs, or keep a copy before a big change. Secrets are never exported or imported.</p>
            </div>
            <a :href="route('admin.backup.export.settings')"
                class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-800 px-3 py-2 text-xs font-semibold text-zinc-300 hover:border-zinc-600 hover:text-zinc-100 transition-colors">
                <Download :size="13" /> Export
            </a>
            <button type="button" :disabled="importForm.processing"
                class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-800 px-3 py-2 text-xs font-semibold text-zinc-300 hover:border-zinc-600 hover:text-zinc-100 transition-colors disabled:opacity-50"
                @click="fileInput?.click()">
                <Upload :size="13" /> {{ importForm.processing ? 'Importing…' : 'Import' }}
            </button>
            <input ref="fileInput" type="file" accept="application/json,.json" class="hidden" @change="onFile" />
            <p v-if="importForm.errors.file" class="basis-full text-red-400 text-xs">{{ importForm.errors.file }}</p>
        </div>

        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5">
            <h3 class="text-zinc-100 text-sm font-semibold mb-3 flex items-center gap-1.5">
                <History :size="14" class="text-zinc-500" /> Recent changes
            </h3>

            <p v-if="!history.length" class="text-zinc-600 text-xs">No changes recorded yet. Every save from this page will appear here.</p>

            <ol v-else class="flex flex-col gap-3">
                <li v-for="entry in history" :key="entry.id" class="rounded-lg border border-zinc-800/70 bg-zinc-900/40 p-3">
                    <div class="flex items-center gap-2 mb-2">
                        <span class="text-xs font-semibold text-zinc-200">{{ entry.by }}</span>
                        <span class="text-[11px] text-zinc-600">{{ when(entry.at) }}</span>
                        <button type="button" :disabled="reverting !== null"
                            class="ml-auto inline-flex items-center gap-1 rounded-md px-2 py-1 text-[11px] font-semibold text-amber-400 hover:bg-amber-500/10 transition-colors disabled:opacity-50"
                            @click="revert(entry)">
                            <RotateCcw :size="11" /> Revert
                        </button>
                    </div>
                    <table class="w-full text-[11px]">
                        <tbody>
                            <tr v-for="(change, key) in entry.changes" :key="key" class="border-t border-zinc-800/50 first:border-0">
                                <td class="py-1 pr-3 font-mono text-zinc-400 align-top whitespace-nowrap">{{ key }}</td>
                                <td v-if="change.masked" class="py-1 text-zinc-500 italic" colspan="2">changed (secret, not shown)</td>
                                <template v-else>
                                    <td class="py-1 pr-2 text-red-400/80 line-through break-all">{{ show(change.from) }}</td>
                                    <td class="py-1 text-emerald-400 break-all">{{ show(change.to) }}</td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </li>
            </ol>
        </div>
    </div>
</template>
