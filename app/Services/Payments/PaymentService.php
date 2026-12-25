<?php

namespace App\Services\Payments;

use App\Jobs\ProcessPaymentEvent;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The only thing an extension talks to. It never imports a payment SDK,
 * builds a webhook route, or verifies a signature — all of that is core's
 * job, hidden behind PaymentManager.
 *
 *   $url = $payments->checkout($package, $user, 999, 'usd', $successUrl, $cancelUrl);
 *   // ...and in the extension's service provider boot():
 *   $registry->payments()->on('paid', fn (Payment $payment) => deliverReward($payment));
 */
class PaymentService
{
    public function __construct(private readonly PaymentManager $manager) {}

    /** @return array<int, array{id: string, name: string, icon: string, description: string, is_default: bool}> */
    public function availableGateways(): array
    {
        $all = config('payments.gateways', []);
        $available = [];

        foreach ($all as $key => $gw) {
            if (($gw['enabled'] ?? true) === false) {
                continue;
            }

            $icon = match ($key) {
                'paypal' => 'PayPal',
                'crypto' => 'Coins',
                'revolut' => 'Zap',
                default => 'CreditCard',
            };

            $desc = match ($key) {
                'paypal' => 'PayPal balance or linked cards',
                'crypto' => 'Bitcoin, USDT, Ethereum, Litecoin',
                'revolut' => 'Revolut Pay (Instant mobile checkout)',
                default => 'Credit / Debit card, Apple Pay, Google Pay',
            };

            $available[] = [
                'id' => $key,
                'name' => $gw['name'] ?? ucfirst($key),
                'icon' => $icon,
                'description' => $desc,
                'is_default' => $key === config('payments.default'),
            ];
        }

        return $available;
    }

    /** Creates a pending Payment for $payable and returns the checkout redirect URL. $buyer is null for guest checkout. */
    public function checkout(
        Model $payable,
        ?User $buyer,
        int $amountCents,
        string $currency,
        string $successUrl,
        string $cancelUrl,
        ?string $gateway = null,
    ): string {
        $gateway ??= config('payments.default');

        $payment = Payment::create([
            'payable_type' => $payable->getMorphClass(),
            'payable_id' => $payable->getKey(),
            'user_id' => $buyer?->id,
            'gateway' => $gateway,
            'amount' => $amountCents,
            'currency' => $currency,
            'status' => Payment::STATUS_PENDING,
        ]);

        return $this->manager->driver($gateway)->createCheckout($payment, $successUrl, $cancelUrl);
    }

    /**
     * Refunds a paid payment through its gateway and marks it refunded.
     * A later refund webhook for the same payment is then a no-op — the
     * status is already refunded, so it won't dispatch a second time.
     */
    public function refund(Payment $payment): void
    {
        $lock = Cache::lock('payment:refund:'.$payment->id, 30);

        if (! $lock->get()) {
            throw new \RuntimeException('Refund is already in progress for this payment.');
        }

        try {
            $fresh = Payment::findOrFail($payment->id);
            if ($fresh->status === Payment::STATUS_REFUNDED) {
                return;
            }

            $this->manager->driver($fresh->gateway)->refund($fresh);

            DB::transaction(function () use ($fresh): void {
                $locked = Payment::whereKey($fresh->id)->lockForUpdate()->first();
                if ($locked !== null && $locked->status !== Payment::STATUS_REFUNDED) {
                    $locked->update(['status' => Payment::STATUS_REFUNDED]);
                    $paymentId = $locked->id;
                    DB::afterCommit(static fn () => ProcessPaymentEvent::dispatch($paymentId));
                }
            });
        } finally {
            $lock->release();
        }
    }

    /** Creates a pending Subscription for $payable and returns the checkout redirect URL. */
    public function subscribe(
        Model $payable,
        User $buyer,
        int $amountCents,
        string $currency,
        string $interval,
        string $successUrl,
        string $cancelUrl,
        ?string $gateway = null,
    ): string {
        $gateway ??= config('payments.default');

        $subscription = Subscription::create([
            'payable_type' => $payable->getMorphClass(),
            'payable_id' => $payable->getKey(),
            'user_id' => $buyer->id,
            'gateway' => $gateway,
            'amount' => $amountCents,
            'currency' => $currency,
            'interval' => $interval,
            'status' => Subscription::STATUS_INCOMPLETE,
        ]);

        return $this->manager->driver($gateway)->createSubscriptionCheckout($subscription, $successUrl, $cancelUrl);
    }

    /**
     * Cancels a subscription at the end of its current period — never
     * immediately, so the subscriber keeps what they already paid for.
     * The actual status flip to `canceled` happens when the
     * customer.subscription.deleted webhook fires at period end.
     */
    public function cancelSubscription(Subscription $subscription): void
    {
        $this->manager->driver($subscription->gateway)->cancelSubscription($subscription);

        $subscription->update(['cancel_at_period_end' => true]);
    }
}
