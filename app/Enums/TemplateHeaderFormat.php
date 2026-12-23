<?php

namespace App\Enums;

enum TemplateHeaderFormat: string
{
    case Image = 'IMAGE';
    case Video = 'VIDEO';
    case Document = 'DOCUMENT';

    public function label(): string
    {
        return match ($this) {
            self::Image => 'Immagine',
            self::Video => 'Video',
            self::Document => 'Documento',
        };
    }

    /** @return list<string> */
    public function acceptedMimeTypes(): array
    {
        return match ($this) {
            self::Image => ['image/jpeg', 'image/png'],
            self::Video => ['video/mp4'],
            self::Document => [
                'application/pdf',
                'text/plain',
                'application/msword',
                'application/vnd.ms-excel',
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            ],
        };
    }

    public function maxSizeKilobytes(): int
    {
        return match ($this) {
            self::Image => 5_120,
            self::Video => 16_384,
            self::Document => 102_400,
        };
    }

    public function mediaType(): string
    {
        return strtolower($this->value);
    }

    public static function fromMimeType(string $mimeType): ?self
    {
        foreach (self::cases() as $format) {
            if (in_array($mimeType, $format->acceptedMimeTypes(), true)) {
                return $format;
            }
        }

        return null;
    }
}
