<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Query;

use InvalidArgumentException;

final readonly class ContentQuery
{
    /**
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     * @param list<string>                                                 $sort
     * @param array<string, list<string>>                                  $sparseFields
     * @param list<string>                                                 $include
     */
    private function __construct(
        private array $filters = [],
        private array $sort = [],
        private ?int $limit = null,
        private ?int $offset = null,
        private array $sparseFields = [],
        private array $include = [],
    ) {}

    public static function create(): self
    {
        return new self();
    }

    /**
     * @param string|int|float|bool|array<array-key, mixed> $value
     */
    public function filter(string $field, string|int|float|bool|array $value): self
    {
        $normalizedField = trim($field);
        if ($normalizedField === '') {
            throw new InvalidArgumentException('Filter field must not be empty.');
        }

        $filters = $this->filters;
        $filters[$normalizedField] = $value;

        return new self(
            filters: $filters,
            sort: $this->sort,
            limit: $this->limit,
            offset: $this->offset,
            sparseFields: $this->sparseFields,
            include: $this->include,
        );
    }

    /**
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     */
    public function filters(array $filters): self
    {
        $query = $this;
        foreach ($filters as $field => $value) {
            $query = $query->filter($field, $value);
        }

        return $query;
    }

    public function sort(string $field, bool $descending = false): self
    {
        $trimmed = trim($field);
        if (str_starts_with($trimmed, '-')) {
            $descending = true;
            $trimmed = trim(substr($trimmed, 1));
        } elseif (str_starts_with($trimmed, '+')) {
            $trimmed = trim(substr($trimmed, 1));
        }

        if ($trimmed === '') {
            throw new InvalidArgumentException('Sort field must not be empty.');
        }

        $sort = $this->sort;
        $sort[] = $descending ? '-' . $trimmed : $trimmed;

        return new self(
            filters: $this->filters,
            sort: $sort,
            limit: $this->limit,
            offset: $this->offset,
            sparseFields: $this->sparseFields,
            include: $this->include,
        );
    }

    public function limit(int $limit): self
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(sprintf('Limit must be at least 1, got %d.', $limit));
        }

        return new self(
            filters: $this->filters,
            sort: $this->sort,
            limit: $limit,
            offset: $this->offset,
            sparseFields: $this->sparseFields,
            include: $this->include,
        );
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException(sprintf('Offset must be non-negative, got %d.', $offset));
        }

        return new self(
            filters: $this->filters,
            sort: $this->sort,
            limit: $this->limit,
            offset: $offset,
            sparseFields: $this->sparseFields,
            include: $this->include,
        );
    }

    /**
     * @param list<string> $fields
     */
    public function sparseFields(string $resourceType, array $fields): self
    {
        $normalizedType = trim($resourceType);
        if ($normalizedType === '') {
            throw new InvalidArgumentException('Sparse fieldset resource type must not be empty.');
        }

        if ($fields === []) {
            throw new InvalidArgumentException('Sparse fieldset must contain at least one field.');
        }

        $normalizedFields = [];
        foreach ($fields as $field) {
            $trimmed = trim($field);
            if ($trimmed === '') {
                throw new InvalidArgumentException('Sparse fieldset field names must not be empty.');
            }

            if (!in_array($trimmed, $normalizedFields, true)) {
                $normalizedFields[] = $trimmed;
            }
        }

        $sparseFields = $this->sparseFields;
        $sparseFields[$normalizedType] = $normalizedFields;

        return new self(
            filters: $this->filters,
            sort: $this->sort,
            limit: $this->limit,
            offset: $this->offset,
            sparseFields: $sparseFields,
            include: $this->include,
        );
    }

    public function include(string ...$relationships): self
    {
        $include = $this->include;
        foreach ($relationships as $relationship) {
            $trimmed = trim($relationship);
            if ($trimmed === '') {
                throw new InvalidArgumentException('Included relationship name must not be empty.');
            }

            if (!in_array($trimmed, $include, true)) {
                $include[] = $trimmed;
            }
        }

        return new self(
            filters: $this->filters,
            sort: $this->sort,
            limit: $this->limit,
            offset: $this->offset,
            sparseFields: $this->sparseFields,
            include: $include,
        );
    }

    /**
     * @return array<string, string|int|float|bool|array<array-key, mixed>>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * @return list<string>
     */
    public function getSort(): array
    {
        return $this->sort;
    }

    public function getLimit(): ?int
    {
        return $this->limit;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getSparseFields(): array
    {
        return $this->sparseFields;
    }

    /**
     * @return list<string>
     */
    public function getInclude(): array
    {
        return $this->include;
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryParams(): array
    {
        $params = [];

        if ($this->filters !== []) {
            $encodedFilters = [];
            foreach ($this->filters as $field => $value) {
                $encodedFilters[$field] = self::normalizeFilterValue($value);
            }
            $params['filter'] = $encodedFilters;
        }

        if ($this->sort !== []) {
            $params['sort'] = implode(',', $this->sort);
        }

        if ($this->limit !== null || $this->offset !== null) {
            $page = [];
            if ($this->limit !== null) {
                $page['limit'] = $this->limit;
            }
            if ($this->offset !== null) {
                $page['offset'] = $this->offset;
            }
            $params['page'] = $page;
        }

        if ($this->sparseFields !== []) {
            $fieldsParam = [];
            foreach ($this->sparseFields as $type => $fields) {
                $fieldsParam[$type] = implode(',', $fields);
            }
            $params['fields'] = $fieldsParam;
        }

        if ($this->include !== []) {
            $params['include'] = implode(',', $this->include);
        }

        return $params;
    }

    private static function normalizeFilterValue(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalizeFilterValue($item);
            }

            return $normalized;
        }

        return $value;
    }
}
