<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Settings, Globe, Search, Users, ShieldCheck, Puzzle, WrenchIcon, Scale, ArrowRight, Mail, Shield,
    Palette, BarChart3, History, RotateCcw, Check,
} from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import AdminLayout from '@/layouts/AdminLayout.vue';
import PageHeader from '@/components/UI/PageHeader.vue';
import GeneralTab from '@/components/Admin/Settings/Tabs/GeneralTab.vue';
import BrandingTab from '@/components/Admin/Settings/Tabs/BrandingTab.vue';
import LocalizationTab from '@/components/Admin/Settings/Tabs/LocalizationTab.vue';
import SeoTab from '@/components/Admin/Settings/Tabs/SeoTab.vue';
import AnalyticsTab from '@/components/Admin/Settings/Tabs/AnalyticsTab.vue';
import UsersTab from '@/components/Admin/Settings/Tabs/UsersTab.vue';
import SecurityTab from '@/components/Admin/Settings/Tabs/SecurityTab.vue';
import OauthTab from '@/components/Admin/Settings/Tabs/OauthTab.vue';
import LegalTab from '@/components/Admin/Settings/Tabs/LegalTab.vue';
import ContactTab from '@/components/Admin/Settings/Tabs/ContactTab.vue';
import CaptchaTab from '@/components/Admin/Settings/Tabs/CaptchaTab.vue';
import ExtensionsTab, { type ExtensionEntry } from '@/components/Admin/Settings/Tabs/ExtensionsTab.vue';
import HistoryTab, { type HistoryEntry } from '@/components/Admin/Settings/Tabs/HistoryTab.vue';
import { settingsFormData, tabOf, type PlatformSettings } from '@/components/Admin/Settings/settingsForm';
import { confirm } from '@/composables/useConfirm';

const props = defineProps<{
    settings: PlatformSettings;
    defaults: PlatformSettings;
    localeCatalog: Record<string, { name: string; native_name: string }>;
    timezones: string[];
    roles: { id: number; name: string; slug: string; color: string }[];
    extensionSettings: ExtensionEntry[];
    disabledExtensions: number;
    history: HistoryEntry[];
}>();

const tabs = [
    { id: 'general',      label: 'General',        icon: Settings },
    { id: 'branding',     label: 'Branding',       icon: Palette },
    { id: 'localization', label: 'Localization',   icon: Globe },
    { id: 'seo',          label: 'SEO',            icon: Search },
    { id: 'analytics',    label: 'Analytics',      icon: BarChart3 },
    { id: 'users',        label: 'Users & Access', icon: Users },
    { id: 'security',     label: 'Security',       icon: ShieldCheck },
    { id: 'oauth',        label: 'OAuth',          icon: Puzzle },
    { id: 'contact',      label: 'Contact',        icon: Mail },
    { id: 'captcha',      label: 'Captcha',        icon: Shield },
    { id: 'legal',        label: 'Legal',          icon: Scale },
    { id: 'extensions',   label: 'Extensions',     icon: WrenchIcon },
    { id: 'history',      label: 'History',        icon: History },
];

/** Tabs with nothing of their own to save. */
const LINK_ONLY_TABS = ['legal', 'extensions', 'history'];

// ── Active tab, kept in the URL (?tab=captcha) so a reload or a link lands there ──
const page = usePage();
function tabFromUrl(): string {
    const q = new URL(page.url, 'http://localhost').searchParams.get('tab');
    return tabs.some((t) => t.id === q) ? (q as string) : 'general';
}
const activeTab = ref(tabFromUrl());

watch(activeTab, (tab) => {
    const url = new URL(window.location.href);
    if (tab === 'general') url.searchParams.delete('tab');
    else url.searchParams.set('tab', tab);
    window.history.replaceState(window.history.state, '', url);
});

// ── The form, and what has changed since the last save ─────────────────────────
const form = useForm(settingsFormData(props.settings));
type FormKey = keyof ReturnType<typeof settingsFormData>;
const baseline = ref(JSON.stringify(settingsFormData(props.settings)));

const changedKeys = computed<FormKey[]>(() => {
    const saved = JSON.parse(baseline.value) as Record<string, unknown>;
    const data = form.data() as Record<string, unknown>;
    return (Object.keys(data) as FormKey[]).filter((k) => JSON.stringify(data[k]) !== JSON.stringify(saved[k]));
});
const dirty = computed(() => changedKeys.value.length > 0);

