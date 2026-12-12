<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Report;
use StJulians\PaymentLinks\Schema;
use StJulians\PaymentLinks\ServiceException;
use StJulians\PaymentLinks\Tests\Support\TestCase;

final class ReportTest extends TestCase
{
    private Report $report;

    protected function setUp(): void
    {
        parent::setUp();
        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
        $this->report = new Report($this->service->repository());
    }

    public function testUkDaysAreConvertedToUtcIncludingSummerTime(): void
    {
        $this->assertSame(['2026-01-01 00:00:00', '2026-02-01 00:00:00'], Report::utcRange('2026-01-01', '2026-01-31'));
        $this->assertSame(['2026-06-30 23:00:00', '2026-07-31 23:00:00'], Report::utcRange('2026-07-01', '2026-07-31'));
        foreach ([['2026-02-30', '2026-03-01'], ['2026-03-02', '2026-03-01'], ['', '2026-03-01'], ['2020-01-01', '2026-01-01']] as [$from, $to]) {
            try {
                Report::utcRange($from, $to);
                $this->fail("$from..$to should be refused");
            } catch (ServiceException $e) {
                $this->assertSame('invalid_range', $e->errorCode());
            }
        }
    }

    public function testSummaryCountsMoneyInAndOutPerTypeOnTheirOwnDays(): void
    {
        // 30 June 23:30 UTC is 1 July 00:30 in the UK: a July payment.
        $july = $this->paid(self::form(['member_reference' => 'M-1']), '2026-06-30 23:30:00');
        $this->paid(self::form(['member_reference' => 'M-2', 'amount' => '100.00']), '2026-07-15 10:00:00');
        $this->paid(self::form(['request_type' => 'booking_deposit', 'member_reference' => 'BK/1', 'amount' => '250.00']), '2026-07-20 10:00:00');
        $this->paid(self::form(['member_reference' => 'M-3']), '2026-06-30 22:30:00'); // 30 June in the UK: not July
        $this->service->create(self::form(['member_reference' => 'M-open', 'amount' => '50.00']), $this->staff); // still unpaid

        $this->refund($july, '25.00', '2026-07-21 09:00:00');
        $this->refund($july, '10.00', '2026-08-02 09:00:00'); // August: not in the July report

        $s = $this->report->summary('2026-07-01', '2026-07-31', 'test');
        $byType = array_column($s['rows'], null, 'request_type');

        $this->assertSame(2, $byType['membership_renewal']['payments']);
        $this->assertSame(102500, $byType['membership_renewal']['received_pence']);
        $this->assertSame(1, $byType['membership_renewal']['refunds']);
        $this->assertSame(2500, $byType['membership_renewal']['refunded_pence']);
        $this->assertSame(100000, $byType['membership_renewal']['net_pence']);
        $this->assertSame(1, $byType['membership_renewal']['outstanding']);
        $this->assertSame(5000, $byType['membership_renewal']['outstanding_pence']);
        $this->assertSame(25000, $byType['booking_deposit']['received_pence']);
        $this->assertSame(0, $byType['new_membership']['payments']);

        $this->assertSame(['payments' => 3, 'received_pence' => 127500, 'refunds' => 1, 'refunded_pence' => 2500, 'net_pence' => 125000, 'outstanding' => 1, 'outstanding_pence' => 5000], $s['total']);
        $this->assertSame(0, $this->report->summary('2026-07-01', '2026-07-31', 'live')['total']['payments'], 'test payments never appear in a live report');
    }

