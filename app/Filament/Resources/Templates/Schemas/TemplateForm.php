<?php

namespace App\Filament\Resources\Templates\Schemas;

use App\Enums\TemplateCategory;
use App\Enums\TemplateHeaderFormat;
use App\Enums\TemplateStatus;
use App\Models\Template;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;

class TemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome tecnico')
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id))
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->rule('regex:/^[a-z0-9_]+$/')
                    ->helperText('Solo minuscole, cifre e trattini bassi: promemoria_scadenza')
                    ->validationMessages([
                        'regex' => 'Meta accetta solo minuscole, cifre e trattini bassi.',
                    ]),

                Select::make('category')
                    ->label('Categoria')
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id))
                    ->options(collect(TemplateCategory::cases())
                        ->mapWithKeys(fn (TemplateCategory $c): array => [$c->value => $c->label()])
                        ->all())
                    ->default(TemplateCategory::Utility)
                    ->required()
                    ->helperText(fn (?Template $record): string => filled($record?->external_id)
                        ? 'Meta non permette di cambiare la categoria dopo l’invio.'
                        : 'Utility viene approvato più facilmente e costa meno.'),

                Select::make('language')
                    ->label('Lingua')
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id))
                    ->options(['it' => 'Italiano', 'en_US' => 'Inglese (US)'])
                    ->default('it')
                    ->required(),

                Textarea::make('body')
                    ->label('Testo')
                    ->rows(6)
                    ->required()
                    ->maxLength(1024)
                    ->live(onBlur: true)
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->helperText(fn (?Template $record): string => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected
                        ? 'Meta permette di modificare solo i template rifiutati. Crea un nuovo template per inviare un’altra versione.'
                        : 'Usa {{1}}, {{2}}… dove il valore cambia da contatto a contatto; non metterle all’inizio o alla fine del testo.')
                    ->columnSpanFull(),

                Select::make('header_format')
                    ->label('Header multimediale (facoltativo)')
                    ->placeholder('Nessun header multimediale')
                    ->options(collect(TemplateHeaderFormat::cases())
                        ->mapWithKeys(fn (TemplateHeaderFormat $format): array => [$format->value => $format->label()])
                        ->all())
                    ->live()
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->helperText('Meta approva il formato dell’header. Il file scelto qui diventa anche il file predefinito negli invii. In locale serve un tunnel HTTPS pubblico e APP_URL configurato sul tunnel.'),

                Select::make('header_media_source')
                    ->label('Origine del file header')
                    ->options([
                        'file' => 'Carica dal computer',
                        'url' => 'Inserisci URL HTTPS',
                    ])
                    ->default('file')
                    ->required(fn (Get $get): bool => filled($get('header_format')) && $get('category') !== TemplateCategory::Authentication->value)
                    ->live()
                    ->visible(fn (Get $get): bool => filled($get('header_format')) && $get('category') !== TemplateCategory::Authentication->value)
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->helperText('Usa un link HTTPS pubblico e diretto al file, senza login. Con un file caricato dal computer, in locale serve un tunnel HTTPS pubblico e APP_URL configurato sul tunnel.'),

                FileUpload::make('header_media_path')
                    ->key(fn (Get $get): string => 'template-header-'.($get('header_format') instanceof TemplateHeaderFormat ? $get('header_format')->value : ($get('header_format') ?: 'none')))
                    ->label('File per l’header')
                    ->disk('local')
                    ->directory('template-header-media')
                    ->storeFileNamesIn('header_media_name')
                    ->acceptedFileTypes(fn (Get $get): array => static::headerFormat($get)?->acceptedMimeTypes() ?? [])
                    ->maxSize(fn (Get $get): int => static::headerFormat($get)?->maxSizeKilobytes() ?? 102_400)
                    ->visibility('private')
                    ->deleteUploadedFileUsing(fn (string $file): bool => Storage::disk('local')->delete($file))
                    ->visible(fn (Get $get, ?Template $record): bool => filled($get('header_format'))
                        && $get('category') !== TemplateCategory::Authentication->value
                        && $get('header_media_source') !== 'url'
                        && ($record === null || $record->status === TemplateStatus::Rejected || filled($record->header_media_path)))
                    ->required(fn (Get $get, ?Template $record): bool => filled($get('header_format'))
                        && $get('category') !== TemplateCategory::Authentication->value
                        && ($record === null || $record->status === TemplateStatus::Rejected)
                        && ($get('header_media_source') ?? 'file') !== 'url'
                        && blank($get('header_media_path')))
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->helperText('Immagine JPG/PNG fino a 5 MB, video MP4 fino a 16 MB, documento fino a 100 MB.'),

                TextInput::make('header_media_url')
                    ->label('URL pubblico del file header')
                    ->url()
                    ->rule('regex:/^https:\/\//i')
                    ->maxLength(2048)
                    ->required(fn (Get $get, ?Template $record): bool => filled($get('header_format'))
                        && $get('category') !== TemplateCategory::Authentication->value
                        && $get('header_media_source') === 'url'
                        && ($record === null || $record->status === TemplateStatus::Rejected))
                    ->visible(fn (Get $get): bool => filled($get('header_format'))
                        && $get('category') !== TemplateCategory::Authentication->value
                        && $get('header_media_source') === 'url')
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->helperText('Kapso e Meta devono poter scaricare il file direttamente da questo URL.'),

                Hidden::make('header_media_name'),

                Repeater::make('buttons')
                    ->label('Pulsanti')
                    ->schema([
                        Select::make('type')
                            ->label('Tipo')
                            ->options([
                                'QUICK_REPLY' => 'Risposta rapida',
                                'PHONE_NUMBER' => 'Chiama',
                                'URL' => 'Link',
                            ])
                            ->required()
                            ->live(),

                        TextInput::make('text')
                            ->label('Testo pulsante')
                            ->required()
                            ->maxLength(25),

                        TextInput::make('phone_number')
                            ->label('Numero da chiamare')
                            ->tel()
                            ->maxLength(16)
                            ->required(fn (Get $get): bool => $get('type') === 'PHONE_NUMBER')
                            ->visible(fn (Get $get): bool => $get('type') === 'PHONE_NUMBER'),

                        TextInput::make('url')
                            ->label('Indirizzo HTTPS')
                            ->maxLength(2000)
                            ->required(fn (Get $get): bool => $get('type') === 'URL')
                            ->visible(fn (Get $get): bool => $get('type') === 'URL'),

                        TextInput::make('url_example')
                            ->label('Link completo di esempio per Meta')
                            ->maxLength(2000)
                            ->required(fn (Get $get): bool => $get('type') === 'URL' && str_contains((string) $get('url'), '{{'))
                            ->visible(fn (Get $get): bool => $get('type') === 'URL' && str_contains((string) $get('url'), '{{')),
                    ])
                    ->default([])
                    ->maxItems(10)
                    ->addActionLabel('Aggiungi pulsante')
                    ->reorderable()
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->visible(fn (Get $get): bool => $get('category') !== TemplateCategory::Authentication->value)
                    ->helperText('Quick reply, chiamata e link HTTPS. Metti le risposte rapide prima di chiamata e link; massimo 10 pulsanti.')
                    ->columnSpanFull(),

                KeyValue::make('body_examples')
                    ->label('Esempi delle variabili per Meta')
                    ->keyLabel('Numero variabile')
                    ->valueLabel('Valore di esempio')
                    ->addActionLabel('Aggiungi esempio')
                    ->disabled(fn (?Template $record): bool => filled($record?->external_id) && $record->status !== TemplateStatus::Rejected)
                    ->visible(fn (Get $get): bool => (new Template(['body' => $get('body')]))->placeholders() !== [])
                    ->helperText('Meta richiede esempi realistici per la revisione: per {{1}} inserisci 1 → Mario, per {{2}} inserisci 2 → 31/12/2026.')
                    ->columnSpanFull(),

                Select::make('status')
                    ->label('Stato approvazione')
                    ->options(collect(TemplateStatus::cases())
                        ->mapWithKeys(fn (TemplateStatus $s): array => [$s->value => $s->value])
                        ->all())
                    ->default(TemplateStatus::Draft)
                    ->required()
                    ->disabled(true)
                    ->helperText('Creazione e modifiche dei template rifiutati vengono inviate a Meta. Lo stato viene aggiornato dalla sincronizzazione.'),

                TextInput::make('external_id')
                    ->label('ID su Kapso')
                    ->disabled()
                    ->dehydrated(false),
            ]);
    }

    /**
     * Mostra il testo con dei valori d'esempio, per vedere come verra mentre scrivi.
     */
    protected static function preview(?string $body): string
    {
        if (blank($body)) {
            return '';
        }

        $samples = ['Mario', '31/12/2026', 'Cuneo', 'valore'];
        $template = new Template(['body' => $body]);

        $values = [];

        foreach ($template->placeholders() as $position => $number) {
            if (isset($samples[$position])) {
                $values[] = $samples[$position];
            } else {
                $values[] = 'valore'.$number;
            }
        }

        return $template->render($values);
    }

    protected static function headerFormat(Get $get): ?TemplateHeaderFormat
    {
        $value = $get('header_format');

        if ($value instanceof TemplateHeaderFormat) {
            return $value;
        }

        return is_string($value) ? TemplateHeaderFormat::tryFrom($value) : null;
    }
}
