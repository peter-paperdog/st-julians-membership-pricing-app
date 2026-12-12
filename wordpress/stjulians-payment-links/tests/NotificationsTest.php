<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\EmailTemplate;
use StJulians\PaymentLinks\Notifier;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\PaymentRequestService;
use StJulians\PaymentLinks\Provider\PaymentResult;
use StJulians\PaymentLinks\Repository;
use StJulians\PaymentLinks\Tests\Support\TestCase;
use StJulians\PaymentLinks\ValidationException;

final class NotificationsTest extends TestCase
{
    // ---- Payment received -------------------------------------------------------------------

    public function testPaymentNotifiesTheCreatorAndSendsTheMemberAReceiptOnce(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertSame([], $this->mails, 'creating a request sends nothing by itself');

        $payment = $this->provider->pay($r->provider_link_id, 92500);
        $this->service->recordPayment($r, $payment, 'webhook', 'evt_paid_1');
        // The same payment again (webhook retry, status check): no second round of emails.
        $this->service->recordPayment($this->find($r), $payment, 'status_check', null);

        $staff = $this->mailsAbout('[Payment links] Paid:');
        $this->assertCount(1, $staff);
        $this->assertSame(['test-staff@example.test'], (array) $staff[0]['to']);
        $this->assertStringContainsString('Jane Member', $staff[0]['subject']);
        $this->assertStringContainsString('Membership number', $staff[0]['message']);
        $this->assertStringContainsString('page=stj-payment-links#/request/' . $r->id, $staff[0]['message']);
        $this->assertStringContainsString('Test – no real money', $staff[0]['message']);
        $this->assertStringNotContainsString('member@example.test', $staff[0]['message'], 'staff emails leave out the member address');

        $receipts = $this->mailsAbout('payment received');
        $this->assertCount(1, $receipts);
        $this->assertSame('member@example.test', $receipts[0]['to']);
        $this->assertStringContainsString('£925.00', $receipts[0]['message']);
        $this->assertStringNotContainsString('stj_pay=', $receipts[0]['message'], 'a receipt has no pay link');

        $events = $this->eventNames($r);
        $this->assertContains('staff_notified', $events);
        $this->assertContains('receipt_sent', $events);
        $this->assertStringNotContainsString('@', wp_json_encode($this->service->repository()->events($r->id)));
    }

    public function testConfiguredRecipientsAreAddedAndDeduplicated(): void
    {
        $this->assertSame([], Notifier::configuredRecipients(), 'not configured in the test site');
        $notifier = new class extends Notifier {
            public function staffRecipients(PaymentRequest $r): array
            {
                return array_values(array_unique([...parent::staffRecipients($r), 'secretary@example.test', 'test-staff@example.test']));
            }
        };
        $service = new PaymentRequestService(new Repository(), $this->provider, $notifier);
        $r = $service->create(self::form(), $this->staff);
        $service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'webhook', 'evt_paid_2');

