<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Worker queues
    |--------------------------------------------------------------------------
    |
    | `queue:work` with no --queue processes the connection's default queue and
    | nothing else, and there is no wildcard — every queue a worker should serve
    | has to be named. These two lists are what routes/console.php starts.
    |
    | They are split so a 56-page research paper cannot hold up a payment
    | receipt: the `default` worker (mail, notifications) runs separately from
    | the per-component generation queues. Within the generation list the order
    | is the priority order, pulse products first.
    |
    | A new component means a new `llm-<code>` queue; add it here, or its jobs
    | will sit in the table unworked. GenerationQueueCoverageTest fails if you
    | forget.
    |
    */

    'worker_queues' => [
        'default' => env('QUEUE_WORKER_QUEUES', 'default'),
        'generation' => env('QUEUE_WORKER_LLM_QUEUES', 'llm-db,llm-wh,llm-mf,llm-cc,llm-es,llm-bs,llm-rp,llm-wp,llm-hm'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            /*
             * Must exceed the longest job timeout on this connection, or the
             * queue hands a job that is still running to a second worker and
             * the work is done — and paid for — twice.
             *
             * Laravel's 90 is written for jobs measured in seconds. A
             * generation job's timeout is LLM_TIMEOUT + 120, already 720 at
             * the default, and long-form stages are specified at 1,800. At 90
             * every single generation was eligible for a second worker after a
             * minute and a half; the only thing hiding it was there being one
             * scheduled worker with withoutOverlapping. Run a worker by hand
             * alongside it — to clear a backlog, say — and the protection is
             * gone.
             *
             * Raise this whenever a job timeout goes up, and keep the margin.
             */
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 2400),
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
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
