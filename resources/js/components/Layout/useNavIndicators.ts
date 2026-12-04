import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

interface FooterSnapshot { players_online?: number; servers_online?: number; latest_news_at?: string | null }

const SEEN_KEY = 'hc-news-seen';

/**
 * Live hints for the header: how many players are on right now, and whether
 * a news article came out since this visitor last looked at the news. Both
 * come from the footer snapshot the server already shares on every page, so
 * the header costs no extra query.
 */
export function useNavIndicators() {
    const page = usePage();
    const snapshot = computed(() => (page.props.siteFooter as FooterSnapshot | null | undefined) ?? null);

    const playersOnline = computed(() => snapshot.value?.players_online ?? 0);
    const latestNews = computed(() => snapshot.value?.latest_news_at ?? null);

    // localStorage only exists in the browser; until mounted nothing is "new",
    // so the server render and the first client render agree.
    const seen = ref<string | null>(null);
    const mounted = ref(false);

    function markSeen() {
        if (!latestNews.value) return;
        seen.value = latestNews.value;
        try {
            window.localStorage.setItem(SEEN_KEY, latestNews.value);
        } catch {
            // Private mode: the dot comes back on the next page, which is harmless.
        }
    }

    onMounted(() => {
        try {
            seen.value = window.localStorage.getItem(SEEN_KEY);
        } catch {
            seen.value = null;
        }
        mounted.value = true;
    });

    // Opening the news (the list or an article) counts as having seen it.
    watch([() => page.url, mounted], ([url, ready]) => {
        if (ready && /^\/news(\/|\?|$)/.test(url)) markSeen();
    }, { immediate: true });

    const newsUnseen = computed(() => {
        if (!mounted.value || !latestNews.value) return false;
        return !seen.value || Date.parse(latestNews.value) > Date.parse(seen.value);
    });

    return { playersOnline, newsUnseen };
}
