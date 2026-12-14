<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

use PhrameCms\Sdk\Exception\TransportException;
use UnexpectedValueException;

final readonly class ResourceObject
{
    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $type,
        public string $id,
        public array $attributes = [],
        public array $relationships = [],
        public array $meta = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $type = $data['type'] ?? null;
        if (!is_string($type) || trim($type) === '') {
            throw new TransportException('JSON:API resource object requires a non-empty string "type".');
        }

        $id = $data['id'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw new TransportException('JSON:API resource object requires a non-empty string "id".');
        }

        return new self(
            type: $type,
            id: $id,
            attributes: self::extractOptionalMap($data, 'attributes'),
            relationships: self::extractOptionalMap($data, 'relationships'),
            meta: self::extractOptionalMap($data, 'meta'),
        );
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    public function string(string $key): string
    {
        $value = $this->requireAttribute($key);
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf(
                'Attribute "%s" must be a string, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public function nullableString(string $key): ?string
    {
        if (!array_key_exists($key, $this->attributes) || $this->attributes[$key] === null) {
            return null;
        }

        $value = $this->attributes[$key];
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf(
                'Attribute "%s" must be a string or null, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public function int(string $key): int
    {
        $value = $this->requireAttribute($key);
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf(
                'Attribute "%s" must be an int, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        $value = $this->requireAttribute($key);
        if (!is_bool($value)) {
            throw new UnexpectedValueException(sprintf(
                'Attribute "%s" must be a bool, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function array(string $key): array
    {
        $value = $this->requireAttribute($key);
        if (!is_array($value)) {
            throw new UnexpectedValueException(sprintf(
                'Attribute "%s" must be an array, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public function state(): ?string
    {
        return $this->nullableString('state');
    }

    public function createdAt(): ?string
    {
        return $this->nullableString('created_at');
    }

    public function updatedAt(): ?string
    {
        return $this->nullableString('updated_at');
    }

    public function createdBy(): ?string
    {
        return $this->nullableString('created_by');
    }

    public function updatedBy(): ?string
    {
        return $this->nullableString('updated_by');
    }

    public function revisionId(): ?string
    {
        return $this->nullableMetaString('revision_id');
    }

    public function displayLabel(): ?string
    {
        return $this->nullableMetaString('display_label');
    }

    private function nullableMetaString(string $key): ?string
    {
        if (!array_key_exists($key, $this->meta) || $this->meta[$key] === null) {
            return null;
        }

        $value = $this->meta[$key];
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf(
                'Meta "%s" must be a string or null, got %s.',
                $key,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    private function requireAttribute(string $key): mixed
    {
        if (!array_key_exists($key, $this->attributes)) {
            throw new UnexpectedValueException(sprintf('Attribute "%s" is missing.', $key));
        }

        return $this->attributes[$key];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function extractOptionalMap(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        $value = $data[$key];
        if (!is_array($value)) {
            throw new TransportException(sprintf('JSON:API resource member "%s" must be an object.', $key));
        }

        $map = [];
        foreach ($value as $k => $v) {
            $map[(string) $k] = $v;
        }

        return $map;
    }
}
