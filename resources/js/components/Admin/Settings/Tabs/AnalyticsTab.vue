<script setup lang="ts">
import { computed } from 'vue';
import { inputClass, type SettingsForm } from '../settingsForm';

const props = defineProps<{ form: SettingsForm }>();

const providers = [
    { id: 'none', name: 'Off', note: 'No analytics script is added.' },
    { id: 'plausible', name: 'Plausible', note: 'plausible.io or your own Plausible server.' },
    { id: 'umami', name: 'Umami', note: 'Umami Cloud or your own Umami server.' },
    { id: 'google', name: 'Google Analytics', note: 'GA4. Sets cookies, so visitors get a consent banner.' },
] as const;

const isGoogle = computed(() => props.form.analytics_provider === 'google');

const siteIdLabel = computed(() => ({ umami: 'Website ID', google: 'Measurement ID' } as Record<string, string>)[props.form.analytics_provider] ?? 'Domain');
const siteIdHint = computed(() => ({
    umami: 'The website ID from Umami, e.g. 4f8c…-…-…',
    google: 'From Google Analytics → Admin → Data streams, e.g. G-ABC123XYZ',
} as Record<string, string>)[props.form.analytics_provider] ?? 'The domain as added in Plausible, e.g. privateserv.net');
const scriptHint = computed(() => (props.form.analytics_provider === 'umami'
    ? 'Required, e.g. https://cloud.umami.is/script.js'
    : 'Leave empty for plausible.io; set it for your own Plausible server.'));
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-col gap-4">
            <h3 class="text-zinc-100 text-sm font-semibold">Visitor analytics</h3>
            <p class="text-zinc-600 text-xs -mt-2">
                Plausible and Umami count visits without cookies, so no consent banner is needed. Google Analytics sets cookies: visitors see a consent banner and it loads only after they accept. The script runs on public pages only, never in the admin panel.
            </p>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2" role="radiogroup" aria-label="Analytics provider">
                <label v-for="p in providers" :key="p.id"
                    class="cursor-pointer rounded-lg border p-3 transition-colors"
                    :class="form.analytics_provider === p.id ? 'border-blue-500/60 bg-blue-500/5' : 'border-zinc-800 hover:border-zinc-700'">
                    <input v-model="form.analytics_provider" type="radio" :value="p.id" class="sr-only" />
                    <span class="block text-sm font-semibold text-zinc-100">{{ p.name }}</span>
                    <span class="block text-[11px] text-zinc-500 mt-0.5">{{ p.note }}</span>
                </label>
            </div>

            <template v-if="form.analytics_provider !== 'none'">
                <div class="flex flex-col gap-1.5">
                    <label for="set-analytics-site" class="text-zinc-400 text-xs font-medium">{{ siteIdLabel }}</label>
                    <input id="set-analytics-site" v-model="form.analytics_site_id" type="text" :class="inputClass" />
                    <p class="text-zinc-600 text-xs">{{ siteIdHint }}</p>
                    <p v-if="form.errors.analytics_site_id" class="text-red-400 text-xs">{{ form.errors.analytics_site_id }}</p>
                </div>
                <div v-if="!isGoogle" class="flex flex-col gap-1.5">
                    <label for="set-analytics-script" class="text-zinc-400 text-xs font-medium">Script URL</label>
                    <input id="set-analytics-script" v-model="form.analytics_script_url" type="url" placeholder="https://…" :class="inputClass" />
                    <p class="text-zinc-600 text-xs">{{ scriptHint }}</p>
                    <p v-if="form.errors.analytics_script_url" class="text-red-400 text-xs">{{ form.errors.analytics_script_url }}</p>
                </div>
            </template>
        </div>
    </div>
</template>
