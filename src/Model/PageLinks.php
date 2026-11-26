<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

final readonly class PageLinks
{
    public function __construct(
        public ?string $self = null,
        public ?string $first = null,
        public ?string $prev = null,
        public ?string $next = null,
        public ?string $last = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self: self::extractLink($data, 'self'),
            first: self::extractLink($data, 'first'),
            prev: self::extractLink($data, 'prev'),
            next: self::extractLink($data, 'next'),
            last: self::extractLink($data, 'last'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function extractLink(array $data, string $key): ?string
    {
        return isset($data[$key]) && is_string($data[$key]) && $data[$key] !== ''
            ? $data[$key]
            : null;
    }
}
