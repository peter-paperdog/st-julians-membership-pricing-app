<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Rest\StripeWebhookController;
use StJulians\PaymentLinks\Tests\Support\TestCase;
use WP_REST_Response;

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

    public function testAsyncPaymentSucceededMarksPaid(): void
    {
        $r = $this->stripeRequest();
        $res = $this->post(self::event('evt_async_1', $r->provider_link_id, 92500, ['type' => 'checkout.session.async_payment_succeeded']));
        $this->assertSame(200, $res->get_status());
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->service->repository()->find($r->id)->status);
    }

    public function testCompletedButUnpaidSessionWaitsForTheNextEvent(): void
    {
        $r = $this->stripeRequest();
        $res = $this->post(self::event('evt_unpaid', $r->provider_link_id, 92500, ['payment_status' => 'unpaid']));
        $this->assertSame(200, $res->get_status());
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
        $this->assertContains('checkout_completed_unpaid', $this->eventNames($r->id));
    }

    public function testWrongAmountOrCurrencyIsFlaggedNotPaid(): void
    {
        $r = $this->stripeRequest();
        $this->post(self::event('evt_short', $r->provider_link_id, 100));
        $this->post(self::event('evt_eur', $r->provider_link_id, 92500, ['currency' => 'eur']));
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
        $this->assertSame(2, count(array_keys($this->eventNames($r->id), 'payment_mismatch', true)));
    }

    public function testLiveEventNeverSettlesATestRequest(): void
    {
        $r = $this->stripeRequest();
        $res = $this->post(self::event('evt_live', $r->provider_link_id, 92500, [], true));
        $this->assertSame(200, $res->get_status());
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
        $this->assertContains('mode_mismatch', $this->eventNames($r->id));
    }

    public function testUnknownLinksAndOtherEventTypesAreAcknowledgedAndIgnored(): void
    {
        $r = $this->stripeRequest();
        foreach ([
            self::event('evt_other_link', 'plink_not_ours', 92500),
            self::event('evt_no_link', null, 92500),
            self::event('evt_expired', $r->provider_link_id, 92500, ['type' => 'checkout.session.expired']),
        ] as $body) {
            $this->assertSame(200, $this->post($body)->get_status());
        }
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
        $this->assertSame(['created', 'link_created'], $this->eventNames($r->id));
    }

    public function testSignedButMalformedPayloadIsRejected(): void
    {
        $this->defineSecret();
        $res = $this->post('{"no":"id"}');
        $this->assertInstanceOf(\WP_Error::class, $res);
        $this->assertSame('invalid_payload', $res->get_error_code());
    }

    public function testRequestsFromAnotherProviderAreNotMatched(): void
    {
        // The FakeProvider stores requests as provider "fake": a Stripe event must not touch them.
        $this->defineSecret();
        $r = $this->service->create(self::form(), $this->staff);
        $this->post(self::event('evt_fake', $r->provider_link_id, 92500));
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
    }

    public function testRefundEventsSyncFromTheApi(): void
    {
        $r = $this->stripeRequest();
        $paid = $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'test', null);
        // Matching is by the stored payment reference; this FakeProvider is not "stripe", so point the service at it.
        $this->provider->dashboardRefund($paid->provider_payment_ref, 2500);

        $body = (string) wp_json_encode(['id' => 'evt_ref_1', 'type' => 'charge.refunded', 'livemode' => false,
            'data' => ['object' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => $paid->provider_payment_ref, 'amount_refunded' => 999999]]]);
        $service = new \StJulians\PaymentLinks\PaymentRequestService($this->service->repository(), new class ($this->provider) implements \StJulians\PaymentLinks\Provider\Provider {
            public function __construct(private \StJulians\PaymentLinks\Tests\Support\FakeProvider $fake) {}
            public function id(): string { return 'stripe'; }
            public function label(): string { return 'Stripe'; }
            public function mode(): string { return 'test'; }
            public function createLink(PaymentRequest $r): \StJulians\PaymentLinks\Provider\LinkResult { return $this->fake->createLink($r); }
            public function deactivateLink(PaymentRequest $r): void { $this->fake->deactivateLink($r); }
            public function fetchPayment(PaymentRequest $r): ?\StJulians\PaymentLinks\Provider\PaymentResult { return $this->fake->fetchPayment($r); }
            public function canSafelyRepeat(PaymentRequest $r): bool { return true; }
            public function refund(PaymentRequest $r, int $a, string $why, string $k): \StJulians\PaymentLinks\Provider\RefundResult { return $this->fake->refund($r, $a, $why, $k); }
            public function fetchRefunds(PaymentRequest $r): array { return $this->fake->fetchRefunds($r); }
        });
        $req = new \WP_REST_Request('POST', '/stj-payment-links/v1/webhooks/stripe');
        $req->set_body($body);
        $req->set_header('stripe-signature', self::sign($body, time()));
        $res = (new StripeWebhookController($service))->handle($req);

        $this->assertSame(200, $res->get_status());
        $this->assertSame(2500, $this->service->repository()->find($r->id)->refunded_pence, 'amount comes from the API, not the event');
        $this->assertContains('refund_found', $this->eventNames($r->id));
    }

    private function defineSecret(): void
    {
        if (!defined('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET')) {
            define('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET', self::SECRET);
        }
    }

    private function stripeRequest(): PaymentRequest
    {
        $this->defineSecret();
        $r = $this->service->create(self::form(), $this->staff);
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'stj_payment_requests', ['provider' => 'stripe'], ['id' => $r->id]);
        return $this->service->repository()->find($r->id);
    }

    /** @return WP_REST_Response|\WP_Error */
    private function post(string $body)
    {
        $req = new \WP_REST_Request('POST', '/stj-payment-links/v1/webhooks/stripe');
        $req->set_body($body);
        $req->set_header('stripe-signature', self::sign($body, time()));
        return (new StripeWebhookController($this->service))->handle($req);
    }

    /** @return string[] */
    private function eventNames(int $id): array
    {
        return array_column($this->service->repository()->events($id), 'event');
    }

    /** @param array<string, mixed> $overrides type and session fields */
    private static function event(string $id, ?string $linkId, int $amount, array $overrides = [], bool $live = false): string
    {
        $type = $overrides['type'] ?? 'checkout.session.completed';
        unset($overrides['type']);
        return (string) wp_json_encode([
            'id' => $id,
            'type' => $type,
            'livemode' => $live,
            'data' => ['object' => $overrides + [
                'id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_link' => $linkId,
                'payment_status' => 'paid', 'payment_intent' => 'pi_webhook', 'amount_total' => $amount, 'currency' => 'gbp',
            ]],
        ]);
    }
}
