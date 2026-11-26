<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use Generator;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PhrameCms\Sdk\Query\ContentQuery;

interface ContentClientInterface
{
    public function list(string $entityType, string $bundle, ?ContentQuery $query = null): ResourceCollection;

    /**
     * @return Generator<int, ResourceObject>
     */
    public function iterateAll(string $entityType, string $bundle, ?ContentQuery $query = null): Generator;

    public function get(string $entityType, string $bundle, string $id, ?ContentQuery $query = null): ResourceObject;

    /**
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     */
    public function findOneBy(
        string $entityType,
        string $bundle,
        array $filters,
        ?ContentQuery $query = null,
    ): ?ResourceObject;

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
    ): MutationResult;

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
    ): MutationResult;

    public function delete(
        string $entityType,
        string $bundle,
        string $id,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult;

    /**
     * @return list<RevisionRecord>
     */
    public function revisions(string $entityType, string $bundle, string $id): array;

    public function transition(
        string $entityType,
        string $bundle,
        string $id,
        string $targetState,
        ?string $logMessage = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult;
}
