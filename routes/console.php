<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Bulk Email Campaign Queue Processing (every minute, non-overlapping)
Schedule::command('email:process-queue')
    ->everyMinute()
    ->withoutOverlapping(10);

// Sync Pabbly hard and soft bounce statuses via API v2 (every 15 minutes, non-overlapping)
Schedule::command('pabbly:sync-bounces --check-campaigns=30')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);
