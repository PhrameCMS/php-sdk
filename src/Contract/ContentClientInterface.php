<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use Generator;
use InvalidArgumentException;
use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PhrameCms\Sdk\Query\ContentQuery;

interface ContentClientInterface
{
    /**
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function list(string $entityType, string $bundle, ?ContentQuery $query = null): ResourceCollection;

    /**
     * @return Generator<int, ResourceObject>
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function iterateAll(string $entityType, string $bundle, ?ContentQuery $query = null): Generator;

    /**
     * Fetch a single resource document including compound-document `included` resources and `links`.
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function get(string $entityType, string $bundle, string $id, ?ContentQuery $query = null): ResourceDocument;

    /**
     * Convenience lookup returning only the first matching resource (without document `included` resources or `links`).
     * Use `list()` or `get()` when compound-document `included` resources or `links` are needed.
     *
     * @param array<string, string|int|float|bool|array<array-key, mixed>> $filters
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function findOneBy(
        string $entityType,
        string $bundle,
        array $filters,
        ?ContentQuery $query = null,
    ): ?ResourceObject;

    /**
     * @param array<string, mixed> $fields
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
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
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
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

    /**
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function delete(
        string $entityType,
        string $bundle,
        string $id,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult;

    /**
     * @return list<RevisionRecord>
     *
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
    public function revisions(string $entityType, string $bundle, string $id): array;

    /**
     * @throws InvalidArgumentException
     * @throws TransportException
     * @throws ApiException
     */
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
