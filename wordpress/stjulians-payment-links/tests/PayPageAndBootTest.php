<?php

namespace StJulians\PaymentLinks\Tests;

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

    public function testActiveTestModeRequestShowsPayButtonAndTestBanner(): void
    {
        $r = $this->service->create(self::form(), $this->staff);
        $html = PayPage::body($r);
        $this->assertStringContainsString('Pay £925.00 securely', $html);
        $this->assertStringContainsString('Test mode', $html);
        $this->assertStringContainsString('M-1042', $html);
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
        $this->assertStringContainsString('no longer active', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_CANCELLED])));
        $this->assertStringContainsString('not ready yet', PayPage::body($this->withRow($r, ['status' => PaymentRequest::STATUS_CREATING])));
        foreach ([PaymentRequest::STATUS_PAID, PaymentRequest::STATUS_CANCELLED, PaymentRequest::STATUS_CREATING] as $status) {
            $this->assertStringNotContainsString('go=1', PayPage::body($this->withRow($r, ['status' => $status])));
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
