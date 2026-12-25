<?php

namespace App\Services\Payments\Drivers;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Payments\Contracts\PaymentGateway;
use App\Services\Payments\Contracts\PaymentWebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class RevolutGateway implements PaymentGateway
{
    /** @param array{secret_key?: string|null, webhook_secret?: string|null, mode?: string} $config */
    public function __construct(private readonly array $config) {}

    private function baseUrl(): string
    {
        return ($this->config['mode'] ?? 'sandbox') === 'live'
            ? 'https://merchant.revolut.com'
            : 'https://sandbox-merchant.revolut.com';
    }

    public function createCheckout(Payment $payment, string $successUrl, string $cancelUrl): string
    {
        $secretKey = $this->config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new \RuntimeException('Revolut gateway credentials are not configured.');
        }

        $res = Http::withToken($secretKey)
            ->post("{$this->baseUrl()}/api/orders", [
                'amount' => $payment->amount,
                'currency' => strtoupper($payment->currency),
                'description' => class_basename($payment->payable_type).' #'.$payment->payable_id,
                'redirect_url' => $successUrl,
            ]);

        if (! $res->successful()) {
            throw new \RuntimeException('Revolut checkout creation failed (HTTP '.$res->status().').');
        }

        $orderId = $res->json('id');
        $checkoutUrl = $res->json('checkout_url');

        if (! $orderId || ! $checkoutUrl) {
            throw new \RuntimeException('Revolut did not return an order ID and checkout URL.');
        }

        $payment->forceFill(['external_id' => $orderId])->save();

        return (string) $checkoutUrl;
    }

    public function createSubscriptionCheckout(Subscription $subscription, string $successUrl, string $cancelUrl): string
    {
        throw new \RuntimeException('Revolut recurring subscriptions are not yet supported.');
    }

    public function parseWebhook(Request $request): ?PaymentWebhookEvent
    {
        if (! $this->verifyWebhookSignature($request)) {
            return null;
        }

        $payload = $request->all();
        $event = $payload['event'] ?? '';

        if ($event === 'ORDER_COMPLETED') {
            $order = $payload['order'] ?? $payload;
            $orderId = $order['id'] ?? null;

            if ($orderId) {
                return new PaymentWebhookEvent(
                    type: 'payment',
                    externalId: (string) $orderId,
                    status: Payment::STATUS_PAID,
                    amount: (int) ($order['order_amount']['value'] ?? 0),
                    currency: $order['order_amount']['currency'] ?? 'EUR',
                    rawPayload: $payload,
                );
            }
        }

        return null;
    }

    private function verifyWebhookSignature(Request $request): bool
    {
        $secret = $this->config['webhook_secret'] ?? null;
        if (empty($secret)) {
            return false;
        }

        $timestamp = $request->header('Revolut-Request-Timestamp');
        $signatureHeader = $request->header('Revolut-Signature');

        if (! $timestamp || ! $signatureHeader || ! ctype_digit($timestamp)) {
            return false;
        }

        $ts = (int) $timestamp;
        // Revolut sends millisecond timestamps (13 digits); normalize to seconds for replay checks.
        $tsSeconds = $ts > 9_999_999_999 ? intdiv($ts, 1000) : $ts;
        if (abs(time() - $tsSeconds) > 300) {
            return false;
        }

        $expected = 'v1='.hash_hmac('sha256', "v1.{$timestamp}.".$request->getContent(), $secret);

        foreach (explode(',', $signatureHeader) as $candidate) {
            if (hash_equals($expected, trim($candidate))) {
                return true;
            }
        }

        return false;
    }

    public function refund(Payment $payment): void
    {
        $secretKey = $this->config['secret_key'] ?? null;
        if (! $secretKey || ! $payment->external_id) {
            throw new \RuntimeException('Revolut refund cannot be processed without valid credentials and external ID.');
        }

        $res = Http::withToken($secretKey)
            ->post("{$this->baseUrl()}/api/orders/{$payment->external_id}/refund", [
                'amount' => $payment->amount,
                'description' => 'Refund for payment #'.$payment->id,
            ]);

        if (! $res->successful()) {
            throw new \RuntimeException('Revolut refund failed (HTTP '.$res->status().').');
        }
    }

    public function cancelSubscription(Subscription $subscription): void {}
}
