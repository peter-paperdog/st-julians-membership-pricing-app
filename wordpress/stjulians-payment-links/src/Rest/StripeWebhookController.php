<?php

namespace StJulians\PaymentLinks\Rest;

use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Provider\StripeProvider;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Receives Stripe events. Only signed events (STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET) are trusted;
 * the payment is matched by the Payment Link id stored on the request and checked against
 * the stored amount and currency before the request is marked paid.
 *
 * Endpoint: /wp-json/stj-payment-links/v1/webhooks/stripe
 * Events:   checkout.session.completed, checkout.session.async_payment_succeeded,
 *           charge.refunded, refund.created, refund.updated
 */
final class StripeWebhookController
{
    public const TOLERANCE_SECONDS = 300;

    /** Refunds made here or in the Stripe Dashboard; the details are fetched from the API, not taken from the event. */
    public const REFUND_EVENTS = ['charge.refunded', 'refund.created', 'refund.updated', 'charge.refund.updated'];

    /**
     * @param PaymentRequestService|null $service Null: use the shared Plugin::service() at request time.
     */
    public function __construct(private ?PaymentRequestService $service = null)
    {
    }

    private function service(): PaymentRequestService
    {
        return $this->service ?? Plugin::service();
    }

    public function register(): void
    {
        register_rest_route(RequestsController::NS, '/webhooks/stripe', [
            'methods' => 'POST',
            'permission_callback' => '__return_true', // Authenticated by signature below.
            'callback' => [$this, 'handle'],
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    public function handle(WP_REST_Request $request)
    {
        $secret = defined('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET') ? (string) STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET : '';
        $payload = $request->get_body();
        if ($secret === '' || !self::verifySignature($payload, (string) $request->get_header('stripe-signature'), $secret, time())) {
            return new WP_Error('invalid_signature', 'Invalid signature.', ['status' => 400]);
        }

        $event = json_decode($payload, true);
        if (!is_array($event) || empty($event['id']) || empty($event['type'])) {
            return new WP_Error('invalid_payload', 'Invalid payload.', ['status' => 400]);
        }

        if (in_array($event['type'], self::REFUND_EVENTS, true)) {
            return $this->handleRefundEvent($event);
        }
        if (!in_array($event['type'], ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return new WP_REST_Response(['received' => true]);
        }

        $session = $event['data']['object'] ?? [];
        $linkId = is_string($session['payment_link'] ?? null) ? $session['payment_link'] : null;
        $request = $linkId ? $this->service()->findByProviderLink('stripe', $linkId) : null;
        if (!$request) {
            // Not one of ours (other Stripe usage on the account).
            return new WP_REST_Response(['received' => true]);
        }

        // A test-mode event must never settle a live request, or the other way round.
        $eventIsLive = (bool) ($event['livemode'] ?? false);
        if ($eventIsLive !== ($request->provider_mode === 'live')) {
            $this->service()->repository()->addEvent($request->id, 'mode_mismatch', null, [
                'event_mode' => $eventIsLive ? 'live' : 'test',
                'request_mode' => $request->provider_mode,
            ], (string) $event['id']);
            return new WP_REST_Response(['received' => true]);
        }

        $payment = StripeProvider::paymentFromSession($session);
        if (!$payment) {
            // e.g. completed but payment still processing (async methods): wait for the next event.
            $this->service()->repository()->addEvent($request->id, 'checkout_completed_unpaid', null, ['session' => (string) ($session['id'] ?? '')], (string) $event['id']);
            return new WP_REST_Response(['received' => true]);
        }

        $this->service()->recordPayment($request, $payment, 'stripe_webhook', (string) $event['id']);
        return new WP_REST_Response(['received' => true]);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleRefundEvent(array $event): WP_REST_Response
    {
        $object = $event['data']['object'] ?? [];
        $intent = $object['payment_intent'] ?? null;
        $request = is_string($intent) ? $this->service()->repository()->findByPaymentRef('stripe', $intent) : null;
        if (!$request) {
            return new WP_REST_Response(['received' => true]);
        }
        if ((bool) ($event['livemode'] ?? false) !== ($request->provider_mode === 'live')) {
            $this->service()->repository()->addEvent($request->id, 'mode_mismatch', null, ['event' => (string) $event['type']], (string) $event['id']);
            return new WP_REST_Response(['received' => true]);
        }
        try {
            $this->service()->syncRefunds($request, null, (string) $event['id']);
        } catch (\StJulians\PaymentLinks\ServiceException $e) {
            // Stripe retries failed deliveries, so a temporary API problem resolves itself.
            return new WP_REST_Response(['received' => false, 'error' => $e->errorCode()], 503);
        }
        return new WP_REST_Response(['received' => true]);
    }

    /**
     * Stripe-Signature: t=<timestamp>,v1=<hex hmac-sha256 of "t.payload">[,v1=…]
     *
     * @see https://docs.stripe.com/webhooks#verify-manually
     */
    public static function verifySignature(string $payload, string $header, string $secret, int $now): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't' && ctype_digit($kv[1])) {
                $timestamp = (int) $kv[1];
            } elseif ($kv[0] === 'v1') {
                $signatures[] = $kv[1];
            }
        }
        if ($timestamp === null || !$signatures || abs($now - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }
        return false;
    }
}
