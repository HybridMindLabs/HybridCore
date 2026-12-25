<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Services\Extensions\Registries\SubscriptionEventRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatches a subscription lifecycle event to the extension handlers
 * registered on SubscriptionEventRegistry. Runs on the queue so the webhook
 * HTTP response returns fast.
 */
class ProcessSubscriptionEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    /** @param  string  $event  'created' | 'renewed' | 'past_due' | 'canceled' */
    public function __construct(public int $subscriptionId, public string $event) {}

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('subscription-event:'.$this->subscriptionId.':'.$this->event))->expireAfter(120)];
    }

    public function handle(SubscriptionEventRegistry $registry): void
    {
        $subscription = Subscription::find($this->subscriptionId);
        if ($subscription === null) {
            return;
        }

        $registry->dispatch($subscription, $this->event);
    }
}
