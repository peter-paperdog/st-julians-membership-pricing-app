<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\ServiceException;
use StJulians\PaymentLinks\Tests\Support\TestCase;
use StJulians\PaymentLinks\ValidationException;

final class ServiceEdgeCasesTest extends TestCase
{
    public function testRequestFromAnotherModeIsNotManagedHere(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'stj_payment_requests', ['provider_mode' => 'live'], ['id' => $r->id]);

        foreach (['cancel', 'retry', 'refreshStatus'] as $method) {
            try {
                $this->service->$method($r->id, $this->staff);
                if ($method !== 'retry') {
                    $this->fail("{$method} should refuse a request from another mode");
                }
            } catch (ServiceException $e) {
                $this->assertSame('provider_changed', $e->errorCode(), $method);
            }
        }
        $this->assertSame([], $this->provider->deactivateCalls);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
    }

    public function testCancelIsRefusedWhenThePaymentStatusCannotBeChecked(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->provider->failFetch = true;
        $this->assertServiceError('provider_error', fn () => $this->service->cancel($r->id, $this->staff));
        $this->assertServiceError('provider_error', fn () => $this->service->refreshStatus($r->id, $this->staff));
        $this->assertSame([], $this->provider->deactivateCalls, 'never deactivate without knowing whether it was paid');
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->repository()->find($r->id)->status);
    }

    public function testCancelFindsALatePaymentAndRecordsItInstead(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->provider->pay($r->provider_link_id, 92500);
        $this->assertServiceError('already_paid', fn () => $this->service->cancel($r->id, $this->staff));
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->service->repository()->find($r->id)->status);
    }

    public function testFailedRequestCanBeReplacedAndIsCancelled(): void
    {
        $this->provider->failNextCreate[] = ['Card payments not enabled', true, false];
        $failed = $this->service->create(self::form(), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_FAILED, $failed->status);

        $new = $this->service->create(self::form(['replace_request_ids' => [$failed->id]]), $this->staff);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $new->status);
        $this->assertSame(PaymentRequest::STATUS_CANCELLED, $this->service->repository()->find($failed->id)->status);
        $this->assertSame([], $this->provider->deactivateCalls, 'a failed request has no link to deactivate');
    }

    public function testEmailNeedsAnActiveRequestWithAnAddress(): void
    {
        $noEmail = $this->service->create(self::form(['email' => '', 'member_reference' => 'M-2']), $this->staff);
        $this->assertServiceError('no_email', fn () => $this->service->sendEmail($noEmail->id, $this->staff));

        $r = $this->service->create(self::form(), $this->staff);
        $this->service->cancel($r->id, $this->staff);
        $this->assertServiceError('not_active', fn () => $this->service->sendEmail($r->id, $this->staff));
    }

    public function testValidationRules(): void
    {
        $this->assertSame('M 1042', $this->service->validate(self::form(['member_reference' => "  M \t 1042 "]))['member_reference']);
        $this->assertSame('member@example.test', $this->service->validate(self::form(['email' => ' Member@Example.TEST ']))['email']);

        foreach ([
            ['member_reference', '<script>'],
            ['member_reference', str_repeat('A', 41)],
            ['member_reference', '-leading-dash'],
            ['amount', '0.10'],
            ['amount', '-5'],
            ['email', 'not-an-email'],
            ['request_type', 'donation'],
        ] as [$field, $value]) {
            try {
                $this->service->validate(self::form([$field => $value]));
                $this->fail("{$field}={$value} should be rejected");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->data()['fields'], "{$field}={$value}");
            }
        }
    }

    public function testMaximumAmountFollowsTheFilter(): void
    {
        $limit = static fn () => 50000;
        add_filter('stj_paylinks_max_pence', $limit);
        try {
            $this->service->validate(self::form(['amount' => '500.00']));
            $this->expectException(ValidationException::class);
            $this->service->validate(self::form(['amount' => '500.01']));
        } finally {
            remove_filter('stj_paylinks_max_pence', $limit);
        }
    }

    private function assertServiceError(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected {$code}");
        } catch (ServiceException $e) {
            $this->assertSame($code, $e->errorCode());
        }
    }
}