// New values from the server (a save, a revert, an import) become the form's
// starting point, so a later Save cannot quietly write the old ones back.
watch(() => props.settings, (fresh) => {
    const data = settingsFormData(fresh);
    Object.assign(form, data);
    baseline.value = JSON.stringify(data);
});

function submit() {
    // Default locale is edited only on the Localization tab — keep the legacy
    // top-level setting in sync so nothing reads a stale value.
    form.default_locale = form.loc_default_locale;
    form.put(route('admin.settings.update'), {
        preserveScroll: true,
        onSuccess: () => {
            // Secrets go back to empty: an empty field means "keep the stored one".
            for (const key of Object.keys(form.data()) as FormKey[]) {
                if (/secret/.test(key)) (form as unknown as Record<string, unknown>)[key] = '';
            }
            baseline.value = JSON.stringify(form.data());
        },
        onError: (errors) => {
            // The field that failed may sit on another tab; go to the first one.
            const first = Object.keys(errors)[0];
            if (first) activeTab.value = tabOf(first);
        },
    });
}

async function discard() {
    if (!await confirm(`Discard ${changedKeys.value.length} unsaved change(s)?`)) return;
    Object.assign(form, JSON.parse(baseline.value));
    form.clearErrors();
}

/** Tabs holding a field that failed validation, for the red dot. */
const tabsWithErrors = computed(() => new Set(Object.keys(form.errors).map(tabOf)));
const tabsWithChanges = computed(() => new Set(changedKeys.value.map(tabOf)));

// ── Reset the open tab to the shipped defaults (applied on Save) ───────────────
const canReset = computed(() => !LINK_ONLY_TABS.includes(activeTab.value));

async function resetTab() {
    const defaults = settingsFormData(props.defaults) as Record<string, unknown>;
    const keys = (Object.keys(defaults) as FormKey[])
        .filter((k) => tabOf(k) === activeTab.value && !/secret/.test(k) && k !== 'default_locale');
    const differing = keys.filter((k) => JSON.stringify(form[k]) !== JSON.stringify(defaults[k]));
    if (differing.length === 0) return;
    const label = tabs.find((t) => t.id === activeTab.value)?.label ?? activeTab.value;
    if (!await confirm(`Reset ${differing.length} setting(s) on "${label}" to their defaults? Nothing is saved until you press Save.`)) return;
    for (const k of differing) (form as unknown as Record<string, unknown>)[k] = defaults[k];
}

// ── Never lose unsaved changes by navigating away ──────────────────────────────
function beforeUnload(e: BeforeUnloadEvent) {
    if (dirty.value) e.preventDefault();
}
let removeRouterGuard: (() => void) | null = null;

onMounted(() => {
    window.addEventListener('beforeunload', beforeUnload);
    removeRouterGuard = router.on('before', (event) => {
        const visit = event.detail.visit;
        // Saving, reverting and importing are this page's own requests.
        if (!dirty.value || visit.method !== 'get') return;
        if (!window.confirm(`You have ${changedKeys.value.length} unsaved change(s). Leave without saving?`)) {
            event.preventDefault();
        }
    });
});
onUnmounted(() => {
    window.removeEventListener('beforeunload', beforeUnload);
    removeRouterGuard?.();
});

// ── Settings search ────────────────────────────────────────────────────────────
// All tab panes stay in the DOM (v-show), so we can scan their labels.
const settingsSearch = ref('');
const searchResults = ref<{ tab: string; tabLabel: string; label: string }[]>([]);

watch(settingsSearch, (value) => {
    const query = value.trim().toLowerCase();
    if (query.length < 2) {
        searchResults.value = [];
        return;
    }
    const results: { tab: string; tabLabel: string; label: string }[] = [];
    document.querySelectorAll<HTMLElement>('[data-tab]').forEach((pane) => {
        const tab = pane.dataset.tab!;
        const tabLabel = tabs.find((t) => t.id === tab)?.label ?? tab;
        pane.querySelectorAll('label, [role="switch"]').forEach((el) => {
            const text = (el.getAttribute('aria-label') ?? el.textContent ?? '').trim();
            if (text && text.toLowerCase().includes(query)) {
                results.push({ tab, tabLabel, label: text.split('—')[0].trim() });
            }
        });
    });
    searchResults.value = results.slice(0, 12);
});

