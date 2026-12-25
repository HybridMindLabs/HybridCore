import type Echo from 'laravel-echo';

let echoPromise: Promise<Echo<'reverb'> | null> | null = null;

/**
 * Lazily load laravel-echo and pusher-js only when Reverb is configured and a
 * component actually needs a realtime subscription. Keeps ~80 KB of socket
 * code out of the initial page bundle for guests and non-Reverb installs.
 */
export function getEcho(): Promise<Echo<'reverb'> | null> {
    if (typeof window === 'undefined') {
        return Promise.resolve(null);
    }

    if (window.Echo) {
        return Promise.resolve(window.Echo);
    }

    const reverbKey = import.meta.env.VITE_REVERB_APP_KEY;
    if (!reverbKey) {
        return Promise.resolve(null);
    }

    if (!echoPromise) {
        echoPromise = Promise.all([import('laravel-echo'), import('pusher-js')])
            .then(([{ default: EchoCtor }, { default: Pusher }]) => {
                const reverbScheme = import.meta.env.VITE_REVERB_SCHEME ?? window.location.protocol.replace(':', '');
                const reverbHost = import.meta.env.VITE_REVERB_HOST || window.location.hostname;
                const forceTLS = reverbScheme === 'https';
                const sameOrigin = reverbHost === window.location.hostname;
                const defaultPort = forceTLS ? 443 : 80;
                const reverbPort = sameOrigin
                    ? Number(window.location.port || defaultPort)
                    : Number(import.meta.env.VITE_REVERB_PORT || defaultPort);

                (window as unknown as Record<string, unknown>).Pusher = Pusher;
                const instance = new EchoCtor({
                    broadcaster: 'reverb',
                    key: reverbKey,
                    wsHost: reverbHost,
                    wsPort: reverbPort,
                    wssPort: reverbPort,
                    forceTLS,
                    enabledTransports: ['ws', 'wss'],
                    disableStats: true,
                });
                window.Echo = instance;
                return instance;
            })
            .catch(() => {
                echoPromise = null;
                return null;
            });
    }

    return echoPromise;
}
