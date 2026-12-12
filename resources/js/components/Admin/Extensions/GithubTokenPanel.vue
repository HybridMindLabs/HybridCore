<script setup lang="ts">
import { confirm } from '@/composables/useConfirm';
import { useForm } from '@inertiajs/vue3';
import { CheckCircle2, ChevronDown, KeyRound } from '@lucide/vue';
import { ref } from 'vue';

/** One GitHub token for every private extension of our own organisation. */
const props = defineProps<{ saved: boolean; owner: string; rejected: boolean; denied: string[]; checking: boolean }>();
defineEmits<{ test: [] }>();

const open = ref(props.rejected || (!props.saved && props.denied.length > 0));
const form = useForm({ token: '' });

function save() {
    form.post(route('admin.extensions.github-token'), { preserveScroll: true, onSuccess: () => form.reset() });
}

async function remove() {
    if (!await confirm('Remove the GitHub token? Private extensions will stop receiving updates.')) return;
    form.token = '';
    save();
}
</script>

<template>
    <section class="mb-4 rounded-xl border bg-admin-surface" :class="rejected ? 'border-red-500/30' : 'border-zinc-800/70'">
        <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left" :aria-expanded="open" aria-controls="github-token-form" @click="open = !open">
            <KeyRound :size="15" :stroke-width="1.75" class="shrink-0 text-zinc-500" />
            <span class="min-w-0 flex-1">
                <span class="block text-sm font-semibold text-zinc-100">Access to private extensions</span>
                <span v-if="rejected" class="block text-xs text-red-300">GitHub no longer accepts the token. It has probably expired, so create a new one.</span>
                <span v-else-if="denied.length" class="block text-xs text-amber-300">No access to: {{ denied.join(', ') }}</span>
                <span v-else-if="saved" class="flex items-center gap-1 text-xs text-emerald-400"><CheckCircle2 :size="11" /> Token saved</span>
                <span v-else class="block text-xs text-zinc-500">No token saved. Only public extensions can be updated.</span>
            </span>
            <ChevronDown :size="14" class="shrink-0 text-zinc-500 transition-transform" :class="open ? 'rotate-180' : ''" />
        </button>

        <div v-show="open" id="github-token-form" class="border-t border-zinc-800/60 px-4 py-4">
            <ol class="mb-3 list-decimal space-y-1 pl-4 text-xs leading-relaxed text-zinc-400">
                <li>
                    <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener noreferrer" class="text-blue-400 hover:underline">Create a fine-grained token</a>
                    and choose <strong class="text-zinc-200">{{ owner }}</strong> as the resource owner.
                </li>
                <li>Select the extension repositories and give <strong class="text-zinc-200">Contents: Read-only</strong>.</li>
                <li>Paste it here. It is stored encrypted and only sent to {{ owner }} repositories on GitHub.</li>
            </ol>
            <form class="flex flex-col gap-2 sm:flex-row" @submit.prevent="save">
                <label for="github-token" class="sr-only">GitHub token</label>
                <input id="github-token" v-model="form.token" type="password" autocomplete="off"
                    :placeholder="saved ? 'A token is saved. Enter a new one to replace it' : 'github_pat_…'"
                    class="min-w-0 flex-1 rounded-lg border border-zinc-800 bg-zinc-900 px-3 py-2 font-mono text-xs text-zinc-200 placeholder:font-sans placeholder:text-zinc-600 focus:border-blue-500/50 focus:outline-none" />
                <button type="submit" :disabled="form.processing || !form.token"
                    class="rounded-lg bg-blue-500 px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-blue-400 disabled:cursor-not-allowed disabled:opacity-40">
                    {{ form.processing ? 'Checking…' : 'Save and test' }}
                </button>
                <template v-if="saved">
                    <button type="button" :disabled="checking || form.processing"
                        class="rounded-lg border border-zinc-700 px-3 py-2 text-xs font-semibold text-zinc-300 transition-colors hover:border-zinc-600 disabled:opacity-40"
                        @click="$emit('test')">{{ checking ? 'Testing…' : 'Test access' }}</button>
                    <button type="button" :disabled="form.processing"
                        class="rounded-lg border border-red-500/30 px-3 py-2 text-xs font-semibold text-red-400 transition-colors hover:bg-red-500/10 disabled:opacity-40"
                        @click="remove">Remove</button>
                </template>
            </form>
            <p v-if="form.errors.token" class="mt-2 text-xs text-red-400">{{ form.errors.token }}</p>
        </div>
    </section>
</template>
