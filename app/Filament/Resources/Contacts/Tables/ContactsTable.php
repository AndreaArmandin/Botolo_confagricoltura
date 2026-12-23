<?php

namespace App\Filament\Resources\Contacts\Tables;

use App\Enums\TemplateHeaderFormat;
use App\Integrations\Kapso\Kapso;
use App\Integrations\Kapso\KapsoException;
use App\Jobs\SendMessageJob;
use App\Models\Contact;
use App\Models\Template;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class ContactsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('surname')
                    ->searchable(),
                TextColumn::make('email')
                    ->searchable(),
                TextColumn::make('phone')
                    ->searchable(),
                TextColumn::make('address')
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('tags')
                    ->relationship('tags', 'name')
                    ->label('Tags'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('sendMessage')
                    ->label('Invia messaggio')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->schema([

                        Select::make('message_content_type')
                            ->label('Tipo di contenuto')
                            ->default('template')
                            ->required()
                            ->live()
                            ->options([
                                'template' => 'Template',
                                'custom' => 'Messaggio personalizzato',
                            ]),

                        Textarea::make('custom_message')
                            ->label('Messaggio o didascalia')
                            ->rows(5)
                            ->required(fn (Get $get): bool => $get('message_content_type') === 'custom' && blank($get('custom_attachment')))
                            ->maxLength(fn (Get $get): int => filled($get('custom_attachment')) ? 1024 : 4096)
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'custom')
                            ->helperText('Scrivi un testo oppure allega un’immagine o un PDF. Il testo diventa la didascalia dell’allegato. L’invio è consentito entro 24 ore dall’ultimo messaggio del contatto.'),

                        FileUpload::make('custom_attachment')
                            ->label('Allega immagine o PDF (facoltativo)')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])
                            ->maxSize(5120)
                            ->disk('local')
                            ->directory('whatsapp-message-attachments')
                            ->storeFileNamesIn('custom_attachment_name')
                            ->visibility('private')
                            ->deleteUploadedFileUsing(fn (string $file): bool => Storage::disk('local')->delete($file))
                            ->live()
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'custom')
                            ->helperText('JPG, PNG o PDF. Massimo 5 MB.'),

                        Select::make('template_id')
                            ->label('Template')
                            ->options(fn (): array => Template::approved()->pluck('name', 'id')->all())
                            ->required(fn (Get $get): bool => $get('message_content_type') === 'template')
                            ->live()
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template')
                            ->helperText('Solo i template approvati da Meta possono partire.'),

                        Select::make('template_header_source')
                            ->label('Origine del file header')
                            ->options([
                                'file' => 'Carica dal computer',
                                'url' => 'Inserisci URL HTTPS',
                            ])
                            ->default('file')
                            ->live()
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template' && static::selectedTemplate($get)?->header_format !== null),

                        FileUpload::make('template_header_media_path')
                            ->key(fn (Get $get): string => 'send-template-header-'.($get('template_id') ?: 'none'))
                            ->label('File header per questo invio')
                            ->acceptedFileTypes(fn (Get $get): array => static::selectedTemplate($get)?->header_format?->acceptedMimeTypes() ?? [])
                            ->maxSize(fn (Get $get): int => static::selectedTemplate($get)?->header_format?->maxSizeKilobytes() ?? 102_400)
                            ->disk('local')
                            ->directory('template-header-overrides')
                            ->storeFileNamesIn('template_header_media_name')
                            ->visibility('private')
                            ->deleteUploadedFileUsing(fn (string $file): bool => Storage::disk('local')->delete($file))
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template'
                                && static::selectedTemplate($get)?->header_format !== null
                                && $get('template_header_source') !== 'url')
                            ->required(fn (Get $get): bool => $get('message_content_type') === 'template'
                                && static::selectedTemplate($get)?->header_format !== null
                                && $get('template_header_source') !== 'url'
                                && blank(static::selectedTemplate($get)?->header_send_media_path)
                                && blank(static::selectedTemplate($get)?->header_media_path)
                                && blank(static::selectedTemplate($get)?->header_send_media_url)
                                && blank(static::selectedTemplate($get)?->header_media_url))
                            ->helperText(fn (Get $get): string => filled(static::selectedTemplate($get)?->header_send_media_path)
                                || filled(static::selectedTemplate($get)?->header_media_path)
                                || filled(static::selectedTemplate($get)?->header_send_media_url)
                                || filled(static::selectedTemplate($get)?->header_media_url)
                                ? 'Facoltativo: se lo lasci vuoto viene usato il file predefinito del template. In locale, per file caricati serve un tunnel HTTPS pubblico e APP_URL configurato sul tunnel.'
                                : 'Questo template richiede un file header per l’invio. In locale, per file caricati serve un tunnel HTTPS pubblico e APP_URL configurato sul tunnel.'),

                        TextInput::make('template_header_media_url')
                            ->label('URL pubblico del file header')
                            ->url()
                            ->rule('regex:/^https:\/\//i')
                            ->maxLength(2048)
                            ->required(fn (Get $get): bool => $get('message_content_type') === 'template'
                                && static::selectedTemplate($get)?->header_format !== null
                                && $get('template_header_source') === 'url')
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template'
                                && static::selectedTemplate($get)?->header_format !== null
                                && $get('template_header_source') === 'url')
                            ->helperText('Link HTTPS pubblico e diretto al file, senza login. Un file su localhost non è raggiungibile da Kapso.'),

                        TextInput::make('template_header_url_filename')
                            ->label('Nome del documento')
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template'
                                && static::selectedTemplate($get)?->header_format === TemplateHeaderFormat::Document
                                && $get('template_header_source') === 'url')
                            ->helperText('Facoltativo per i documenti: se vuoto viene ricavato dall’URL.'),

                        Placeholder::make('anteprima')
                            ->label('Testo che verrà inviato')
                            ->content(fn (Get $get): string => static::previewFor($get))
                            ->visible(fn (Get $get): bool => $get('message_content_type') === 'template'),

                        ...static::valueFields(),
                        ...static::buttonValueFields(),

                        Toggle::make('schedule_send')
                            ->label('Invia in un secondo momento')
                            ->live(),

                        DateTimePicker::make('scheduled_at')
                            ->label('Data e ora di invio (Italia)')
                            ->timezone('Europe/Rome')
                            ->required(fn (Get $get): bool => (bool) $get('schedule_send'))
                            ->visible(fn (Get $get): bool => (bool) $get('schedule_send')),

                    ])
                    ->action(function (Collection $records, array $data, Kapso $kapso) {
                        static::sendMessages($records, $data, $kapso);
                    }),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    protected static function sendMessages(Collection $contacts, array $data, Kapso $kapso): void
    {
        $template = null;
        $values = [];
        $buttonParameters = [];

        // Se il tipo di contenuto del messaggio è un template, recupera il template approvato e i valori associati.
        if ($data['message_content_type'] === 'template') {
            $template = Template::approved()->findOrFail($data['template_id']);
            $values = static::valuesFrom($data, $template);
            $buttonParameters = static::buttonValuesFrom($data, $template);
        }

        try {
            // Prova a caricare l'allegato personalizzato se presente.
            $attachment = $template === null
                ? static::uploadCustomAttachment($data, $contacts, $template, $kapso)
                : static::templateHeaderForSend($data, $contacts, $template);
        } catch (KapsoException $exception) {
            Notification::make()
                ->title('Allegato non caricato')
                ->body($exception->getMessage())
                ->status('danger')
                ->send();

            return;
        }

        // Determina la data e l'ora di invio programmata, se presente.
        $scheduledAt = empty($data['schedule_send'])
            ? null
            : Carbon::parse($data['scheduled_at']);

        // Prepara i messaggi per l'invio, tenendo conto della data e ora programmata.
        $counts = static::prepareMessages($contacts, $data, $template, $values, $attachment, $buttonParameters, $scheduledAt);
        $title = $scheduledAt === null
            ? "{$counts['prepared']} messaggi in coda"
            : "{$counts['prepared']} messaggi programmati";

        Notification::make()
            ->title($title)
            ->body($counts['skipped'] > 0 ? "{$counts['skipped']} saltati perche senza telefono." : null)
            ->status($counts['skipped'] > 0 ? 'warning' : 'success')
            ->send();
    }

    protected static function uploadCustomAttachment(array $data, Collection $contacts, ?Template $template, Kapso $kapso): ?array
    {
        $filePath = $data['custom_attachment'] ?? null;

        if (! is_string($filePath) || blank($filePath)) {
            return null;
        }

        $disk = Storage::disk('local');

        try {
            $mimeType = $disk->mimeType($filePath);
            $mediaType = match ($mimeType) {
                'image/jpeg', 'image/png' => 'image',
                'application/pdf' => 'document',
                default => throw new KapsoException('Tipo di file non supportato.'),
            };

            if ($template !== null || ! $contacts->contains(fn (Contact $contact): bool => $contact->whatsAppNumber() !== null)) {
                return null;
            }

            $filename = basename((string) ($data['custom_attachment_name'] ?? $filePath));

            return [
                'id' => $kapso->uploadMedia($filePath, (string) $mimeType, $filename),
                'type' => $mediaType,
                'filename' => $filename,
            ];
        } finally {
            $disk->delete($filePath);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{path?: string, url?: string, type: string, filename: string}|null
     *
     * @throws KapsoException
     */
    protected static function templateHeaderForSend(array $data, Collection $contacts, Template $template): ?array
    {
        $format = $template->header_format;

        if ($format === null || ! $contacts->contains(fn (Contact $contact): bool => $contact->whatsAppNumber() !== null)) {
            return null;
        }

        $source = $data['template_header_source'] ?? 'file';
        $overridePath = $data['template_header_media_path'] ?? null;
        $overrideUrl = trim((string) ($data['template_header_media_url'] ?? ''));

        if ($source === 'url') {
            if (filter_var($overrideUrl, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($overrideUrl), 'https://')) {
                throw new KapsoException('Inserisci un URL HTTPS pubblico e diretto al file header.');
            }

            $filename = trim((string) ($data['template_header_url_filename'] ?? ''));
            $filename = $filename !== '' ? $filename : basename(rawurldecode((string) parse_url($overrideUrl, PHP_URL_PATH)));
            $filename = $filename !== '' ? $filename : 'documento';

            $template->forceFill([
                'header_send_media_path' => null,
                'header_send_media_url' => $overrideUrl,
                'header_send_media_name' => $filename,
            ])->saveQuietly();

            return [
                'url' => $overrideUrl,
                'type' => $format->mediaType(),
                'filename' => $filename,
            ];
        }

        $hasOverridePath = is_string($overridePath) && filled($overridePath);
        $path = $hasOverridePath
            ? $overridePath
            : ($template->header_send_media_path ?: $template->header_media_path);

        if (! is_string($path) || blank($path)) {
            $defaultUrl = $template->header_send_media_url ?: $template->header_media_url;

            if (is_string($defaultUrl) && filled($defaultUrl)) {
                if (filter_var($defaultUrl, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($defaultUrl), 'https://')) {
                    throw new KapsoException('Il file URL predefinito del template non è un link HTTPS valido. Aggiorna il file del template.');
                }

                $filename = $template->header_send_media_name ?: $template->header_media_name;
                $filename = $filename ?: basename(rawurldecode((string) parse_url($defaultUrl, PHP_URL_PATH)));

                return [
                    'url' => $defaultUrl,
                    'type' => $format->mediaType(),
                    'filename' => $filename ?: 'documento',
                ];
            }

            throw new KapsoException('Questo template richiede un file header. Seleziona un file oppure inserisci un URL HTTPS.');
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            throw new KapsoException('Il file header predefinito non è più disponibile. Caricane uno nuovo per l’invio.');
        }

        $mimeType = $disk->mimeType($path);
        $detectedFormat = is_string($mimeType) ? TemplateHeaderFormat::fromMimeType($mimeType) : null;

        if ($detectedFormat !== $format) {
            throw new KapsoException('Il file scelto non corrisponde al formato header richiesto dal template.');
        }

        $filename = filled($data['template_header_media_name'] ?? null)
            ? basename((string) $data['template_header_media_name'])
            : basename((string) ($template->header_send_media_name ?: $template->header_media_name ?: $path));

        if ($hasOverridePath) {
            $template->forceFill([
                'header_send_media_path' => $path,
                'header_send_media_url' => null,
                'header_send_media_name' => $filename,
            ])->saveQuietly();
        }

        return [
            'path' => $path,
            'type' => $format->mediaType(),
            'filename' => $filename,
        ];
    }

    // Costruisce i messaggi da inviare per ciascun contatto, tenendo conto del template, dei valori e della data e ora programmata.
    // prepareCustomMessage: quando non è selezionato alcun template
    // prepareMessage: quando è selezionato un template
    protected static function prepareMessages(
        Collection $contacts,
        array $data,
        ?Template $template,
        array $values,
        ?array $attachment,
        array $buttonParameters,
        ?Carbon $scheduledAt,
    ): array {
        $prepared = 0;
        $skipped = 0;

        foreach ($contacts as $contact) {
            $message = $template === null
                ? $contact->prepareCustomMessage(
                    body: (string) ($data['custom_message'] ?? ''),
                    mediaId: $attachment['id'] ?? null,
                    scheduledAt: $scheduledAt,
                    mediaType: $attachment['type'] ?? null,
                    mediaFilename: $attachment['filename'] ?? null,
                )
                : $contact->prepareMessage(
                    template: $template,
                    values: $values,
                    scheduledAt: $scheduledAt,
                    headerMediaPath: $attachment['path'] ?? null,
                    headerMediaUrl: $attachment['url'] ?? null,
                    headerMediaType: $attachment['type'] ?? null,
                    headerMediaFilename: $attachment['filename'] ?? null,
                    buttonParameters: $buttonParameters,
                );

            if ($message === null) {
                $skipped++;

                continue;
            }

            if ($scheduledAt === null) {

                // Job per inviare il messaggio immediatamente se non è programmato.
                SendMessageJob::dispatch($message);
            }

            $prepared++;
        }

        return ['prepared' => $prepared, 'skipped' => $skipped];
    }

    // Funzioni per gestire i campi dei valori dei template e la loro anteprima.
    protected static function valueFields(): array
    {
        $fields = [];

        for ($n = 1; $n <= 4; $n++) {
            $field = TextInput::make("value_{$n}")
                ->label("Valore {{{$n}}}")
                ->required(fn (Get $get): bool => $get('message_content_type') === 'template' && count(static::placeholdersOf($get)) >= $n)
                ->maxLength(255)
                ->visible(function (Get $get) use ($n): bool {
                    return $get('message_content_type') === 'template' && count(static::placeholdersOf($get)) >= $n;
                });

            // la prima casella e quasi sempre il nome, la precompiliamo
            if ($n === 1) {
                $field->default('{nome}')
                    ->helperText('Puoi usare {nome}, {cognome} o {email}: vengono sostituiti contatto per contatto.');
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /** @return array<int, TextInput> */
    protected static function buttonValueFields(): array
    {
        $fields = [];

        for ($index = 0; $index < 10; $index++) {
            $buttonIndex = $index;
            $fields[] = TextInput::make('url_button_'.$buttonIndex)
                ->label('Valore per il link dinamico '.($buttonIndex + 1))
                ->maxLength(255)
                ->required(fn (Get $get): bool => $get('message_content_type') === 'template' && static::hasDynamicUrlButton($get, $buttonIndex))
                ->visible(fn (Get $get): bool => $get('message_content_type') === 'template' && static::hasDynamicUrlButton($get, $buttonIndex));
        }

        return $fields;
    }

    protected static function hasDynamicUrlButton(Get $get, int $index): bool
    {
        return array_key_exists($index, static::selectedTemplate($get)?->dynamicUrlButtons() ?? []);
    }

    /**
     * I buchi del template attualmente scelto nella tendina.
     *
     * @return array<int, int>
     */
    protected static function placeholdersOf(Get $get): array
    {
        $template = static::selectedTemplate($get);

        if ($template === null) {
            return [];
        }

        return $template->placeholders();
    }

    /**
     * Il testo come apparira, con dentro i valori scritti finora.
     */
    protected static function previewFor(Get $get): string
    {
        $template = static::selectedTemplate($get);

        if ($template === null) {
            return 'Scegli un template.';
        }

        $values = [];

        foreach ($template->placeholders() as $position => $number) {
            // se la casella e ancora vuota lasciamo vedere il buco
            $values[] = (string) ($get('value_'.($position + 1)) ?? '{{'.$number.'}}');
        }

        return $template->render($values);
    }

    /**
     * I valori scritti nella modale, in ordine di buco.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected static function valuesFrom(array $data, Template $template): array
    {
        $values = [];

        foreach ($template->placeholders() as $position => $number) {
            $values[] = (string) ($data['value_'.($position + 1)] ?? '');
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected static function buttonValuesFrom(array $data, Template $template): array
    {
        $values = [];

        foreach ($template->dynamicUrlButtons() as $index => $button) {
            $values[$index] = (string) ($data['url_button_'.$index] ?? '');
        }

        return $values;
    }

    protected static function selectedTemplate(Get $get): ?Template
    {
        $id = $get('template_id');

        if (blank($id)) {
            return null;
        }

        return Template::find($id);
    }
}
