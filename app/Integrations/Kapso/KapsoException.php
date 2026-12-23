<?php

namespace App\Integrations\Kapso;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

class KapsoException extends RuntimeException
{
    public static function fromResponse(Response $response): self
    {
        $message = $response->json('error')
            ?? $response->json('error.message')
            ?? $response->body();

        if (is_array($message)) {
            $message = json_encode($message);
        }

        if ($response->status() === 403 && Str::contains(strtolower((string) $message), 'url host is not allowed')) {
            $message = 'Kapso non può raggiungere questo host. In locale esponi l’app con un tunnel HTTPS pubblico e imposta APP_URL sul suo indirizzo, oppure usa un URL HTTPS pubblico per il file.';
        }

        return new self(sprintf('Kapso %d: %s', $response->status(), Str::of((string) $message)->limit(300)), $response->status());
    }
}