    public function testCsvIsReadyForSpreadsheetsAndSafeFromFormulas(): void
    {
        $r = $this->paid(self::form(['member_reference' => 'M-1']), '2026-07-01 08:05:00');
        $this->refund($r, '25.00', '2026-07-02 12:00:00', 'other', '=HYPERLINK("http://evil.test","x")');

        $csv = Report::csv($this->report->transactions('2026-07-01', '2026-07-31', 'test'), 'test');
        $this->assertStringStartsWith("\xEF\xBB\xBF" . 'Date,Time,Type,"Payment request"', $csv);
        $lines = explode("\r\n", trim(substr($csv, 3)));
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('2026-07-01,09:05,Payment,' . $r->public_id . ',"Membership renewal","Jane Member",M-1,925.00,GBP,"Part refunded",', $lines[1]);
        $this->assertStringContainsString(',-25.00,GBP,Refunded,', $lines[2]);
        $this->assertStringContainsString('"Other: =HYPERLINK(""http://evil.test"",""x"")"', $lines[2], 'quoted, and not at the start of the cell');

        $evil = ['at' => '2026-07-01 08:00:00', 'kind' => 'Refund', 'public_id' => 'X', 'type' => 'T', 'reference' => '+1', 'amount_pence' => -100,
            'currency' => 'GBP', 'status' => 'Refunded', 'provider_ref' => '@x', 'staff' => '=cmd|calc', 'note' => "-2\nline"];
        $line = explode("\r\n", Report::csv([$evil], 'live'))[1];
        $this->assertSame("2026-07-01,09:00,Refund,X,T,,'+1,-1.00,GBP,Refunded,'@x,Live,'=cmd|calc,\"'-2 line\"", $line, 'text cells cannot start a formula; amounts stay numbers');
        $this->assertStringNotContainsString('member@example.test', $csv);
        $this->assertSame('stjulians-payments-2026-07-01-to-2026-07-31-TEST.csv', Report::filename('2026-07-01', '2026-07-31', 'test'));
    }

    public function testRestReportNeedsViewAccessAndAuditsExports(): void
    {
        Plugin::setService($this->service);
        try {
            $this->paid(self::form(), '2026-07-01 08:00:00');
            $params = ['from' => '2026-07-01', 'to' => '2026-07-31'];

            wp_set_current_user($this->subscriber);
            $this->assertSame(403, $this->rest('/reports/summary', $params)->get_status());
            $this->assertSame(403, $this->rest('/reports/export', $params)->get_status());

            wp_set_current_user($this->staff);
            $summary = $this->rest('/reports/summary', $params);
            $this->assertSame(200, $summary->get_status());
            $this->assertSame('test', $summary->get_data()['mode'], 'defaults to the configured provider mode');
            $this->assertSame('no-store', $summary->get_headers()['Cache-Control']);
            $listed = $summary->get_data()['transactions'];
            $this->assertCount(1, $listed, 'the screen lists the period\'s payments');
            $this->assertSame('Payment', $listed[0]['kind']);
            $this->assertIsInt($listed[0]['request_id']);
            $this->assertMatchesRegularExpression('/T\d\d:\d\d:\d\d\+00:00$/', $listed[0]['at'], 'ISO 8601 in UTC');
            $this->assertStringNotContainsString('@', wp_json_encode($listed), 'no member email addresses');

            $export = $this->rest('/reports/export', $params)->get_data();
            $this->assertSame(1, $export['rows']);
            $this->assertStringContainsString('925.00', $export['csv']);

            global $wpdb;
            $audit = $wpdb->get_row("SELECT * FROM " . Schema::eventsTable() . " WHERE event = 'report_exported' ORDER BY id DESC LIMIT 1");
            $this->assertSame((string) $this->staff, (string) $audit->user_id);
            $this->assertNull($audit->request_id);

            $this->assertSame(400, $this->rest('/reports/summary', ['from' => '2026-07-31', 'to' => '2026-07-01'])->get_status());
            $this->assertSame(400, $this->rest('/reports/summary', $params + ['mode' => 'other'])->get_status());
        } finally {
            Plugin::setService(null);
            wp_set_current_user(0);
        }
    }

    private function rest(string $route, array $params): \WP_REST_Response
    {
        $req = new \WP_REST_Request('GET', '/stj-payment-links/v1' . $route);
        foreach ($params as $k => $v) {
            $req->set_param($k, $v);
        }
        return rest_ensure_response(rest_do_request($req));
    }

    private function paid(array $form, string $paidAtUtc): PaymentRequest
    {
        $r = $this->service->create($form, $this->staff);
        $r = $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, $r->amount_pence), 'test', null);
        global $wpdb;
        $wpdb->update(Schema::requestsTable(), ['paid_at' => $paidAtUtc], ['id' => $r->id]);
        return $this->service->repository()->find($r->id);
    }

    private function refund(PaymentRequest $r, string $amount, string $atUtc, string $reason = 'requested_by_customer', string $note = ''): void
    {
        $this->service->refund($r->id, ['idempotency_key' => wp_generate_uuid4(), 'amount' => $amount, 'reason' => $reason, 'note' => $note], $this->staff);
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE ' . Schema::refundsTable() . ' SET created_at = %s WHERE request_id = %d ORDER BY id DESC LIMIT 1', $atUtc, $r->id));
    }
}
