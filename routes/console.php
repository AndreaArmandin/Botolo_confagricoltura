<?php

use App\Enums\TemplateStatus;
use App\Integrations\Kapso\Kapso;
use App\Models\Template;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('messages:send-due')->everyMinute();

// Una sola richiesta per tutti i template: Meta accetta di base 200 chiamate all'ora per account.
Schedule::call(function (Kapso $kapso): void {
    $templates = Template::whereNotNull('external_id')->get();

    if ($templates->isEmpty()) {
        return;
    }

    try {
        $remoteTemplates = collect($kapso->templates())->keyBy('id');
    } catch (Throwable $e) {
        report($e);

        return;
    }

    foreach ($templates as $template) {
        $remoteStatus = $remoteTemplates->get($template->external_id)['status'] ?? null;

        if ($remoteStatus === null) {
            continue;
        }

        $newStatus = TemplateStatus::fromMeta($remoteStatus);

        if ($newStatus !== $template->status) {
            $template->update(['status' => $newStatus]);
            Log::info('Template con external_id: '.$template->external_id.' aggiornato con nuovo status: '.$newStatus->value);
        }
    }
})->everyFiveMinutes();
