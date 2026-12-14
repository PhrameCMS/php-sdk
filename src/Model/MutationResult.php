<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class MutationResult
{
    /**
     * @param ?array<string, mixed> $diff
     * @param array<string, mixed>  $meta
     */
    public function __construct(
        public ?ResourceObject $resource,
        public bool $dryRun,
        public ?array $diff = null,
        public array $meta = [],
    ) {}

    /**
     * @param array<string, mixed> $document
     */
    public static function fromDocument(array $document): self
    {
        $resource = null;
        if (array_key_exists('data', $document) && $document['data'] !== null) {
            if (!is_array($document['data']) || array_is_list($document['data'])) {
                throw new TransportException('JSON:API mutation "data" member must be an object or null.');
            }

            $resource = ResourceObject::fromArray($document['data']);
        }

        $meta = [];
        if (isset($document['meta']) && is_array($document['meta'])) {
            foreach ($document['meta'] as $key => $value) {
                $meta[(string) $key] = $value;
            }
        }

        $dryRun = isset($meta['dry_run']) && is_bool($meta['dry_run']) ? $meta['dry_run'] : false;

        $diff = null;
        if (isset($meta['diff']) && is_array($meta['diff'])) {
            $diff = [];
            foreach ($meta['diff'] as $key => $value) {
                $diff[(string) $key] = $value;
            }
        }

        return new self(
            resource: $resource,
            dryRun: $dryRun,
            diff: $diff,
            meta: $meta,
        );
    }
}
