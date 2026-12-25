<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, MoreHorizontal } from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useClickOutside } from '@/composables/useClickOutside';
import { useLocale } from '@/composables/useLocale';
import { useTheme } from '@/composables/useTheme';
import { isInternalHref } from '@/lib/navLink';
import NavBadges from './NavBadges.vue';
import NavDropdownItem from './NavDropdownItem.vue';
import { usePublicNav, type NavNode } from './usePublicNav';

/**
 * Desktop navigation: links and dropdown groups (Servers, Community, Info and
 * the admin's own submenus) in one row that never wraps. Whatever does not fit
 * moves into "More", so the header holds up at any width and with any number
 * of extensions installed.
 */
const { t } = useLocale();
const { theme } = useTheme();
const dark = computed(() => theme.value === 'dark');
const { navTree, isActive, nodeActive } = usePublicNav();

const root = ref<HTMLElement | null>(null);
const measure = ref<HTMLElement | null>(null);
// Everything is shown until the browser can measure (and on the server).
const fit = ref(Number.MAX_SAFE_INTEGER);
const visible = computed(() => navTree.value.slice(0, fit.value));
const overflow = computed(() => navTree.value.slice(fit.value));
const overflowActive = computed(() => overflow.value.some(nodeActive));

/** The one open dropdown: a group's key, "more", or none. */
const open = ref<string | null>(null);
let closeTimer: ReturnType<typeof setTimeout> | null = null;
useClickOutside(root, () => { open.value = null; });

function toggle(key: string) {
    open.value = open.value === key ? null : key;
}
// Hover opens for a mouse; touch and keyboard use the click.
function hoverOpen(key: string, e: PointerEvent) {
    if (e.pointerType !== 'mouse') return;
    if (closeTimer) clearTimeout(closeTimer);
    open.value = key;
}
function hoverClose(e: PointerEvent) {
    if (e.pointerType !== 'mouse') return;
    if (closeTimer) clearTimeout(closeTimer);
    closeTimer = setTimeout(() => { open.value = null; }, 160);
}

/** How many nodes fit: widths come from an invisible copy of the full row. */
function layout() {
    if (!root.value || !measure.value) return;
    const items = [...measure.value.querySelectorAll<HTMLElement>('[data-item]')];
    const more = measure.value.querySelector<HTMLElement>('[data-more]')?.offsetWidth ?? 0;
    const room = root.value.clientWidth;
    if (items.reduce((w, el) => w + el.offsetWidth, 0) <= room) {
        fit.value = items.length;
        return;
    }
    let used = more;
    let n = 0;
    for (const el of items) {
        if (used + el.offsetWidth > room) break;
        used += el.offsetWidth;
        n++;
    }
    fit.value = n;
}

let observer: ResizeObserver | null = null;
onMounted(() => {
    layout();
    observer = new ResizeObserver(() => layout());
    if (root.value) observer.observe(root.value);
    // Web fonts change the widths once they arrive.
    document.fonts?.ready.then(layout);
});
onUnmounted(() => {
    observer?.disconnect();
    if (closeTimer) clearTimeout(closeTimer);
});
watch(navTree, () => nextTick(layout));

const linkClass = (active: boolean) => active
    ? (dark.value ? 'text-white bg-zinc-800/70' : 'text-zinc-900 bg-zinc-100')
    : (dark.value ? 'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/40' : 'text-zinc-500 hover:text-zinc-900 hover:bg-zinc-100/70');
const itemClass = 'group relative flex shrink-0 items-center gap-1.5 whitespace-nowrap px-3 py-2 text-[13px] font-medium rounded-lg outline-none transition-colors duration-200 focus-visible:ring-2 focus-visible:ring-hc-accent/50';
const panel = computed(() => dark.value
    ? 'bg-zinc-900/95 backdrop-blur-xl border-zinc-800 shadow-black/50'
    : 'bg-white/95 backdrop-blur-xl border-zinc-200 shadow-zinc-300/40');
const heading = computed(() => (dark.value ? 'text-zinc-500' : 'text-zinc-400'));

function nodeKey(node: NavNode): string {
    return node.kind === 'link' ? node.link.key : node.key;
}
</script>

