<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Testing;

use Closure;
use Generator;
use InvalidArgumentException;
use PhrameCms\Sdk\Client\PathSegment;
use PhrameCms\Sdk\Contract\ContentClientInterface;
use PhrameCms\Sdk\Exception\ConflictException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\PageLinks;
use PhrameCms\Sdk\Model\PageMeta;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PhrameCms\Sdk\Problem\ProblemDetails;
use PhrameCms\Sdk\Query\ContentQuery;

final class FakeContentClient implements ContentClientInterface
{
    private const string DEFAULT_TIMESTAMP = '2026-01-01T00:00:00+00:00';

    private const string DEFAULT_ACTOR_ID = 'fake-actor';

    /** @var array<string, array<string, ResourceObject>> */
    private array $resources = [];

    /** @var array<string, array<string, list<RevisionRecord>>> */
    private array $revisions = [];

    private int $idSequence = 0;

    private int $revisionSequence = 0;

    /**
     * @param ?(Closure(array<string, mixed>): void) $mutationRecorder
     */
    public function __construct(
        private readonly ?Closure $mutationRecorder = null,
    ) {}

    public function seed(ResourceObject $resource, string $entityType, string $bundle): void
    {
        $type = self::resourceType($entityType, $bundle);
        $this->resources[$type][$resource->id] = $resource;
    }

    public function list(string $entityType, string $bundle, ?ContentQuery $query = null): ResourceCollection
    {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);
        $matched = array_values($this->resources[$type] ?? []);

        if ($query !== null && $query->getFilters() !== []) {
            $filters = $query->getFilters();
            $matched = array_values(array_filter(
                $matched,
                static fn(ResourceObject $resource): bool => self::matchesFilters($resource, $filters),
            ));
        }

        if ($query !== null && $query->getSort() !== []) {
            $sort = $query->getSort();
            usort(
                $matched,
                static fn(ResourceObject $a, ResourceObject $b): int => self::compareResources($a, $b, $sort),
            );
        }

        $total = count($matched);
        $offset = $query?->getOffset() ?? 0;
        $requestedLimit = $query?->getLimit();
        $sliced = array_slice($matched, $offset, $requestedLimit);
        $effectiveLimit = $requestedLimit ?? count($sliced);

        $included = [];
        if ($query !== null && $query->getInclude() !== []) {
            $included = $this->resolveIncluded($sliced, $query->getInclude());
        }

        $sparseFields = $query?->getSparseFields() ?? [];
        if ($sparseFields !== []) {
            $sliced = array_map(
                static fn(ResourceObject $resource): ResourceObject => self::applySparseFields($resource, $sparseFields),
                $sliced,
            );
            $included = array_map(
                static fn(ResourceObject $resource): ResourceObject => self::applySparseFields($resource, $sparseFields),
                $included,
            );
        }

