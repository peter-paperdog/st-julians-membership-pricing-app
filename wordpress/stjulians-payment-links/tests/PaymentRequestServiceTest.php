<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Provider\PaymentResult;
use StJulians\PaymentLinks\ServiceException;
use StJulians\PaymentLinks\Tests\Support\TestCase;
use StJulians\PaymentLinks\ValidationException;

final class PaymentRequestServiceTest extends TestCase
{
    public function testCreatesMembershipFeeLink(): void
    {
        $r = $this->service->create(self::form(['amount' => '1,125.00', 'request_type' => 'new_membership', 'secretary_approved' => true]), $this->staff);

        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $r->status);
        $this->assertSame(112500, $r->amount_pence);
        $this->assertSame('GBP', $r->currency);
        $this->assertMatchesRegularExpression('/^STJ-\d{6}-[A-Z2-9]{5}$/', $r->public_id);
        $this->assertNotNull($r->provider_link_id);
        $this->assertCount(1, $this->provider->createCalls);
    }

    public function testCreatesBookingDepositLink(): void
    {
        $r = $this->service->create(self::form(['request_type' => 'booking_deposit', 'member_reference' => 'BK/2026/118', 'amount' => '250']), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $r->status);
        $this->assertSame(25000, $r->amount_pence);
        $this->assertStringContainsString('Booking reference BK/2026/118', $r->description());
    }

    public function testNewMembershipNeedsSecretaryApproval(): void
    {
        try {
            $this->service->create(self::form(['request_type' => 'new_membership']), $this->staff);
            $this->fail('Expected validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('secretary_approved', $e->fieldErrors());
        }
        $this->assertCount(0, $this->provider->createCalls);
    }

    public function testValidatesAmountAndReference(): void
    {
        try {
            $this->service->create(self::form(['amount' => '0.50', 'member_reference' => '<script>']), $this->staff);
            $this->fail('Expected validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->fieldErrors());
            $this->assertArrayHasKey('member_reference', $e->fieldErrors());
        }
    }

    public function testRefusesUsersWithoutCapability(): void
    {
        foreach ([$this->subscriber, 0] as $user) {
            try {
                $this->service->create(self::form(), $user);
                $this->fail('Expected forbidden');
            } catch (ServiceException $e) {
                $this->assertSame(403, $e->httpStatus());
            }
        }
        $this->assertCount(0, $this->provider->createCalls);
    }

    public function testDoubleSubmitReturnsSameRequestAndOneLink(): void
    {
        $form = self::form();
        $a = $this->service->create($form, $this->staff);
        $b = $this->service->create($form, $this->staff);

        $this->assertSame($a->id, $b->id);
        $this->assertSame($a->provider_link_id, $b->provider_link_id);
        $this->assertCount(1, $this->provider->createCalls);
    }

    public function testSameKeyWithDifferentAmountIsRejected(): void
    {
        $form = self::form();
        $this->service->create($form, $this->staff);
        $this->expectExceptionMessage('already submitted with different details');
        $this->service->create(['amount' => '999.00'] + $form, $this->staff);
    }

    public function testTimeoutThenRetryReusesProviderKeyAndCreatesOneLink(): void
    {
        // The provider created the link but the response was lost.
        $this->provider->failNextCreate[] = ['Timed out', false, true];
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_CREATING, $r->status);
        $this->assertTrue($r->isUnconfirmed());

        $retried = $this->service->retry($r->id, $this->staff);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $retried->status);
        $this->assertSame($this->provider->createCalls[0], $this->provider->createCalls[1], 'same idempotency key');
        $this->assertCount(1, $this->provider->linksByKey);

        // Retrying an active request does nothing.
        $this->service->retry($r->id, $this->staff);
        $this->assertCount(2, $this->provider->createCalls);
    }

    public function testDefinitiveFailureRetriesWithNewAttemptKey(): void
    {
        $this->provider->failNextCreate[] = ['Invalid API key', true, false];
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_FAILED, $r->status);

        $retried = $this->service->retry($r->id, $this->staff);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $retried->status);
        $this->assertNotSame($this->provider->createCalls[0], $this->provider->createCalls[1]);
        $this->assertSame(2, $retried->attempt);
    }

    public function testConcurrentRetryIsRefusedWhileLocked(): void
    {
        $this->provider->failNextCreate[] = ['Timed out', false, false];
        $r = $this->service->create(self::form(), $this->staff);
        // Another process takes the lock first.
        $this->assertTrue($this->service->repository()->claimRetry($r->id, 120));
        $this->expectExceptionMessage('being created');
        $this->service->retry($r->id, $this->staff);
    }

    public function testUnconfirmedRequestTooOldToRepeatIsNotRetried(): void
    {
        $this->provider->failNextCreate[] = ['Timed out', false, false];
        $r = $this->service->create(self::form(), $this->staff);
        $this->provider->safeToRepeat = false;
        $this->expectExceptionMessage('too old to retry safely');
        $this->service->retry($r->id, $this->staff);
    }

    public function testSecondRequestForSameReferenceNeedsExplicitReplacement(): void
    {
        $first = $this->service->create(self::form(), $this->staff);
        try {
            $this->service->create(self::form(['amount' => '550.00']), $this->staff);
            $this->fail('Expected conflict');
        } catch (ServiceException $e) {
            $this->assertSame('open_request_exists', $e->errorCode());
            $this->assertSame(409, $e->httpStatus());
        }

        $second = $this->service->create(self::form(['amount' => '550.00', 'replace_request_ids' => [$first->id]]), $this->staff);
        $old = $this->service->repository()->find($first->id);

        $this->assertSame(PaymentRequest::STATUS_CANCELLED, $old->status);
        $this->assertFalse($this->provider->active[$first->provider_link_id]);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $second->status);
        $this->assertSame($first->id, $second->replaces_id);
        $this->assertCount(1, $this->service->repository()->findOpenFor('membership_renewal', 'M-1042'));
    }

    public function testWithoutAReferenceTheMemberNameFindsTheOpenRequest(): void
    {
        $first = $this->service->create(self::form(['member_reference' => '', 'member_name' => 'Ann  Lee']), $this->staff);
        $this->assertSame('', $first->member_reference);
        $this->assertSame('Ann Lee', $first->member_name, 'spaces tidied');
        $this->assertStringContainsString('Ann Lee', $first->description());

        try {
            $this->service->create(self::form(['member_reference' => '', 'member_name' => 'ann lee']), $this->staff);
            $this->fail('Expected conflict');
        } catch (ServiceException $e) {
            $this->assertSame('open_request_exists', $e->errorCode());
        }
        // Someone else, or the same name with a reference, is a separate request.
        $this->service->create(self::form(['member_reference' => '', 'member_name' => 'Bob Lee']), $this->staff);
        $this->assertCount(1, $this->service->repository()->findOpenFor('membership_renewal', '', 'ANN LEE'));
    }

    public function testTheMemberNameIsRequired(): void
    {
        try {
            $this->service->preview(self::form(['member_name' => '  ']), $this->staff);
            $this->fail('Expected validation error');
        } catch (\StJulians\PaymentLinks\ValidationException $e) {
            $this->assertArrayHasKey('member_name', $e->fieldErrors());
        }
    }

    public function testReplacementIsAbortedIfOldLinkCannotBeDeactivated(): void
    {
        $first = $this->service->create(self::form(), $this->staff);
        $this->provider->failDeactivate = true;
        $second = $this->service->create(self::form(['amount' => '550.00', 'replace_request_ids' => [$first->id]]), $this->staff);

        $this->assertSame(PaymentRequest::STATUS_FAILED, $second->status);
        $this->assertNull($second->provider_link_id);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($first->id)->status);
        $this->assertCount(1, $this->provider->createCalls, 'no new link while the old one is live');
    }

    public function testCannotReplaceOrCancelAPaidRequest(): void
    {
        $first = $this->service->create(self::form(), $this->staff);
        $this->provider->pay($first->provider_link_id, 92500);

        try {
            $this->service->cancel($first->id, $this->staff);
            $this->fail('Expected already_paid');
        } catch (ServiceException $e) {
            $this->assertSame('already_paid', $e->errorCode());
        }
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->service->repository()->find($first->id)->status);
    }

    public function testRecordPaymentIsIdempotentAndChecksAmount(): void
    {
        $r = $this->service->create(self::form(), $this->staff);

        $wrong = new PaymentResult('pi_wrong', 100, 'GBP');
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->recordPayment($r, $wrong, 'test', 'evt_1')->status);

        $wrongCurrency = new PaymentResult('pi_eur', 92500, 'EUR');
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->recordPayment($r, $wrongCurrency, 'test', 'evt_2')->status);

        $ok = new PaymentResult('pi_ok', 92500, 'GBP');
        $paid = $this->service->recordPayment($r, $ok, 'test', 'evt_3');
        $this->assertSame(PaymentRequest::STATUS_PAID, $paid->status);
        $this->assertSame('pi_ok', $paid->provider_payment_ref);

        // Same event again, and the same payment via the status check: no change, no duplicate notice.
        $this->service->recordPayment($paid, $ok, 'test', 'evt_3');
        $this->service->recordPayment($paid, $ok, 'status_check', null);
        $events = array_column($this->service->repository()->events($r->id), 'event');
        $this->assertSame(1, count(array_keys($events, 'paid', true)));
        $this->assertNotContains('duplicate_payment', $events);
        $this->assertContains('payment_mismatch', $events);

        // A different second payment is flagged for a refund, not counted.
        $this->service->recordPayment($paid, new PaymentResult('pi_second', 92500, 'GBP'), 'test', 'evt_4');
        $this->assertContains('duplicate_payment', array_column($this->service->repository()->events($r->id), 'event'));
        $this->assertSame('pi_ok', $this->service->repository()->find($r->id)->provider_payment_ref);
    }

    public function testPaymentAfterCancelIsRecordedAndFlagged(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->service->cancel($r->id, $this->staff);
        $cancelled = $this->service->repository()->find($r->id);

        $paid = $this->service->recordPayment($cancelled, new PaymentResult('pi_late', 92500, 'GBP'), 'test', 'evt_late');
        $this->assertSame(PaymentRequest::STATUS_PAID, $paid->status);
        $this->assertContains('paid_after_cancel', array_column($this->service->repository()->events($r->id), 'event'));
    }

    public function testRefreshStatusMarksPaidFromProvider(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->refreshStatus($r->id, $this->staff)->status);
        $this->provider->pay($r->provider_link_id, 92500);
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->service->refreshStatus($r->id, $this->staff)->status);
    }

    public function testUnconfirmedRequestCannotBeCancelledBeforeRetry(): void
    {
        $this->provider->failNextCreate[] = ['Timed out', false, true];
        $r = $this->service->create(self::form(), $this->staff);
        $this->expectExceptionMessage('Retry it first');
        $this->service->cancel($r->id, $this->staff);
    }

    public function testSendEmailUsesWpMailWithHtmlAndDoesNotLogAddress(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $captured = null;
        $capture = static function ($null, $atts) use (&$captured) {
            $captured = $atts;
            return true; // short-circuit: nothing is sent
        };
        add_filter('pre_wp_mail', $capture, 10, 2);
        try {
            $this->service->sendEmail($r->id, $this->staff);
        } finally {
            remove_filter('pre_wp_mail', $capture, 10);
        }
        $this->assertSame('member@example.test', $captured['to']);
        $this->assertStringContainsString('£925.00', $captured['message']);
        $this->assertStringContainsString('M-1042', $captured['message']);
        $this->assertStringContainsString('stj_pay=' . $r->pay_token, $captured['message']);
        $this->assertStringContainsString('text/html', implode("\n", (array) $captured['headers']));
        $this->assertStringNotContainsString('member@example.test', wp_json_encode($this->service->repository()->events($r->id)));
    }

    public function testEmailsArePurgedFromClosedRequests(): void
    {
        global $wpdb;
        $open = $this->service->create(self::form(), $this->staff);
        $closed = $this->service->create(self::form(['member_reference' => 'M-2000']), $this->staff);
        $this->service->cancel($closed->id, $this->staff);
        $wpdb->query("UPDATE {$wpdb->prefix}stj_payment_requests SET updated_at = '2020-01-01 00:00:00'");

        $this->assertSame(1, $this->service->repository()->purgeEmails(90));
        $this->assertNull($this->service->repository()->find($closed->id)->email);
        $this->assertSame('member@example.test', $this->service->repository()->find($open->id)->email);
    }
}
