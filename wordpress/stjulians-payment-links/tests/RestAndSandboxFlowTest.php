<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Provider\SandboxProvider;
use StJulians\PaymentLinks\PublicPage\PayPage;
use StJulians\PaymentLinks\Tests\Support\TestCase;

/**
 * End to end through the REST API with the local sandbox provider: what the Angular app does.
 */
final class RestAndSandboxFlowTest extends TestCase
{
    private function rest(string $method, string $route, array $body = []): \WP_REST_Response
    {
        $req = new \WP_REST_Request($method, '/stj-payment-links/v1' . $route);
        foreach ($body as $k => $v) {
            $req->set_param($k, $v);
        }
        return rest_ensure_response(rest_do_request($req));
    }

    private function createVia(array $form): array
    {
        wp_set_current_user($this->staff);
        $preview = $this->rest('POST', '/requests/preview', $form);
        $this->assertSame(200, $preview->get_status(), wp_json_encode($preview->get_data()));
        $res = $this->rest('POST', '/requests', $form + ['idempotency_key' => $preview->get_data()['idempotency_key']]);
        $this->assertSame(200, $res->get_status(), wp_json_encode($res->get_data()));
        return $res->get_data();
    }

    public function testAnonymousAndUnauthorisedUsersCannotCreateLinks(): void
    {
        $form = self::form();
        wp_set_current_user(0);
        $this->assertSame(401, $this->rest('POST', '/requests', $form)->get_status());
        $this->assertSame(401, $this->rest('GET', '/requests')->get_status());

        wp_set_current_user($this->subscriber);
        $this->assertSame(403, $this->rest('POST', '/requests/preview', $form)->get_status());
        $this->assertSame(403, $this->rest('POST', '/requests', $form)->get_status());
        $this->assertSame(403, $this->rest('GET', '/config')->get_status());

        global $wpdb;
        $this->assertSame('0', (string) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}stj_payment_requests"));
    }

    public function testMembershipFeeAndBookingDepositInSandbox(): void
    {
        wp_set_current_user($this->staff);
        $config = $this->rest('GET', '/config')->get_data();
        $this->assertSame('sandbox', $config['provider']['id']);
        $this->assertSame('test', $config['provider']['mode']);

        $fee = $this->createVia(['request_type' => 'new_membership', 'member_name' => 'New Member', 'member_reference' => 'NEW-2026-031', 'amount' => '1,125.00', 'email' => '', 'secretary_approved' => true]);
        $deposit = $this->createVia(['request_type' => 'booking_deposit', 'member_name' => 'Jane Member', 'member_reference' => 'BK/2026/118', 'amount' => '250', 'email' => 'member@example.test', 'secretary_approved' => false]);

        foreach ([[$fee, 112500, '£1,125.00'], [$deposit, 25000, '£250.00']] as [$data, $pence, $formatted]) {
            $this->assertSame('active', $data['status']);
            $this->assertSame($pence, $data['amount_pence']);
            $this->assertSame('GBP', $data['currency']);
            $this->assertStringContainsString('stj_pay=', $data['payment_url']);
            $this->assertStringContainsString($formatted, $data['email_text']);
            $this->assertStringContainsString($data['public_id'], $data['email_text']);

            $request = Plugin::service()->repository()->find($data['id']);
            $page = PayPage::body($request);
            $this->assertStringContainsString($formatted . ' GBP', $page);
            $this->assertStringContainsString(esc_html($request->member_reference), $page);
            $this->assertStringContainsString($request->public_id, $page);
            $this->assertStringNotContainsString('member@example.test', $page);

            // The sandbox "checkout" charges the stored amount in GBP.
            $link = SandboxProvider::link($request->provider_link_id);
            $this->assertSame($pence, $link['amount_pence']);
            $this->assertSame('GBP', $link['currency']);
        }

        // Searchable by member reference and by request id.
        $this->assertSame(1, $this->rest('GET', '/requests', ['search' => 'BK/2026/118'])->get_data()['total']);
        $this->assertSame(1, $this->rest('GET', '/requests', ['search' => $fee['public_id']])->get_data()['total']);
    }

    public function testPaidLinkCannotBePaidAgainOrReplacedByANewActiveLink(): void
    {
        $data = $this->createVia(['request_type' => 'membership_renewal', 'member_name' => 'Jane Member', 'member_reference' => 'M-1042', 'amount' => '925', 'email' => '', 'secretary_approved' => false]);
        $request = Plugin::service()->repository()->find($data['id']);

        $payment = SandboxProvider::pay($request->provider_link_id);
        $this->assertNotNull($payment);
        Plugin::service()->recordPayment($request, $payment, 'sandbox_checkout', 'sbx_evt_' . $payment->reference);

        // Re-opening the paid link: the sandbox refuses a second charge…
        $this->assertNull(SandboxProvider::pay($request->provider_link_id));
        // …and the member page says it is paid, with no pay button.
        $paid = Plugin::service()->repository()->find($data['id']);
        $this->assertSame('paid', $paid->status);
        $this->assertStringContainsString('Payment received', PayPage::body($paid));
        $this->assertStringNotContainsString('go=1', PayPage::body($paid));

        // Retrying, cancelling and refreshing a paid request create nothing new.
        $this->assertSame('paid', $this->rest('POST', '/requests/' . $data['id'] . '/retry')->get_data()['status']);
        $this->assertSame(409, $this->rest('POST', '/requests/' . $data['id'] . '/cancel')->get_status());
        $this->assertSame('paid', $this->rest('POST', '/requests/' . $data['id'] . '/refresh')->get_data()['status']);
        $this->assertCount(0, Plugin::service()->repository()->findOpenFor('membership_renewal', 'M-1042'));
        $events = array_column(Plugin::service()->repository()->events($data['id']), 'event');
        $this->assertSame(1, count(array_keys($events, 'paid', true)));
    }

    public function testDoubleClickedCreateReturnsOneRequest(): void
    {
        wp_set_current_user($this->staff);
        $form = ['request_type' => 'booking_deposit', 'member_name' => 'Jane Member', 'member_reference' => 'BK-9', 'amount' => '100', 'email' => '', 'secretary_approved' => false];
        $key = $this->rest('POST', '/requests/preview', $form)->get_data()['idempotency_key'];
        $a = $this->rest('POST', '/requests', $form + ['idempotency_key' => $key])->get_data();
        $b = $this->rest('POST', '/requests', $form + ['idempotency_key' => $key])->get_data();
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame($a['payment_url'], $b['payment_url']);
        $this->assertSame(1, $this->rest('GET', '/requests', ['search' => 'BK-9'])->get_data()['total']);
    }

    public function testCancelledLinkNoLongerForwardsToCheckout(): void
    {
        $data = $this->createVia(['request_type' => 'booking_deposit', 'member_name' => 'Jane Member', 'member_reference' => 'BK-10', 'amount' => '100', 'email' => '', 'secretary_approved' => false]);
        $res = $this->rest('POST', '/requests/' . $data['id'] . '/cancel');
        $this->assertSame('cancelled', $res->get_data()['status']);
        $this->assertNull($res->get_data()['payment_url']);

        $request = Plugin::service()->repository()->find($data['id']);
        $this->assertStringContainsString('no longer active', PayPage::body($request));
        $this->assertNull(SandboxProvider::pay($request->provider_link_id), 'deactivated at the provider');
    }
}
