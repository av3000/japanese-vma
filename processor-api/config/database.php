<?php

use App\Application\Operations\Services\HealthCheckRunner;
use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for all database work. Of course
    | you may use many connections at once using the Database library.
    |
    */

    'default' => env('DB_CONNECTION', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Here are each of the database connections setup for your application.
    | Of course, examples of configuring each database platform that is
    | supported by Laravel is shown below to make development simple.
    |
    |
    | All database work in Laravel is done through the PHP PDO facilities
    | so make sure you have the driver for your particular database of
    | choice installed on your machine before you begin development.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DATABASE_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // Send each query's text and parameters to Postgres in one message (PQexecParams)
            // instead of a prepare round trip followed by an execute round trip. The server still
            // binds the parameters. DB_DISABLE_PREPARES=false switches it off. The constant exists
            // only when pdo_pgsql is loaded, so it is added conditionally; further driver options
            // go on the end with `+`, because a spread would renumber the integer keys.
            //
            // DB_PERSISTENT=true keeps the Postgres connection open in each Apache child between
            // requests, so a request skips the TCP, TLS and login handshake (~250 ms through the
            // Supabase pooler). It is off unless the environment sets it: production only. Each
            // child then holds one connection for its lifetime, so Apache's MaxRequestWorkers
            // (.docker/mpm-prefork-ci.conf) is the most connections the API can hold open.
            'options' => ((env('DB_DISABLE_PREPARES', true) && defined('PDO::PGSQL_ATTR_DISABLE_PREPARES'))
                ? [PDO::PGSQL_ATTR_DISABLE_PREPARES => true]
                : [])
                + (env('DB_PERSISTENT', false) ? [PDO::ATTR_PERSISTENT => true] : []),
        ],

        // The health check's own connection to the same database, with a connect timeout inside
        // the check's budget (pdo_pgsql maps PDO::ATTR_TIMEOUT to connect_timeout; its default
        // is 30 s). Opened and purged per check, so it also proves new connections are accepted.
        'pgsql_health' => [
            'driver' => 'pgsql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [PDO::ATTR_TIMEOUT => (int) ceil((float) env('HEALTH_CHECK_TIMEOUT', HealthCheckRunner::BUDGET_MS / 1000))],
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run in the database.
    |
    */

    'migrations' => 'migrations',

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as APC or Memcached. Laravel makes it easy to dig right in.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'scheme' => env('REDIS_SCHEME', 'tcp'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', null),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'scheme' => env('REDIS_SCHEME', 'tcp'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', null),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

        // The health check's PING, bounded to the check's budget. Without these, phpredis falls
        // back to default_socket_timeout (60 s) and an unreachable host hangs the health page.
        'health' => [
            'url' => env('REDIS_URL'),
            'scheme' => env('REDIS_SCHEME', 'tcp'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', null),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'timeout' => (float) env('HEALTH_CHECK_TIMEOUT', HealthCheckRunner::BUDGET_MS / 1000),
            'read_timeout' => (float) env('HEALTH_CHECK_TIMEOUT', HealthCheckRunner::BUDGET_MS / 1000),
            'read_write_timeout' => (float) env('HEALTH_CHECK_TIMEOUT', HealthCheckRunner::BUDGET_MS / 1000),
        ],

    ],

];