let highlightTimer: ReturnType<typeof setTimeout> | null = null;
onUnmounted(() => { if (highlightTimer) clearTimeout(highlightTimer); });

function goToSetting(result: { tab: string; label: string }) {
    activeTab.value = result.tab;
    settingsSearch.value = '';
    searchResults.value = [];
    nextTick(() => {
        const pane = document.querySelector(`[data-tab="${result.tab}"]`);
        const target = Array.from(pane?.querySelectorAll<HTMLElement>('label, [role="switch"]') ?? [])
            .find((el) => (el.getAttribute('aria-label') ?? el.textContent ?? '').trim().startsWith(result.label));
        if (!target) return;
        // A switch is just a pill; highlight the row text next to it instead.
        const highlight = target.getAttribute('role') === 'switch'
            ? target.parentElement?.querySelector('p') ?? target
            : target;
        highlight.scrollIntoView({ behavior: 'smooth', block: 'center' });
        highlight.classList.add('!text-blue-400');
        if (highlightTimer) clearTimeout(highlightTimer);
        highlightTimer = setTimeout(() => highlight.classList.remove('!text-blue-400'), 2500);
    });
}
</script>

<template>
    <Head title="Settings" />
    <AdminLayout title="Settings">
        <PageHeader title="Platform Settings" description="Configure global options for your platform." :icon="Settings" />

        <!-- Settings search -->
        <div class="relative mb-5 max-w-md">
            <Search :size="13" :stroke-width="1.8" class="absolute left-3 top-1/2 -translate-y-1/2 text-zinc-600" />
            <input
                v-model="settingsSearch"
                type="search"
                aria-label="Search settings"
                placeholder="Search settings… (e.g. avatar, locale, captcha)"
                class="w-full pl-8 pr-3 py-2 rounded-xl border border-zinc-800 bg-zinc-900/60 text-zinc-100 text-[13px] placeholder:text-zinc-600 focus:outline-none focus:border-blue-500/50 transition"
                @keydown.esc="settingsSearch = ''"
            />
            <div
                v-if="searchResults.length"
                class="absolute z-30 mt-1.5 w-full bg-admin-hover border border-zinc-800 rounded-xl shadow-xl overflow-hidden"
            >
                <button
                    v-for="(result, i) in searchResults"
                    :key="i"
                    type="button"
                    class="w-full flex items-center gap-2 px-3.5 py-2.5 text-left hover:bg-zinc-800/60 transition-colors border-b border-zinc-800/50 last:border-0"
                    @click="goToSetting(result)"
                >
                    <span class="text-[13px] text-zinc-200 truncate">{{ result.label }}</span>
                    <span class="ml-auto text-[11px] text-zinc-600 shrink-0">{{ result.tabLabel }}</span>
                    <ArrowRight :size="11" :stroke-width="2" class="text-zinc-700 shrink-0" />
                </button>
            </div>
            <div
                v-else-if="settingsSearch.trim().length >= 2"
                class="absolute z-30 mt-1.5 w-full bg-admin-hover border border-zinc-800 rounded-xl shadow-xl px-3.5 py-2.5"
            >
                <span class="text-[12px] text-zinc-600">No settings match "{{ settingsSearch }}".</span>
            </div>
        </div>

        <form @submit.prevent="submit">
            <!-- Phones and tablets: the tabs as one select -->
            <label class="lg:hidden mb-4 block">
                <span class="sr-only">Settings section</span>
                <select v-model="activeTab"
                    class="w-full rounded-xl border border-zinc-800 bg-admin-surface px-3 py-2.5 text-sm text-zinc-100 focus:outline-none focus:border-blue-500/50">
                    <option v-for="tab in tabs" :key="tab.id" :value="tab.id">
                        {{ tab.label }}{{ tabsWithErrors.has(tab.id) ? ' — has errors' : tabsWithChanges.has(tab.id) ? ' — changed' : '' }}
                    </option>
                </select>
            </label>

            <div class="flex gap-5 items-start">
                <!-- Vertical tab sidebar (desktop) -->
                <div class="hidden lg:block w-48 shrink-0 bg-admin-surface border border-zinc-800/70 rounded-xl p-1.5 sticky top-6" role="tablist" aria-orientation="vertical">
                    <button
                        v-for="tab in tabs"
                        :key="tab.id"
                        type="button"
                        role="tab"
                        :aria-selected="activeTab === tab.id"
                        class="w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-sm font-medium transition-colors text-left"
                        :class="activeTab === tab.id
                            ? 'bg-blue-500/10 text-blue-400'
                            : 'text-zinc-500 hover:text-zinc-100 hover:bg-zinc-800/50'"
                        @click="activeTab = tab.id"
                    >
                        <component :is="tab.icon" :size="13" :stroke-width="1.75" class="shrink-0" />
                        <span class="flex-1">{{ tab.label }}</span>
                        <span v-if="tabsWithErrors.has(tab.id)" class="h-1.5 w-1.5 rounded-full bg-red-500" title="Has errors" />
                        <span v-else-if="tabsWithChanges.has(tab.id)" class="h-1.5 w-1.5 rounded-full bg-amber-400" title="Unsaved changes" />
                    </button>
                </div>

                <!-- Content area — every pane stays mounted (v-show) so the search above can scan all labels. -->
                <div class="flex-1 min-w-0">
                    <div v-if="canReset" class="flex justify-end mb-2">
                        <button type="button"
                            class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-[11px] font-medium text-zinc-500 hover:text-zinc-200 hover:bg-zinc-800/60 transition-colors"
                            @click="resetTab">
                            <RotateCcw :size="11" /> Reset this section to defaults
                        </button>
                    </div>

                    <GeneralTab v-show="activeTab === 'general'" data-tab="general" :form="form" :settings="settings" :timezones="timezones" />
                    <BrandingTab v-show="activeTab === 'branding'" data-tab="branding" :form="form" :app-name="settings.app_name" />
                    <LocalizationTab v-show="activeTab === 'localization'" data-tab="localization" :form="form" :locale-catalog="localeCatalog" />
                    <SeoTab v-show="activeTab === 'seo'" data-tab="seo" :form="form" />
                    <AnalyticsTab v-show="activeTab === 'analytics'" data-tab="analytics" :form="form" />
                    <UsersTab v-show="activeTab === 'users'" data-tab="users" :form="form" :roles="roles" />
                    <SecurityTab v-show="activeTab === 'security'" data-tab="security" :form="form" />
                    <OauthTab v-show="activeTab === 'oauth'" data-tab="oauth" :form="form" :settings="settings" />
                    <ContactTab v-show="activeTab === 'contact'" data-tab="contact" :form="form" />
                    <CaptchaTab v-show="activeTab === 'captcha'" data-tab="captcha" :form="form" :settings="settings" />
                    <LegalTab v-show="activeTab === 'legal'" data-tab="legal" />
                    <ExtensionsTab v-show="activeTab === 'extensions'" data-tab="extensions" :extensions="extensionSettings" :disabled="disabledExtensions" />
                    <HistoryTab v-show="activeTab === 'history'" data-tab="history" :history="history" />
                </div>
            </div>

            <!-- Sticky save bar: what changed, discard, save -->
            <div v-show="!LINK_ONLY_TABS.includes(activeTab) || dirty"
                class="sticky bottom-0 mt-6 -mx-4 sm:-mx-6 px-4 sm:px-6 py-3 bg-admin-bg/90 backdrop-blur border-t border-zinc-800/70 flex flex-wrap items-center gap-3">
                <button
                    type="submit"
                    :disabled="form.processing || !dirty"
                    class="bg-blue-500 text-white font-semibold rounded-lg px-5 py-2 text-sm hover:bg-blue-400 transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                >
                    {{ form.processing ? 'Saving…' : 'Save Settings' }}
                </button>
                <button v-if="dirty && !form.processing" type="button"
                    class="rounded-lg px-3 py-2 text-sm text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/60 transition-colors"
                    @click="discard">
                    Discard
                </button>
                <p v-if="Object.keys(form.errors).length > 0" class="text-red-400 text-sm" role="alert">
                    {{ Object.keys(form.errors).length }} field(s) need attention — marked in red in the sections list.
                </p>
                <p v-else-if="dirty" class="text-amber-400 text-sm" role="status">
                    {{ changedKeys.length }} unsaved change(s)
                </p>
                <p v-else-if="form.recentlySuccessful" class="flex items-center gap-1.5 text-emerald-400 text-sm" role="status">
                    <Check :size="14" /> Saved
                </p>
                <p v-else class="text-zinc-600 text-sm">All changes saved</p>
            </div>
        </form>
    </AdminLayout>
</template>
