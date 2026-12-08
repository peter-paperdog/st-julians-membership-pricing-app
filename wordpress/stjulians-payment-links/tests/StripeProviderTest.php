<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Provider\ProviderException;
use StJulians\PaymentLinks\Provider\ProviderFactory;
use StJulians\PaymentLinks\Provider\StripeProvider;
use StJulians\PaymentLinks\Tests\Support\TestCase;

/**
 * Checks the exact Stripe API calls against a recorded transport (no network, no Stripe account).
 */
final class StripeProviderTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, params: array, headers: array}> */
    private array $calls = [];
    /** @var array<int, array{status: int, body: string}> */
    private array $responses = [];

    private function stripe(): StripeProvider
    {
        return new StripeProvider('sk_test_FAKEKEYFORUNITTESTS', function ($method, $url, $params, $headers) {
            $this->calls[] = compact('method', 'url', 'params', 'headers');
            return array_shift($this->responses) ?? ['status' => 500, 'body' => '{}'];
        });
    }

    private function request(): PaymentRequest
    {
        $row = (object) [
            'id' => 7, 'public_id' => 'STJ-261208-ABCDE', 'idempotency_key' => '0f4a1c9e-1111-4222-8333-944455556666',
            'pay_token' => str_repeat('a', 40), 'request_type' => 'booking_deposit', 'member_reference' => 'BK/2026/118',
            'amount_pence' => 25000, 'currency' => 'GBP', 'email' => 'member@example.test', 'status' => 'creating',
            'provider' => 'stripe', 'provider_mode' => 'test', 'provider_link_id' => null, 'provider_url' => null,
            'provider_payment_ref' => null, 'attempt' => 1, 'secretary_approved' => 0, 'replaces_id' => null,
            'created_by' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
            'locked_until' => null, 'paid_at' => null, 'cancelled_at' => null, 'last_error' => null,
        ];
        return PaymentRequest::fromRow($row);
    }

    public function testCreatesSingleUseGbpLinkWithIdempotencyKeys(): void
    {
        $this->responses = [
            ['status' => 200, 'body' => '{"id":"price_123"}'],
            ['status' => 200, 'body' => '{"id":"plink_123","url":"https://buy.stripe.com/test_abc"}'],
        ];
        $link = $this->stripe()->createLink($this->request());

        $this->assertSame('plink_123', $link->id);
        $this->assertSame('https://buy.stripe.com/test_abc?client_reference_id=STJ-261208-ABCDE', $link->url);

        [$price, $plink] = $this->calls;
        $this->assertSame('https://api.stripe.com/v1/prices', $price['url']);
        $this->assertSame('gbp', $price['params']['currency']);
        $this->assertSame(25000, $price['params']['unit_amount']);
        $this->assertStringContainsString('Booking deposit', $price['params']['product_data']['name']);
        $this->assertSame('stj:0f4a1c9e-1111-4222-8333-944455556666:1:price', $price['headers']['Idempotency-Key']);

        $this->assertSame('https://api.stripe.com/v1/payment_links', $plink['url']);
        $this->assertSame(1, $plink['params']['restrictions']['completed_sessions']['limit']);
        $this->assertSame('price_123', $plink['params']['line_items'][0]['price']);
        $this->assertSame(1, $plink['params']['line_items'][0]['quantity']);
        $this->assertSame('STJ-261208-ABCDE', $plink['params']['metadata']['stj_request_id']);
        $this->assertSame('STJ-261208-ABCDE', $plink['params']['payment_intent_data']['metadata']['stj_request_id']);
        $this->assertSame('stj:0f4a1c9e-1111-4222-8333-944455556666:1:link', $plink['headers']['Idempotency-Key']);
        $this->assertSame('Bearer sk_test_FAKEKEYFORUNITTESTS', $plink['headers']['Authorization']);

        // After paying, Stripe sends the member back to the club's own page, which confirms the payment.
        $this->assertSame('redirect', $plink['params']['after_completion']['type']);
        $this->assertStringContainsString('stj_pay=', $plink['params']['after_completion']['redirect']['url']);
        $this->assertStringContainsString('done=1', $plink['params']['after_completion']['redirect']['url']);
        $this->assertStringContainsString('STJ-261208-ABCDE', $plink['params']['custom_text']['submit']['message']);

        // Personal data stays out of Stripe metadata.
        $this->assertStringNotContainsString('member@example.test', wp_json_encode($this->calls));
    }

    public function testEncodesNestedParamsAsStripeExpects(): void
    {
        $query = http_build_query(['restrictions' => ['completed_sessions' => ['limit' => 1]], 'line_items' => [['price' => 'p', 'quantity' => 1]]]);
        $this->assertSame('restrictions%5Bcompleted_sessions%5D%5Blimit%5D=1&line_items%5B0%5D%5Bprice%5D=p&line_items%5B0%5D%5Bquantity%5D=1', $query);
    }

    public function testClassifiesErrors(): void
    {
        $cases = [[400, true], [401, true], [402, true], [404, true], [409, false], [429, false], [500, false], [503, false]];
        foreach ($cases as [$status, $definitive]) {
            $this->responses = [['status' => $status, 'body' => '{"error":{"message":"Nope"}}']];
            try {
                $this->stripe()->createLink($this->request());
                $this->fail('Expected exception');
            } catch (ProviderException $e) {
                $this->assertSame($definitive, $e->isDefinitive(), "HTTP {$status}");
                $this->assertSame('Stripe: Nope', $e->getMessage());
            }
        }
    }

    public function testDeactivatesLink(): void
    {
        $r = $this->request();
        $r->provider_link_id = 'plink_123';
        $this->responses = [['status' => 200, 'body' => '{"id":"plink_123","active":false}']];
        $this->stripe()->deactivateLink($r);
        $this->assertSame('https://api.stripe.com/v1/payment_links/plink_123', $this->calls[0]['url']);
        $this->assertSame('false', $this->calls[0]['params']['active']);
    }

    public function testFetchesPaidSessionForLink(): void
    {
        $r = $this->request();
        $r->provider_link_id = 'plink_123';
        $this->responses = [['status' => 200, 'body' => wp_json_encode(['data' => [
            ['id' => 'cs_1', 'payment_status' => 'unpaid', 'amount_total' => 25000, 'currency' => 'gbp'],
            ['id' => 'cs_2', 'payment_status' => 'paid', 'payment_intent' => 'pi_9', 'amount_total' => 25000, 'currency' => 'gbp', 'created' => 1765200000],
        ]])]];
        $payment = $this->stripe()->fetchPayment($r);

        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('plink_123', $this->calls[0]['params']['payment_link']);
        $this->assertSame('pi_9', $payment->reference);
        $this->assertSame(25000, $payment->amountPence);
        $this->assertSame('GBP', $payment->currency);
    }

    public function testReadsPaymentsFromSessionVariants(): void
    {
        $this->assertNull(StripeProvider::paymentFromSession(['payment_status' => 'unpaid', 'amount_total' => 100, 'currency' => 'gbp']));
        $this->assertNull(StripeProvider::paymentFromSession(['payment_status' => 'no_payment_required', 'amount_total' => 0, 'currency' => 'gbp']));
        $expanded = StripeProvider::paymentFromSession(['id' => 'cs_1', 'payment_status' => 'paid', 'payment_intent' => ['id' => 'pi_obj'], 'amount_total' => 100, 'currency' => 'gbp']);
        $this->assertSame('pi_obj', $expanded->reference);
        $noIntent = StripeProvider::paymentFromSession(['id' => 'cs_2', 'payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'gbp']);
        $this->assertSame('cs_2', $noIntent->reference);
        $noAmount = StripeProvider::paymentFromSession(['id' => 'cs_3', 'payment_status' => 'paid', 'currency' => 'gbp']);
        $this->assertSame(-1, $noAmount->amountPence, 'a missing amount must never match a request');
    }

    public function testUnexpectedSuccessResponsesAreNotTreatedAsDefinitive(): void
    {
        foreach ([
            [['status' => 200, 'body' => '{"id":"price_1"}'], ['status' => 200, 'body' => '{"id":"plink_1"}']],
            [['status' => 200, 'body' => 'not json']],
        ] as $responses) {
            $this->calls = [];
            $this->responses = $responses;
            try {
                $this->stripe()->createLink($this->request());
                $this->fail('Expected exception');
            } catch (ProviderException $e) {
                $this->assertFalse($e->isDefinitive(), 'outcome unknown: a retry must repeat the same idempotency key');
            }
        }
    }

    public function testNetworkErrorsFromTheTransportPropagate(): void
    {
        $stripe = new StripeProvider('sk_test_FAKEKEYFORUNITTESTS', static function () {
            throw new ProviderException('Could not reach Stripe: timeout', false);
        });
        $this->expectException(ProviderException::class);
        $stripe->createLink($this->request());
    }

    public function testRefundsThePaymentIntentWithIdempotencyKey(): void
    {
        $r = $this->request();
        $r->provider_payment_ref = 'pi_123';
        $this->responses = [['status' => 200, 'body' => '{"id":"re_1","amount":5000,"status":"succeeded","metadata":{"stj_refund_key":"k1"}}']];
        $refund = $this->stripe()->refund($r, 5000, 'requested_by_customer', 'k1');

        $this->assertSame('https://api.stripe.com/v1/refunds', $this->calls[0]['url']);
        $this->assertSame('pi_123', $this->calls[0]['params']['payment_intent']);
        $this->assertSame(5000, $this->calls[0]['params']['amount']);
        $this->assertSame('requested_by_customer', $this->calls[0]['params']['reason']);
        $this->assertSame('k1', $this->calls[0]['headers']['Idempotency-Key']);
        $this->assertSame(['re_1', 5000, 'succeeded', 'k1'], [$refund->id, $refund->amountPence, $refund->status, $refund->key]);

        $this->calls = [];
        $this->responses = [['status' => 200, 'body' => '{"id":"re_2","amount":1,"status":"pending"}']];
        $this->stripe()->refund($r, 1, 'other', 'k2');
        $this->assertArrayNotHasKey('reason', $this->calls[0]['params'], '"other" is not a Stripe reason');
    }

    public function testListsRefundsAndMapsStatuses(): void
    {
        $r = $this->request();
        $r->provider_payment_ref = 'pi_123';
        $this->responses = [['status' => 200, 'body' => wp_json_encode(['data' => [
            ['id' => 're_a', 'amount' => 100, 'status' => 'succeeded'],
            ['id' => 're_b', 'amount' => 200, 'status' => 'requires_action'],
            ['id' => 're_c', 'amount' => 300, 'status' => 'canceled'],
        ]])]];
        $refunds = $this->stripe()->fetchRefunds($r);
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('pi_123', $this->calls[0]['params']['payment_intent']);
        $this->assertSame(['succeeded', 'pending', 'failed'], array_map(fn ($x) => $x->status, $refunds));
    }

    public function testPaymentWithoutIntentCannotBeRefundedHere(): void
    {
        $r = $this->request();
        $r->provider_payment_ref = 'cs_123';
        try {
            $this->stripe()->refund($r, 100, 'duplicate', 'k');
            $this->fail('Expected exception');
        } catch (ProviderException $e) {
            $this->assertTrue($e->isDefinitive());
            $this->assertSame([], $this->calls);
        }
    }

    public function testKeyModeAndLiveKeyGuard(): void
    {
        $this->assertSame('test', StripeProvider::keyMode('sk_test_x'));
        $this->assertSame('live', StripeProvider::keyMode('rk_live_x'));
        // The local site is configured for the sandbox provider; the factory must not hand out Stripe.
        $this->assertSame('sandbox', ProviderFactory::fromConfig()->id());
    }
}
