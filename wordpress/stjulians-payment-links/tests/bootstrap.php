<?php
/**
 * Runs the tests inside a real local WordPress (see README: "Local development").
 * Set WP_ROOT to the directory that contains wp-load.php. Never point it at a live site:
 * the tests empty the plugin's tables.
 */

$root = getenv('WP_ROOT');
if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Set WP_ROOT to a local WordPress install that has this plugin active.\n");
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
define('WP_USE_THEMES', false);
require rtrim($root, '/') . '/wp-load.php';

if (!in_array(wp_get_environment_type(), ['local', 'development'], true)) {
    fwrite(STDERR, "Refusing to run: WP_ENVIRONMENT_TYPE must be local or development.\n");
    exit(1);
}
if (!class_exists(\StJulians\PaymentLinks\Plugin::class)) {
    fwrite(STDERR, "The St Julians Payment Links plugin is not active in WP_ROOT.\n");
    exit(1);
}
