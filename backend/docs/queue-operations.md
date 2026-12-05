# Queue operations

The MVP uses Laravel's database queue on PostgreSQL. The existing framework migration creates `jobs`, `job_batches`, and `failed_jobs`; do not add a second queue schema.

## Run a worker

Run this command from `backend/` under a process manager that restarts the worker if it exits:

```sh
php artisan queue:work database --queue=default --sleep=3 --tries=4 --backoff=60,300,900 --timeout=60
```

The database connection uses `retry_after=90`; keep the worker timeout below that value so a job is not made available to another worker while still running. Jobs are dispatched after the surrounding database transaction commits.

## Inspect and recover failures

```sh
php artisan queue:failed
php artisan queue:retry <failed-job-id>
```

Investigate the cause before retrying. Do not treat queue dispatch or job acceptance as proof that an email reached its recipient.
Automated alerting depends on the still-unselected deployment/monitoring platform; this guide does not claim that alerts are configured.

## Deployments

After deploying code or changing worker configuration, run:

```sh
php artisan queue:restart
```

The production deployment platform and its process-manager configuration are not selected yet. Configure a supervised, continuously running worker for that platform before production. Select a production mail provider before GATE-009.
