<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Loader2, XCircle } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Updates the listed extensions one request at a time, so a long list cannot
 * run into the server's time limit and one failure does not stop the rest.
 */
interface Item { id: number; name: string; version: string; update: { version: string; notes: string } }

const props = defineProps<{ items: Item[] }>();
const emit = defineEmits<{ close: [] }>();

// Copied: the page's own list shrinks as each update lands.
const queue = props.items.map((i) => ({ ...i }));
const state = ref<Record<number, 'waiting' | 'running' | 'done' | 'failed'>>(Object.fromEntries(queue.map((i) => [i.id, 'waiting'])));
const errors = ref<Record<number, string>>({});
const phase = ref<'review' | 'running' | 'finished'>('review');
const finished = computed(() => queue.filter((i) => ['done', 'failed'].includes(state.value[i.id])).length);
const failed = computed(() => Object.keys(errors.value).length);

const page = usePage<{ flash?: { error?: string | null } }>();

function updateOne(item: Item): Promise<void> {
    return new Promise((resolve) => {
        let answered = false;
        const fail = (message: string) => { state.value[item.id] = 'failed'; errors.value[item.id] = message; };
        state.value[item.id] = 'running';
        router.post(route('admin.extensions.update', { extension: item.id }), {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                answered = true;
                const error = page.props.flash?.error;
                if (error) fail(error);
                else state.value[item.id] = 'done';
            },
            onFinish: () => {
                if (!answered) fail('The server did not answer. Check the extension before you try again.');
                resolve();
            },
        });
    });
}

async function start() {
    phase.value = 'running';
    for (const item of queue) await updateOne(item);
    phase.value = 'finished';
}

function close() {
    if (phase.value !== 'running') emit('close');
}

const dialog = ref<HTMLElement | null>(null);
const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') close(); };
const onLeave = (e: BeforeUnloadEvent) => { if (phase.value === 'running') e.preventDefault(); };
onMounted(() => {
    dialog.value?.focus();
    window.addEventListener('keydown', onKey);
    window.addEventListener('beforeunload', onLeave);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', onLeave);
});
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 px-4" @click.self="close">
        <div ref="dialog" role="dialog" aria-modal="true" aria-labelledby="update-all-title" tabindex="-1"
            class="w-full max-w-lg overflow-hidden rounded-2xl border border-zinc-800/70 bg-admin-surface shadow-2xl outline-none">
            <div class="border-b border-zinc-800/60 bg-admin-elevated px-5 py-4">
                <h2 id="update-all-title" class="text-sm font-bold text-zinc-100">
                    {{ phase === 'finished' ? `${finished - failed} updated${failed ? `, ${failed} failed` : ''}` : `Update ${queue.length} extension(s)` }}
                </h2>
                <p class="mt-0.5 text-xs text-zinc-500" aria-live="polite">
                    <template v-if="phase === 'running'">{{ finished }} of {{ queue.length }} finished. Keep this page open.</template>
                    <template v-else-if="phase === 'review'">If one fails, its previous files are put back. Database changes are not undone.</template>
                    <template v-else>Extensions that failed still run their previous version.</template>
                </p>
            </div>

            <ul class="max-h-[55vh] divide-y divide-zinc-800/50 overflow-y-auto">
                <li v-for="item in queue" :key="item.id" class="px-5 py-3">
                    <div class="flex items-center gap-2">
                        <span class="min-w-0 flex-1 truncate text-sm font-semibold text-zinc-100">{{ item.name }}</span>
                        <span class="shrink-0 font-mono text-xs text-zinc-500">{{ item.version }} → <span class="text-blue-400">{{ item.update.version }}</span></span>
                        <Loader2 v-if="state[item.id] === 'running'" :size="14" class="shrink-0 animate-spin text-blue-400" aria-label="Updating" />
                        <CheckCircle2 v-else-if="state[item.id] === 'done'" :size="14" class="shrink-0 text-emerald-400" aria-label="Updated" />
                        <XCircle v-else-if="state[item.id] === 'failed'" :size="14" class="shrink-0 text-red-400" aria-label="Failed" />
                    </div>
                    <p v-if="errors[item.id]" class="mt-1 break-words text-xs text-red-300">{{ errors[item.id] }}</p>
                    <details v-else-if="item.update.notes" class="mt-1 text-xs text-zinc-500">
                        <summary class="cursor-pointer hover:text-zinc-300">What's new</summary>
                        <p class="mt-1 whitespace-pre-wrap break-words leading-relaxed">{{ item.update.notes }}</p>
                    </details>
                </li>
            </ul>

            <div class="flex items-center justify-end gap-2 border-t border-zinc-800/60 bg-admin-elevated px-5 py-4">
                <button type="button" :disabled="phase === 'running'" class="rounded-lg px-3 py-2 text-xs font-semibold text-zinc-400 transition-colors hover:text-zinc-200 disabled:opacity-40" @click="close">
                    {{ phase === 'finished' ? 'Close' : 'Cancel' }}
                </button>
                <button v-if="phase !== 'finished'" type="button" :disabled="phase === 'running'"
                    class="rounded-lg bg-blue-500 px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-blue-400 disabled:opacity-50" @click="start">
                    {{ phase === 'running' ? 'Updating…' : 'Update all' }}
                </button>
            </div>
        </div>
    </div>
</template>