        return new ResourceCollection(
            items: $sliced,
            included: $included,
            meta: new PageMeta(
                total: $total,
                limit: $effectiveLimit,
                offset: $offset,
            ),
            links: self::buildPageLinks($trimmedEntityType, $trimmedBundle, $total, $effectiveLimit, $offset),
        );
    }

    /**
     * @return Generator<int, ResourceObject>
     */
    public function iterateAll(string $entityType, string $bundle, ?ContentQuery $query = null): Generator
    {
        $baseQuery = $query ?? ContentQuery::create();
        $offset = $baseQuery->getOffset() ?? 0;

        while (true) {
            $collection = $this->list($entityType, $bundle, $baseQuery->offset($offset));
            if ($collection->items === []) {
                break;
            }

            foreach ($collection->items as $item) {
                yield $item;
            }

            $offset += count($collection->items);

            if ($offset >= $collection->meta->total) {
                break;
            }
        }
    }

    public function get(string $entityType, string $bundle, string $id, ?ContentQuery $query = null): ResourceDocument
    {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $resource = $this->requireResource($trimmedEntityType, $trimmedBundle, $trimmedId);

        $included = [];
        if ($query !== null && $query->getInclude() !== []) {
            $included = $this->resolveIncluded([$resource], $query->getInclude());
        }

        $sparseFields = $query?->getSparseFields() ?? [];
        if ($sparseFields !== []) {
            $resource = self::applySparseFields($resource, $sparseFields);
            $included = array_map(
                static fn(ResourceObject $item): ResourceObject => self::applySparseFields($item, $sparseFields),
                $included,
            );
        }

        return new ResourceDocument(
            resource: $resource,
            included: $included,
            links: [
                'self' => sprintf(
                    '/api/v1/content/%s/%s/%s',
                    rawurlencode($trimmedEntityType),
                    rawurlencode($trimmedBundle),
                    rawurlencode($trimmedId),
                ),
            ],
        );
    }

    /**
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     */
    public function findOneBy(
        string $entityType,
        string $bundle,
        array $filters,
        ?ContentQuery $query = null,
    ): ?ResourceObject {
        $effectiveQuery = ($query ?? ContentQuery::create())
            ->filters($filters)
            ->limit(1);

        $collection = $this->list($entityType, $bundle, $effectiveQuery);

        return $collection->items[0] ?? null;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function create(
        string $entityType,
        string $bundle,
        array $fields,
        ?string $state = null,
        ?string $id = null,
        ?string $logMessage = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);

        if ($id !== null && isset($this->resources[$type][$id])) {
            throw new ConflictException(
                ProblemDetails::fallback(
                    status: 409,
                    detail: sprintf('Entity "%s" already exists.', $id),
                ),
                409,
            );
        }

        $resourceId = $id ?? sprintf('%s-%d', $trimmedBundle, $dryRun ? $this->idSequence + 1 : ++$this->idSequence);

        $attributes = $fields;
        if ($state !== null) {
            $attributes['state'] = $state;
        } elseif (!array_key_exists('state', $attributes)) {
            $attributes['state'] = 'draft';
        }

        if (!array_key_exists('created_at', $attributes)) {
            $attributes['created_at'] = self::DEFAULT_TIMESTAMP;
        }
        if (!array_key_exists('updated_at', $attributes)) {
            $attributes['updated_at'] = self::DEFAULT_TIMESTAMP;
        }
        if (!array_key_exists('created_by', $attributes)) {
            $attributes['created_by'] = self::DEFAULT_ACTOR_ID;
        }
        if (!array_key_exists('updated_by', $attributes)) {
            $attributes['updated_by'] = self::DEFAULT_ACTOR_ID;
        }

        $revisionId = sprintf('rev-%d', $dryRun ? $this->revisionSequence + 1 : ++$this->revisionSequence);
        $displayLabel = self::resolveDisplayLabel($attributes, $resourceId);

        $resolvedState = is_string($attributes['state']) ? $attributes['state'] : 'draft';
        $resource = new ResourceObject(
            type: $type,
            id: $resourceId,
            attributes: $attributes,
            meta: [
                'revision_id' => $revisionId,
                'display_label' => $displayLabel,
            ],
        );

        if (!$dryRun) {
            $this->resources[$type][$resourceId] = $resource;
            $this->appendRevision(
                $revisionId,
                $trimmedEntityType,
                $trimmedBundle,
                $resourceId,
                $resolvedState,
                $attributes,
                $logMessage ?? '',
            );
            $this->recordMutation([
                'operation' => 'content.create',
                'entityType' => $trimmedEntityType,
                'bundle' => $trimmedBundle,
                'id' => $resourceId,
                'fields' => $fields,
                'state' => $resolvedState,
                'logMessage' => $logMessage,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        return new MutationResult(
            resource: $resource,
            dryRun: $dryRun,
            diff: ['after' => $attributes],
            meta: ['dry_run' => $dryRun],
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function update(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        ?string $logMessage = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $existing = $this->requireResource($trimmedEntityType, $trimmedBundle, $trimmedId);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);
        $updatedAttributes = array_merge($existing->attributes, $fields);
        if (!array_key_exists('updated_at', $fields)) {
            $updatedAttributes['updated_at'] = self::DEFAULT_TIMESTAMP;
        }
        if (!array_key_exists('updated_by', $fields)) {
            $updatedAttributes['updated_by'] = self::DEFAULT_ACTOR_ID;
        }

        $revisionId = sprintf('rev-%d', $dryRun ? $this->revisionSequence + 1 : ++$this->revisionSequence);
        $updatedMeta = array_merge($existing->meta, [
            'revision_id' => $revisionId,
            'display_label' => self::resolveDisplayLabel($updatedAttributes, $existing->id),
        ]);

        $updated = new ResourceObject(
            type: $existing->type,
            id: $existing->id,
            attributes: $updatedAttributes,
            relationships: $existing->relationships,
            meta: $updatedMeta,
        );

        if (!$dryRun) {
            $this->resources[$type][$trimmedId] = $updated;
            $this->appendRevision(
                $revisionId,
                $trimmedEntityType,
                $trimmedBundle,
                $trimmedId,
                $updated->state() ?? 'draft',
                $updatedAttributes,
                $logMessage ?? '',
            );
            $this->recordMutation([
                'operation' => 'content.update',
                'entityType' => $trimmedEntityType,
                'bundle' => $trimmedBundle,
                'id' => $trimmedId,
                'fields' => $fields,
                'logMessage' => $logMessage,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        return new MutationResult(
            resource: $updated,
            dryRun: $dryRun,
            diff: [
                'before' => $existing->attributes,
                'after' => $updatedAttributes,
            ],
            meta: ['dry_run' => $dryRun],
        );
    }

    public function delete(
        string $entityType,
        string $bundle,
        string $id,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $existing = $this->requireResource($trimmedEntityType, $trimmedBundle, $trimmedId);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);

        if (!$dryRun) {
            unset($this->resources[$type][$trimmedId], $this->revisions[$type][$trimmedId]);
            $this->recordMutation([
                'operation' => 'content.delete',
                'entityType' => $trimmedEntityType,
                'bundle' => $trimmedBundle,
                'id' => $trimmedId,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        return new MutationResult(
            resource: null,
            dryRun: $dryRun,
            diff: [
                'before' => $existing->attributes,
                'after' => null,
            ],
            meta: [
                'id' => $trimmedId,
                'dry_run' => $dryRun,
                'deleted' => !$dryRun,
            ],
        );
    }

    /**
     * @return list<RevisionRecord>
     */
    public function revisions(string $entityType, string $bundle, string $id): array
    {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);
        if (!isset($this->resources[$type][$trimmedId])) {
            throw self::notFound($trimmedEntityType, $trimmedBundle, $trimmedId);
        }

        return array_reverse($this->revisions[$type][$trimmedId] ?? []);
    }

    public function transition(
        string $entityType,
        string $bundle,
        string $id,
        string $targetState,
        ?string $logMessage = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult {
        $trimmedEntityType = PathSegment::validate($entityType, 'Entity type', trim: true);
        $trimmedBundle = PathSegment::validate($bundle, 'Bundle', trim: true);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $trimmedState = trim($targetState);
        if ($trimmedState === '') {
            throw new InvalidArgumentException('Target state must not be empty.');
        }

        $existing = $this->requireResource($trimmedEntityType, $trimmedBundle, $trimmedId);
        $type = self::resourceType($trimmedEntityType, $trimmedBundle);
        $previousState = $existing->state();

        $updatedAttributes = $existing->attributes;
        $updatedAttributes['state'] = $trimmedState;
        $updatedAttributes['updated_at'] = self::DEFAULT_TIMESTAMP;
        $updatedAttributes['updated_by'] = self::DEFAULT_ACTOR_ID;

        $revisionId = sprintf('rev-%d', $dryRun ? $this->revisionSequence + 1 : ++$this->revisionSequence);
        $updatedMeta = array_merge($existing->meta, [
            'revision_id' => $revisionId,
        ]);

        $updated = new ResourceObject(
            type: $existing->type,
            id: $existing->id,
            attributes: $updatedAttributes,
            relationships: $existing->relationships,
            meta: $updatedMeta,
        );

        if (!$dryRun) {
            $this->resources[$type][$trimmedId] = $updated;
            $this->appendRevision(
                $revisionId,
                $trimmedEntityType,
                $trimmedBundle,
                $trimmedId,
                $trimmedState,
                $updatedAttributes,
                $logMessage ?? '',
            );
            $this->recordMutation([
                'operation' => 'content.transition',
                'entityType' => $trimmedEntityType,
                'bundle' => $trimmedBundle,
                'id' => $trimmedId,
                'targetState' => $trimmedState,
                'logMessage' => $logMessage,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        return new MutationResult(
            resource: $updated,
            dryRun: $dryRun,
            diff: [
                'state' => [
                    'before' => $previousState,
                    'after' => $trimmedState,
                ],
            ],
            meta: ['dry_run' => $dryRun],
        );
    }

    private function requireResource(string $entityType, string $bundle, string $id): ResourceObject
    {
        $type = self::resourceType($entityType, $bundle);
        if (!isset($this->resources[$type][$id])) {
            throw self::notFound($entityType, $bundle, $id);
        }

        return $this->resources[$type][$id];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function appendRevision(
        string $revisionId,
        string $entityType,
        string $bundle,
        string $entityId,
        string $state,
        array $fields,
        string $logMessage,
    ): void {
        $type = self::resourceType($entityType, $bundle);
        $this->revisions[$type][$entityId][] = new RevisionRecord(
            revisionId: $revisionId,
            entityId: $entityId,
            entityType: $entityType,
            bundle: $bundle,
            state: $state,
            fields: $fields,
            logMessage: $logMessage,
            actorId: self::DEFAULT_ACTOR_ID,
            actorType: 'system',
            createdAt: self::DEFAULT_TIMESTAMP,
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function resolveDisplayLabel(array $attributes, string $fallback): string
    {
        return is_string($attributes['title'] ?? null) && $attributes['title'] !== ''
            ? $attributes['title']
            : $fallback;
    }

    /**
     * @param list<ResourceObject> $items
     * @param list<string>         $includes
     *
     * @return list<ResourceObject>
     */
    private function resolveIncluded(array $items, array $includes): array
    {
        $seen = [];
        $included = [];

        foreach ($items as $item) {
            foreach ($includes as $path) {
                $segments = explode('.', $path);
                $frontier = [$item];

                foreach ($segments as $segment) {
                    $nextFrontier = [];
                    foreach ($frontier as $current) {
                        foreach ($this->resolveRelationshipTargets($current, $segment) as $target) {
                            $key = $target->type . ':' . $target->id;
                            if (!isset($seen[$key])) {
                                $seen[$key] = true;
                                $included[] = $target;
                            }
                            $nextFrontier[] = $target;
                        }
                    }
                    $frontier = $nextFrontier;
                }
            }
        }

        return $included;
    }

    /**
     * @return list<ResourceObject>
     */
    private function resolveRelationshipTargets(ResourceObject $resource, string $relationshipName): array
    {
        $relationship = $resource->relationships[$relationshipName] ?? null;
        if (!is_array($relationship) || !isset($relationship['data']) || !is_array($relationship['data'])) {
            return [];
        }

        $data = $relationship['data'];
        $identifiers = array_is_list($data) ? $data : [$data];
        $targets = [];

        foreach ($identifiers as $identifier) {
            if (!is_array($identifier)) {
                continue;
            }

            $targetType = $identifier['type'] ?? null;
            $targetId = $identifier['id'] ?? null;
            if (!is_string($targetType) || !is_string($targetId)) {
                continue;
            }

            $found = $this->resources[$targetType][$targetId] ?? null;
            if ($found !== null) {
                $targets[] = $found;
            }
        }

        return $targets;
    }

    /**
     * @param array<string, mixed> $mutation
     */
    private function recordMutation(array $mutation): void
    {
        if ($this->mutationRecorder !== null) {
            ($this->mutationRecorder)($mutation);
        }
    }

    private static function resourceType(string $entityType, string $bundle): string
    {
        return sprintf('%s--%s', $entityType, $bundle);
    }

    private static function notFound(string $entityType, string $bundle, string $id): NotFoundException
    {
        return new NotFoundException(
            ProblemDetails::fallback(
                status: 404,
                detail: sprintf('Resource "%s--%s" with id "%s" not found.', $entityType, $bundle, $id),
            ),
            404,
        );
    }

    /**
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     */
    private static function matchesFilters(ResourceObject $resource, array $filters): bool
    {
        foreach ($filters as $field => $expected) {
            $actual = self::extractFieldValue($resource, $field);
            if (!self::matchesCondition($actual, $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string|int|float|bool|array<array-key, mixed> $expected
     */
    private static function matchesCondition(mixed $actual, string|int|float|bool|array $expected): bool
    {
        if (!is_array($expected)) {
            return $actual === $expected;
        }

        if (array_is_list($expected)) {
            return in_array($actual, $expected, true);
        }

        foreach ($expected as $operator => $operand) {
            $matched = match ((string) $operator) {
                'eq' => $actual === $operand,
                'neq' => $actual !== $operand,
                'gt' => $actual !== null && self::compareValues($actual, $operand) > 0,
                'gte' => $actual !== null && self::compareValues($actual, $operand) >= 0,
                'lt' => $actual !== null && self::compareValues($actual, $operand) < 0,
                'lte' => $actual !== null && self::compareValues($actual, $operand) <= 0,
                'in' => is_array($operand) && in_array($actual, $operand, true),
                'contains' => is_string($actual) && is_string($operand) && str_contains($actual, $operand),
                default => false,
            };

            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $sort
     */
    private static function compareResources(ResourceObject $a, ResourceObject $b, array $sort): int
    {
        foreach ($sort as $spec) {
            $descending = str_starts_with($spec, '-');
            $field = $descending ? substr($spec, 1) : $spec;
            $aVal = self::extractFieldValue($a, $field);
            $bVal = self::extractFieldValue($b, $field);

            $cmp = self::compareValues($aVal, $bVal);
            if ($cmp !== 0) {
                return $descending ? -$cmp : $cmp;
            }
        }

        return 0;
    }

    private static function extractFieldValue(ResourceObject $resource, string $field): mixed
    {
        if ($field === 'id') {
            return $resource->id;
        }

        return $resource->attributes[$field] ?? null;
    }

    private static function compareValues(mixed $a, mixed $b): int
    {
        if ($a === $b) {
            return 0;
        }

        if ($a === null) {
            return 1;
        }

        if ($b === null) {
            return -1;
        }

        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a <=> $b;
        }

        $aString = is_scalar($a) ? (string) $a : '';
        $bString = is_scalar($b) ? (string) $b : '';

        return strcmp($aString, $bString);
    }

    /**
     * @param array<string, list<string>> $sparseFields
     */
    private static function applySparseFields(ResourceObject $resource, array $sparseFields): ResourceObject
    {
        $allowed = $sparseFields[$resource->type] ?? null;
        if ($allowed === null) {
            return $resource;
        }

        $allowedMap = array_flip($allowed);
        $attributes = array_intersect_key($resource->attributes, $allowedMap);
        $relationships = array_intersect_key($resource->relationships, $allowedMap);

        return new ResourceObject(
            type: $resource->type,
            id: $resource->id,
            attributes: $attributes,
            relationships: $relationships,
            meta: $resource->meta,
        );
    }

    private static function buildPageLinks(
        string $entityType,
        string $bundle,
        int $total,
        int $limit,
        int $offset,
    ): PageLinks {
        $basePath = sprintf('/api/v1/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));
        $formatLink = static fn(int $targetOffset): string => sprintf(
            '%s?page[limit]=%d&page[offset]=%d',
            $basePath,
            $limit,
            $targetOffset,
        );

        $prev = $offset > 0 ? $formatLink(max(0, $offset - $limit)) : null;
        $next = ($limit > 0 && ($offset + $limit) < $total)
            ? $formatLink($offset + $limit)
            : null;
        $lastOffset = ($limit > 0 && $total > 0)
            ? intdiv($total - 1, $limit) * $limit
            : 0;

        return new PageLinks(
            self: $formatLink($offset),
            first: $formatLink(0),
            prev: $prev,
            next: $next,
            last: $formatLink($lastOffset),
        );
    }
}
