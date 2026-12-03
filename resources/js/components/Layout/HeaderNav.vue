<script setup lang="ts">
import { ChevronDown, MoreHorizontal } from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch, type Component } from 'vue';
import { useClickOutside } from '@/composables/useClickOutside';
import { useLocale } from '@/composables/useLocale';
import { useTheme } from '@/composables/useTheme';
import { safeUrl } from '@/lib/safeUrl';
import { publicNavIcon, usePublicNav } from './usePublicNav';

/**
 * Desktop navigation that never wraps or overflows: as many links as fit stay
 * in the bar, the rest move into a "More" menu. The site's own links, the
 * extension links and the admin's header menu all share the one row, so the
 * header holds up whatever is installed and at any width.
 */
const { t } = useLocale();
const { theme } = useTheme();
const dark = computed(() => theme.value === 'dark');
const { navLinks, isActive, publicNav, headerMenu } = usePublicNav();

interface NavEntry { key: string; label: string; href: string; icon: Component | null; target?: string }

const links = computed<NavEntry[]>(() => [
    ...navLinks.map((l) => ({ key: l.key, label: t('navigation.' + l.key), href: l.href, icon: l.icon })),
    ...publicNav.value.map((i) => ({ key: i.url, label: i.label, href: safeUrl(i.url), icon: publicNavIcon(i.icon) })),
    ...headerMenu.value.filter((m) => !m.children?.length)
        .map((m) => ({ key: `menu:${m.label}`, label: m.label, href: safeUrl(m.url), icon: null, target: m.target })),
]);
// Admin menu entries with a submenu keep their own dropdown at the end of the bar.
const groups = computed(() => headerMenu.value.filter((m) => m.children?.length));

const nav = ref<HTMLElement | null>(null);
const measure = ref<HTMLElement | null>(null);
// Everything is shown until the browser can measure (and on the server).
const fit = ref(Number.MAX_SAFE_INTEGER);
const visible = computed(() => links.value.slice(0, fit.value));
const overflow = computed(() => links.value.slice(fit.value));
const overflowActive = computed(() => overflow.value.some((l) => isActive(l.href)));

const moreOpen = ref(false);
const moreEl = ref<HTMLElement | null>(null);
useClickOutside(moreEl, () => { moreOpen.value = false; });

/** How many links fit: widths come from an invisible copy of the full row. */
function layout() {
    if (!nav.value || !measure.value) return;
    const items = [...measure.value.querySelectorAll<HTMLElement>('[data-item]')];
    const more = measure.value.querySelector<HTMLElement>('[data-more]')?.offsetWidth ?? 0;
    const groupsWidth = [...measure.value.querySelectorAll<HTMLElement>('[data-group]')].reduce((w, el) => w + el.offsetWidth, 0);
    const room = nav.value.clientWidth - groupsWidth;
    const total = items.reduce((w, el) => w + el.offsetWidth, 0);
    if (total <= room) {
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
    if (nav.value) observer.observe(nav.value);
    // Web fonts change the widths once they arrive.
    document.fonts?.ready.then(layout);
});
onUnmounted(() => observer?.disconnect());
watch(links, () => nextTick(layout));

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') moreOpen.value = false;
}

const linkClass = (active: boolean) => active
    ? (dark.value ? 'text-white bg-zinc-800/70' : 'text-zinc-900 bg-zinc-100')
    : (dark.value ? 'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/40' : 'text-zinc-500 hover:text-zinc-900 hover:bg-zinc-100/70');
const itemClass = 'group relative flex shrink-0 items-center gap-1.5 whitespace-nowrap px-3 py-2 text-[13px] font-medium rounded-lg outline-none transition-colors duration-200 focus-visible:ring-2 focus-visible:ring-hc-accent/50';
const panel = computed(() => dark.value
    ? 'bg-zinc-900/95 backdrop-blur-xl border-zinc-800 shadow-black/50'
    : 'bg-white/95 backdrop-blur-xl border-zinc-200 shadow-zinc-300/40');
const panelLink = (active: boolean) => active
    ? (dark.value ? 'text-white bg-zinc-800' : 'text-zinc-900 bg-zinc-100')
    : (dark.value ? 'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800' : 'text-zinc-500 hover:text-zinc-900 hover:bg-zinc-50');
</script>

