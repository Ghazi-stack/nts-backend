# Queue operations

The application defaults to `QUEUE_CONNECTION=sync`. In production, queued product imports, URL redirect jobs, and store media cleanup require an asynchronous queue connection and a continuously running worker. They are dispatched to the `imports` queue. The worker must use the same queue backend configured for the web application.

## Database queue storage

When using Laravel's database queue, queue rows, batch metadata, and failed-job records are explicitly stored through the `central` connection. This is required because request middleware changes the default connection to a tenant database. Do not change `QUEUE_DB_CONNECTION` to a tenant connection.

Suggested environment values for a database queue:

```dotenv
QUEUE_CONNECTION=database
QUEUE_DB_CONNECTION=central
QUEUE_RETRY_AFTER=3600
```

Run separate supervised workers so long imports and media cleanup do not
block ordinary jobs:

```text
php artisan queue:work database --queue=imports --sleep=3 --tries=3 --timeout=3300 --max-time=3600
php artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=3300 --max-time=3600
```

## Redis worker

Redis is the recommended asynchronous worker backend where Redis is already provisioned and configured:

```dotenv
QUEUE_CONNECTION=redis
REDIS_RETRY_AFTER=3600
```

Run both queues so imports do not wait behind ordinary work:

```text
php artisan queue:work redis --queue=imports --sleep=3 --tries=3 --timeout=3300 --max-time=3600
php artisan queue:work redis --queue=default --sleep=3 --tries=3 --timeout=3300 --max-time=3600
```

Keep the Redis retry interval greater than the worker timeout. The current default retry interval is 3600 seconds; individual import and redirect jobs use a 3300 second timeout and up to three attempts with 60, 300, and 900 second backoffs. Product import progress records are idempotent by spreadsheet row so a retried chunk does not inflate its counts.

## Amazon SQS

The SQS driver does not use Laravel's `retry_after`; configure the selected SQS queue's visibility timeout to exceed the worker's 3300 second timeout (3600 seconds is the matching application target). Do not change AWS queue settings as part of code deployment without the normal infrastructure approval. Run separate supervised workers against the configured SQS connection:

```text
php artisan queue:work sqs --queue=imports --sleep=3 --tries=3 --timeout=3300 --max-time=3600
php artisan queue:work sqs --queue=default --sleep=3 --tries=3 --timeout=3300 --max-time=3600
```

Set the SQS queue visibility timeout to 3600 seconds for both queues. This is an AWS queue setting that must be verified during deployment; the worker command cannot set it. Use names matching provisioned SQS queues. `DeleteStoreMediaObject` is dispatched to `imports` and retries up to five times with backoff, so keep the imports worker online until these jobs drain.

## Deployment checks

- Ensure `jobs`, `job_batches`, and `failed_jobs` exist in the central database before using the database queue.
- Ensure a worker is supervised and restarted after deploy; run `php artisan queue:restart` as part of the approved application deployment process.
- Monitor `php artisan queue:failed` and import progress for failures. Do not retry tenant jobs until the tenant-context middleware is present in the deployed release.
- Never run an `imports` worker with `QUEUE_CONNECTION=sync`; no long-running worker is involved in that mode.
