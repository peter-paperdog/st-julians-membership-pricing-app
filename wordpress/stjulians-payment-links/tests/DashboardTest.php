<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\Dashboard;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Provider\PaymentResult;
use StJulians\PaymentLinks\Schema;
use StJulians\PaymentLinks\ServiceException;
use StJulians\PaymentLinks\Tests\Support\TestCase;

final class DashboardTest extends TestCase
{
    public function testDashboardShowsMonthUnpaidExpiringAndRecentPayments(): void
    {
        $paid = $this->service->create(self::form(['member_reference' => 'M-paid']), $this->staff);
        $this->service->recordPayment($paid, $this->provider->pay($paid->provider_link_id, 92500), 'test', null);
        $soon = $this->service->create(self::form(['member_reference' => 'M-soon', 'amount' => '50.00']), $this->staff);
        $this->setRow($soon, ['expires_at' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)]);
        $this->service->create(self::form(['member_reference' => 'M-later', 'amount' => '20.00']), $this->staff);

        $d = (new Dashboard($this->service->repository()))->build('test');

        $this->assertSame(1, $d['month']['payments']);
        $this->assertSame(92500, $d['month']['received_pence']);
        $this->assertSame(2, $d['month']['outstanding']);
        $this->assertSame(7000, $d['month']['outstanding_pence']);
        $this->assertSame(['M-soon'], array_column($d['expiring'], 'member_reference'));
        $this->assertSame(['M-paid'], array_column($d['recent_paid'], 'member_reference'));
        $this->assertSame([], $d['attention']);
        $this->assertSame(0, (new Dashboard($this->service->repository()))->build('live')['month']['payments'], 'modes are kept apart');
    }

    public function testAttentionListsStuckRequestsRefundsAndRecentAlertsOncePerReason(): void
    {
        $failed = $this->service->create(self::form(['member_reference' => 'M-failed']), $this->staff);
        $this->setRow($failed, ['status' => 'failed']);
        $expired = $this->service->create(self::form(['member_reference' => 'M-expired']), $this->staff);
        $this->setRow($expired, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $twice = $this->service->create(self::form(['member_reference' => 'M-twice']), $this->staff);
        $this->service->recordPayment($twice, $this->provider->pay($twice->provider_link_id, 92500), 'test', 'evt_a');
        $this->service->recordPayment($this->find($twice), new PaymentResult('pi_2', 92500, 'GBP'), 'test', 'evt_b');
        $this->service->recordPayment($this->find($twice), new PaymentResult('pi_3', 92500, 'GBP'), 'test', 'evt_c');

        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
        $this->provider->failNextRefund[] = ['timeout', false, false];
        try {
            $this->service->refund($twice->id, ['idempotency_key' => wp_generate_uuid4(), 'amount' => '10.00', 'reason' => 'duplicate'], $this->staff);
            $this->fail('the refund should be unconfirmed');
        } catch (ServiceException $e) {
            $this->assertSame('refund_unconfirmed', $e->errorCode()); // shows on the dashboard after a few minutes
        }
        global $wpdb;
        $wpdb->query("UPDATE " . Schema::refundsTable() . " SET updated_at = '" . gmdate('Y-m-d H:i:s', time() - 600) . "'");

        $old = $this->service->create(self::form(['member_reference' => 'M-old']), $this->staff);
        $this->service->repository()->addEvent($old->id, 'receipt_failed', null);
        $wpdb->query($wpdb->prepare('UPDATE ' . Schema::eventsTable() . " SET created_at = %s WHERE request_id = %d AND event = 'receipt_failed'", gmdate('Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS), $old->id));

        $items = (new Dashboard($this->service->repository()))->build('test')['attention'];
        $lines = array_map(static fn ($i) => $i['request']['member_reference'] . ': ' . $i['reason'], $items);

        $this->assertContains('M-failed: Link could not be created: retry or cancel', $lines);
        $this->assertContains('M-expired: Expired but not deactivated yet: check that the hourly job runs', $lines);
        $this->assertContains('M-twice: Paid twice: refund one payment', $lines);
        $this->assertContains('M-twice: Refund of £10.00 not confirmed: open it and press Refund again', $lines);
        $this->assertSame(1, count(array_keys($lines, 'M-twice: Paid twice: refund one payment', true)), 'two duplicate payments, one line');
        $this->assertEmpty(array_filter($lines, static fn ($l) => str_starts_with($l, 'M-old')), 'alerts older than 14 days drop off');
    }

    public function testRestDashboardNeedsViewAccess(): void
    {
        Plugin::setService($this->service);
        try {
            wp_set_current_user($this->subscriber);
            $this->assertSame(403, rest_do_request(new \WP_REST_Request('GET', '/stj-payment-links/v1/dashboard'))->get_status());
            wp_set_current_user($this->staff);
            $res = rest_do_request(new \WP_REST_Request('GET', '/stj-payment-links/v1/dashboard'));
            $this->assertSame(200, $res->get_status());
            $this->assertSame('test', $res->get_data()['mode']);
        } finally {
            Plugin::setService(null);
            wp_set_current_user(0);
        }
    }

    private function setRow(PaymentRequest $r, array $changes): void
    {
        global $wpdb;
        $wpdb->update(Schema::requestsTable(), $changes, ['id' => $r->id]);
    }

    private function find(PaymentRequest $r): PaymentRequest
    {
        return $this->service->repository()->find($r->id);
    }
}