        $staff = $this->mailsAbout('[Payment links] Paid:');
        $this->assertSame(['test-staff@example.test', 'secretary@example.test'], (array) $staff[0]['to']);
    }

    public function testNoReceiptWithoutEmailAndCreatorWithoutAccessIsNotNotified(): void
    {
        $r = $this->service->create(self::form(['email' => '']), $this->staff);
        (new \WP_User($this->staff))->remove_cap('stj_view_payment_links');
        wp_set_current_user($this->staff);
        try {
            $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'webhook', 'evt_paid_3');
        } finally {
            (new \WP_User($this->staff))->add_cap('stj_view_payment_links');
            wp_set_current_user(0);
        }
        $this->assertSame([], $this->mails);
        $this->assertSame(PaymentRequest::STATUS_PAID, $this->find($r)->status);
    }

    public function testAMailFailureIsRecordedAndDoesNotStopThePayment(): void
    {
        $fail = static fn () => false;
        add_filter('pre_wp_mail', $fail, 20);
        try {
            $r = $this->service->create(self::form(), $this->staff);
            $paid = $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'webhook', 'evt_paid_4');
        } finally {
            remove_filter('pre_wp_mail', $fail, 20);
        }
        $this->assertSame(PaymentRequest::STATUS_PAID, $paid->status);
        $this->assertContains('staff_notify_failed', $this->eventNames($r));
        $this->assertContains('receipt_failed', $this->eventNames($r));
    }

    public function testPaymentAfterCancellationAlertsStaffWithoutAReceipt(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->service->cancel($r->id, $this->staff);
        $this->service->recordPayment($this->find($r), new PaymentResult('pi_late', 92500, 'GBP'), 'webhook', 'evt_late');

        $this->assertCount(1, $this->mailsAbout('Paid after cancellation'));
        $this->assertStringContainsString('refund', $this->mailsAbout('Paid after cancellation')[0]['message']);
        $this->assertSame([], $this->mailsAbout('payment received'));
    }

    // ---- Alerts -----------------------------------------------------------------------------

    public function testAmountMismatchAlertsStaffOnceEvenWhenSeenAgain(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $wrong = new PaymentResult('pi_wrong_amount', 100, 'GBP');
        $this->service->recordPayment($r, $wrong, 'webhook', 'evt_mm_1');
        $this->service->recordPayment($r, $wrong, 'webhook', 'evt_mm_1'); // webhook retry
        $this->service->recordPayment($r, $wrong, 'status_check', null);  // seen again by a status check

        $alerts = $this->mailsAbout('Check payment');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('NOT been marked as paid', $alerts[0]['message']);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->find($r)->status);
    }

    public function testSecondPaymentAndDashboardRefundAlertStaff(): void
    {
        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
        $r = $this->service->create(self::form(), $this->staff);
        $first = $this->provider->pay($r->provider_link_id, 92500);
        $this->service->recordPayment($r, $first, 'webhook', 'evt_d_1');
        $this->service->recordPayment($this->find($r), new PaymentResult('pi_second', 92500, 'GBP'), 'webhook', 'evt_d_2');
        $this->assertCount(1, $this->mailsAbout('Second payment'));

        $this->provider->dashboardRefund($first->reference, 2500);
        $this->service->refreshStatus($r->id, $this->staff);
        $this->service->refreshStatus($r->id, $this->staff);
        $this->assertCount(1, $this->mailsAbout('Refund made in the dashboard'));
        $this->assertStringContainsString('£25.00', $this->mailsAbout('Refund made in the dashboard')[0]['message']);
    }

    public function testRefundFromTheStaffScreenSendsNoAlert(): void
    {
        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
        $r = $this->service->create(self::form(), $this->staff);
        $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'webhook', 'evt_r_1');
        $this->service->refund($r->id, ['idempotency_key' => wp_generate_uuid4(), 'amount' => '10.00', 'reason' => 'duplicate'], $this->staff);
        $this->service->refreshStatus($r->id, $this->staff);
        $this->assertSame([], $this->mailsAbout('Refund made in the dashboard'));
    }

    // ---- Reminders --------------------------------------------------------------------------

    public function testReminderIsScheduledBeforeExpiryAndNeedsAnEmail(): void
    {
        $r = $this->service->create(self::form(['reminder' => true]), $this->staff);
        $this->assertEqualsWithDelta(time() + 11 * DAY_IN_SECONDS, strtotime($r->remind_at . ' UTC'), 5);

        $never = $this->service->create(self::form(['member_reference' => 'M-2', 'reminder' => true, 'expires_in_days' => 0]), $this->staff);
        $this->assertEqualsWithDelta(time() + 7 * DAY_IN_SECONDS, strtotime($never->remind_at . ' UTC'), 5);

        $none = $this->service->create(self::form(['member_reference' => 'M-3']), $this->staff);
        $this->assertNull($none->remind_at);

        $preview = $this->service->preview(self::form(['reminder' => true, 'expires_in_days' => 7]), $this->staff);
        $this->assertTrue($preview['request']['reminder']);
        $this->assertEqualsWithDelta(time() + 4 * DAY_IN_SECONDS, strtotime($preview['request']['remind_at']), 5);

        try {
            $this->service->validate(self::form(['reminder' => true, 'email' => '']));
            $this->fail('a reminder without an email address should be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reminder', $e->fieldErrors());
        }
    }

    public function testDueRemindersAreSentOnceAndOnlyForActiveUnpaidLinks(): void
    {
        $due = $this->service->create(self::form(['reminder' => true]), $this->staff);
        $notYet = $this->service->create(self::form(['member_reference' => 'M-2', 'reminder' => true]), $this->staff);
        $paid = $this->service->create(self::form(['member_reference' => 'M-3', 'reminder' => true]), $this->staff);
        $cancelled = $this->service->create(self::form(['member_reference' => 'M-4', 'reminder' => true]), $this->staff);
        $past = gmdate('Y-m-d H:i:s', time() - 60);
        foreach ([$due, $paid, $cancelled] as $r) {
            $this->setRow($r, ['remind_at' => $past]);
        }
        $this->service->recordPayment($this->find($paid), $this->provider->pay($paid->provider_link_id, 92500), 'webhook', 'evt_rem');
        $this->service->cancel($cancelled->id, $this->staff);
        $this->mails = [];

        $this->assertSame(1, $this->service->sendDueReminders());
        $this->assertSame(0, $this->service->sendDueReminders(), 'a reminder goes once');

        $reminders = $this->mailsAbout('reminder');
        $this->assertCount(1, $reminders);
        $this->assertSame('member@example.test', $reminders[0]['to']);
        $this->assertStringContainsString('stj_pay=' . $due->pay_token, $reminders[0]['message']);
        $this->assertStringContainsString('valid until', $reminders[0]['message']);
        $this->assertNotNull($this->find($due)->reminded_at);
        $this->assertContains('reminder_sent', $this->eventNames($due));
        $this->assertNull($this->find($notYet)->reminded_at);
    }

    public function testReminderSkipsAnErasedEmailAndRecordsAFailedSend(): void
    {
        $erased = $this->service->create(self::form(['reminder' => true]), $this->staff);
        $this->setRow($erased, ['remind_at' => gmdate('Y-m-d H:i:s', time() - 60), 'email' => null]);
        $this->assertSame(0, $this->service->sendDueReminders());

        $failing = $this->service->create(self::form(['member_reference' => 'M-2', 'reminder' => true]), $this->staff);
        $this->setRow($failing, ['remind_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $fail = static fn () => false;
        add_filter('pre_wp_mail', $fail, 20);
        try {
            $this->assertSame(0, $this->service->sendDueReminders());
        } finally {
            remove_filter('pre_wp_mail', $fail, 20);
        }
        $this->assertContains('reminder_failed', $this->eventNames($failing));
        $this->assertSame(0, $this->service->sendDueReminders(), 'not retried, so the member is never spammed');
    }

    public function testMemberEmailsShareOneLayoutAndHaveTextParts(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        foreach ([EmailTemplate::build($r), EmailTemplate::reminder($r)] as $mail) {
            $this->assertStringContainsString('Dear Jane Member,', $mail['text']);
            $this->assertStringContainsString('Pay securely: ', $mail['text']);
            $this->assertStringContainsString('<strong>£925.00</strong>', $mail['html']);
            $this->assertStringContainsString('St Julians Club', $mail['html']);
        }
        $this->assertStringNotContainsString('Pay securely', EmailTemplate::receipt($r)['text']);
    }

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
