<script setup lang="ts">
import { confirm } from '@/composables/useConfirm';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { HeartPulse, CheckCircle2, AlertTriangle, XCircle, Eraser, Check as CheckIcon, ChevronRight, Construction, Copy, HardDrive, X, RefreshCw } from '@lucide/vue';
import AdminLayout from '@/layouts/AdminLayout.vue';
import PageHeader from '@/components/UI/PageHeader.vue';
import { computed, ref } from 'vue';

interface Check { label: string; category: string; status: 'ok' | 'warn' | 'fail'; detail: string; fix?: string; href?: string }
interface Maintenance { enabled: boolean; message: string }

const props = defineProps<{ checks: Check[]; checkedAt: string; maintenance: Maintenance }>();

// Short "why this matters" text per check — keyed by label, mirrors the
// event-metadata pattern used on the Activity Log page.
const EXPLANATIONS: Record<string, string> = {
    'PHP Version': 'The PHP runtime version the app is executing on. Older versions miss security fixes and language features this codebase relies on.',
    'Laravel Version': 'The framework version currently installed.',
    'PHP Extensions': 'Native PHP modules the app requires for database access, string handling, and encryption. Missing ones cause hard crashes, not degraded behavior.',
    'APP_KEY': 'The encryption key used for sessions, cookies, and encrypted data. Without it, logins and encrypted fields break.',
    'Database Connection': 'Whether the app can currently reach its configured database. Nothing works without this.',
    'Storage Writable': 'The storage/ directory needs to be writable for logs, uploads, and cached views.',
    'Bootstrap Cache Writable': 'Laravel writes compiled config and route caches here — if it can\'t, performance optimizations silently fail to apply.',
    'Cache Writable': 'Confirms the configured cache driver actually accepts writes, not just that it\'s configured.',
    'Disk Space': 'Free space where uploads, backups and logs are stored.',
    'Database Updates': 'Changes to the database that a new version needs. Pages that use them fail until they are applied.',
    'Last Backup': 'The newest database backup in storage/app/backups.',
    'Failed Jobs': 'Background work that gave up after an error, such as an email that was never sent.',
    'Waiting Jobs': 'Background work that is queued and not started yet. A number that keeps growing means the worker cannot keep up.',
    'Site Address': 'The address used in emails, webhooks and redirects (APP_URL).',
    'Application Errors': 'Errors written to the application log. Visitors may have seen an error page.',
    'Session Driver': 'Where login sessions are stored (file, database, redis, etc).',
    'Queue Driver': 'Where background jobs (emails, webhooks, backups) are dispatched to for processing.',
    'Scheduler': 'The cron-driven process that runs Laravel\'s scheduled tasks every minute. If it stops, backups, cleanups, and other timed jobs silently stop running.',
    'Queue Worker': 'The background process that actually executes queued jobs. If it stops, emails and other async work pile up unsent.',
    'Reverb (Websockets)': 'The websocket server powering live notifications, presence, and real-time server stats.',
    'Mail Configuration': 'Whether outbound email is configured. Password resets, notifications, and contact replies depend on this.',
    'Installation Lock': 'Prevents the installer from running again. If missing, anyone can re-run setup on a live site.',
    'Environment': 'Whether this instance is running in production or a lower environment (local/staging).',
    'Debug Mode': 'When enabled, errors expose stack traces and environment details to visitors — a real information leak in production.',
};

const CATEGORY_ORDER = ['Runtime', 'Storage & Data', 'Background Services', 'Environment & Security'];
const groupedChecks = computed(() => {
    const groups = new Map<string, Check[]>();
    for (const check of props.checks) {
        if (!groups.has(check.category)) groups.set(check.category, []);
        groups.get(check.category)!.push(check);
    }
    return CATEGORY_ORDER
        .filter((cat) => groups.has(cat))
        .map((cat) => ({ category: cat, items: groups.get(cat)! }));
});

const refreshing = ref(false);
function refresh() {
    refreshing.value = true;
    router.reload({ only: ['checks', 'checkedAt', 'maintenance'], onFinish: () => { refreshing.value = false; } });
}

function formatCheckedAt(iso: string): string {
    return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
}

const statusMeta = {
    ok:   { icon: CheckCircle2,  label: 'Passing', class: 'text-emerald-400' },
    warn: { icon: AlertTriangle, label: 'Warning', class: 'text-amber-400' },
    fail: { icon: XCircle,       label: 'Failing', class: 'text-red-400' },
};

