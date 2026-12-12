<?php
/**
 * Plugin Name:       St Julians Payment Links
 * Description:       Lets authorised club staff create single-use, fixed-amount payment links for membership fees and booking deposits.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            St Julians Club
 * Text Domain:       stj-payment-links
 * License:           GPL-2.0-or-later
 */

namespace StJulians\PaymentLinks;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '0.1.0';
const PLUGIN_FILE = __FILE__;

/** Capability needed to see payment requests. */
const CAP_VIEW = 'stj_view_payment_links';
/** Capability needed to create, cancel or retry payment requests. */
const CAP_MANAGE = 'stj_manage_payment_links';
/** Capability needed to refund payments (money leaves the club): administrators only by default. */
const CAP_REFUND = 'stj_refund_payment_links';

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);

add_action('plugins_loaded', [Plugin::class, 'boot']);
