<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { LogOut, Menu, Moon, Sun, User, X } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import SocialLinks from '@/components/UI/SocialLinks.vue';
import { useLocale } from '@/composables/useLocale';
import { useTheme } from '@/composables/useTheme';
import { isInternalHref } from '@/lib/navLink';
import HeaderLanguageMenu from './HeaderLanguageMenu.vue';
import HeaderNav from './HeaderNav.vue';
import NavBadges from './NavBadges.vue';
import HeaderNotifications from './HeaderNotifications.vue';
import HeaderUserMenu from './HeaderUserMenu.vue';
import { usePublicNav, type SharedProps } from './usePublicNav';

const { t } = useLocale();
const { theme, toggle: toggleTheme } = useTheme();
const dark = computed(() => theme.value === 'dark');
const page = usePage<SharedProps>();
const user = computed(() => page.props.auth?.user ?? null);
const brandLogo = computed(() => (dark.value ? page.props.app.logo_dark || page.props.app.logo : page.props.app.logo) || null);

const { isActive, navTree } = usePublicNav();

const mobileOpen = ref(false);

/**
 * The header slims down once the page is scrolled, leaving more room for the
 * content. Two thresholds, so it does not flicker while hovering around one.
 */
const scrolled = ref(false);
let ticking = false;
function onScroll() {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(() => {
        const y = window.scrollY;
        if (!scrolled.value && y > 48) scrolled.value = true;
        else if (scrolled.value && y < 8) scrolled.value = false;
        ticking = false;
    });
}
onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});
onUnmounted(() => window.removeEventListener('scroll', onScroll));

function logout() {
    mobileOpen.value = false;
    router.post(route('logout'));
}

const mobileLink = computed(() => dark.value
    ? 'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/60'
    : 'text-zinc-500 hover:text-zinc-900 hover:bg-zinc-100');

const iconButton = computed(() => dark.value
    ? 'border-zinc-800 text-zinc-500 hover:text-zinc-100 hover:bg-zinc-800/60'
    : 'border-zinc-200 text-zinc-400 hover:text-zinc-500 hover:bg-zinc-100');
</script>

