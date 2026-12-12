@php
    $page = \App\Support\ErrorPage::data($status, $exception ?? null, $key ?? null);
    $text = fn (string $name, array $replace = []) => __("errors.{$page['key']}.{$name}", $replace);
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
    $message = $message ?? $page['reason'];
    // Some errors are solved by trying again, the rest by going somewhere else.
    $canRetry = in_array($page['status'], [419, 429, 500, 502, 503, 504], true);
    // A maintenance message written by the owner replaces the standard text.
    $lead = $text('message', ['path' => $page['path']]);
    if ($page['status'] === 503 && $message) {
        [$lead, $message] = [$message, null];
    }
    $hasHome = $page['status'] !== 503 && $page['key'] !== 'banned';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $page['locale']) }}" dir="{{ $page['direction'] }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $text('title') }} — {{ $page['brand'] }}</title>
    <link rel="icon" href="{{ $page['favicon'] }}">
    @if (! empty($refresh))
        <meta http-equiv="refresh" content="{{ $refresh }}">
    @endif
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>
        try { if (localStorage.getItem('hc-theme') === 'light') document.documentElement.classList.remove('dark'); } catch (e) {}
    </script>
    {{-- Self-contained on purpose: the built assets may be what failed. --}}
    <style>
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }

        :root {
            --accent: {{ $page['key'] === 'banned' ? '#ef4444' : $page['accent'] }};
            --bg: #eceef2; --text: #18181b; --muted: #52525b; --line: #cdd2db;
            --mark: color-mix(in srgb, var(--accent) 60%, #18181b);
        }
        .dark { --bg: #0a0f1a; --text: #f1f5f9; --muted: #94a3b8; --line: #24344f; --mark: var(--accent); }

        body {
            min-height: 100vh; min-height: 100dvh;
            display: grid; grid-template-rows: auto 1fr auto;
            background: var(--bg); color: var(--text);
            font: 400 1rem/1.6 Inter, ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            padding: clamp(1.25rem, 4vw, 3rem);
        }

        header, footer { width: 100%; max-width: 68rem; justify-self: center; }
        .brand { display: inline-flex; align-items: center; color: var(--text); font-weight: 700; font-size: 1.125rem; letter-spacing: -0.01em; text-decoration: none; }
        .brand img { display: block; max-height: 36px; max-width: 200px; }

        main {
            align-self: center; justify-self: center;
            width: 100%; max-width: 68rem;
            display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
            align-items: center; gap: clamp(2rem, 6vw, 5.5rem);
            padding-block: 2.5rem;
        }

        .impacts { grid-column: 2; width: 100%; height: auto; overflow: visible; }
        .impacts g { transform-box: fill-box; transform-origin: center; animation: hit .14s ease-out both; }
        .impacts .ring { fill: var(--mark); }
        .impacts .hole { fill: var(--bg); }
        @keyframes hit { from { opacity: 0; transform: scale(2.2); } }

        .copy { grid-column: 1; grid-row: 1; }
        h1 { font-size: clamp(1.75rem, 1.2rem + 2.2vw, 2.75rem); line-height: 1.1; letter-spacing: -0.025em; font-weight: 700; text-wrap: balance; }
        .lead { margin-top: 1rem; color: var(--muted); max-width: 46ch; overflow-wrap: anywhere; }
        .reason { margin-top: 1.25rem; padding-inline-start: 1rem; border-inline-start: 2px solid var(--mark); max-width: 46ch; overflow-wrap: anywhere; }
        .reference { margin-top: 1.25rem; color: var(--muted); font-size: .9375rem; }
        .reference b { color: var(--text); font-weight: 600; letter-spacing: .04em; user-select: all; }

        .actions { margin-top: 2rem; display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.5rem; }
        .primary { background: var(--accent); color: #0a0f1a; font-weight: 600; text-decoration: none; padding: .7rem 1.35rem; border-radius: .5rem; }
        .primary:hover { filter: brightness(1.1); }
        .primary[aria-disabled="true"] { background: var(--line); color: var(--muted); pointer-events: none; }
        .secondary { color: var(--text); text-underline-offset: .3em; text-decoration-color: var(--line); text-decoration-thickness: 1px; padding-block: .5rem; }
        .secondary:hover { text-decoration-color: currentColor; }
        a:focus-visible { outline: 2px solid var(--mark); outline-offset: 4px; border-radius: .375rem; }

        footer { color: var(--muted); font-size: .875rem; }

        @media (max-width: 52rem) {
            main { grid-template-columns: minmax(0, 1fr); gap: 2.25rem; }
            .impacts, .copy { grid-column: 1; grid-row: auto; }
            .impacts { max-width: 20rem; }
        }
        @media (prefers-reduced-motion: reduce) { .impacts g { animation: none; } }
    </style>
</head>
<body>
    <header><a href="{{ url('/') }}" class="brand">
        @if ($page['logo'])
            <img src="{{ $page['logo'] }}" alt="{{ $page['brand'] }}">
        @else
            {{ $page['brand'] }}
        @endif
    </a></header>

    <main>
        <svg class="impacts" viewBox="0 0 216 96" aria-hidden="true" focusable="false">
            @foreach ($page['impacts'] as $impact)
                <g style="animation-delay:{{ $impact['delay'] }}ms"><circle class="ring" cx="{{ $impact['x'] }}" cy="{{ $impact['y'] }}" r="{{ $impact['r'] }}"/><circle class="hole" cx="{{ $impact['x'] }}" cy="{{ $impact['y'] }}" r="{{ round($impact['r'] * 0.42, 1) }}"/></g>
            @endforeach
        </svg>

        <div class="copy">
            <h1>{{ $text('title') }}</h1>
            <p class="lead">{{ $lead }}</p>

            @if ($message)
                <p class="reason">{{ $message }}</p>
            @endif

            @if ($page['reference'])
                <p class="reference">{{ __('errors.reference') }} <b>{{ $page['reference'] }}</b></p>
            @endif

            <div class="actions">
                @if ($canRetry)
                    <a href="{{ $page['retryUrl'] }}" class="primary" data-wait="{{ $page['status'] === 429 ? $page['retryAfter'] : 0 }}" data-waiting="{{ __('errors.retry_in') }}">{{ __('errors.retry') }}</a>
                    @if ($hasHome)
                        <a href="{{ url('/') }}" class="secondary">{{ __('errors.home') }}</a>
                    @endif
                @elseif ($hasHome)
                    <a href="{{ url('/') }}" class="primary">{{ __('errors.home') }}</a>
                    @if ($page['backUrl'])
                        <a href="{{ $page['backUrl'] }}" class="secondary">{{ __('errors.back') }}</a>
                    @endif
                @endif
            </div>
        </div>
    </main>

    <footer>{{ __('errors.code', ['code' => $page['status']]) }}</footer>

    @if ($page['status'] === 429 && $page['retryAfter'] > 0)
        <script @if ($nonce) nonce="{{ $nonce }}" @endif>
            (function () {
                var link = document.querySelector('[data-wait]'), label = link.textContent, left = +link.dataset.wait, timer;
                function tick() {
                    if (left <= 0) { clearInterval(timer); link.removeAttribute('aria-disabled'); link.textContent = label; return; }
                    link.setAttribute('aria-disabled', 'true');
                    link.textContent = link.dataset.waiting.replace(':seconds', left--);
                }
                timer = setInterval(tick, 1000); tick();
            })();
        </script>
    @endif
</body>
</html>
