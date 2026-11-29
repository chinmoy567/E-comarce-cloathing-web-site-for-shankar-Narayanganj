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
