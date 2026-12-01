import { usePage } from '@inertiajs/vue3';
import {
    Award, BadgeCheck, CalendarDays, Crown, Flame, Gem, Gift, Heart, Medal, PartyPopper, Snowflake, Sparkles, Star, TreePine, Trophy,
} from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Badges added by extensions. Core badges have their own icon maps on the
 * pages that list them; an extension registers its badge on the server with
 * an icon name (AchievementService::define) and translates it under
 * ext.{namespace}.achievements.{key}, using the slug "{namespace}.{key}".
 */

/** Icons an extension badge may use, by Lucide name. */
const ICONS: Record<string, Component> = {
    Award, BadgeCheck, CalendarDays, Crown, Flame, Gem, Gift, Heart, Medal, PartyPopper, Snowflake, Sparkles, Star, TreePine, Trophy,
};

type Translate = (key: string, params?: Record<string, string | number>) => string;

/** A badge's label or description: core translation first, then the extension's own. */
export function badgeText(t: Translate, slug: string, field: 'label' | 'description'): string | null {
    const core = `achievements.${slug}.${field}`;
    const coreText = t(core);
    if (coreText !== core) return coreText;

    const dot = slug.indexOf('.');
    if (dot > 0) {
        const ext = `ext.${slug.slice(0, dot)}.achievements.${slug.slice(dot + 1)}.${field}`;
        const extText = t(ext);
        if (extText !== ext) return extText;
    }

    return null;
}

/** The icon an extension registered for its badge, or null for core and unknown badges. */
export function badgeIcon(slug: string): Component | null {
    const icons = (usePage().props.achievementIcons as Record<string, string> | undefined) ?? {};
    const name = icons[slug];

    return name ? ICONS[name] ?? null : null;
}
