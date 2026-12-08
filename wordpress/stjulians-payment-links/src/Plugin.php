<?php

namespace StJulians\PaymentLinks;

use StJulians\PaymentLinks\Admin\AdminPage;
use StJulians\PaymentLinks\Provider\ProviderFactory;
use StJulians\PaymentLinks\PublicPage\PayPage;
use StJulians\PaymentLinks\Rest\RequestsController;
use StJulians\PaymentLinks\Rest\StripeWebhookController;
use StJulians\PaymentLinks\Sandbox\SandboxCheckout;

final class Plugin
{
    public const RETENTION_HOOK = 'stj_paylinks_purge_emails';

    private static ?PaymentRequestService $service = null;

    public static function activate(): void
    {
        Schema::install();
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap(CAP_VIEW);
            $admin->add_cap(CAP_MANAGE);
        }
        if (!wp_next_scheduled(self::RETENTION_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::RETENTION_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::RETENTION_HOOK);
    }

    /** Days after a request is paid or cancelled before the member's email address is erased. */
    public static function emailRetentionDays(): int
    {
        return defined('STJ_PAYLINKS_EMAIL_RETENTION_DAYS') ? max(1, (int) STJ_PAYLINKS_EMAIL_RETENTION_DAYS) : 90;
    }

    public static function boot(): void
    {
        if (get_option(Schema::VERSION_OPTION) !== Schema::VERSION) {
            Schema::install();
        }

        add_action('rest_api_init', static function (): void {
            (new RequestsController(self::service()))->register();
            (new StripeWebhookController(self::service()))->register();
        });

        add_action(self::RETENTION_HOOK, static function (): void {
            self::service()->repository()->purgeEmails(self::emailRetentionDays());
        });

        (new PayPage(self::service()))->register();

        if (is_admin()) {
            (new AdminPage())->register();
        }

        if (ProviderFactory::configuredProviderId() === 'sandbox') {
            (new SandboxCheckout(self::service()))->register();
        }
    }

    public static function service(): PaymentRequestService
    {
        if (self::$service === null) {
            self::$service = new PaymentRequestService(new Repository(), ProviderFactory::fromConfig());
        }
        return self::$service;
    }

    /** For tests: replace the shared service (e.g. with a fake provider). */
    public static function setService(?PaymentRequestService $service): void
    {
        self::$service = $service;
    }

    public static function clubName(): string
    {
        return defined('STJ_PAYLINKS_CLUB_NAME') ? (string) STJ_PAYLINKS_CLUB_NAME : 'St Julians Club';
    }
}
