<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;

final readonly class RevisionRecord
{
    public const string RESOURCE_TYPE = 'entity-revision';

    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(
        public string $revisionId,
        public string $entityId,
        public string $entityType,
        public string $bundle,
        public string $state,
        public array $fields,
        public string $logMessage,
        public string $actorId,
        public string $actorType,
        public string $createdAt,
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return self::fromResource(ResourceObject::fromArray($data));
    }

    public static function fromResource(ResourceObject $resource): self
    {
        if ($resource->type !== self::RESOURCE_TYPE) {
            throw new TransportException(sprintf(
                'Expected revision resource type "%s", got "%s".',
                self::RESOURCE_TYPE,
                $resource->type,
            ));
        }

        $attrs = $resource->attributes;

        $fields = [];
        if (isset($attrs['fields']) && is_array($attrs['fields'])) {
            foreach ($attrs['fields'] as $key => $value) {
                $fields[(string) $key] = $value;
            }
        }

        return new self(
            revisionId: $resource->id,
            entityId: self::extractString($attrs, 'entity_id'),
            entityType: self::extractString($attrs, 'entity_type'),
            bundle: self::extractString($attrs, 'bundle'),
            state: self::extractString($attrs, 'state'),
            fields: $fields,
            logMessage: self::extractString($attrs, 'log_message'),
            actorId: self::extractString($attrs, 'actor_id'),
            actorType: self::extractString($attrs, 'actor_type'),
            createdAt: self::extractString($attrs, 'created_at'),
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function extractString(array $attributes, string $key): string
    {
        return isset($attributes[$key]) && is_string($attributes[$key]) ? $attributes[$key] : '';
    }
}
