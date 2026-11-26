<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;

final readonly class ConfigDiff
{
    /**
     * @param list<ConfigChange>   $created
     * @param list<ConfigChange>   $updated
     * @param list<ConfigChange>   $deleted
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $links
     */
    public function __construct(
        public bool $empty,
        public array $created = [],
        public array $updated = [],
        public array $deleted = [],
        public array $meta = [],
        public array $links = [],
        public ?string $correlationId = null,
    ) {}

    public static function fromResponse(ResponseData $response): self
    {
        $meta = is_array($response->body['meta'] ?? null)
            ? self::normalizeMap($response->body['meta'])
            : [];

        $links = is_array($response->body['links'] ?? null)
            ? self::normalizeMap($response->body['links'])
            : [];

        $rawDiff = is_array($meta['diff'] ?? null) ? $meta['diff'] : [];
        $empty = is_bool($meta['empty'] ?? null) ? $meta['empty'] : null;

        return self::fromDiffArray(
            diff: $rawDiff,
            empty: $empty,
            meta: $meta,
            links: $links,
            correlationId: $response->correlationId,
        );
    }

    /**
     * @param array<array-key, mixed> $diff
     * @param array<string, mixed>    $meta
     * @param array<string, mixed>    $links
     */
    public static function fromDiffArray(
        array $diff,
        ?bool $empty = null,
        array $meta = [],
        array $links = [],
        ?string $correlationId = null,
    ): self {
        $created = self::parseChanges($diff['created'] ?? null);
        $updated = self::parseChanges($diff['updated'] ?? null);
        $deleted = self::parseChanges($diff['deleted'] ?? null);

        return new self(
            empty: $empty ?? ($created === [] && $updated === [] && $deleted === []),
            created: $created,
            updated: $updated,
            deleted: $deleted,
            meta: $meta,
            links: $links,
            correlationId: $correlationId,
        );
    }

    /**
     * @return list<ConfigChange>
     */
    private static function parseChanges(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $changes = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new TransportException('Configuration diff change entry must be a JSON object.');
            }

            $changes[] = ConfigChange::fromArray($entry);
        }

        return $changes;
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