<template>
    <nav ref="root" class="relative hidden min-w-0 flex-1 items-center gap-0.5 md:flex" :aria-label="t('navigation.nav_home')"
        @keydown.escape="open = null">
        <!-- Invisible full row, only for measuring widths; the zero-size box keeps it from widening the page. -->
        <div class="pointer-events-none invisible absolute left-0 top-0 h-0 w-0 overflow-hidden" aria-hidden="true">
            <div ref="measure" class="flex w-max gap-0.5">
                <span v-for="node in navTree" :key="nodeKey(node)" data-item :class="itemClass">
                    <template v-if="node.kind === 'link'">
                        <component :is="node.link.icon" v-if="node.link.icon" :size="14" />{{ node.link.label }}
                        <NavBadges :live="node.link.live" :fresh="node.link.fresh" compact />
                    </template>
                    <template v-else>
                        <component :is="node.icon" v-if="node.icon" :size="14" />{{ node.label }}
                        <NavBadges :live="node.live" :fresh="node.fresh" compact /><ChevronDown :size="11" />
                    </template>
                </span>
                <span data-more :class="itemClass"><MoreHorizontal :size="14" />{{ t('navigation.more') }}<ChevronDown :size="11" /></span>
            </div>
        </div>

        <template v-for="node in visible" :key="nodeKey(node)">
            <!-- A plain link -->
            <Link v-if="node.kind === 'link' && isInternalHref(node.link.href, node.link.target)"
                :href="node.link.href" prefetch
                :aria-current="isActive(node.link.href) ? 'page' : undefined"
                :class="[itemClass, linkClass(isActive(node.link.href))]">
                <component :is="node.link.icon" v-if="node.link.icon" :size="14" :stroke-width="1.75" class="transition-transform duration-200 group-hover:-translate-y-px" aria-hidden="true" />
                {{ node.link.label }}
                <NavBadges :live="node.link.live" :fresh="node.link.fresh" compact />
                <span v-if="isActive(node.link.href)" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
            </Link>
            <a v-else-if="node.kind === 'link'" :href="node.link.href" :target="node.link.target"
                :rel="node.link.target === '_blank' ? 'noopener noreferrer' : undefined"
                :aria-current="isActive(node.link.href) ? 'page' : undefined"
                :class="[itemClass, linkClass(isActive(node.link.href))]">
                <component :is="node.link.icon" v-if="node.link.icon" :size="14" :stroke-width="1.75" class="transition-transform duration-200 group-hover:-translate-y-px" aria-hidden="true" />
                {{ node.link.label }}
                <NavBadges :live="node.link.live" :fresh="node.link.fresh" compact />
                <span v-if="isActive(node.link.href)" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
            </a>

            <!-- A dropdown group -->
            <div v-else class="relative shrink-0" @pointerenter="hoverOpen(node.key, $event)" @pointerleave="hoverClose">
                <button type="button" :class="[itemClass, linkClass(nodeActive(node) || open === node.key)]"
                    aria-haspopup="true" :aria-expanded="open === node.key" @click="toggle(node.key)">
                    <component :is="node.icon" v-if="node.icon" :size="14" :stroke-width="1.75" aria-hidden="true" />
                    {{ node.label }}
                    <NavBadges :live="node.live" :fresh="node.fresh" compact />
                    <ChevronDown :size="11" :stroke-width="2" class="transition-transform duration-200" :class="{ 'rotate-180': open === node.key }" aria-hidden="true" />
                    <span v-if="nodeActive(node)" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
                </button>
                <Transition enter-active-class="transition duration-200 ease-out" enter-from-class="opacity-0 -translate-y-1.5 scale-[0.98]"
                    leave-active-class="transition duration-100 ease-in" leave-to-class="opacity-0 -translate-y-1">
                    <div v-if="open === node.key" class="absolute left-0 top-full z-50 origin-top-left pt-2">
                        <div class="w-[300px] rounded-2xl border p-1.5 shadow-2xl" :class="panel">
                            <NavDropdownItem v-for="link in node.items" :key="link.key" :link="link"
                                :active="isActive(link.href)" @navigate="open = null" />
                        </div>
                    </div>
                </Transition>
            </div>
        </template>

        <!-- More: whatever did not fit, groups shown as headed sections -->
        <div v-if="overflow.length" class="relative shrink-0" @pointerenter="hoverOpen('more', $event)" @pointerleave="hoverClose">
            <button type="button" :class="[itemClass, linkClass(overflowActive || open === 'more')]"
                aria-haspopup="true" :aria-expanded="open === 'more'" @click="toggle('more')">
                <MoreHorizontal :size="14" :stroke-width="1.75" aria-hidden="true" />
                {{ t('navigation.more') }}
                <ChevronDown :size="11" :stroke-width="2" class="transition-transform duration-200" :class="{ 'rotate-180': open === 'more' }" aria-hidden="true" />
                <span v-if="overflowActive" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
            </button>
            <Transition enter-active-class="transition duration-200 ease-out" enter-from-class="opacity-0 -translate-y-1.5 scale-[0.98]"
                leave-active-class="transition duration-100 ease-in" leave-to-class="opacity-0 -translate-y-1">
                <div v-if="open === 'more'" class="absolute right-0 top-full z-50 origin-top-right pt-2">
                    <div class="max-h-[75vh] w-[300px] overflow-y-auto rounded-2xl border p-1.5 shadow-2xl" :class="panel">
                        <template v-for="(node, i) in overflow" :key="nodeKey(node)">
                            <!-- A link after a group would read as part of it. -->
                            <div v-if="node.kind === 'link' && overflow[i - 1]?.kind === 'group'" class="mx-2.5 my-1.5 border-t" :class="dark ? 'border-zinc-800' : 'border-zinc-200'" />
                            <NavDropdownItem v-if="node.kind === 'link'" :link="node.link" :active="isActive(node.link.href)" @navigate="open = null" />
                            <template v-else>
                                <div class="px-2.5 pb-1 pt-2.5 text-[10px] font-bold uppercase tracking-wider" :class="heading">{{ node.label }}</div>
                                <NavDropdownItem v-for="link in node.items" :key="link.key" :link="link"
                                    :active="isActive(link.href)" @navigate="open = null" />
                            </template>
                        </template>
                    </div>
                </div>
            </Transition>
        </div>
    </nav>
</template>
