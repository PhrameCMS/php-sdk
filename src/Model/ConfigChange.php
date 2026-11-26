<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class ConfigChange
{
    /**
     * @param ?array<string, mixed> $before
     * @param ?array<string, mixed> $after
     */
    public function __construct(
        public string $name,
        public ?array $before = null,
        public ?array $after = null,
    ) {}

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $name = $payload['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new TransportException('Configuration diff entry is missing a valid "name".');
        }

        $before = is_array($payload['before'] ?? null)
            ? self::normalizeMap($payload['before'])
            : null;

        $after = is_array($payload['after'] ?? null)
            ? self::normalizeMap($payload['after'])
            : null;

        return new self(
            name: $name,
            before: $before,
            after: $after,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalizeMap(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
