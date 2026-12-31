<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <meta name="theme-color" content="#3b82f6" />
    <meta name="mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
    <link rel="manifest" href="/manifest.json" />
    @php($favicon = app(\App\Services\SettingsService::class)->get('branding_favicon'))
    @if ($favicon)
        <link rel="icon" href="{{ $favicon }}" />
        <link rel="apple-touch-icon" href="{{ $favicon }}" />
    @else
        <link rel="icon" href="/favicon.ico" sizes="32x32" />
        <link rel="icon" href="/icon-192.png" type="image/png" sizes="192x192" />
        <link rel="apple-touch-icon" href="/icon-192.png" />
    @endif
    @php($analytics = \App\Support\Analytics::script())
    @if ($analytics)
        <script defer nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" src="{{ $analytics['src'] }}" @foreach ($analytics['attributes'] as $name => $value) {{ $name }}="{{ $value }}" @endforeach></script>
    @endif
    @php($googleAnalytics = \App\Support\Analytics::googleId())
    @if ($googleAnalytics)
        {{-- Consent Mode v2: everything denied until the visitor accepts in the cookie banner; gtag.js is not even fetched before that. --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('consent', 'default', {ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied'});
            window.hcAnalytics = {
                id: @json($googleAnalytics),
                loaded: false,
                load: function () {
                    if (this.loaded) return;
                    this.loaded = true;
                    gtag('consent', 'update', {analytics_storage: 'granted'});
                    var s = document.createElement('script');
                    s.async = true;
                    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(this.id);
                    document.head.appendChild(s);
                    gtag('js', new Date());
                    gtag('config', this.id, {allow_google_signals: false, allow_ad_personalization_signals: false});
                }
            };
            if (/(?:^|; )hc_consent=granted(?:;|$)/.test(document.cookie)) window.hcAnalytics.load();
        </script>
    @endif

    {{-- Fallback title only when the SSR head lacks one — some crawlers read the first <title> tag they find. --}}
    @if (! str_contains((string) app(\Inertia\Ssr\SsrState::class)->setPage($page)->dispatch()?->head, '<title'))
        <title inertia>{{ app(\App\Services\SettingsService::class)->appName() }}</title>
    @endif

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        window.__APP_NAME__ = @json(app(\App\Services\SettingsService::class)->appName());
        (function(){var t=localStorage.getItem('hc-theme');if(t==='light'){document.documentElement.classList.remove('dark');}else{document.documentElement.classList.add('dark');}})();
    </script>
    @routes(null, \Illuminate\Support\Facades\Vite::cspNonce())
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
