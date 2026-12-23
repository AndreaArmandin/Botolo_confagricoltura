<?php

namespace App\Integrations\Kapso;

use App\Enums\TemplateStatus;
use App\Models\Template;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

class TemplateStatusSync
{
    public function __construct(protected Kapso $kapso) {}

    /**
     * Legge gli stati da Kapso con una sola richiesta e salva quelli cambiati.
     *
     * @return int Quanti template sono stati aggiornati.
     *
     * @throws KapsoException
     * @throws ConnectionException
     */
    public function run(): int
    {
        $templates = Template::whereNotNull('external_id')->get();

        if ($templates->isEmpty()) {
            return 0;
        }

        $remoteTemplates = collect($this->kapso->templates())->keyBy('id');
        $updated = 0;

        foreach ($templates as $template) {
            $remoteStatus = $remoteTemplates->get($template->external_id)['status'] ?? null;

            if ($remoteStatus === null) {
                continue;
            }

            $newStatus = TemplateStatus::fromMeta($remoteStatus);

            if ($newStatus !== $template->status) {
                $template->update(['status' => $newStatus]);
                $updated++;
                Log::info('Template con external_id: '.$template->external_id.' aggiornato con nuovo status: '.$newStatus->value);
            }
        }

        return $updated;
    }
}
