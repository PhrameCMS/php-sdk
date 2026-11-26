<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class ResourceCollection
{
    /**
     * @param list<ResourceObject> $items
     * @param list<ResourceObject> $included
     */
    public function __construct(
        public array $items,
        public array $included,
        public PageMeta $meta,
        public PageLinks $links,
    ) {}

    /**
     * @param array<string, mixed> $document
     */
    public static function fromDocument(array $document): self
    {
        $rawItems = $document['data'] ?? null;
        if (!is_array($rawItems) || !array_is_list($rawItems)) {
            throw new TransportException('JSON:API collection document requires a list "data" member.');
        }

        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                throw new TransportException('JSON:API collection "data" items must be objects.');
            }
            $items[] = ResourceObject::fromArray($rawItem);
        }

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

        $rawMeta = [];
        if (isset($document['meta']) && is_array($document['meta'])) {
            foreach ($document['meta'] as $key => $value) {
                $rawMeta[(string) $key] = $value;
            }
        }

        $rawLinks = [];
        if (isset($document['links']) && is_array($document['links'])) {
            foreach ($document['links'] as $key => $value) {
                $rawLinks[(string) $key] = $value;
            }
        }

        return new self(
            items: $items,
            included: $included,
            meta: PageMeta::fromArray($rawMeta),
            links: PageLinks::fromArray($rawLinks),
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
