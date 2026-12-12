<?php

namespace StJulians\PaymentLinks\Provider;

/**
 * Builds the provider from wp-config.php constants. Secrets live only there, never in the database
 * or the browser:
 *
 *   define('STJ_PAYLINKS_PROVIDER', 'stripe');            // or 'sandbox' on a local site
 *   define('STJ_PAYLINKS_STRIPE_SECRET_KEY', 'sk_test_…'); // a restricted key (rk_…) is better
 *   define('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET', 'whsec_…');
 *   define('STJ_PAYLINKS_ALLOW_LIVE', true);              // only once the club approves live payments
 */
final class ProviderFactory
{
    private static ?string $configError = null;

    public static function configuredProviderId(): string
    {
        return defined('STJ_PAYLINKS_PROVIDER') ? (string) STJ_PAYLINKS_PROVIDER : '';
    }

    public static function fromConfig(): ?Provider
    {
        self::$configError = null;
        switch (self::configuredProviderId()) {
            case 'stripe':
                $key = defined('STJ_PAYLINKS_STRIPE_SECRET_KEY') ? (string) STJ_PAYLINKS_STRIPE_SECRET_KEY : '';
                if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/', $key)) {
                    self::$configError = 'STJ_PAYLINKS_STRIPE_SECRET_KEY is missing or not a Stripe secret key.';
                    return null;
                }
                if (StripeProvider::keyMode($key) === 'live' && !(defined('STJ_PAYLINKS_ALLOW_LIVE') && STJ_PAYLINKS_ALLOW_LIVE === true)) {
                    self::$configError = 'A live Stripe key is configured but STJ_PAYLINKS_ALLOW_LIVE is not set to true.';
                    return null;
                }
                return new StripeProvider($key);
            case 'sandbox':
                if (!in_array(wp_get_environment_type(), ['local', 'development'], true)) {
                    self::$configError = 'The sandbox provider only works when WP_ENVIRONMENT_TYPE is local or development.';
                    return null;
                }
                return new SandboxProvider();
            case '':
                self::$configError = 'No payment provider is configured (STJ_PAYLINKS_PROVIDER).';
                return null;
            default:
                self::$configError = 'Unknown payment provider in STJ_PAYLINKS_PROVIDER.';
                return null;
        }
    }

    public static function configError(): ?string
    {
        return self::$configError;
    }
}
