<?php

namespace App\Services\Images;

final class FetchedImage
{
    public function __construct(
        public readonly string $body,
        public readonly string $mime,
        public readonly string $extension,
        public readonly int $width,
        public readonly int $height,
        public readonly string $finalUrl,
    ) {}

    public function bytes(): int
    {
        return strlen($this->body);
    }
}
