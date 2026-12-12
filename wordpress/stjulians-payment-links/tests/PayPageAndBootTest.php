<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\Admin\AdminPage;
use StJulians\PaymentLinks\PaymentRequest;
use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\PublicPage\PayPage;
use StJulians\PaymentLinks\Tests\Support\TestCase;

final class PayPageAndBootTest extends TestCase
{
    public function testBootDoesNotReadTheProviderConfiguration(): void
    {
        // wp-config.php lines placed after wp-settings.php are defined only after plugins_loaded:
        // booting must not build the service (which reads STJ_PAYLINKS_*) that early.
        Plugin::setService(null);
        Plugin::boot();
        $property = new \ReflectionProperty(Plugin::class, 'service');
        $this->assertNull($property->getValue(), 'Plugin::boot() built the service eagerly');
    }

    public function testPaymentStaffRoleOnlyGetsPaymentLinksAndLandsThere(): void
    {
        Plugin::activate();
        $role = get_role(Plugin::STAFF_ROLE);
        $this->assertNotNull($role);
        $this->assertTrue($role->has_cap('stj_manage_payment_links'));
        $this->assertFalse($role->has_cap('edit_posts'));

        $id = self::user('test-payment-staff', Plugin::STAFF_ROLE, true);
        $editor = self::user('test-editor', 'editor', true);
        $this->assertStringContainsString('page=stj-payment-links', apply_filters('login_redirect', admin_url(), '', get_userdata($id)));
        $this->assertSame(admin_url(), apply_filters('login_redirect', admin_url(), '', get_userdata($editor)));
    }

    public function testPaymentStaffDoNotSeeOtherPluginsNotices(): void
    {
        Plugin::activate();
        $notice = static function (): void {
            echo 'Licence warning';
        };
        foreach (['test-payment-staff' => [Plugin::STAFF_ROLE, false], 'test-editor' => ['editor', true]] as $login => [$role, $sees]) {
            wp_set_current_user(self::user($login, $role, true));
            add_action('admin_notices', $notice);
            AdminPage::hideNoticesFromPaymentStaff();
            $this->assertSame($sees, has_action('admin_notices', $notice) !== false, $login);
            remove_all_actions('admin_notices');
        }
    }

    public function testActiveTestModeRequestShowsPayButtonAndTestBanner(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $html = PayPage::body($r);
        $this->assertStringContainsString('Pay £925.00 securely', $html);
        $this->assertStringContainsString('Test mode', $html);
        $this->assertStringContainsString('M-1042', $html);
        $this->assertStringContainsString('Jane Member', $html);
        $this->assertStringNotContainsString('member@example.test', $html, 'the pay page must not show the email');
        $this->assertStringNotContainsString($r->provider_url, $html, 'the checkout URL is only reached through ?go=1');
    }

    public function testLiveRequestHasNoTestBanner(): void
    {
        $r = $this->withRow($this->service->create(self::form(), $this->staff), ['provider' => 'stripe', 'provider_mode' => 'live']);
        $this->assertStringNotContainsString('Test mode', PayPage::body($r));
    }

    public function testClosedRequestsExplainTheirState(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertStringContainsString('Payment received', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_PAID])));
        $this->assertStringNotContainsString('receipt', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_PAID, 'email' => null])));
        $this->assertStringContainsString('A receipt is on its way', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_PAID, 'email' => 'member@example.test'])));
        $this->assertStringContainsString('no longer active', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_CANCELLED])));
        $this->assertStringContainsString('not ready yet', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_CREATING])));
        foreach ([PaymentRequest::STATUS_PAID, PaymentRequest::STATUS_CANCELLED, PaymentRequest::STATUS_CREATING] as $status) {
            $this->assertStringNotContainsString('go=1', PayPage::body($this->withRow($r, ['status' => $status])));
        }
    }

    public function testReturnFromCheckoutConfirmsThePaymentWithTheProviderAtMostEvery10Seconds(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        delete_transient('stj_paylinks_return_' . $r->id);

        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->confirmReturn($r)->status, 'not paid yet');
        $this->provider->pay($r->provider_link_id, 92500);
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->confirmReturn($r)->status, 'asked again too soon');

        delete_transient('stj_paylinks_return_' . $r->id);
        $paid = $this->service->confirmReturn($r);
        $this->assertSame(PaymentRequest::STATUS_PAID, $paid->status);
        $this->assertContains('paid', array_column($this->service->repository()->events($r->id), 'event'));
        $this->assertStringContainsString('Payment received', PayPage::body($paid));
        delete_transient('stj_paylinks_return_' . $r->id);
    }

    public function testConfirmReturnIgnoresClosedRequestsAndProviderErrors(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        delete_transient('stj_paylinks_return_' . $r->id);
        $this->provider->failFetch = true;
        $this->assertSame(PaymentRequest::STATUS_ACTIVE, $this->service->confirmReturn($r)->status);
        delete_transient('stj_paylinks_return_' . $r->id);

        $cancelled = $this->withRow($r, ['status' => PaymentRequest::STATUS_CANCELLED]);
        $this->provider->failFetch = false;
        $this->provider->pay($r->provider_link_id, 92500);
        $this->assertSame(PaymentRequest::STATUS_CANCELLED, $this->service->confirmReturn($cancelled)->status, 'only active links are checked here');
        delete_transient('stj_paylinks_return_' . $r->id);
    }

    public function testConfirmingPageExplainsWhatToDo(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $this->assertStringContainsString('updates by itself', PayPage::confirming($r, false));
        $this->assertStringContainsString('before paying again', PayPage::confirming($r, true));
    }

    public function testLayoutUsesOnlyALogoFromTheSiteItself(): void
    {
        $this->assertSame('avia_options_enfold_child', \StJulians\PaymentLinks\PublicPage\Layout::aviaOption('enfold-child'));
        $option = \StJulians\PaymentLinks\PublicPage\Layout::aviaOption(get_stylesheet());
        $before = get_option($option);
        try {
            update_option($option, ['avia' => ['logo' => 'https://cdn.example.org/logo.png']]);
            $this->assertNull(\StJulians\PaymentLinks\PublicPage\Layout::logoUrl(), 'an image from another site would break the CSP');
            $html = \StJulians\PaymentLinks\PublicPage\Layout::html('Payment request', '<p>x</p>');
            $this->assertStringContainsString('<span class="club">St Julians Club</span>', $html);

            $own = home_url('/wp-content/uploads/logo.png');
            update_option($option, ['avia' => ['logo' => $own]]);
            $this->assertSame(set_url_scheme($own), \StJulians\PaymentLinks\PublicPage\Layout::logoUrl());
            $this->assertStringContainsString('<img src="' . esc_url(set_url_scheme($own)) . '"', \StJulians\PaymentLinks\PublicPage\Layout::html('Payment request', '<p>x</p>'));
        } finally {
            $before === false ? delete_option($option) : update_option($option, $before);
        }
    }

    /** @param array<string, mixed> $changes */
    private function withRow(PaymentRequest $r, array $changes): PaymentRequest
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'stj_payment_requests', $changes, ['id' => $r->id]);
        return $this->service->repository()->find($r->id);
    }
}
