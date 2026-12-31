import { ref } from 'vue';

/** Choice cookie read by the inline Google Analytics loader in app.blade.php. */
const COOKIE = 'hc_consent';
const MAX_AGE = 60 * 60 * 24 * 180;

type Choice = 'granted' | 'denied';

declare global {
    interface Window {
        hcAnalytics?: { load: () => void };
        gtag?: (...args: unknown[]) => void;
    }
}

const open = ref(false);

function stored(): Choice | null {
    if (typeof document === 'undefined') return null;
    const match = document.cookie.match(/(?:^|; )hc_consent=(granted|denied)(?:;|$)/);
    return match ? (match[1] as Choice) : null;
}

/** Remove Google Analytics' own cookies after consent is withdrawn. */
function clearAnalyticsCookies(): void {
    const host = window.location.hostname;
    const domains = ['', host, '.' + host, '.' + host.split('.').slice(-2).join('.')];
    for (const name of document.cookie.split('; ').map((c) => c.split('=')[0])) {
        if (name !== '_ga' && !name.startsWith('_ga_')) continue;
        for (const domain of domains) {
            document.cookie = `${name}=; Max-Age=0; path=/${domain ? `; domain=${domain}` : ''}`;
        }
    }
}

export function useCookieConsent() {
    function choose(choice: Choice): void {
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = `${COOKIE}=${choice}; Max-Age=${MAX_AGE}; path=/; SameSite=Lax${secure}`;
        open.value = false;

        if (choice === 'granted') {
            window.hcAnalytics?.load();
        } else {
            window.gtag?.('consent', 'update', { analytics_storage: 'denied' });
            clearAnalyticsCookies();
        }
    }

    /** Show the banner on first visit, or when the visitor asks to change their choice. */
    function showIfUndecided(): void {
        if (stored() === null) open.value = true;
    }

    return { open, choose, showIfUndecided, reopen: () => { open.value = true; } };
}
