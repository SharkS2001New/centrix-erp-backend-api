<?php

use App\Support\EnvironmentSettings;
use Illuminate\Support\Str;
use Pdo\Mysql;

$resolveDb = static fn (string $key, mixed $default = null): mixed => EnvironmentSettings::value($key, $default);

$mysql = [
    'driver' => 'mysql',
    'url' => env('DB_URL'),
    'host' => $resolveDb('DB_HOST', '127.0.0.1'),
    'port' => $resolveDb('DB_PORT', '3306'),
    'database' => $resolveDb(
        'DB_DATABASE',
        match (true) {
            EnvironmentSettings::isProduction() => 'centrix_erp',
            EnvironmentSettings::isTesting() => 'pos_erp_test',
            default => 'pos_erp',
        },
    ),
    'username' => $resolveDb('DB_USERNAME', 'root'),
    'password' => $resolveDb('DB_PASSWORD', ''),
    'unix_socket' => env('DB_SOCKET', ''),
    'charset' => env('DB_CHARSET', 'utf8mb4'),
    'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => null,
    'options' => extension_loaded('pdo_mysql') ? array_filter([
        Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
        // Honor the standard PDO constant when MYSQL_ATTR_SSL_CA is set.
        // MySQL 8.4 requires an encrypted channel even for mysql_native_password
        // auth; without MYSQL_ATTR_SSL_CA, PDO stays plaintext and the server
        // rejects the handshake. Setting MYSQL_ATTR_SSL_CA to any path triggers
        // TLS negotiation; MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=false lets a
        // self-signed server cert without matching SAN through — acceptable on a
        // private, firewalled network.
        Mysql::ATTR_SSL_VERIFY_SERVER_CERT => env('MYSQL_ATTR_SSL_CA')
            ? filter_var(env('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', true), FILTER_VALIDATE_BOOL)
            : null,
    ], static fn ($v) => $v !== null) : [],
];

return [

    /*
    |--------------------------------------------------------------------------
    | Destructive Artisan commands
    |--------------------------------------------------------------------------
    |
    | Default false everywhere. When false, migrate:fresh / db:wipe / refresh
    | are blocked unless APP_ENV=testing AND the DB name is a dedicated test
    | database (*_test). Never set true in production.
    |
    */
    'allow_destructive_commands' => filter_var(
        env('DB_ALLOW_DESTRUCTIVE_COMMANDS', false),
        FILTER_VALIDATE_BOOL
    ),

    'default' => env('DB_CONNECTION', 'sqlite'),

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],

        'mysql' => $mysql,

        // Dedicated connection for OrderNumberAllocator's atomic watermark
        // increment. Same credentials/database as 'mysql' but a distinct PDO, so
        // the single-row watermark X-lock is held only for a short autonomous
        // transaction and releases immediately — instead of being pinned for the
        // whole checkout transaction on the default connection. See
        // App\Services\Sales\OrderNumberAllocator.
        'mysql_allocator' => array_merge($mysql, ['name' => 'mysql_allocator']),

        'mariadb' => array_merge($mysql, ['driver' => 'mariadb']),

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
        ],

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_database_'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],
];