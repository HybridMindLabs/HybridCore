<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Check, RotateCcw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ImageField from '@/components/Admin/PageBuilder/ImageField.vue';
import SettingsSwitch from '@/components/Admin/Settings/SettingsSwitch.vue';

/**
 * The settings an extension (or theme) declares in its manifest, as a form:
 * grouped, with the right control per type, a hint under each field, a way
 * back to each default, and Save only once something changed.
 */
export interface SettingField {
    key: string;
    type: 'color' | 'text' | 'textarea' | 'toggle' | 'select' | 'image';
    label: string;
    group?: string;
    /** Optional one-line explanation from the manifest. */
    description?: string;
    default: string | boolean;
    options?: string[];
}

const props = defineProps<{ schema: SettingField[]; values: Record<string, string | boolean>; submitUrl: string }>();

const initial = () => Object.fromEntries(props.schema.map((f) => [f.key, props.values[f.key] ?? f.default]));
const form = useForm<Record<string, string | boolean>>(initial());
const baseline = ref(JSON.stringify(initial()));
watch(() => props.values, () => {
    const data = initial();
    Object.assign(form, data);
    baseline.value = JSON.stringify(data);
});

const changed = computed(() => {
    const saved = JSON.parse(baseline.value) as Record<string, unknown>;
    return props.schema.filter((f) => JSON.stringify(form[f.key]) !== JSON.stringify(saved[f.key])).length;
});

const groups = computed(() => {
    const out: Record<string, SettingField[]> = {};
    for (const field of props.schema) (out[field.group || 'General'] ??= []).push(field);
    return out;
});

function isDefault(f: SettingField): boolean {
    return JSON.stringify(form[f.key]) === JSON.stringify(f.default);
}

function save() {
    form.post(props.submitUrl, { preserveScroll: true });
}

function discard() {
    Object.assign(form, JSON.parse(baseline.value));
    form.clearErrors();
}

const control = 'w-full bg-zinc-900 border border-zinc-800 rounded-lg px-3 py-2 text-xs text-zinc-200 focus:outline-none focus:border-blue-500/50';
</script>

<template>
    <form class="flex flex-col gap-4" @submit.prevent="save">
        <section v-for="(fields, group) in groups" :key="group" class="rounded-lg border border-zinc-800/70 bg-zinc-900/30">
            <h4 class="border-b border-zinc-800/60 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-zinc-500">{{ group }}</h4>
            <div class="divide-y divide-zinc-800/50">
                <div v-for="field in fields" :key="field.key"
                    class="grid gap-2 px-4 py-3"
                    :class="field.type === 'toggle' ? 'grid-cols-[1fr_auto] items-center' : 'grid-cols-1'">
                    <div class="flex items-start gap-2">
                        <div class="min-w-0 flex-1">
                            <label :for="`ext-${field.key}`" class="block text-xs font-medium text-zinc-200">{{ field.label }}</label>
                            <p v-if="field.description" class="mt-0.5 text-[11px] leading-snug text-zinc-500">{{ field.description }}</p>
                        </div>
                        <button v-if="!isDefault(field) && field.type !== 'toggle'" type="button"
                            class="inline-flex shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-[10px] text-zinc-500 hover:bg-zinc-800 hover:text-zinc-200"
                            :title="`Default: ${field.default}`"
                            @click="form[field.key] = field.default">
                            <RotateCcw :size="10" /> Default
                        </button>
                    </div>

                    <SettingsSwitch v-if="field.type === 'toggle'" :id="`ext-${field.key}`"
                        :model-value="Boolean(form[field.key])" :label="field.label"
                        @update:model-value="form[field.key] = $event" />

                    <div v-else-if="field.type === 'color'" class="flex items-center gap-2">
                        <input :id="`ext-${field.key}`" v-model="form[field.key]" type="color"
                            class="h-9 w-11 cursor-pointer rounded-lg border border-zinc-800 bg-zinc-900" />
                        <input v-model="form[field.key]" type="text" :class="[control, 'font-mono']" aria-label="Hex value" />
                    </div>

                    <select v-else-if="field.type === 'select'" :id="`ext-${field.key}`" v-model="form[field.key]" :class="control">
                        <option v-for="opt in field.options ?? []" :key="opt" :value="opt">{{ opt }}</option>
                    </select>

                    <textarea v-else-if="field.type === 'textarea'" :id="`ext-${field.key}`" rows="3" :class="[control, 'resize-y']"
                        :value="String(form[field.key] ?? '')"
                        @input="form[field.key] = ($event.target as HTMLTextAreaElement).value" />

                    <ImageField v-else-if="field.type === 'image'"
                        :model-value="String(form[field.key] ?? '')" :input-class="control"
                        @update:model-value="form[field.key] = $event" />

                    <input v-else :id="`ext-${field.key}`" v-model="form[field.key]" type="text" :class="control" />

                    <p v-if="form.errors[field.key]" class="text-[11px] text-red-400" :class="field.type === 'toggle' ? 'col-span-2' : ''">
                        {{ form.errors[field.key] }}
                    </p>
                </div>
            </div>
        </section>

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" :disabled="form.processing || changed === 0"
                class="rounded-lg bg-blue-500 px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-blue-400 disabled:cursor-not-allowed disabled:opacity-40">
                {{ form.processing ? 'Saving…' : 'Save settings' }}
            </button>
            <button v-if="changed > 0 && !form.processing" type="button"
                class="rounded-lg px-3 py-2 text-xs text-zinc-400 hover:bg-zinc-800/60 hover:text-zinc-100" @click="discard">
                Discard
            </button>
            <span v-if="changed > 0" class="text-xs text-amber-400">{{ changed }} unsaved change(s)</span>
            <span v-else-if="form.recentlySuccessful" class="flex items-center gap-1 text-xs text-emerald-400"><Check :size="12" /> Saved</span>
        </div>
    </form>
</template>
