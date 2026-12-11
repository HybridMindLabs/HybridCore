/// <reference types="ziggy-js" />
import type { route as ziggyRoute } from 'ziggy-js';
import type Echo from 'laravel-echo';

// route() is installed globally by ZiggyVue, and window.Echo by app.ts; this
// tells TypeScript they exist, in scripts and in templates alike.
declare global {
    const route: typeof ziggyRoute;

    interface Window {
        Echo?: Echo<'reverb'>;
    }
}

declare module 'vue' {
    interface ComponentCustomProperties {
        route: typeof ziggyRoute;
    }
}

export {};
