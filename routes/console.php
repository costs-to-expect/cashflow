<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Housekeeping for the queue's tables. Nothing posts from the scheduler, recurring
// expenses are queued when someone signs in, so if it isn't running the only effect
// is that these tables grow.
//
// Batches: finished ones go after 2 days, and ones that never finished (a worker killed
// part way through) or were cancelled (a rejected token) after 3.
// Failed jobs are kept for a week so there's time to look at one.
Schedule::command('queue:prune-batches --hours=48 --unfinished=72 --cancelled=72')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
