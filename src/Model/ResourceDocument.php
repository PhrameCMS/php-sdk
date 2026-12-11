<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class ResourceDocument
{
    /**
     * @param list<ResourceObject> $included
     * @param array<string, mixed> $links
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public ResourceObject $resource,
        public array $included = [],
        public array $links = [],
        public array $meta = [],
    ) {}

    /**
     * @param array<string, mixed> $document
     */
    public static function fromDocument(array $document): self
    {
        $data = $document['data'] ?? null;
        if (!is_array($data) || array_is_list($data)) {
            throw new TransportException('JSON:API single-resource document requires an object "data" member.');
        }

        $resource = ResourceObject::fromArray($data);

        $included = [];
        if (array_key_exists('included', $document) && $document['included'] !== null) {
            if (!is_array($document['included']) || !array_is_list($document['included'])) {
                throw new TransportException('JSON:API document "included" member must be a list.');
            }

            foreach ($document['included'] as $rawIncluded) {
                if (!is_array($rawIncluded)) {
                    throw new TransportException('JSON:API "included" items must be objects.');
                }
                $included[] = ResourceObject::fromArray($rawIncluded);
            }
        }

        $links = [];
        if (isset($document['links']) && is_array($document['links'])) {
            foreach ($document['links'] as $key => $value) {
                $links[(string) $key] = $value;
            }
        }

        $meta = [];
        if (isset($document['meta']) && is_array($document['meta'])) {
            foreach ($document['meta'] as $key => $value) {
                $meta[(string) $key] = $value;
            }
        }

        return new self(
            resource: $resource,
            included: $included,
            links: $links,
            meta: $meta,
        );
    }

    public function findIncluded(string $type, string $id): ?ResourceObject
    {
        foreach ($this->included as $resource) {
            if ($resource->type === $type && $resource->id === $id) {
                return $resource;
            }
        }

        return null;
    }
}
