<?php

require dirname(__DIR__) . '/vendor/autoload.php';

$wordpressPath = getenv('WP_ELOQUENT_WORDPRESS_PATH');
$databaseName = getenv('WP_ELOQUENT_DB_NAME');

if (!$wordpressPath || !is_file($wordpressPath . '/wp-settings.php')) {
    throw new RuntimeException('Set WP_ELOQUENT_WORDPRESS_PATH to a separate WordPress test installation.');
}

if (!$databaseName || !str_starts_with($databaseName, 'wp_eloquent_test_')) {
    throw new RuntimeException('WP_ELOQUENT_DB_NAME must start with wp_eloquent_test_. Tests must use a disposable database.');
}

// Load core with explicit test credentials, never an existing site's wp-config.php.
define('ABSPATH', rtrim($wordpressPath, '/') . '/');
define('DB_NAME', $databaseName);
define('DB_USER', getenv('WP_ELOQUENT_DB_USER') ?: 'root');
define('DB_PASSWORD', getenv('WP_ELOQUENT_DB_PASSWORD') ?: '');
define('DB_HOST', getenv('WP_ELOQUENT_DB_HOST') ?: '127.0.0.1');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_DEBUG', true);
if (!defined('SAVEQUERIES')) {
    define('SAVEQUERIES', true);
}
define('DISABLE_WP_CRON', true);
define('WP_USE_THEMES', false);
$table_prefix = 'wpet_';
$_SERVER['HTTP_HOST'] = 'wp-eloquent.test';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

require ABSPATH . 'wp-settings.php';

$wpdb->suppress_errors(true);
