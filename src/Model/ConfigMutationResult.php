<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Http\ResponseData;

final readonly class ConfigMutationResult
{
    /**
     * @param ?array<string, mixed> $data
     * @param array<string, mixed>  $meta
     * @param array<string, mixed>  $links
     */
    public function __construct(
        public string $name,
        public bool $changed,
        public bool $deleted,
        public bool $dryRun,
        public ?string $snapshotId = null,
        public ?ConfigDiff $diff = null,
        public ?array $data = null,
        public array $meta = [],
        public array $links = [],
        public ?string $correlationId = null,
    ) {}

    public static function fromResponse(ResponseData $response, string $fallbackName): self
    {
        $meta = is_array($response->body['meta'] ?? null)
            ? self::normalizeMap($response->body['meta'])
            : [];

        $links = is_array($response->body['links'] ?? null)
            ? self::normalizeMap($response->body['links'])
            : [];

        $resource = is_array($response->body['data'] ?? null)
            ? $response->body['data']
            : null;

        if ($resource !== null && is_string($resource['id'] ?? null) && $resource['id'] !== '') {
            $name = $resource['id'];
        } elseif (is_string($meta['name'] ?? null) && $meta['name'] !== '') {
            $name = $meta['name'];
        } else {
            $name = $fallbackName;
        }

        $data = $resource !== null && is_array($resource['attributes'] ?? null)
            ? self::normalizeMap($resource['attributes'])
            : null;

        $deleted = is_bool($meta['deleted'] ?? null) ? $meta['deleted'] : false;
        $changed = is_bool($meta['changed'] ?? null) ? $meta['changed'] : $deleted;
        $dryRun = is_bool($meta['dry_run'] ?? null) ? $meta['dry_run'] : false;

        $rawSnapshotId = $meta['snapshot_id'] ?? null;
        $snapshotId = is_string($rawSnapshotId) && $rawSnapshotId !== '' ? $rawSnapshotId : null;

        $diff = is_array($meta['diff'] ?? null)
            ? ConfigDiff::fromDiffArray($meta['diff'])
            : null;

        return new self(
            name: $name,
            changed: $changed,
            deleted: $deleted,
            dryRun: $dryRun,
            snapshotId: $snapshotId,
            diff: $diff,
            data: $data,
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
