<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessPaymentEvent;
use App\Jobs\ProcessSubscriptionEvent;
use App\Models\Payment;
use App\Models\Subscription;
use App\Notifications\SystemNotification;
use App\Services\AdminNotifier;
use App\Services\Payments\Contracts\PaymentWebhookEvent;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Inbound webhook delivery from a payment gateway.
 *
 *   POST /api/payments/webhook/{gateway}
 *
 * Signature verification happens inside the resolved PaymentGateway driver,
 * not here — the controller stays gateway-agnostic. It only branches on
 * PaymentWebhookEvent::$type, never on a gateway-specific event name.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(private readonly PaymentManager $payments) {}

    public function __invoke(Request $request, string $gateway): JsonResponse
    {
        $gatewayConfig = config("payments.gateways.{$gateway}");
        if (! is_array($gatewayConfig) || ($gatewayConfig['enabled'] ?? false) !== true) {
            return response()->json(['error' => 'Gateway not enabled'], 404);
        }

        try {
            $event = $this->payments->driver($gateway)->parseWebhook($request);
        } catch (InvalidArgumentException) {
            return response()->json(['error' => 'Unknown gateway'], 404);
        }

        if ($event === null) {
            return response()->json(['error' => 'Invalid webhook'], 400);
        }

        match ($event->type) {
            'payment' => $this->handlePayment($event, $gateway),
            'subscription_created' => $this->handleSubscriptionCreated($event, $gateway),
            'subscription_renewed' => $this->handleSubscriptionRenewed($event, $gateway),
            'subscription_past_due' => $this->handleSubscriptionPastDue($event, $gateway),
            'subscription_updated' => $this->handleSubscriptionUpdated($event, $gateway),
            'subscription_canceled' => $this->handleSubscriptionCanceled($event, $gateway),
            default => null,
        };

        return response()->json(['received' => true]);
    }

    private function handlePayment(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $payment = null;
            if ($event->externalId !== '') {
                $payment = Payment::where('gateway', $gateway)
                    ->where('external_id', $event->externalId)
                    ->lockForUpdate()
                    ->first();
            }

            if ($payment === null && $event->referenceId !== null && ctype_digit((string) $event->referenceId)) {
                $payment = Payment::where('gateway', $gateway)
                    ->whereKey((int) $event->referenceId)
                    ->lockForUpdate()
                    ->first();
            }

            if ($payment === null) {
                return;
            }

            // Never allow delayed webhooks to revert a terminal refunded state.
            if ($payment->status === Payment::STATUS_REFUNDED && $event->status !== Payment::STATUS_REFUNDED) {
                return;
            }

            // Never allow a delayed failed webhook to overwrite an already-paid payment.
            if ($payment->status === Payment::STATUS_PAID && $event->status === Payment::STATUS_FAILED) {
                return;
            }

            $statusChanged = $payment->status !== $event->status;

            $updates = [
                'status' => $event->status,
                'metadata' => $event->rawPayload,
            ];
            if ($payment->external_id === null && $event->externalId !== '') {
                $updates['external_id'] = $event->externalId;
            }

            $payment->update($updates);

            if ($statusChanged) {
                $paymentId = $payment->id;
                DB::afterCommit(static fn () => ProcessPaymentEvent::dispatch($paymentId));
            }

            if ($statusChanged && $event->status === Payment::STATUS_FAILED) {
                $message = "Payment #{$payment->id} failed (".number_format($payment->amount / 100, 2).' '.strtoupper($payment->currency).", {$gateway})";
                $actionUrl = route('admin.payments.index', ['search' => '#'.$payment->id]);
                DB::afterCommit(static fn () => app(AdminNotifier::class)->send('payment_failed', new SystemNotification(
                    message: $message,
                    level: 'danger',
                    actionUrl: $actionUrl,
                    actionLabel: 'View payment',
                )));
            }
        });
    }

    /** Fires once, when checkout actually completes — this is where external_id first exists. */
    private function handleSubscriptionCreated(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $subscription = Subscription::whereKey($event->referenceId)->lockForUpdate()->first();

            if ($subscription === null || $subscription->external_id === $event->externalId) {
                return; // not found, or a duplicate delivery already processed
            }

            $subscription->update(['gateway' => $gateway, 'external_id' => $event->externalId, 'status' => Subscription::STATUS_ACTIVE]);

            $subscriptionId = $subscription->id;
            DB::afterCommit(static fn () => ProcessSubscriptionEvent::dispatch($subscriptionId, 'created'));
        });
    }

    /**
     * Fires for every successful billing cycle, including the first — creates
     * a normal Payment row per renewal, reusing the entire existing
     * PaymentEventRegistry pipeline instead of a separate mechanism.
     */
    private function handleSubscriptionRenewed(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $subscription = Subscription::where('gateway', $gateway)
                ->where('external_id', $event->externalId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null) {
                return;
            }

            $payment = Payment::firstOrCreate(
                ['gateway' => $gateway, 'external_id' => $event->referenceId],
                [
                    'payable_type' => $subscription->payable_type,
                    'payable_id' => $subscription->payable_id,
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'amount' => $event->amount,
                    'currency' => $event->currency,
                    'status' => Payment::STATUS_PAID,
                    'metadata' => $event->rawPayload,
                ],
            );

            if ($payment->wasRecentlyCreated) {
                $paymentId = $payment->id;
                $subscriptionId = $subscription->id;
                DB::afterCommit(static function () use ($paymentId, $subscriptionId): void {
                    ProcessPaymentEvent::dispatch($paymentId);
                    ProcessSubscriptionEvent::dispatch($subscriptionId, 'renewed');
                });
            }
        });
    }

    private function handleSubscriptionPastDue(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $subscription = Subscription::where('gateway', $gateway)
                ->where('external_id', $event->externalId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null || $subscription->status === Subscription::STATUS_PAST_DUE || $subscription->status === Subscription::STATUS_CANCELED) {
                return;
            }

            $subscription->update(['status' => Subscription::STATUS_PAST_DUE]);
            $subscriptionId = $subscription->id;
            DB::afterCommit(static fn () => ProcessSubscriptionEvent::dispatch($subscriptionId, 'past_due'));
        });
    }

    /** Metadata sync only (current_period_end / cancel_at_period_end) — never touches status. */
    private function handleSubscriptionUpdated(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $subscription = Subscription::where('gateway', $gateway)
                ->where('external_id', $event->externalId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null) {
                return;
            }

            $subscription->update([
                'current_period_end' => $event->currentPeriodEnd,
                'cancel_at_period_end' => $event->cancelAtPeriodEnd ?? $subscription->cancel_at_period_end,
            ]);
        });
    }

    private function handleSubscriptionCanceled(PaymentWebhookEvent $event, string $gateway): void
    {
        DB::transaction(function () use ($event, $gateway): void {
            $subscription = Subscription::where('gateway', $gateway)
                ->where('external_id', $event->externalId)
                ->lockForUpdate()
                ->first();

            if ($subscription === null || $subscription->status === Subscription::STATUS_CANCELED) {
                return;
            }

            $subscription->update(['status' => Subscription::STATUS_CANCELED]);
            $subscriptionId = $subscription->id;
            DB::afterCommit(static fn () => ProcessSubscriptionEvent::dispatch($subscriptionId, 'canceled'));
        });
    }
}
