<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects -- a bootstrap script runs code by design

$testsDir = getenv('WP_TESTS_DIR');
if ($testsDir === false || $testsDir === '') {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- reports to the console before WordPress loads
    fwrite(STDERR, "WP_TESTS_DIR is not set; run the integration tests inside wp-env's tests-cli container.\n");
    exit(1);
}

// The repository's root vendor/ is mounted into wp-env by .wp-env.json.
$devVendor = dirname(__DIR__, 4) . '/kalaka-dev-vendor';
require_once $devVendor . '/autoload.php';
define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $devVendor . '/yoast/phpunit-polyfills');

// Test classes, cases and doubles load on demand. Kalaka\Tests\Integration\WooCommerce\ maps to this
// folder and the rest of Kalaka\Tests\Integration\ to core's integration folder, whose cases these
// tests extend.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Kalaka\\Tests\\Integration\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $own = 'WooCommerce\\';
    $file = str_starts_with($relative, $own)
        ? __DIR__ . '/' . str_replace('\\', '/', substr($relative, strlen($own))) . '.php'
        : dirname(__DIR__, 3) . '/kalaka/tests/integration/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once $testsDir . '/includes/functions.php';

// The plugins sit side by side under wp-content/plugins/: core, WooCommerce (as its own test suite
// loads it) and this extension, core first, as WordPress's dependency order does. wp-env names the
// WooCommerce folder after the download's file name, so find its main file.
$pluginsDir = dirname(__DIR__, 3);
$woocommerce = $pluginsDir . '/woocommerce/woocommerce.php';
if (!is_file($woocommerce)) {
    foreach (glob($pluginsDir . '/woocommerce*/woocommerce.php') ?: [] as $candidate) {
        $woocommerce = $candidate;
        break;
    }
}

tests_add_filter('muplugins_loaded', static function () use ($woocommerce): void {
    require dirname(__DIR__, 3) . '/kalaka/kalaka.php';
    require $woocommerce;
    require dirname(__DIR__, 2) . '/kalaka-woocommerce.php';
});

require $testsDir . '/includes/bootstrap.php';

// WooCommerce installed itself while WordPress booted above. add_cap() stores its capabilities but leaves
// the loaded WP_Role objects as they were, so the administrator has no product or order capabilities until
// the roles are read again, as the next request of a real site does. Until WordPress 7.2 the test installer
// hid this by writing the previous install's roles back.
wp_roles()->for_site();
