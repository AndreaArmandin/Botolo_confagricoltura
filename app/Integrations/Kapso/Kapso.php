<?php

namespace App\Integrations\Kapso;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Kapso
{
    public function __construct(
        protected ?string $phoneId = null,
    ) {
        $this->phoneId ??= config('kapso.phone_id');
    }

    /**
     * Manda un testo libero.
     *
     * Funziona solo se la finestra di 24 ore e aperta, cioe se il destinatario
     * ci ha scritto per primo. Fuori da quella, WhatsApp risponde 422 e bisogna
     * usare un template.
     *
     * @return string L'id del messaggio, serve dopo per agganciare i webhook.
     *
     * @throws KapsoException
     */
    public function sendText(string $to, string $body): string
    {
        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => $body],
        ]);
    }

    public function uploadMedia(string $path, string $mimeType, string $filename): string
    {
        $disk = Storage::disk('local');

        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
            throw new KapsoException('Allega un’immagine JPG o PNG oppure un PDF.');
        }

        $response = Http::baseUrl(rtrim((string) config('kapso.base_url'), '/').'/')
            ->withHeader('X-API-Key', (string) config('kapso.api_key'))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout((int) config('kapso.timeout'))
            ->attach('file', $disk->get($path), $filename, ['Content-Type' => $mimeType])
            ->post("{$this->phoneId}/media", [
                'messaging_product' => 'whatsapp',
                'type' => $mimeType,
            ]);

        if ($response->failed()) {
            throw KapsoException::fromResponse($response);
        }

        $id = $response->json('id');

        if (blank($id)) {
            throw new KapsoException('Kapso ha caricato l’allegato ma non ha restituito il suo ID.');
        }

        return $id;
    }

    /**
     * Carica su Kapso il file di esempio richiesto da Meta per approvare un header multimediale.
     *
     * @throws KapsoException
     */
    /**
     * @return array{handle: string, mime_type: string|null}
     *
     * @throws KapsoException
     */
    public function uploadTemplateHeaderHandle(string $sourceUrl): array
    {
        if (blank($this->phoneId)) {
            throw new KapsoException('KAPSO_PHONE_ID non configurato: serve per caricare il file di esempio dell’header.');
        }

        try {
            $response = $this->platformRequest()->post('whatsapp/media', [
                'media_ingest' => [
                    'phone_number_id' => $this->phoneId,
                    'source' => $sourceUrl,
                    'delivery' => 'meta_resumable_asset',
                ],
            ]);
        } catch (ConnectionException $exception) {
            throw new KapsoException('Connessione a Kapso non riuscita durante il caricamento del file header.', previous: $exception);
        }

        if ($response->failed()) {
            throw KapsoException::fromResponse($response);
        }

        $handle = $response->json('data.target.handle');

        if (! is_string($handle) || blank($handle)) {
            throw new KapsoException('Kapso non ha restituito il riferimento del file header.');
        }

        $mimeType = $response->json('data.resource.mime_type');

        return [
            'handle' => $handle,
            'mime_type' => is_string($mimeType) ? $mimeType : null,
        ];
    }

    public function sendDocument(string $to, string $mediaId, string $caption, string $filename): string
    {
        $document = ['id' => $mediaId];

        if (filled($caption)) {
            $document['caption'] = $caption;
        }

        if (filled($filename)) {
            $document['filename'] = $filename;
        }

        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'document',
            'document' => $document,
        ]);
    }

    public function sendImage(string $to, string $mediaId, string $caption): string
    {
        $image = ['id' => $mediaId];

        if (filled($caption)) {
            $image['caption'] = $caption;
        }

        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'image',
            'image' => $image,
        ]);
    }

    /**
     * Manda un template gia approvato. Non serve nessuna finestra aperta.
     *
     * @param  array<int, string>  $parameters  I valori per {{1}}, {{2}}...
     *
     * @throws KapsoException
     */
    public function sendTemplate(
        string $to,
        string $templateName,
        string $language = 'it',
        array $parameters = [],
        ?string $mediaPath = null,
        ?string $mediaUrl = null,
        ?string $mediaType = null,
        ?string $mediaFilename = null,
        array $buttonComponents = [],
    ): string {
        $template = [
            'name' => $templateName,
            'language' => ['code' => $language],
        ];

        $components = [];

        if (filled($mediaPath) || filled($mediaUrl)) {
            $type = strtolower((string) $mediaType);

            if (! in_array($type, ['image', 'video', 'document'], true)) {
                throw new KapsoException('Il template richiede un header immagine, video o documento valido.');
            }

            if (filled($mediaPath)) {
                $disk = Storage::disk('local');

                if (! $disk->exists($mediaPath)) {
                    throw new KapsoException('Il file header del template non è più disponibile.');
                }

                try {
                    $mediaUrl = $disk->temporaryUrl($mediaPath, now()->addMinutes(15));
                } catch (Throwable $exception) {
                    throw new KapsoException('Non è stato possibile preparare il link sicuro per il file header.', previous: $exception);
                }
            }

            if (! is_string($mediaUrl) || filter_var($mediaUrl, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($mediaUrl), 'https://')) {
                throw new KapsoException('Il link del file header deve essere un URL HTTPS accessibile senza login.');
            }

            $media = ['link' => $mediaUrl];

            if ($type === 'document' && filled($mediaFilename)) {
                $media['filename'] = $mediaFilename;
            }

            $components[] = [
                'type' => 'header',
                'parameters' => [[
                    'type' => $type,
                    $type => $media,
                ]],
            ];
        }

        if (filled($parameters)) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    fn (string $value): array => ['type' => 'text', 'text' => $value],
                    array_values($parameters),
                ),
            ];
        }

        array_push($components, ...$buttonComponents);

        if ($components !== []) {
            $template['components'] = $components;
        }

        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * Chiede a Meta l'elenco dei template del nostro business account.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws KapsoException
     */
    public function templates(?string $businessId = null): array
    {
        $businessId ??= config('kapso.business_id');

        if (blank($businessId)) {
            throw new KapsoException('KAPSO_BUSINESS_ID non configurato: senza non si possono leggere i template.');
        }

        $response = $this->request()->get("{$businessId}/message_templates", ['limit' => 100]);

        if ($response->failed()) {
            throw KapsoException::fromResponse($response);
        }

        return $response->json('data') ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws KapsoException
     */
    protected function send(array $payload): string
    {
        $response = $this->request()->post("{$this->phoneId}/messages", $payload);

        if ($response->failed()) {
            throw KapsoException::fromResponse($response);
        }

        $id = $response->json('messages.0.id');

        if (blank($id)) {
            throw new KapsoException('Kapso accepted the message but returned no message id.');
        }

        return $id;
    }

    protected function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('kapso.base_url'), '/').'/')
            ->withHeader('X-API-Key', (string) config('kapso.api_key'))
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('kapso.timeout'));
    }

    protected function platformRequest(): PendingRequest
    {
        $url = parse_url((string) config('kapso.base_url'));
        $origin = ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'api.kapso.ai');

        if (isset($url['port'])) {
            $origin .= ':'.$url['port'];
        }

        return Http::baseUrl(rtrim($origin, '/').'/platform/v1/')
            ->withHeader('X-API-Key', (string) config('kapso.api_key'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout((int) config('kapso.timeout'));
    }
}
