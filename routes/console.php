<?php

use App\Integrations\Kapso\TemplateStatusSync;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('messages:send-due')->everyMinute();

// Una sola richiesta per tutti i template: Meta accetta di base 200 chiamate all'ora per account.
Schedule::call(function (TemplateStatusSync $sync): void {
    try {
        $sync->run();
    } catch (Throwable $e) {
        report($e);
    }
})->everyFiveMinutes();