// Failures first: they are what the page was opened for.
const problems = computed(() => [
    ...props.checks.filter((c) => c.status === 'fail'),
    ...props.checks.filter((c) => c.status === 'warn'),
]);

const verdict = computed(() => {
    const failing = props.checks.filter((c) => c.status === 'fail').length;
    const warnings = problems.value.length - failing;
    if (failing > 0) return { status: 'fail' as const, title: failing === 1 ? 'One thing is broken' : `${failing} things are broken` };
    if (warnings > 0) return { status: 'warn' as const, title: warnings === 1 ? 'One thing needs attention' : `${warnings} things need attention` };
    return { status: 'ok' as const, title: 'Everything works' };
});

const copied = ref(false);
async function copyReport() {
    const lines = props.checks.map((c) => `[${c.status.toUpperCase()}] ${c.label}: ${c.detail}`);
    try {
        await navigator.clipboard.writeText([`System Health, ${new Date(props.checkedAt).toLocaleString()}`, ...lines].join('\n'));
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 1500);
    } catch {
        // The clipboard needs https.
    }
}

const cacheActions = [
    { label: 'Clear App Cache',    route: 'admin.system-health.clear-cache'   },
    { label: 'Clear Config Cache', route: 'admin.system-health.clear-config'  },
    { label: 'Clear Route Cache',  route: 'admin.system-health.clear-routes'  },
];

async function runAction(routeName: string, label: string) {
    if (await confirm(`Run "${label}"?`)) {
        router.post(route(routeName));
    }
}

// Maintenance modal
const showModal = ref(false);
const maintenanceForm = useForm({ message: '' });

function openEnableModal() {
    maintenanceForm.message = props.maintenance.message;
    showModal.value = true;
}

function confirmEnable() {
    maintenanceForm.post(route('admin.maintenance.enable'), {
        onSuccess: () => { showModal.value = false; },
    });
}

async function disableMaintenance() {
    if (await confirm('Disable maintenance mode and restore public access?')) {
        router.post(route('admin.maintenance.disable'));
    }
}

const inputClass = 'w-full bg-zinc-900/60 border border-zinc-800/70 text-zinc-100 rounded-lg px-3 py-2 text-sm placeholder:text-zinc-600 focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500/20 resize-none';
</script>

