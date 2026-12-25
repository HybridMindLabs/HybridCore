<?php

namespace App\Services;

use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Fans a core Hooks:: event out to every active endpoint subscribed to it.
 * One queued delivery per endpoint — a slow or dead receiver never blocks
 * the request that fired the hook, and one endpoint's failure never affects
 * another's delivery.
 */
class WebhookDispatcher
{
    public const CACHE_KEY = 'webhooks.active_subscriptions';

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @param  array<string, mixed>  $payload */
    public function dispatch(string $event, array $payload): void
    {
        try {
            /** @var array<string, list<int>> $map */
            $map = Cache::remember(self::CACHE_KEY, 300, static function (): array {
                if (! Schema::hasTable('webhook_endpoints')) {
                    return [];
                }

                $subscriptions = [];
                foreach (WebhookEndpoint::query()->where('is_active', true)->get(['id', 'events']) as $endpoint) {
                    foreach ((array) $endpoint->events as $subscribedEvent) {
                        if ($subscribedEvent !== '') {
                            $subscriptions[$subscribedEvent][] = $endpoint->id;
                        }
                    }
                }

                return $subscriptions;
            });
        } catch (Throwable) {
            return;
        }

        foreach ($map[$event] ?? [] as $endpointId) {
            DeliverWebhookJob::dispatch($endpointId, $event, $payload);
        }
    }
}
