<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\EmailTemplate;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Provider\RefundResult;
use StJulians\PaymentLinks\PublicPage\PayPage;
use StJulians\PaymentLinks\ServiceException;
use StJulians\PaymentLinks\Tests\Support\TestCase;
use StJulians\PaymentLinks\ValidationException;

final class RefundAndExpiryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
    }

    // ---- Expiry -------------------------------------------------------------------------------

    public function testNewRequestsExpireAfterTheChosenNumberOfDays(): void
    {
        $default = $this->service->create(self::form(), $this->staff);
        $this->assertEqualsWithDelta(time() + 14 * DAY_IN_SECONDS, strtotime($default->expires_at . ' UTC'), 5);

        $never = $this->service->create(self::form(['member_reference' => 'M-2', 'expires_in_days' => 0]), $this->staff);
        $this->assertNull($never->expires_at);

        $this->expectException(ValidationException::class);
        $this->service->validate(self::form(['expires_in_days' => 5]));
    }

    public function testExpiryJobDeactivatesDueLinksOnly(): void
    {
        $due = $this->service->create(self::form(), $this->staff);
        $later = $this->service->create(self::form(['member_reference' => 'M-2']), $this->staff);
        $this->setRow($due, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $this->assertSame(1, $this->service->expireDue());
        $this->assertSame(PaymentRequest::STATUS_CANCELLED, $this->find($due)->status);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->find($later)->status);
        $this->assertSame([$due->provider_link_id], $this->provider->deactivateCalls);
        $this->assertContains('expired', $this->eventNames($due));
        $this->assertSame(0, $this->service->expireDue(), 'nothing left to expire');
    }

    public function testExpiryRecordsALatePaymentInsteadOfCancelling(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->setRow($r, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->provider->pay($r->provider_link_id, 92500);

        $this->service->expireDue();
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->find($r)->status);
        $this->assertNotContains('expired', $this->eventNames($r));
    }

    public function testExpiryFailureIsRetriedAndNotedOnce(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->setRow($r, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        delete_transient('stj_paylinks_expire_failed_' . $r->id);
        $this->provider->failFetch = true;

        $this->service->expireDue();
        $this->service->expireDue();
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->find($r)->status);
        $this->assertSame(1, count(array_keys($this->eventNames($r), 'expire_failed', true)));
        delete_transient('stj_paylinks_expire_failed_' . $r->id);
    }

    public function testExpiredLinkIsNotOfferedToTheMember(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertStringContainsString('valid until', PayPage::body($r));
        $this->assertStringContainsString('valid until', EmailTemplate::build($r)['text']);

        $expired = $this->setRow($r, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $html = PayPage::body($expired);
        $this->assertStringContainsString('Payment link expired', $html);
        $this->assertStringNotContainsString('go=1', $html);
    }

    // ---- Refunds ------------------------------------------------------------------------------

    public function testPartialRefundsUpToThePaymentAndNoFurther(): void
    {
        $r = $this->paid();
        $after = $this->service->refund($r->id, $this->refundForm('300.00'), $this->staff);
        $this->assertSame(30000, $after->refunded_pence);
        $this->assertSame(62500, $after->refundablePence());

        $after = $this->service->refund($r->id, $this->refundForm('625.00'), $this->staff);
        $this->assertSame(92500, $after->refunded_pence);
        $this->assertSame(PaymentRequest::STATUS_PAID, $after->status, 'a refunded payment stays paid');

        try {
            $this->service->refund($r->id, $this->refundForm('0.01'), $this->staff);
            $this->fail('over-refund accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->data()['fields']);
        }
        $this->assertCount(2, $this->provider->refundCalls);
        $this->assertSame(2, count(array_keys($this->eventNames($r), 'refunded', true)));
    }

    public function testDoubleSubmittedRefundRefundsOnce(): void
    {
        $r = $this->paid();
        $form = $this->refundForm('100.00');
        $this->service->refund($r->id, $form, $this->staff);
        $again = $this->service->refund($r->id, $form, $this->staff);
        $this->assertSame(10000, $again->refunded_pence);
        $this->assertCount(1, $this->provider->refundCalls);

        $this->assertServiceError('idempotency_mismatch', fn () => $this->service->refund($r->id, ['amount' => '200.00'] + $form, $this->staff));
    }

    public function testUnconfirmedRefundIsRetriedWithTheSameProviderKey(): void
    {
        $r = $this->paid();
        $this->provider->failNextRefund[] = ['Timeout', false, true]; // Stripe made it, but the response was lost
        $form = $this->refundForm('925.00');
        try {
            $this->service->refund($r->id, $form, $this->staff);
            $this->fail('expected refund_unconfirmed');
        } catch (ServiceException $e) {
            $this->assertSame('refund_unconfirmed', $e->errorCode());
        }
        $this->assertSame(0, $this->find($r)->refunded_pence);

        // A different refund must not slip past the one whose outcome is unknown.
        try {
            $this->service->refund($r->id, $this->refundForm('1.00'), $this->staff);
            $this->fail('second refund accepted while the first is unconfirmed');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->data()['fields']);
        }

        $done = $this->service->refund($r->id, $form, $this->staff);
        $this->assertSame(92500, $done->refunded_pence);
        $this->assertSame($this->provider->refundCalls[0], $this->provider->refundCalls[1], 'same provider idempotency key');
        $this->assertCount(1, $this->provider->refunds[$r->provider_payment_ref], 'one refund at the provider');
    }

    public function testRefusedRefundFreesTheAmount(): void
    {
        $r = $this->paid();
        $this->provider->failNextRefund[] = ['Charge already refunded', true, false];
        try {
            $this->service->refund($r->id, $this->refundForm('925.00'), $this->staff);
            $this->fail('expected refund_failed');
        } catch (ServiceException $e) {
            $this->assertSame('refund_failed', $e->errorCode());
        }
        $this->assertSame(92500, $this->service->refund($r->id, $this->refundForm('925.00'), $this->staff)->refunded_pence);
    }

    public function testRefundNeedsItsOwnCapabilityAndAPaidRequest(): void
    {
        $r = $this->paid();
        (new \WP_User($this->staff))->remove_cap('stj_refund_payment_links');
        try {
            $this->service->refund($r->id, $this->refundForm('1.00'), $this->staff);
            $this->fail('refund without capability');
        } catch (ServiceException $e) {
            $this->assertSame('forbidden', $e->errorCode());
        }
        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');

        $unpaid = $this->service->create(self::form(['member_reference' => 'M-2']), $this->staff);
        $this->assertServiceError('not_paid', fn () => $this->service->refund($unpaid->id, $this->refundForm('1.00'), $this->staff));
    }

    public function testOtherReasonNeedsANote(): void
    {
        $r = $this->paid();
        $this->expectException(ValidationException::class);
        $this->service->refund($r->id, $this->refundForm('1.00', 'other'), $this->staff);
    }

    public function testDashboardRefundsAndStatusChangesAreSynced(): void
    {
        $r = $this->paid();
        $this->provider->refundStatus = RefundResult::STATUS_PENDING;
        $this->service->refund($r->id, $this->refundForm('100.00'), $this->staff);
        $this->provider->dashboardRefund($r->provider_payment_ref, 5000);

        $synced = $this->service->refreshStatus($r->id, $this->staff);
        $this->assertSame(15000, $synced->refunded_pence);
        $this->assertContains('refund_found', $this->eventNames($r));

        // The pending refund later fails at the provider: its amount becomes refundable again.
        foreach ($this->provider->refunds[$r->provider_payment_ref] as $refund) {
            if ($refund->amountPence === 10000) {
                $refund->status = RefundResult::STATUS_FAILED;
            }
        }
        $this->assertSame(5000, $this->service->refreshStatus($r->id, $this->staff)->refunded_pence);
        $this->service->refreshStatus($r->id, $this->staff);
        $this->assertSame(1, count(array_keys($this->eventNames($r), 'refund_found', true)), 'sync is idempotent');
        $this->assertCount(2, $this->service->repository()->refunds($r->id));
    }

    // ---- helpers ------------------------------------------------------------------------------

    private function assertServiceError(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected {$code}");
        } catch (ServiceException $e) {
            $this->assertSame($code, $e->errorCode());
        }
    }

    private function paid(): PaymentRequest
    {
        $r = $this->service->create(self::form(), $this->staff);
        $payment = $this->provider->pay($r->provider_link_id, 92500);
        return $this->service->recordPayment($r, $payment, 'test', null);
    }

    /** @return array<string, string> */
    private function refundForm(string $amount, string $reason = 'requested_by_customer'): array
    {
        return ['amount' => $amount, 'reason' => $reason, 'note' => '', 'idempotency_key' => wp_generate_uuid4()];
    }

    /** @param array<string, mixed> $changes */
    private function setRow(PaymentRequest $r, array $changes): PaymentRequest
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'stj_payment_requests', $changes, ['id' => $r->id]);
        return $this->find($r);
    }

    private function find(PaymentRequest $r): PaymentRequest
    {
        return $this->service->repository()->find($r->id);
    }

    /** @return string[] */
    private function eventNames(PaymentRequest $r): array
    {
        return array_column($this->service->repository()->events($r->id), 'event');
    }
}
