<?php

declare(strict_types=1);

namespace Anneal;

final readonly class Diagnostic implements \JsonSerializable
{
    public function __construct(
        public string $pass,
        public string $status,
        public string $symbol,
        public string $reason,
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    public function jsonSerialize(): array
    {
        return array_filter(get_object_vars($this), static fn ($value) => $value !== null);
    }
}
