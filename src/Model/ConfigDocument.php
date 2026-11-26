<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;

final readonly class ConfigDocument
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $links
     */
    public function __construct(
        public string $name,
        public array $data,
        public ?string $hash = null,
        public array $meta = [],
        public array $links = [],
        public ?string $correlationId = null,
    ) {}

    public static function fromResponse(ResponseData $response): self
    {
        $resource = $response->body['data'] ?? null;
        if (!is_array($resource)) {
            throw new TransportException('Configuration response is missing a valid "data" resource object.');
        }

        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new TransportException('Configuration resource is missing a valid "id".');
        }

        $attributes = is_array($resource['attributes'] ?? null)
            ? self::normalizeMap($resource['attributes'])
            : [];

        $meta = is_array($resource['meta'] ?? null)
            ? self::normalizeMap($resource['meta'])
            : [];

        $rawHash = $meta['hash'] ?? null;
        $hash = is_string($rawHash) && $rawHash !== '' ? $rawHash : null;

        $links = is_array($response->body['links'] ?? null)
            ? self::normalizeMap($response->body['links'])
            : [];

        return new self(
            name: $id,
            data: $attributes,
            hash: $hash,
            meta: $meta,
            links: $links,
            correlationId: $response->correlationId,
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
