<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Tests\Support\TestCase;

/**
 * The REST contract the staff app relies on: permissions, error shape, filters and caching.
 */
final class RestApiTest extends TestCase
{
    private int $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        Plugin::setService($this->service);
        $user = get_user_by('login', 'test-viewer');
        $this->viewer = $user ? $user->ID : wp_insert_user([
            'user_login' => 'test-viewer', 'user_pass' => wp_generate_password(24),
            'user_email' => 'test-viewer@example.test', 'role' => 'subscriber',
        ]);
        $u = new \WP_User($this->viewer);
        $u->add_cap('stj_view_payment_links');
        $u->remove_cap('stj_manage_payment_links');
    }

    protected function tearDown(): void
    {
        Plugin::setService(null);
        parent::tearDown();
    }

    private function rest(string $method, string $route, array $params = []): \WP_REST_Response
    {
        $req = new \WP_REST_Request($method, '/stj-payment-links/v1' . $route);
        foreach ($params as $k => $v) {
            $req->set_param($k, $v);
        }
        return rest_ensure_response(rest_do_request($req));
    }

    public function testViewOnlyStaffCanReadButNotChange(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        wp_set_current_user($this->viewer);

        $this->assertSame(200, $this->rest('GET', '/requests')->get_status());
        $this->assertSame(200, $this->rest('GET', "/requests/{$r->id}")->get_status());
        $this->assertSame(200, $this->rest('POST', "/requests/{$r->id}/refresh")->get_status());
        $this->assertFalse($this->rest('GET', '/config')->get_data()['can_manage']);

        foreach (['/requests/preview', '/requests', "/requests/{$r->id}/cancel", "/requests/{$r->id}/retry", "/requests/{$r->id}/send-email"] as $route) {
            $this->assertSame(403, $this->rest('POST', $route, self::form())->get_status(), $route);
        }
        $this->assertSame([], $this->provider->deactivateCalls);
    }

    public function testValidationErrorsListTheFields(): void
    {
        wp_set_current_user($this->staff);
        $res = $this->rest('POST', '/requests/preview', ['request_type' => 'new_membership', 'member_reference' => '', 'amount' => 'abc']);
        $this->assertSame(422, $res->get_status());
        $data = $res->get_data();
        $this->assertSame('invalid_request', $data['code']);
        $this->assertEqualsCanonicalizing(['member_reference', 'amount', 'secretary_approved'], array_keys($data['data']['fields']));
    }

    public function testOpenRequestConflictReturnsTheOpenRequests(): void
    {
        wp_set_current_user($this->staff);
        $first = $this->service->create(self::form(), $this->staff);
        $res = $this->rest('POST', '/requests', self::form());
        $this->assertSame(409, $res->get_status());
        $this->assertSame('open_request_exists', $res->get_data()['code']);
        $this->assertSame($first->public_id, $res->get_data()['data']['open_requests'][0]['public_id']);

        $preview = $this->rest('POST', '/requests/preview', self::form())->get_data();
        $this->assertCount(1, $preview['open_requests']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $preview['idempotency_key']);
    }

    public function testListFiltersSearchesAndIsNeverCached(): void
    {
        $a = $this->service->create(self::form(['member_reference' => 'M-1']), $this->staff);
        $b = $this->service->create(self::form(['member_reference' => 'BK/9', 'request_type' => 'booking_deposit']), $this->staff);
        $this->service->cancel($b->id, $this->staff);
        wp_set_current_user($this->viewer);

        $all = $this->rest('GET', '/requests');
        $this->assertSame(2, $all->get_data()['total']);
        $this->assertSame('no-store', $all->get_headers()['Cache-Control']);
        $this->assertSame('no-store', $this->rest('GET', '/config')->get_headers()['Cache-Control']);

        $cancelled = $this->rest('GET', '/requests', ['status' => 'cancelled'])->get_data();
        $this->assertSame([$b->public_id], array_column($cancelled['items'], 'public_id'));

        $this->assertSame([$a->public_id], array_column($this->rest('GET', '/requests', ['search' => 'M-1'])->get_data()['items'], 'public_id'));
        $this->assertSame([$b->public_id], array_column($this->rest('GET', '/requests', ['search' => $b->public_id])->get_data()['items'], 'public_id'));
        $this->assertSame(2, $this->rest('GET', '/requests', ['status' => 'bogus'])->get_data()['total'], 'unknown status = no filter');
    }

    public function testRefundEndpointNeedsTheRefundCapability(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->service->recordPayment($r, $this->provider->pay($r->provider_link_id, 92500), 'test', null);
        $body = ['amount' => '10.00', 'reason' => 'duplicate', 'idempotency_key' => wp_generate_uuid4()];

        (new \WP_User($this->staff))->remove_cap('stj_refund_payment_links');
        wp_set_current_user(0);
        wp_set_current_user($this->staff);
        $this->assertSame(403, $this->rest('POST', "/requests/{$r->id}/refund", $body)->get_status());
        $this->assertFalse($this->rest('GET', '/config')->get_data()['can_refund']);

        (new \WP_User($this->staff))->add_cap('stj_refund_payment_links');
        wp_set_current_user(0);
        wp_set_current_user($this->staff);
        $res = $this->rest('POST', "/requests/{$r->id}/refund", $body);
        $this->assertSame(200, $res->get_status(), wp_json_encode($res->get_data()));
        $this->assertSame(1000, $res->get_data()['refunded_pence']);
        $this->assertSame('succeeded', $res->get_data()['refunds'][0]['status']);
        (new \WP_User($this->staff))->remove_cap('stj_refund_payment_links');
    }

    public function testUnknownRequestIs404(): void
    {
        wp_set_current_user($this->staff);
        $this->assertSame(404, $this->rest('GET', '/requests/999999')->get_status());
        $this->assertSame(404, $this->rest('POST', '/requests/999999/cancel')->get_status());
    }
}
