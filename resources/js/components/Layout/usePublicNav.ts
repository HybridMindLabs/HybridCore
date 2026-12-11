import { usePage } from '@inertiajs/vue3';
import {
    BookOpen, CircleHelp, Gift, Home, Info, Link as LinkIcon, MessageSquare, Newspaper, Package, Phone, Puzzle, Server,
    ShieldAlert, ShoppingCart, Star, Swords, ThumbsUp, Trophy, Users,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { safeUrl } from '@/lib/safeUrl';
import { useNavIndicators } from './useNavIndicators';

export interface MenuItem { label: string; url: string; target: string; children: MenuItem[] }
export interface PublicNavItem { label: string; url: string; icon: string; group?: string | null; description?: string | null }

export interface PublicUser {
    id?: number; name: string; username: string | null; avatar: string | null; verified: boolean;
    two_factor_enabled: boolean; is_admin: boolean; can_access_admin: boolean;
}

export interface SharedProps {
    auth: { user: PublicUser | null } | null;
    registrationEnabled: boolean;
    impersonating: { name: string } | null;
    app: { name: string; logo?: string | null; logo_dark?: string | null };
    menus: Record<string, MenuItem[]>;
    [key: string]: unknown;
}

/** One link in the header, from core, an extension or the admin's menu. */
export type NavTone = 'servers' | 'community' | 'info' | null;

export interface NavLink {
    key: string; label: string; href: string; icon: Component | null; target?: string;
    /** One short line under the label in dropdowns. */
    description?: string | null;
    /** The group it belongs to, which colours its icon. */
    tone?: NavTone;
    /** A live count shown next to it (players online). */
    live?: number | null;
    /** Something new behind it the visitor has not seen. */
    fresh?: boolean;
}

/** The header as it is laid out: plain links and dropdown groups, in order. */
export type NavNode =
    | { kind: 'link'; link: NavLink }
    | { kind: 'group'; key: string; label: string; icon: Component | null; items: NavLink[]; live: number | null; fresh: boolean };

const extensionIcons: Record<string, Component> = {
    ThumbsUp, Trophy, Gift, Package, Server, BookOpen, Star, ShoppingCart,
    ShieldAlert, MessageSquare, CircleHelp, Users, Swords, Puzzle,
};

/** An icon an extension asked for by name, or a plain link icon. */
export function publicNavIcon(name: string): Component {
    return extensionIcons[name] ?? LinkIcon;
}

/** Path of an href, without trailing slash. The base only lets relative hrefs parse (SSR has no window). */
function pathOf(href: string): string {
    try {
        return new URL(href, 'http://localhost').pathname.replace(/\/+$/, '') || '/';
    } catch {
        return href;
    }
}

/** The header's groups, in the order they appear; extension links without a group sit between Community and Info. */
const GROUPS = [
    { key: 'servers', icon: Server },
    { key: 'community', icon: Users },
    { key: 'info', icon: Info },
] as const;

/** The site's own links, extension links and which of them is the current page. */
export function usePublicNav() {
    const page = usePage<SharedProps>();
    const { t } = useLocale();
    const { playersOnline, newsUnseen } = useNavIndicators();

    const navLinks = [
        { key: 'nav_home', href: route('home'), icon: Home },
        { key: 'nav_servers', href: route('servers.index'), icon: Server },
        { key: 'nav_rules', href: route('rules.index'), icon: BookOpen },
        { key: 'nav_contacts', href: route('contact.show'), icon: Phone },
    ];

    const currentPath = computed(() => (page.url || '/').split('?')[0].replace(/\/+$/, '') || '/');

    /** Home only matches exactly; every other section also matches its children (/servers/cs2 → Servers). */
    function isActive(href: string): boolean {
        const target = pathOf(href);
        return target === '/'
            ? currentPath.value === '/'
            : currentPath.value === target || currentPath.value.startsWith(`${target}/`);
    }

    const publicNav = computed(() => (page.props.publicNav as PublicNavItem[] | undefined) ?? []);
    const userMenu = computed(() => (page.props.userMenu as PublicNavItem[] | undefined) ?? []);
    const headerMenu = computed(() => page.props.menus?.header ?? []);

    /**
     * Home, then Servers, Community, the extension links that stand alone,
     * Info, and the admin's own menu. A group with one link is just that
     * link; an empty group is left out.
     */
    const navTree = computed<NavNode[]>(() => {
        const core = (key: string, href: string, icon: Component, desc?: string): NavLink => ({
            key, label: t('navigation.' + key), href, icon,
            description: desc ? t(`navigation.desc.${desc}`) : null,
        });
        const grouped: Record<string, NavLink[]> = {
            servers: [{ ...core('nav_server_list', route('servers.index'), Server, 'servers_index'), live: playersOnline.value || null }],
            community: [
                { ...core('nav_news', route('news.index'), Newspaper, 'news_index'), fresh: newsUnseen.value },
                core('nav_members', route('members.index'), Users, 'members_index'),
            ],
            info: [
                core('nav_rules', route('rules.index'), BookOpen, 'rules_index'),
                core('nav_contacts', route('contact.show'), Phone, 'contact_show'),
            ],
        };
        const loose: NavLink[] = [];

        for (const item of publicNav.value) {
            const link: NavLink = {
                key: item.url, label: item.label, href: safeUrl(item.url), icon: publicNavIcon(item.icon),
                description: item.description ?? null,
            };
            (item.group && grouped[item.group] ? grouped[item.group] : loose).push(link);
        }

        const groupNode = (key: string, icon: Component): NavNode | null => {
            const items = grouped[key].map((l) => ({ ...l, tone: key as NavTone }));
            if (items.length === 0) return null;
            if (items.length === 1) return { kind: 'link', link: items[0] };
            return {
                kind: 'group', key: `group:${key}`, label: t(`navigation.group_${key}`), icon, items,
                live: items.find((l) => l.live)?.live ?? null,
                fresh: items.some((l) => l.fresh),
            };
        };

        const nodes: (NavNode | null)[] = [
            { kind: 'link', link: core('nav_home', route('home'), Home) },
            groupNode(GROUPS[0].key, GROUPS[0].icon),
            groupNode(GROUPS[1].key, GROUPS[1].icon),
            ...loose.map((link): NavNode => ({ kind: 'link', link })),
            groupNode(GROUPS[2].key, GROUPS[2].icon),
            ...headerMenu.value.map((m): NavNode => (m.children?.length
                ? {
                    kind: 'group', key: `menu:${m.label}`, label: m.label, icon: null,
                    items: m.children.map((c) => ({ key: `menu:${m.label}:${c.label}`, label: c.label, href: safeUrl(c.url), icon: null, target: c.target })),
                    live: null, fresh: false,
                }
                : { kind: 'link', link: { key: `menu:${m.label}`, label: m.label, href: safeUrl(m.url), icon: null, target: m.target } })),
        ];

        return nodes.filter((n): n is NavNode => n !== null);
    });

    /** Whether the current page is the link, or one of the group's links. */
    function nodeActive(node: NavNode): boolean {
        return node.kind === 'link' ? isActive(node.link.href) : node.items.some((l) => isActive(l.href));
    }

    return { navLinks, isActive, publicNav, userMenu, headerMenu, navTree, nodeActive };
}
