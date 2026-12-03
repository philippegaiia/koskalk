<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('backup:database')
    ->dailyAt('02:30')
    ->timezone('UTC')
    ->environments(['production'])
    ->withoutOverlapping(120)
    ->onOneServer();

Schedule::command('media:prune-orphaned-recipe')
    ->dailyAt('03:30')
    ->withoutOverlapping();

Schedule::command('formula-shares:prune')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('media:fail-stale-assets')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('help:snapshot')
    ->dailyAt('02:45')
    ->timezone('UTC')
    ->environments(['production'])
    ->withoutOverlapping(120)
    ->onOneServer();

Schedule::command('help:recover-jobs')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('exports:prune')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('workspaces:process-file-deletions')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground();
