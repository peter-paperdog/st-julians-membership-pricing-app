<?php

namespace StJulians\PaymentLinks\Admin;

use StJulians\PaymentLinks\Plugin;
use StJulians\PaymentLinks\Rest\RequestsController;

use const StJulians\PaymentLinks\CAP_VIEW;
use const StJulians\PaymentLinks\PLUGIN_FILE;
use const StJulians\PaymentLinks\VERSION;

/**
 * WP admin screen that hosts the Angular staff app (built into admin-app/browser by
 * `npm run build:staff` in the Angular workspace). Same origin as the REST API, so the app
 * uses the WordPress login cookie and a REST nonce: no separate login or tokens.
 */
final class AdminPage
{
    public const SLUG = 'stj-payment-links';

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            $hook = add_menu_page(
                'Payment links',
                'Payment links',
                CAP_VIEW,
                self::SLUG,
                [$this, 'render'],
                'dashicons-money-alt',
                58
            );
            add_action('admin_print_styles-' . $hook, [$this, 'enqueueStyles']);
            if (Plugin::isPaymentsOnly(wp_get_current_user())) {
                remove_menu_page('index.php');
            }
        });
        // Other plugins' and WordPress's notices ("WordPress x.y is available", licence warnings) are for
        // the site's administrators: payments-only staff can do nothing about them. admin_head runs just
        // before the notices are printed, after every plugin has added its own.
        add_action('admin_head', [self::class, 'hideNoticesFromPaymentStaff']);
        // The WordPress dashboard means nothing to payments-only staff: send them to Payment links.
        add_action('load-index.php', static function (): void {
            if (Plugin::isPaymentsOnly(wp_get_current_user())) {
                wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
                exit;
            }
        });
    }

    public static function appDir(): string
    {
        return plugin_dir_path(PLUGIN_FILE) . 'admin-app/browser/';
    }

    public static function hideNoticesFromPaymentStaff(): void
    {
        if (Plugin::isPaymentsOnly(wp_get_current_user())) {
            foreach (['admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices'] as $hook) {
                remove_all_actions($hook);
            }
        }
    }

    public static function appUrl(): string
    {
        return plugin_dir_url(PLUGIN_FILE) . 'admin-app/browser/';
    }

    public function enqueueStyles(): void
    {
        if (is_file(self::appDir() . 'styles.css')) {
            wp_enqueue_style('stj-payment-links-app', self::appUrl() . 'styles.css', [], self::assetVersion('styles.css'));
        }
    }

    public function render(): void
    {
        if (!current_user_can(CAP_VIEW)) {
            wp_die(esc_html__('You do not have permission to view payment links.'), 403);
        }

        $config = [
            'restRoot' => esc_url_raw(rest_url(RequestsController::NS . '/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'clubName' => Plugin::clubName(),
        ];

        echo '<div class="wrap stj-paylinks-wrap">';
        echo '<script type="application/json" id="stj-payment-links-config">' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';

        if (!is_file(self::appDir() . 'main.js')) {
            echo '<h1>Payment links</h1><div class="notice notice-error"><p>The staff app has not been built. Run <code>npm run build:staff</code> in the Angular workspace.</p></div></div>';
            return;
        }

        echo '<stj-payment-links-root><p>Loading…</p></stj-payment-links-root>';
        // Module scripts run in document order: zone.js polyfills first, then the app.
        foreach (['polyfills.js', 'main.js'] as $file) {
            if (is_file(self::appDir() . $file)) {
                printf(
                    '<script type="module" src="%s"></script>',
                    esc_url(add_query_arg('ver', self::assetVersion($file), self::appUrl() . $file))
                );
            }
        }
        echo '</div>';
    }

    private static function assetVersion(string $file): string
    {
        return VERSION . '.' . (string) @filemtime(self::appDir() . $file);
    }
}
