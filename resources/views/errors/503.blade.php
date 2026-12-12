@php
    // A core update in progress gets its own wording and a page that reloads itself.
    $updating = rescue(fn () => (bool) (\Illuminate\Support\Facades\Cache::get(\App\Services\CoreUpdater::PROGRESS_KEY)['running'] ?? false), false, false);
@endphp
@include('errors.layout', ['status' => 503, 'key' => $updating ? 'updating' : '503', 'refresh' => $updating ? 20 : null])
