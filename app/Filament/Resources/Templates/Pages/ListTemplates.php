<?php

namespace App\Filament\Resources\Templates\Pages;

use App\Filament\Resources\Templates\TemplateResource;
use App\Integrations\Kapso\TemplateStatusSync;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class ListTemplates extends ListRecords
{
    protected static string $resource = TemplateResource::class;

    protected static ?string $title = 'Lista Template';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncStatuses')
                ->label('Sincronizza')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(fn (TemplateStatusSync $sync) => $this->syncStatuses($sync)),
            CreateAction::make()
                ->label('Crea Template'),
        ];
    }

    /**
     * Rilegge gli stati da Kapso, al massimo una volta al minuto fra tutti gli utenti.
     */
    protected function syncStatuses(TemplateStatusSync $sync): void
    {
        if (! RateLimiter::attempt('kapso-template-status-sync', 1, fn (): bool => true)) {
            Notification::make()
                ->title('Hai appena sincronizzato')
                ->body('Aspetta un minuto prima di riprovare.')
                ->warning()
                ->send();

            return;
        }

        try {
            $updated = $sync->run();
        } catch (Throwable $exception) {
            report($exception);

            $isRateLimited = $exception->getCode() === 429 || Str::contains($exception->getMessage(), '80008');

            Notification::make()
                ->title($isRateLimited ? 'Troppe richieste a WhatsApp' : 'Sincronizzazione non riuscita')
                ->body($isRateLimited ? 'Riprova più tardi: gli stati si aggiornano comunque da soli.' : 'Kapso non ha risposto correttamente. Riprova fra qualche minuto.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(match ($updated) {
                0 => 'Gli stati sono già aggiornati',
                1 => '1 template aggiornato',
                default => $updated.' template aggiornati',
            })
            ->success()
            ->send();
    }
}
