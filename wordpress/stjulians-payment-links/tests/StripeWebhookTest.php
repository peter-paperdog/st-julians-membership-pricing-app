<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Rest\StripeWebhookController;
use StJulians\PaymentLinks\Tests\Support\TestCase;

final class StripeWebhookTest extends TestCase
{
    private const SECRET = 'whsec_unit_test_only';

    private static function sign(string $payload, int $t, string $secret = self::SECRET): string
    {
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
    }

    public function testSignatureVerification(): void
    {
        $now = 1765200000;
        $payload = '{"id":"evt_1"}';
        $this->assertTrue(StripeWebhookController::verifySignature($payload, self::sign($payload, $now), self::SECRET, $now));
        $this->assertTrue(StripeWebhookController::verifySignature($payload, 'v0=x,' . self::sign($payload, $now) . ',v1=deadbeef', self::SECRET, $now + 299));
        $this->assertFalse(StripeWebhookController::verifySignature($payload, self::sign($payload, $now), self::SECRET, $now + 301), 'stale');
        $this->assertFalse(StripeWebhookController::verifySignature($payload, self::sign($payload, $now, 'whsec_other'), self::SECRET, $now), 'wrong secret');
        $this->assertFalse(StripeWebhookController::verifySignature($payload . ' ', self::sign($payload, $now), self::SECRET, $now), 'tampered');
        $this->assertFalse(StripeWebhookController::verifySignature($payload, '', self::SECRET, $now));
    }

    public function testRejectsUnsignedEventsWithoutChangingAnything(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $controller = new StripeWebhookController($this->service);
        $req = new \WP_REST_Request('POST', '/stj-payment-links/v1/webhooks/stripe');
        $req->set_body(self::event('evt_x', $r->provider_link_id, 92500));
        $req->set_header('stripe-signature', 't=1,v1=00');
        $res = $controller->handle($req);
        $this->assertInstanceOf(\WP_Error::class, $res);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
    }

    public function testPaidCheckoutSessionMarksRequestPaidOnce(): void
    {
        if (!defined('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET')) {
            define('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET', self::SECRET);
        }
        // Requests created through Stripe are stored with provider "stripe".
        $r = $this->service->create(self::form(), $this->staff);
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'stj_payment_requests', ['provider' => 'stripe'], ['id' => $r->id]);

        $controller = new StripeWebhookController($this->service);
        foreach ([1, 2] as $_) { // Stripe may deliver the same event twice.
            $body = self::event('evt_paid_1', $r->provider_link_id, 92500);
            $req = new \WP_REST_Request('POST', '/stj-payment-links/v1/webhooks/stripe');
            $req->set_body($body);
            $req->set_header('stripe-signature', self::sign($body, time()));
            $res = $controller->handle($req);
            $this->assertSame(200, $res->get_status());
        }

        $paid = $this->service->repository()->find($r->id);
        $this->assertSame(PaymentRequest::STATUS_PAID, $paid->status);
        $this->assertSame('pi_webhook', $paid->provider_payment_ref);
        $events = array_column($this->service->repository()->events($r->id), 'event');
        $this->assertSame(1, count(array_keys($events, 'paid', true)));
    }

    private static function event(string $id, ?string $linkId, int $amount): string
    {
        return (string) wp_json_encode([
            'id' => $id,
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_link' => $linkId,
                'payment_status' => 'paid', 'payment_intent' => 'pi_webhook', 'amount_total' => $amount, 'currency' => 'gbp',
            ]],
        ]);
    }
}
