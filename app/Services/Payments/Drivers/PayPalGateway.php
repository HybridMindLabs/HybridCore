<?php

namespace App\Services\Payments\Drivers;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Payments\Contracts\PaymentGateway;
use App\Services\Payments\Contracts\PaymentWebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class PayPalGateway implements PaymentGateway
{
    /** @param array{client_id?: string|null, client_secret?: string|null, mode?: string, webhook_id?: string|null} $config */
    public function __construct(private readonly array $config) {}

    private function baseUrl(): string
    {
        return ($this->config['mode'] ?? 'sandbox') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    private function getAccessToken(): ?string
    {
        $clientId = $this->config['client_id'] ?? null;
        $clientSecret = $this->config['client_secret'] ?? null;

        if (empty($clientId) || empty($clientSecret)) {
            return null;
        }

        $res = Http::asForm()
            ->withBasicAuth($clientId, $clientSecret)
            ->post("{$this->baseUrl()}/v1/oauth2/token", ['grant_type' => 'client_credentials']);

        return $res->json('access_token');
    }

    public function createCheckout(Payment $payment, string $successUrl, string $cancelUrl): string
    {
        $token = $this->getAccessToken();

        if (! $token) {
            throw new \RuntimeException('PayPal gateway credentials are not configured.');
        }

        $amountFormatted = number_format($payment->amount / 100, 2, '.', '');
        $response = Http::withToken($token)
            ->post("{$this->baseUrl()}/v2/checkout/orders", [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => (string) $payment->id,
                    'amount' => [
                        'currency_code' => strtoupper($payment->currency),
                        'value' => $amountFormatted,
                    ],
                    'description' => class_basename($payment->payable_type).' #'.$payment->payable_id,
                ]],
                'application_context' => [
                    'return_url' => $successUrl,
                    'cancel_url' => $cancelUrl,
                    'user_action' => 'PAY_NOW',
                ],
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('PayPal checkout creation failed (HTTP '.$response->status().').');
        }

        $orderId = $response->json('id');
        if (! $orderId) {
            throw new \RuntimeException('PayPal did not return an order ID.');
        }

        $payment->forceFill(['external_id' => $orderId])->save();

        foreach ($response->json('links', []) as $link) {
            if (($link['rel'] ?? '') === 'approve' && ! empty($link['href'])) {
                return (string) $link['href'];
            }
        }

        throw new \RuntimeException('PayPal did not return an approval URL.');
    }

    public function createSubscriptionCheckout(Subscription $subscription, string $successUrl, string $cancelUrl): string
    {
        throw new \RuntimeException('PayPal recurring subscriptions are not yet supported.');
    }

    public function parseWebhook(Request $request): ?PaymentWebhookEvent
    {
        if (! $this->verifyWebhookSignature($request)) {
            return null;
        }

        $payload = $request->all();
        $eventType = $payload['event_type'] ?? '';

        if ($eventType === 'PAYMENT.CAPTURE.COMPLETED' || $eventType === 'CHECKOUT.ORDER.APPROVED') {
            $resource = $payload['resource'] ?? [];
            $externalId = $resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? null;

            if (! $externalId) {
                return null;
            }

            $amountValue = (int) (round(((float) ($resource['amount']['value'] ?? 0)) * 100));
            $currency = $resource['amount']['currency_code'] ?? 'EUR';

            return new PaymentWebhookEvent(
                type: 'payment',
                externalId: (string) $externalId,
                status: Payment::STATUS_PAID,
                amount: $amountValue,
                currency: $currency,
                rawPayload: $payload,
            );
        }

        if ($eventType === 'PAYMENT.CAPTURE.REFUNDED') {
            $resource = $payload['resource'] ?? [];
            $externalId = $resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? null;

            if ($externalId) {
                return new PaymentWebhookEvent(
                    type: 'payment',
                    externalId: (string) $externalId,
                    status: Payment::STATUS_REFUNDED,
                    rawPayload: $payload,
                );
            }
        }

        return null;
    }

    private function verifyWebhookSignature(Request $request): bool
    {
        $webhookId = $this->config['webhook_id'] ?? null;
        if (empty($webhookId)) {
            return false;
        }

        $transmissionId = $request->header('PAYPAL-TRANSMISSION-ID');
        $transmissionTime = $request->header('PAYPAL-TRANSMISSION-TIME');
        $transmissionSig = $request->header('PAYPAL-TRANSMISSION-SIG');
        $certUrl = $request->header('PAYPAL-CERT-URL');
        $authAlgo = $request->header('PAYPAL-AUTH-ALGO');

        if (! $transmissionId || ! $transmissionTime || ! $transmissionSig || ! $certUrl || ! $authAlgo) {
            return false;
        }

        $token = $this->getAccessToken();
        if (! $token) {
            return false;
        }

        $webhookEvent = json_decode($request->getContent(), true);
        if (! is_array($webhookEvent)) {
            return false;
        }

        $response = Http::withToken($token)
            ->post("{$this->baseUrl()}/v1/notifications/verify-webhook-signature", [
                'auth_algo' => $authAlgo,
                'cert_url' => $certUrl,
                'transmission_id' => $transmissionId,
                'transmission_sig' => $transmissionSig,
                'transmission_time' => $transmissionTime,
                'webhook_id' => $webhookId,
                'webhook_event' => $webhookEvent,
            ]);

        return $response->successful() && $response->json('verification_status') === 'SUCCESS';
    }

    public function refund(Payment $payment): void
    {
        $token = $this->getAccessToken();
        if (! $token || ! $payment->external_id) {
            throw new \RuntimeException('PayPal refund cannot be processed without valid credentials and external ID.');
        }

        $response = Http::withToken($token)->post("{$this->baseUrl()}/v2/payments/captures/{$payment->external_id}/refund");

        if (! $response->successful()) {
            throw new \RuntimeException('PayPal refund failed (HTTP '.$response->status().').');
        }
    }

    public function cancelSubscription(Subscription $subscription): void
    {
        // Cancel subscription
    }
}