<template>
    <Head title="System Health" />
    <AdminLayout title="System Health">

        <PageHeader title="System Health" description="Platform diagnostics and maintenance tools." :icon="HeartPulse">
            <template #actions>
                <button
                    type="button"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-zinc-800/70 bg-zinc-900/60 text-zinc-400 text-xs font-semibold hover:text-zinc-100 hover:border-zinc-700 transition-colors disabled:opacity-50"
                    :disabled="refreshing"
                    @click="refresh"
                >
                    <RefreshCw :size="12" :stroke-width="2" :class="refreshing ? 'animate-spin' : ''" /> {{ refreshing ? 'Refreshing…' : 'Refresh' }}
                </button>
                <button
                    type="button"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-zinc-800/70 bg-zinc-900/60 text-zinc-400 text-xs font-semibold hover:text-zinc-100 hover:border-zinc-700 transition-colors"
                    title="Copy every check as text, for a support request"
                    @click="copyReport"
                >
                    <component :is="copied ? CheckIcon : Copy" :size="12" :stroke-width="2" /> {{ copied ? 'Copied' : 'Copy report' }}
                </button>
                <a
                    href="/pulse"
                    target="_blank"
                    rel="noopener"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-zinc-800/70 bg-zinc-900/60 text-zinc-400 text-xs font-semibold hover:text-zinc-100 hover:border-zinc-700 transition-colors"
                    title="Live application monitoring: exceptions, slow queries, slow requests, queues"
                >
                    Pulse
                </a>
                <a
                    href="/horizon"
                    target="_blank"
                    rel="noopener"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-zinc-800/70 bg-zinc-900/60 text-zinc-400 text-xs font-semibold hover:text-zinc-100 hover:border-zinc-700 transition-colors"
                    title="Queue dashboard: workers, throughput, failed jobs with retry"
                >
                    Horizon
                </a>
            </template>
        </PageHeader>

        <!-- Verdict -->
        <section class="mb-6" aria-labelledby="verdict">
            <div class="flex items-start gap-3">
                <component :is="statusMeta[verdict.status].icon" :size="26" :stroke-width="1.75" class="shrink-0 mt-0.5" :class="statusMeta[verdict.status].class" />
                <div>
                    <h2 id="verdict" class="text-xl font-semibold text-zinc-100 tracking-tight">{{ verdict.title }}</h2>
                    <p class="text-sm text-zinc-500 mt-0.5">{{ checks.length - problems.length }} of {{ checks.length }} checks pass. Checked at {{ formatCheckedAt(checkedAt) }}.</p>
                </div>
            </div>

            <ul v-if="problems.length" class="mt-4 rounded-xl border border-zinc-800/70 bg-admin-surface divide-y divide-zinc-800/60">
                <li v-for="check in problems" :key="check.label" class="flex flex-wrap items-start gap-x-4 gap-y-2 px-4 py-3.5">
                    <component :is="statusMeta[check.status].icon" :size="16" :stroke-width="2" class="shrink-0 mt-0.5" :class="statusMeta[check.status].class" :aria-label="statusMeta[check.status].label" />
                    <div class="min-w-0 flex-1 basis-60">
                        <p class="text-sm text-zinc-100 font-medium">{{ check.label }}<span class="font-normal text-zinc-400 break-words">: {{ check.detail }}</span></p>
                        <p class="text-sm text-zinc-500 mt-1 max-w-[70ch]">{{ check.fix ?? EXPLANATIONS[check.label] }}</p>
                    </div>
                    <component
                        :is="check.href.startsWith('/horizon') ? 'a' : Link"
                        v-if="check.href"
                        :href="check.href"
                        class="text-sm font-semibold text-blue-400 hover:text-blue-300 py-0.5"
                    >
                        Open<span class="sr-only"> {{ check.label }}</span>
                    </component>
                </li>
            </ul>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_280px] gap-4 items-start">

            <!-- Every check -->
            <div class="bg-admin-surface border border-zinc-800/70 rounded-xl overflow-hidden">
                <section v-for="group in groupedChecks" :key="group.category" class="border-b border-zinc-800/70 last:border-0">
                    <h3 class="px-4 pt-4 pb-1.5 text-sm font-semibold text-zinc-100">{{ group.category }}</h3>
                    <details v-for="check in group.items" :key="check.label" class="group">
                        <summary class="flex items-center gap-3 px-4 py-2 cursor-pointer list-none [&::-webkit-details-marker]:hidden hover:bg-zinc-900/40 transition-colors">
                            <component :is="statusMeta[check.status].icon" :size="14" :stroke-width="2" class="shrink-0" :class="statusMeta[check.status].class" :aria-label="statusMeta[check.status].label" />
                            <span class="text-sm text-zinc-300 shrink-0">{{ check.label }}</span>
                            <span class="ml-auto min-w-0 truncate text-right text-sm text-zinc-500">{{ check.detail }}</span>
                            <ChevronRight :size="13" class="shrink-0 text-zinc-600 transition-transform group-open:rotate-90" />
                        </summary>
                        <div class="pl-[42px] pr-4 pb-3 text-sm text-zinc-500 max-w-[75ch]">
                            <p class="text-zinc-400 break-words">{{ check.detail }}</p>
                            <p class="mt-1">{{ EXPLANATIONS[check.label] }}</p>
                        </div>
                    </details>
                    <div class="h-2" />
                </section>
            </div>

            <!-- Sidebar -->
            <div class="flex flex-col gap-4">

                <!-- Maintenance mode -->
                <div class="bg-admin-surface border rounded-xl overflow-hidden" :class="maintenance.enabled ? 'border-amber-500/30' : 'border-zinc-800/70'">
                    <div class="px-4 py-3 border-b flex items-center gap-2" :class="maintenance.enabled ? 'border-amber-500/20 bg-amber-500/5' : 'border-zinc-800/70'">
                        <Construction :size="13" :stroke-width="1.75" :class="maintenance.enabled ? 'text-amber-400' : 'text-zinc-600'" />
                        <span class="text-sm font-semibold text-zinc-100">Maintenance</span>
                        <span
                            class="ml-auto text-[10px] font-bold px-2 py-0.5 rounded border"
                            :class="maintenance.enabled
                                ? 'bg-amber-500/10 text-amber-400 border-amber-500/20'
                                : 'bg-zinc-800 text-zinc-500 border-zinc-700'"
                        >{{ maintenance.enabled ? 'ON' : 'OFF' }}</span>
                    </div>

                    <div class="p-4">
                        <template v-if="!maintenance.enabled">
                            <p class="text-zinc-500 text-xs mb-3">Visitors will see a 503 page. Admins can still browse normally.</p>
                            <button
                                type="button"
                                class="w-full px-3 py-2 rounded-lg text-sm font-semibold bg-amber-500/10 text-amber-400 border border-amber-500/25 hover:bg-amber-500/20 transition-colors"
                                @click="openEnableModal"
                            >
                                Enable Maintenance Mode
                            </button>
                        </template>
                        <template v-else>
                            <p v-if="maintenance.message" class="text-zinc-400 text-xs mb-3 italic">"{{ maintenance.message }}"</p>
                            <p class="text-zinc-500 text-xs mb-3">Public site shows 503. Admins can still browse.</p>
                            <button
                                type="button"
                                class="w-full px-3 py-2 rounded-lg text-sm font-semibold bg-emerald-500/10 text-emerald-400 border border-emerald-500/25 hover:bg-emerald-500/20 transition-colors"
                                @click="disableMaintenance"
                            >
                                Disable Maintenance Mode
                            </button>
                        </template>
                    </div>
                </div>

                <!-- Cache -->
                <div class="bg-admin-surface border border-zinc-800/70 rounded-xl overflow-hidden">
                    <div class="px-4 py-3 border-b border-zinc-800/70 flex items-center gap-2">
                        <HardDrive :size="13" :stroke-width="1.75" class="text-zinc-600" />
                        <span class="text-sm font-semibold text-zinc-100">Cache</span>
                    </div>
                    <div class="p-3 flex flex-col gap-1.5">
                        <button
                            v-for="action in cacheActions"
                            :key="action.route"
                            type="button"
                            class="flex items-center gap-2 px-3 py-2 rounded-lg text-sm text-zinc-400 hover:text-zinc-100 bg-zinc-900/60 border border-zinc-800/70 hover:border-zinc-700 transition-colors text-left"
                            @click="runAction(action.route, action.label)"
                        >
                            <Eraser :size="12" :stroke-width="1.75" class="text-zinc-600 shrink-0" />
                            {{ action.label }}
                        </button>
                    </div>
                </div>

            </div>
        </div>

    </AdminLayout>

    <!-- Maintenance enable modal -->
    <Teleport to="body">
        <Transition name="fade">
            <div
                v-if="showModal"
                class="fixed inset-0 z-50 flex items-center justify-center p-4"
                style="background:rgba(0,0,0,0.7);backdrop-filter:blur(4px)"
                @click.self="showModal = false"
            >
                <div class="bg-admin-surface border border-zinc-800 rounded-2xl w-full max-w-md shadow-2xl">
                    <!-- Header -->
                    <div class="flex items-center justify-between px-5 py-4 border-b border-zinc-800">
                        <div class="flex items-center gap-2.5">
                            <Construction :size="16" :stroke-width="1.75" class="text-amber-400" />
                            <span class="font-semibold text-zinc-100">Enable Maintenance Mode</span>
                        </div>
                        <button type="button" class="text-zinc-600 hover:text-zinc-300 transition-colors" @click="showModal = false">
                            <X :size="16" />
                        </button>
                    </div>

                    <!-- Body -->
                    <div class="p-5 flex flex-col gap-4">
                        <p class="text-sm text-zinc-400">
                            The public site will show a maintenance page to all visitors.
                            Admins can still browse normally.
                        </p>
                        <div class="flex flex-col gap-1.5">
                            <label class="text-xs font-medium text-zinc-400">
                                Message shown to visitors
                                <span class="text-zinc-600">(leave empty for the standard text in each visitor's language)</span>
                            </label>
                            <textarea
                                v-model="maintenanceForm.message"
                                rows="3"
                                :class="inputClass"
                                placeholder="For example: new servers are being added, back at 18:00."
                                autofocus
                            />
                        </div>
                    </div>

                    <!-- Footer -->
                    <div class="flex items-center justify-end gap-2 px-5 py-4 border-t border-zinc-800">
                        <button
                            type="button"
                            class="px-4 py-2 rounded-lg text-sm text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800 border border-zinc-800 transition-colors"
                            @click="showModal = false"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            class="px-4 py-2 rounded-lg text-sm font-semibold bg-amber-500/15 text-amber-400 border border-amber-500/30 hover:bg-amber-500/25 transition-colors"
                            :disabled="maintenanceForm.processing"
                            @click="confirmEnable"
                        >
                            Enable
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity .15s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
