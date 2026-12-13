<?php

return [

    'default' => env('QUEUE_CONNECTION', 'database'),

    /**
     * Named queues so long KRA/export work does not stall checkout side-effects.
     * Workers: `queue:work --queue=checkout,kra,exports,default`
     */
    'names' => [
        'checkout' => env('QUEUE_CHECKOUT', 'checkout'),
        'kra' => env('QUEUE_KRA', 'kra'),
        'exports' => env('QUEUE_EXPORTS', 'exports'),
    ],

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // Must exceed the longest job + worker timeout (long KRA / exports use 7200s).
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 10800),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            // Must exceed the longest job + worker timeout (long KRA / exports use 7200s).
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 10800),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'redis',
                'database',
                'deferred',
            ],
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
        // ERP Speed "Clear failed" only targets rows older than this (matches nightly prune).
        'clear_after_days' => max(1, (int) env('QUEUE_FAILED_CLEAR_AFTER_DAYS', 30)),
    ],

];