<template>
    <header class="sticky top-0 z-50 border-b backdrop-blur-xl transition-[background-color,box-shadow,border-color] duration-300"
        :class="scrolled
            ? (dark ? 'border-zinc-800 bg-[#09090b]/92 shadow-lg shadow-black/30' : 'border-zinc-200 bg-white/92 shadow-md shadow-zinc-900/5')
            : (dark ? 'border-zinc-800/60 bg-[#09090b]/80' : 'border-zinc-200/70 bg-white/80')">
        <div class="max-w-[1600px] mx-auto px-4 sm:px-6 flex items-center gap-6 transition-[height] duration-300 ease-out"
            :class="scrolled ? 'h-12' : 'h-16'">

            <!-- Brand — a plain wordmark until the owner uploads a real logo. -->
            <Link :href="route('home')"
                class="group flex items-center shrink-0 rounded-lg px-1 -mx-1 outline-none transition focus-visible:ring-2 focus-visible:ring-hc-accent/50">
                <!-- The dark-theme logo is optional; without it the main one serves both. -->
                <img v-if="brandLogo" :src="brandLogo" :alt="page.props.app.name"
                    class="h-8 w-auto max-w-[180px] object-contain transition-opacity group-hover:opacity-85" />
                <span v-else class="text-[17px] font-black tracking-tight transition-colors duration-200"
                    :class="dark ? 'text-white group-hover:text-hc-accent-hover' : 'text-zinc-900 group-hover:text-hc-accent'">
                    {{ page.props.app.name }}
                </span>
            </Link>

            <!-- Desktop nav: what does not fit moves into "More". -->
            <HeaderNav />

            <!-- Right side -->
            <div class="flex items-center gap-1.5 sm:gap-2 ml-auto shrink-0">
                <SocialLinks class="hidden lg:flex mr-1" />
                <HeaderLanguageMenu />

                <!-- Extension-registered header icons (e.g. Shop's cart badge) -->
                <ExtensionSlot name="header.actions" />

                <button type="button"
                    class="w-8 h-8 flex items-center justify-center rounded-md border transition-colors" :class="iconButton"
                    :aria-label="dark ? t('navigation.light_mode') : t('navigation.dark_mode')"
                    :title="dark ? t('navigation.light_mode') : t('navigation.dark_mode')"
                    @click="toggleTheme">
                    <Sun v-if="dark" :size="14" :stroke-width="1.75" aria-hidden="true" />
                    <Moon v-else :size="14" :stroke-width="1.75" aria-hidden="true" />
                </button>

                <template v-if="user">
                    <HeaderNotifications :user-id="user.id ?? null" />
                    <HeaderUserMenu :user="user" />
                </template>
                <template v-else>
                    <Link v-if="page.props.registrationEnabled" :href="route('register')"
                        class="hidden px-3 py-1.5 text-[13px] font-medium rounded-md transition-colors sm:inline-flex"
                        :class="dark ? 'text-zinc-300 hover:text-zinc-100 hover:bg-zinc-800' : 'text-zinc-600 hover:text-zinc-900 hover:bg-zinc-100'">
                        {{ t('home.create_account') }}
                    </Link>
                    <Link :href="route('login')"
                        class="px-3 sm:px-4 py-1.5 text-[13px] font-medium rounded-md bg-hc-accent text-hc-base hover:bg-hc-accent-hover transition-colors">
                        {{ t('home.login') }}
                    </Link>
                </template>

                <button type="button"
                    class="md:hidden w-8 h-8 flex items-center justify-center rounded-md border transition-colors"
                    :class="dark ? 'border-zinc-800 text-zinc-400 hover:text-zinc-100' : 'border-zinc-200 text-zinc-500 hover:text-zinc-900'"
                    :aria-label="mobileOpen ? t('navigation.close_menu') : t('navigation.open_menu')"
                    :aria-expanded="mobileOpen"
                    aria-controls="mobile-menu"
                    @click="mobileOpen = !mobileOpen">
                    <component :is="mobileOpen ? X : Menu" :size="15" :stroke-width="1.75" aria-hidden="true" />
                </button>
            </div>
        </div>

        <!-- Mobile menu -->
        <nav v-if="mobileOpen" id="mobile-menu" class="md:hidden border-t px-4 py-3 flex flex-col gap-0.5"
            :class="dark ? 'border-zinc-800 bg-[#09090b]' : 'border-zinc-200 bg-white'"
            :aria-label="t('navigation.nav_home')">
            <!-- Same groups as the desktop bar, as headed sections. -->
            <template v-for="(node, i) in navTree" :key="node.kind === 'link' ? node.link.key : node.key">
                <div v-if="node.kind === 'group'" class="px-3 pb-1 pt-3 text-[10px] font-bold uppercase tracking-wider"
                    :class="dark ? 'text-zinc-500' : 'text-zinc-400'">{{ node.label }}</div>
                <!-- A link after a group would read as part of it. -->
                <div v-else-if="navTree[i - 1]?.kind === 'group'" class="mx-3 my-1.5 border-t" :class="dark ? 'border-zinc-800' : 'border-zinc-200'" />
                <component :is="isInternalHref(link.href, link.target) ? Link : 'a'"
                    v-for="link in node.kind === 'link' ? [node.link] : node.items" :key="link.key"
                    :href="link.href"
                    :target="isInternalHref(link.href, link.target) ? undefined : link.target"
                    :rel="!isInternalHref(link.href, link.target) && link.target === '_blank' ? 'noopener noreferrer' : undefined"
                    :aria-current="isActive(link.href) ? 'page' : undefined"
                    class="flex items-center gap-2.5 px-3 py-2.5 text-[13px] rounded-md transition-colors"
                    :class="isActive(link.href) ? (dark ? 'text-white bg-zinc-800/70' : 'text-zinc-900 bg-zinc-100') : mobileLink"
                    @click="mobileOpen = false">
                    <component :is="link.icon" v-if="link.icon" :size="14" :stroke-width="1.75" aria-hidden="true" />
                    {{ link.label }}
                    <NavBadges :live="link.live" :fresh="link.fresh" class="ml-auto" />
                </component>
            </template>
            <div class="flex items-center gap-3 pt-3 mt-1 border-t" :class="dark ? 'border-zinc-800' : 'border-zinc-200'">
                <template v-if="!user">
                    <Link :href="route('login')" class="px-4 py-1.5 text-sm font-medium rounded-md bg-hc-accent text-hc-base hover:bg-hc-accent-hover transition-colors">{{ t('home.login') }}</Link>
                    <Link v-if="page.props.registrationEnabled" :href="route('register')" class="text-sm font-medium transition-colors" :class="dark ? 'text-zinc-400 hover:text-zinc-100' : 'text-zinc-500 hover:text-zinc-900'">{{ t('home.create_account') }}</Link>
                </template>
                <template v-else>
                    <Link :href="route('account.index')" class="flex items-center gap-2 text-sm" :class="dark ? 'text-zinc-400' : 'text-zinc-500'" @click="mobileOpen = false">
                        <User :size="14" :stroke-width="1.8" aria-hidden="true" />
                        {{ t('account.my_account') }}
                    </Link>
                    <button type="button" class="flex items-center gap-2 text-sm text-red-400 ml-auto" @click="logout">
                        <LogOut :size="14" :stroke-width="1.8" aria-hidden="true" />
                        {{ t('account.sign_out') }}
                    </button>
                </template>
            </div>
        </nav>
    </header>
</template>
