<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Client;

use Generator;
use InvalidArgumentException;
use PhrameCms\Sdk\Contract\ContentClientInterface;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PhrameCms\Sdk\Query\ContentQuery;

final readonly class ContentClient implements ContentClientInterface
{
    public function __construct(
        private HttpTransportInterface $transport,
    ) {}

    public function list(string $entityType, string $bundle, ?ContentQuery $query = null): ResourceCollection
    {
        $path = $this->collectionPath($entityType, $bundle);
        $response = $this->transport->request(
            method: 'GET',
            path: $path,
            query: $query !== null ? $query->toQueryParams() : [],
        );

        return ResourceCollection::fromDocument($response->body);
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

            if ($offset > 0 && $collection->meta->limit > 0 && $collection->meta->offset < $offset) {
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

    public function get(string $entityType, string $bundle, string $id, ?ContentQuery $query = null): ResourceObject
    {
        $path = $this->itemPath($entityType, $bundle, $id);
        $response = $this->transport->request(
            method: 'GET',
            path: $path,
            query: $query !== null ? $query->toQueryParams() : [],
        );

        $data = $response->body['data'] ?? null;
        if (!is_array($data) || array_is_list($data)) {
            throw new TransportException('JSON:API single-resource document requires an object "data" member.');
        }

        return ResourceObject::fromArray($data);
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
        $type = $this->resourceType($entityType, $bundle);
        $path = $this->collectionPath($entityType, $bundle);

        $attributes = $fields;
        if ($state !== null) {
            $attributes['state'] = $state;
        }

        $data = [
            'type' => $type,
            'attributes' => $attributes,
        ];

        if ($id !== null) {
            $data['id'] = $id;
        }

        $body = ['data' => $data];
        if ($logMessage !== null) {
            $body['meta'] = ['log_message' => $logMessage];
        }

        $response = $this->transport->request(
            method: 'POST',
            path: $path,
            query: $dryRun ? ['dry_run' => 'true'] : [],
            body: $body,
            idempotencyKey: $idempotencyKey,
        );

        return MutationResult::fromDocument($response->body);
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
        $type = $this->resourceType($entityType, $bundle);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $path = $this->itemPath($entityType, $bundle, $trimmedId);

        $body = [
            'data' => [
                'type' => $type,
                'id' => $trimmedId,
                'attributes' => $fields,
            ],
        ];

        if ($logMessage !== null) {
            $body['meta'] = ['log_message' => $logMessage];
        }

        $response = $this->transport->request(
            method: 'PATCH',
            path: $path,
            query: $dryRun ? ['dry_run' => 'true'] : [],
            body: $body,
            idempotencyKey: $idempotencyKey,
        );

        return MutationResult::fromDocument($response->body);
    }

    public function delete(
        string $entityType,
        string $bundle,
        string $id,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): MutationResult {
        $path = $this->itemPath($entityType, $bundle, $id);

        $response = $this->transport->request(
            method: 'DELETE',
            path: $path,
            query: $dryRun ? ['dry_run' => 'true'] : [],
            idempotencyKey: $idempotencyKey,
        );

        return MutationResult::fromDocument($response->body);
    }

    /**
     * @return list<RevisionRecord>
     */
    public function revisions(string $entityType, string $bundle, string $id): array
    {
        $path = $this->itemPath($entityType, $bundle, $id) . '/revisions';
        $response = $this->transport->request(
            method: 'GET',
            path: $path,
        );

        $rawRevisions = $response->body['data'] ?? null;
        if (!is_array($rawRevisions) || !array_is_list($rawRevisions)) {
            throw new TransportException('JSON:API revisions document requires a list "data" member.');
        }

        $revisions = [];
        foreach ($rawRevisions as $rawRevision) {
            if (!is_array($rawRevision)) {
                throw new TransportException('JSON:API revision entries must be objects.');
            }
            $revisions[] = RevisionRecord::fromArray($rawRevision);
        }

        return $revisions;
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
        $type = $this->resourceType($entityType, $bundle);
        $trimmedId = PathSegment::validate($id, 'Entity ID', trim: true);
        $trimmedState = $this->requireNonEmpty($targetState, 'Target state');
        $path = $this->itemPath($entityType, $bundle, $trimmedId) . '/transitions';

        $attributes = ['state' => $trimmedState];
        if ($logMessage !== null) {
            $attributes['log_message'] = $logMessage;
        }

        $body = [
            'data' => [
                'type' => $type,
                'id' => $trimmedId,
                'attributes' => $attributes,
            ],
        ];

        $response = $this->transport->request(
            method: 'POST',
            path: $path,
            query: $dryRun ? ['dry_run' => 'true'] : [],
            body: $body,
            idempotencyKey: $idempotencyKey,
        );

        return MutationResult::fromDocument($response->body);
    }

    private function resourceType(string $entityType, string $bundle): string
    {
        return sprintf(
            '%s--%s',
            PathSegment::validate($entityType, 'Entity type', trim: true),
            PathSegment::validate($bundle, 'Bundle', trim: true),
        );
    }

    private function collectionPath(string $entityType, string $bundle): string
    {
        return sprintf(
            '/api/v1/content/%s/%s',
            PathSegment::encode($entityType, 'Entity type', trim: true),
            PathSegment::encode($bundle, 'Bundle', trim: true),
        );
    }

    private function itemPath(string $entityType, string $bundle, string $id): string
    {
        return sprintf(
            '%s/%s',
            $this->collectionPath($entityType, $bundle),
            PathSegment::encode($id, 'Entity ID', trim: true),
        );
    }

    private function requireNonEmpty(string $value, string $label): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $label));
        }

        return $trimmed;
    }
}
