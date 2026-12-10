<?php

use Illuminate\Support\Facades\Schedule;

/*
| Run the scheduler with `php artisan schedule:work` (dev) or a cron entry
| calling `php artisan schedule:run` every minute (production).
*/

Schedule::command('devices:check-offline')
    ->everyThirtySeconds()
    ->withoutOverlapping();

Schedule::command('proxy:enforce')
    ->everyThirtySeconds()
    ->withoutOverlapping();
