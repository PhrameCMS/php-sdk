<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;

final readonly class BundleSchema
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $links
     */
    public function __construct(
        public string $id,
        public string $entityType,
        public string $bundle,
        public array $schema,
        public array $meta = [],
        public array $links = [],
        public ?string $correlationId = null,
    ) {}

    public static function fromResponse(ResponseData $response): self
    {
        $resource = $response->body['data'] ?? null;
        if (!is_array($resource)) {
            throw new TransportException('Bundle schema response is missing a valid "data" resource object.');
        }

        $links = is_array($response->body['links'] ?? null)
            ? self::normalizeMap($response->body['links'])
            : [];

        return self::fromResource(
            resource: $resource,
            links: $links,
            correlationId: $response->correlationId,
        );
    }

    /**
     * @param array<array-key, mixed> $resource
     * @param array<string, mixed>    $links
     */
    public static function fromResource(
        array $resource,
        array $links = [],
        ?string $correlationId = null,
    ): self {
        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new TransportException('Bundle schema resource is missing a valid "id".');
        }

        $attributes = $resource['attributes'] ?? null;
        if (!is_array($attributes)) {
            throw new TransportException('Bundle schema resource is missing a valid "attributes" object.');
        }

        $entityType = $attributes['entity_type'] ?? null;
        if (!is_string($entityType) || $entityType === '') {
            throw new TransportException('Bundle schema resource is missing a valid "attributes.entity_type".');
        }

        $bundle = $attributes['bundle'] ?? null;
        if (!is_string($bundle) || $bundle === '') {
            throw new TransportException('Bundle schema resource is missing a valid "attributes.bundle".');
        }

        $schema = is_array($attributes['schema'] ?? null)
            ? self::normalizeMap($attributes['schema'])
            : [];

        $meta = is_array($resource['meta'] ?? null)
            ? self::normalizeMap($resource['meta'])
            : [];

        return new self(
            id: $id,
            entityType: $entityType,
            bundle: $bundle,
            schema: $schema,
            meta: $meta,
            links: $links,
            correlationId: $correlationId,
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
