<?php

use Illuminate\Support\Facades\Schedule;

/*
| The host runs ONE cron entry every minute (spec 23 §10):
|   * * * * * cd ~/frabrilike/laravel && php artisan schedule:run >> /dev/null 2>&1
| There is no queue daemon on shared hosting; the scheduler drains the database
| queue each minute. Later specs add their commands below.
*/

Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()
    ->withoutOverlapping();

// Spec 09: idle anonymous carts become ABANDONED after 30 days and are deleted after 90 (never inside a request).
// Spec 14: a shipment still CREATING past the timeout means a request died mid-call; unlock it (outcome unknown).
Schedule::command('shipments:recover-stuck')->everyFiveMinutes()->withoutOverlapping();

// Spec 15: poll couriers for status changes (a webhook is the fast path where a provider has one).
Schedule::command('courier:poll')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('carts:prune')->dailyAt('03:15')->withoutOverlapping();

// Spec 18: the high-volume browser-event rows have no lasting value; Purchase rows stay for reconciliation.
Schedule::command('meta:prune-log')->dailyAt('03:30')->withoutOverlapping();

// Spec 20: the sales-trend rollup. Recomputed (never incremented), so hourly runs and the nightly full-window pass are
// idempotent; the export CSVs are built by the queue worker above.
Schedule::command('reports:refresh --days=3')->hourly()->withoutOverlapping();
Schedule::command('reports:refresh')->dailyAt('02:45')->withoutOverlapping();
