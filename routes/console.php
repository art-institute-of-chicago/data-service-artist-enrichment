<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Artist enrichment: run hourly for incremental updates
\Illuminate\Support\Facades\Schedule::command('artist:enrich')->hourly();
