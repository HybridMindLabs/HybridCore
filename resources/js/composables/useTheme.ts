import { ref } from 'vue';

type Theme = 'dark' | 'light';

const theme = ref<Theme>('dark');

function applyTheme(t: Theme) {
    if (typeof document === 'undefined') return;
    if (t === 'dark') {
        document.documentElement.classList.add('dark');
    } else {
        document.documentElement.classList.remove('dark');
    }
}

export function useTheme() {
    function init() {
        try {
            const stored = localStorage.getItem('hc-theme') as Theme | null;
            theme.value = stored === 'light' ? 'light' : 'dark';
        } catch {
            theme.value = 'dark';
        }
        applyTheme(theme.value);
    }

    function toggle() {
        theme.value = theme.value === 'dark' ? 'light' : 'dark';
        try {
            localStorage.setItem('hc-theme', theme.value);
        } catch {
            // Storage unavailable (private mode / quota).
        }
        applyTheme(theme.value);
    }

    return { theme, toggle, init };
}
