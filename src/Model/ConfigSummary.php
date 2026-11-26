<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class ConfigSummary
{
    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $name,
        public string $type = 'config',
        public array $attributes = [],
        public array $meta = [],
    ) {}

    /**
     * @param array<array-key, mixed> $resource
     */
    public static function fromResource(array $resource): self
    {
        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new TransportException('Configuration summary resource is missing a valid "id".');
        }

        $type = $resource['type'] ?? null;
        $resolvedType = is_string($type) && $type !== '' ? $type : 'config';

        $attributes = is_array($resource['attributes'] ?? null)
            ? self::normalizeMap($resource['attributes'])
            : [];

        $meta = is_array($resource['meta'] ?? null)
            ? self::normalizeMap($resource['meta'])
            : [];

        return new self(
            name: $id,
            type: $resolvedType,
            attributes: $attributes,
            meta: $meta,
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
