<?php

if (PHP_SAPI === 'cli') {
    ini_set('memory_limit', '1G');
}

if (isset($_SERVER['REQUEST_URI']) && preg_match('/^\/admin\/people\/permissions/', $_SERVER['REQUEST_URI'])) {
    ini_set('memory_limit', '512M');
}
$settings['trusted_host_patterns'] = [
  '^localhost$',
  '^.+\.localhost$',
  '^osuwams.ews.oregonstate.edu$',
  '^localhost.oregonstate.edu$',
  '^.+\.localhost.oregonstate.edu$',
];
$salt = getenv('DRUPAL_HASH_SALT');

if ($salt === FALSE || $salt == '') {
    $salt_file = $app_root . '/' . $site_path . '/.hash_salt';
    $salt = trim(file_get_contents($salt_file));
}
$settings['hash_salt'] = $salt;
$databases['default']['default'] = [
  'database' => getenv('DRUPAL_DBNAME'),
  'username' => getenv('DRUPAL_DBUSER'),
  'password' => getenv('DRUPAL_DBPASS'),
  'host' => getenv('DRUPAL_DBHOST') ?: 'localhost',
  'port' => getenv('DRUPAL_DBPORT') ?: '3306',
  'driver' => 'mysql',
  'prefix' => '',
  'collation' => 'utf8mb4_general_ci',
];

$drupal_migrate_dbhost = getenv('DRUPAL_MIGRATE_DBHOST');
$drupal_migrate_dbuser = getenv('DRUPAL_MIGRATE_DBUSER');
$drupal_migrate_dbpass = getenv('DRUPAL_MIGRATE_DBPASS');
$drupal_migrate_dbname = getenv('DRUPAL_MIGRATE_DBNAME');

if ($drupal_migrate_dbhost && $drupal_migrate_dbuser && $drupal_migrate_dbpass && $drupal_migrate_dbname) {
    $databases['migrate']['default'] = [
    'database' => $drupal_migrate_dbname,
    'username' => $drupal_migrate_dbuser,
    'password' => $drupal_migrate_dbpass,
    'host' => $drupal_migrate_dbhost ?: 'localhost',
    'port' => getenv('DRUPAL_MIGRATE_DBPORT') ?: '3306',
    'driver' => 'mysql',
    'prefix' => '',
    'collation' => 'utf8mb4_general_ci',
    ];
}

$settings['file_temp_path'] = '/tmp';
$settings['file_private_path'] = '/var/www/files-private';
$settings['config_sync_directory'] = $app_root . '/../config/' . basename($site_path);
$config['cas.settings']['forced_login']['enabled'] = false;
$config['cas.settings']['user_accounts']['prevent_normal_login'] = false;
$config['field_ui.settings']['field_prefix'] = 'field_';
$config['seckit.settings']['seckit_xss']['csp']['upgrade-req'] = false;
$memcache_exists = class_exists('Memcache', false);
$memcached_exists = class_exists('Memcached', false);
$memcache_services_yml = DRUPAL_ROOT . '/modules/contrib/memcache/memcache.services.yml';
$memcache_module_is_present = file_exists($memcache_services_yml);
$memcache_is_active = filter_var(getenv('DRUPAL_MEMCACHE'), FILTER_VALIDATE_BOOLEAN);

if ($memcache_is_active && $memcache_module_is_present && ($memcache_exists || $memcached_exists)) {
    $memcache_host = getenv('DRUPAL_MEMCACHEHOST') ?: '127.0.0.1';
    $settings['memcache']['servers'] = [
    "{$memcache_host}:11211" => 'default',
    ];

    // Use Memcached extension if available.
    if ($memcached_exists) {
        $settings['memcache']['extension'] = 'Memcached';
    }
    $class_loader->addPsr4('Drupal\memcache\\', $app_root . '/modules/contrib/memcache/src');
    $settings['container_yamls'][] = $memcache_services_yml;
    $settings['memcache']['options'] = [
    Memcached::OPT_COMPRESSION => true,
    Memcached::OPT_TCP_NODELAY => true,
    Memcached::OPT_DISTRIBUTION => Memcached::DISTRIBUTION_CONSISTENT,
    ];
    $settings['memcache']['key_prefix'] = '';
    // Define custom bootstrap container definition to use Memcache for cache.container.
    $settings['bootstrap_container_definition'] = [
    'parameters' => [],
    'services' => [
      'database' => [
        'class' => 'Drupal\Core\Database\Connection',
        'factory' => 'Drupal\Core\Database\Database::getConnection',
        'arguments' => ['default'],
      ],
      'settings' => [
        'class' => 'Drupal\Core\Site\Settings',
        'factory' => 'Drupal\Core\Site\Settings::getInstance',
      ],
      'memcache.settings' => [
        'class' => 'Drupal\memcache\MemcacheSettings',
        'arguments' => ['@settings'],
      ],
      'memcache.factory' => [
        'class' => 'Drupal\memcache\Driver\MemcacheDriverFactory',
        'arguments' => ['@memcache.settings'],
      ],
      'memcache.timestamp.invalidator.bin' => [
        'class' => 'Drupal\memcache\Invalidator\MemcacheTimestampInvalidator',
        // Adjust tolerance factor as appropriate when not running memcache on localhost.
        'arguments' => ['@memcache.factory', 'memcache_bin_timestamps', 0.001],
      ],
      'memcache.backend.cache.container' => [
        'class' => 'Drupal\memcache\DrupalMemcacheInterface',
        'factory' => ['@memcache.factory', 'get'],
        'arguments' => ['container'],
      ],
      'cache_tags_provider.container' => [
        'class' => 'Drupal\Core\Cache\DatabaseCacheTagsChecksum',
        'arguments' => ['@database'],
      ],
      'cache.container' => [
        'class' => 'Drupal\memcache\MemcacheBackend',
        'arguments' => ['container', '@memcache.backend.cache.container', '@cache_tags_provider.container', '@memcache.timestamp.invalidator.bin'],
      ],
    ],
    ];
    $settings['cache']['default'] = 'cache.backend.memcache';
}
