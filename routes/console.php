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
