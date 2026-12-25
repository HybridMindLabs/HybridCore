<?php

namespace App\Services\Payments\Drivers;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Payments\Contracts\PaymentGateway;
use App\Services\Payments\Contracts\PaymentWebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CryptoGateway implements PaymentGateway
{
    /** @param array{provider?: string, api_key?: string|null, webhook_secret?: string|null} $config */
    public function __construct(private readonly array $config) {}

    public function createCheckout(Payment $payment, string $successUrl, string $cancelUrl): string
    {
        $apiKey = $this->config['api_key'] ?? null;
        if (! $apiKey) {
            throw new \RuntimeException('Cryptocurrency gateway credentials are not configured.');
        }

        $amount = number_format($payment->amount / 100, 2, '.', '');

        $res = Http::withHeaders([
            'X-CC-Api-Key' => $apiKey,
            'X-CC-Version' => '2018-03-22',
        ])->post('https://api.commerce.coinbase.com/charges', [
            'name' => class_basename($payment->payable_type).' #'.$payment->payable_id,
            'description' => 'Payment for order #'.$payment->id,
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => $amount,
                'currency' => strtoupper($payment->currency),
            ],
            'metadata' => [
                'payment_id' => $payment->id,
            ],
            'redirect_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);

        if (! $res->successful()) {
            throw new \RuntimeException('Cryptocurrency checkout creation failed (HTTP '.$res->status().').');
        }

        $charge = $res->json('data', []);
        $code = $charge['code'] ?? null;
        $hostedUrl = $charge['hosted_url'] ?? null;

        if (! $code || ! $hostedUrl) {
            throw new \RuntimeException('Cryptocurrency gateway did not return a charge code and hosted URL.');
        }

        $payment->forceFill(['external_id' => $code])->save();

        return (string) $hostedUrl;
    }

    public function createSubscriptionCheckout(Subscription $subscription, string $successUrl, string $cancelUrl): string
    {
        throw new \RuntimeException('Cryptocurrency does not support automated recurring billing.');
    }

    public function parseWebhook(Request $request): ?PaymentWebhookEvent
    {
        $secret = $this->config['webhook_secret'] ?? null;
        $signature = $request->header('X-CC-Webhook-Signature');

        if (empty($secret) || ! is_string($signature) || $signature === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $payload = $request->all();
        $event = $payload['event'] ?? [];
        $type = $event['type'] ?? '';

        if ($type === 'charge:confirmed' || $type === 'charge:resolved') {
            $data = $event['data'] ?? [];
            $code = $data['code'] ?? null;

            if ($code) {
                $amount = (int) (round(((float) ($data['pricing']['local']['amount'] ?? 0)) * 100));
                $currency = $data['pricing']['local']['currency'] ?? 'EUR';

                return new PaymentWebhookEvent(
                    type: 'payment',
                    externalId: (string) $code,
                    status: Payment::STATUS_PAID,
                    amount: $amount,
                    currency: $currency,
                    rawPayload: $payload,
                );
            }
        }

        return null;
    }

    public function refund(Payment $payment): void
    {
        // Crypto refunds are manual
    }

    public function cancelSubscription(Subscription $subscription): void {}
}
