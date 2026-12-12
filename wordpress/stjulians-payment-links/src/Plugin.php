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
    public const EXPIRY_HOOK = 'stj_paylinks_expire_links';

    /**
     * A WordPress role for club staff who only take payments: they see the Payment links screen and their
     * profile, not the rest of wp-admin, and land on Payment links when they log in.
     */
    public const STAFF_ROLE = 'stj_payment_staff';

    private static ?PaymentRequestService $service = null;

    public static function activate(): void
    {
        Schema::install();
        self::grantAdministratorCaps();
        self::scheduleJobs();
    }

    private static function grantAdministratorCaps(): void
    {
        if (!get_role(self::STAFF_ROLE)) {
            add_role(self::STAFF_ROLE, 'Payment staff', ['read' => true, CAP_VIEW => true, CAP_MANAGE => true, CAP_REFUND => true]);
        }
        $admin = get_role('administrator');
        if ($admin) {
            foreach ([CAP_VIEW, CAP_MANAGE, CAP_REFUND] as $cap) {
                $admin->add_cap($cap);
            }
        }
    }

    public static function scheduleJobs(): void
    {
        if (!wp_next_scheduled(self::RETENTION_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::RETENTION_HOOK);
        }
        if (!wp_next_scheduled(self::EXPIRY_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::EXPIRY_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::RETENTION_HOOK);
        wp_clear_scheduled_hook(self::EXPIRY_HOOK);
    }

    /** Days after a request is paid or cancelled before the member's email address is erased. */
    public static function emailRetentionDays(): int
    {
        return defined('STJ_PAYLINKS_EMAIL_RETENTION_DAYS') ? max(1, (int) STJ_PAYLINKS_EMAIL_RETENTION_DAYS) : 90;
    }

    public static function boot(): void
    {
        if (get_option(Schema::VERSION_OPTION) !== Schema::VERSION) {
            // Upgrades of an already active plugin do not run the activation hook.
            Schema::install();
            self::grantAdministratorCaps();
        }
        add_action('init', [self::class, 'scheduleJobs']);

        // Staff who can only use payment links go straight to them, and do not see the WordPress dashboard.
        add_filter('login_redirect', static function ($to, $requested, $user) {
            return $user instanceof \WP_User && self::isPaymentsOnly($user) ? admin_url('admin.php?page=' . AdminPage::SLUG) : $to;
        }, 10, 3);

        add_action('rest_api_init', static function (): void {
            (new RequestsController())->register();
            (new StripeWebhookController())->register();
        });

        add_action(self::RETENTION_HOOK, static function (): void {
            self::service()->repository()->purgeEmails(self::emailRetentionDays());
        });

        // Hourly: expire links that have run out, then remind members whose links are still unpaid.
        add_action(self::EXPIRY_HOOK, static function (): void {
            self::service()->expireDue();
            self::service()->sendDueReminders();
        });

        // Build the service (and read the STJ_PAYLINKS_* constants) only when a request needs it, not here:
        // plugins_loaded runs inside wp-settings.php, before any lines placed after it in wp-config.php.
        add_action('template_redirect', static function (): void {
            (new PayPage(self::service()))->maybeRender();
        }, 0);

        if (is_admin()) {
            (new AdminPage())->register();
        }

        if (ProviderFactory::configuredProviderId() === 'sandbox') {
            add_action('template_redirect', static function (): void {
                (new SandboxCheckout(self::service()))->maybeRender();
            }, 0);
        }
    }

    /** A user who can see payment links but cannot edit the website (no other reason to be in wp-admin). */
    public static function isPaymentsOnly(\WP_User $user): bool
    {
        return $user->has_cap(CAP_VIEW) && !$user->has_cap('edit_posts');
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