<template>
    <nav ref="nav" class="relative hidden min-w-0 flex-1 items-center gap-0.5 md:flex" :aria-label="t('navigation.nav_home')" @keydown="onKey">
        <!-- Invisible full row, only for measuring widths; the zero-size box keeps it from widening the page. -->
        <div class="pointer-events-none invisible absolute left-0 top-0 h-0 w-0 overflow-hidden" aria-hidden="true">
            <div ref="measure" class="flex w-max gap-0.5">
                <span v-for="link in links" :key="link.key" data-item :class="itemClass">
                    <component :is="link.icon" v-if="link.icon" :size="14" />{{ link.label }}
                </span>
                <span v-for="g in groups" :key="g.label" data-group :class="itemClass">{{ g.label }}<ChevronDown :size="11" /></span>
                <span data-more :class="itemClass"><MoreHorizontal :size="14" />{{ t('navigation.more') }}<ChevronDown :size="11" /></span>
            </div>
        </div>

        <!-- The row. overflow-hidden keeps it to one line before it is measured. -->
        <div class="flex min-w-0 items-center gap-0.5 overflow-hidden">
            <a v-for="link in visible" :key="link.key" :href="link.href" :target="link.target"
                :rel="link.target === '_blank' ? 'noopener noreferrer' : undefined"
                :aria-current="isActive(link.href) ? 'page' : undefined"
                :class="[itemClass, linkClass(isActive(link.href))]">
                <component :is="link.icon" v-if="link.icon" :size="14" :stroke-width="1.75" class="transition-transform duration-200 group-hover:-translate-y-px" aria-hidden="true" />
                {{ link.label }}
                <span v-if="isActive(link.href)" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
            </a>
        </div>

        <!-- More -->
        <div v-if="overflow.length" ref="moreEl" class="relative shrink-0">
            <button type="button" :class="[itemClass, linkClass(overflowActive || moreOpen)]"
                aria-haspopup="true" :aria-expanded="moreOpen" @click="moreOpen = !moreOpen">
                <MoreHorizontal :size="14" :stroke-width="1.75" aria-hidden="true" />
                {{ t('navigation.more') }}
                <ChevronDown :size="11" :stroke-width="2" class="transition-transform duration-200" :class="{ 'rotate-180': moreOpen }" aria-hidden="true" />
                <span v-if="overflowActive" class="absolute inset-x-3 -bottom-px h-px rounded-full bg-hc-accent" aria-hidden="true" />
            </button>
            <Transition enter-active-class="transition duration-150 ease-out" enter-from-class="opacity-0 -translate-y-1"
                leave-active-class="transition duration-100 ease-in" leave-to-class="opacity-0 -translate-y-1">
                <div v-if="moreOpen" class="absolute right-0 top-full z-50 mt-1.5 min-w-[200px] rounded-xl border py-1.5 shadow-xl" :class="panel">
                    <a v-for="link in overflow" :key="link.key" :href="link.href" :target="link.target"
                        :rel="link.target === '_blank' ? 'noopener noreferrer' : undefined"
                        :aria-current="isActive(link.href) ? 'page' : undefined"
                        class="flex items-center gap-2.5 px-3.5 py-2 text-[13px] outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-hc-accent/50"
                        :class="panelLink(isActive(link.href))"
                        @click="moreOpen = false">
                        <component :is="link.icon" v-if="link.icon" :size="14" :stroke-width="1.75" aria-hidden="true" />
                        {{ link.label }}
                    </a>
                </div>
            </Transition>
        </div>

        <!-- Admin-managed menu entries with a submenu. focus-within keeps it reachable by keyboard. -->
        <div v-for="item in groups" :key="item.label" class="group relative shrink-0">
            <button type="button" aria-haspopup="true" :class="[itemClass, linkClass(false)]">
                {{ item.label }}
                <ChevronDown :size="11" :stroke-width="2" class="transition-transform duration-200 group-hover:rotate-180 group-focus-within:rotate-180" aria-hidden="true" />
            </button>
            <div class="invisible absolute left-0 top-full z-50 mt-1.5 min-w-[180px] -translate-y-1 rounded-xl border py-1.5 opacity-0 shadow-xl transition-all duration-200
                        group-hover:visible group-hover:translate-y-0 group-hover:opacity-100
                        group-focus-within:visible group-focus-within:translate-y-0 group-focus-within:opacity-100"
                :class="panel">
                <a v-for="child in item.children" :key="child.label" :href="safeUrl(child.url)" :target="child.target"
                    :rel="child.target === '_blank' ? 'noopener noreferrer' : undefined"
                    class="block px-3.5 py-2 text-[13px] outline-none transition-colors focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-hc-accent/50"
                    :class="panelLink(false)">{{ child.label }}</a>
            </div>
        </div>
    </nav>
</template>
