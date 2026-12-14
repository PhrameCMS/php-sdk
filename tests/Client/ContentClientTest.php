<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Client;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\Client\ContentClient;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Query\ContentQuery;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentClientTest extends TestCase
{
    private function createClient(StubPsr18Client $stub): ContentClient
    {
        $factory = new Psr17Factory();
        $config = new ClientConfig('https://cms.example.test', token: 'tok_content');
        $transport = new HttpTransport($config, $stub, $factory, $factory);

        return new ContentClient($transport);
    }

    public function testListSendsQueryParamsAndDeserializesCollection(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                [
                    'type' => 'node--article',
                    'id' => 'art_1',
                    'attributes' => ['title' => 'Alpha Guide', 'state' => 'published'],
                    'relationships' => [
                        'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_1']],
                    ],
                ],
            ],
            'included' => [
                [
                    'type' => 'profile--author',
                    'id' => 'auth_1',
                    'attributes' => ['display_name' => 'Alice'],
                ],
            ],
            'meta' => [
                'total' => 2,
                'limit' => 1,
                'offset' => 1,
            ],
            'links' => [
                'self' => '/api/v1/content/node/article?page[limit]=1&page[offset]=1',
                'prev' => '/api/v1/content/node/article?page[limit]=1&page[offset]=0',
            ],
        ]);

        $client = $this->createClient($stub);
        $query = ContentQuery::create()
            ->filter('state', 'published')
            ->sort('-title')
            ->limit(1)
            ->offset(1)
            ->sparseFields('node--article', ['title', 'state'])
            ->include('author');

        $collection = $client->list('node', 'article', $query);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/content/node/article', $request->getUri()->getPath());

        parse_str($request->getUri()->getQuery(), $parsedQuery);
        self::assertSame([
            'filter' => ['state' => 'published'],
            'sort' => '-title',
            'page' => ['limit' => '1', 'offset' => '1'],
            'fields' => ['node--article' => 'title,state'],
            'include' => 'author',
        ], $parsedQuery);

        self::assertCount(1, $collection->items);
        self::assertSame('Alpha Guide', $collection->items[0]->string('title'));
        self::assertSame(2, $collection->meta->total);
        self::assertSame('Alice', $collection->findIncluded('profile--author', 'auth_1')?->string('display_name'));
    }

    public function testIterateAllPaginatesAcrossMultiplePagesAndStopsAtTotal(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_1', 'attributes' => ['title' => 'One']],
                ['type' => 'node--article', 'id' => 'art_2', 'attributes' => ['title' => 'Two']],
            ],
            'meta' => ['total' => 5, 'limit' => 2, 'offset' => 0],
        ]);
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_3', 'attributes' => ['title' => 'Three']],
                ['type' => 'node--article', 'id' => 'art_4', 'attributes' => ['title' => 'Four']],
            ],
            'meta' => ['total' => 5, 'limit' => 2, 'offset' => 2],
        ]);
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_5', 'attributes' => ['title' => 'Five']],
            ],
            'meta' => ['total' => 5, 'limit' => 2, 'offset' => 4],
        ]);

        $client = $this->createClient($stub);
        $items = iterator_to_array(
            $client->iterateAll('node', 'article', ContentQuery::create()->filter('state', 'published')->limit(2)),
            false,
        );

        self::assertSame(['art_1', 'art_2', 'art_3', 'art_4', 'art_5'], array_map(static fn($r) => $r->id, $items));
        self::assertCount(3, $stub->requests());

        $queries = array_map(static function ($req): array {
            parse_str($req->getUri()->getQuery(), $params);

            return $params;
        }, $stub->requests());
        self::assertSame([
            ['filter' => ['state' => 'published'], 'page' => ['limit' => '2', 'offset' => '0']],
            ['filter' => ['state' => 'published'], 'page' => ['limit' => '2', 'offset' => '2']],
            ['filter' => ['state' => 'published'], 'page' => ['limit' => '2', 'offset' => '4']],
        ], $queries);
    }

    public function testIterateAllRespectsInitialOffsetAndStopsOnEmptyPage(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_3'],
            ],
            'meta' => ['total' => 10, 'limit' => 2, 'offset' => 2],
        ]);
        $stub->queueJson(200, [
            'data' => [],
            'meta' => ['total' => 10, 'limit' => 2, 'offset' => 3],
        ]);

        $client = $this->createClient($stub);
        $items = iterator_to_array(
            $client->iterateAll('node', 'article', ContentQuery::create()->offset(2)),
            false,
        );

        self::assertSame(['art_3'], array_map(static fn($r) => $r->id, $items));
        self::assertCount(2, $stub->requests());
        parse_str($stub->requests()[0]->getUri()->getQuery(), $firstParams);
        self::assertSame(['page' => ['offset' => '2']], $firstParams);
    }

    public function testIterateAllStopsOnEmptyFirstPage(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [],
            'meta' => ['total' => 0, 'limit' => 50, 'offset' => 0],
        ]);

        $client = $this->createClient($stub);
        $items = iterator_to_array($client->iterateAll('node', 'article'), false);

        self::assertSame([], $items);
        self::assertCount(1, $stub->requests());
    }

    public function testIterateAllGuardsAgainstNonAdvancingServerPagination(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_1'],
                ['type' => 'node--article', 'id' => 'art_2'],
            ],
            'meta' => ['total' => 10, 'limit' => 2, 'offset' => 0],
        ]);
        // Buggy server ignores page[offset]=2 and returns offset=0 again
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_1'],
                ['type' => 'node--article', 'id' => 'art_2'],
            ],
            'meta' => ['total' => 10, 'limit' => 2, 'offset' => 0],
        ]);

        $client = $this->createClient($stub);
        $items = iterator_to_array($client->iterateAll('node', 'article', ContentQuery::create()->limit(2)), false);

        self::assertSame(['art_1', 'art_2'], array_map(static fn($r) => $r->id, $items));
        self::assertCount(2, $stub->requests());
    }

    public function testGetFetchesSingleResourceWithOptionalQuery(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Hello', 'state' => 'draft'],
                'meta' => ['revision_id' => 'rev_1'],
            ],
            'included' => [
                [
                    'type' => 'profile--author',
                    'id' => 'auth_1',
                    'attributes' => ['display_name' => 'Alice'],
                ],
            ],
            'links' => [
                'self' => '/api/v1/content/node/article/art_1',
            ],
            'meta' => [
                'source' => 'live',
            ],
        ]);

        $client = $this->createClient($stub);
        $document = $client->get('node', 'article', 'art_1', ContentQuery::create()->include('author'));

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/content/node/article/art_1', $request->getUri()->getPath());
        self::assertSame('include=author', $request->getUri()->getQuery());
        self::assertInstanceOf(ResourceDocument::class, $document);
        self::assertSame('art_1', $document->resource->id);
        self::assertSame('Hello', $document->resource->string('title'));
        self::assertCount(1, $document->included);
        self::assertSame('Alice', $document->findIncluded('profile--author', 'auth_1')?->string('display_name'));
        self::assertSame(['self' => '/api/v1/content/node/article/art_1'], $document->links);
        self::assertSame(['source' => 'live'], $document->meta);
    }

    public function testGetThrowsTransportExceptionOnInvalidDataShape(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['data' => []]);

        $client = $this->createClient($stub);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('single-resource document requires an object "data"');

        $client->get('node', 'article', 'art_1');
    }

    public function testFindOneByReturnsFirstMatchOrNull(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_slug', 'attributes' => ['slug' => 'welcome']],
            ],
            'meta' => ['total' => 1, 'limit' => 1, 'offset' => 0],
        ]);
        $stub->queueJson(200, [
            'data' => [],
            'meta' => ['total' => 0, 'limit' => 1, 'offset' => 0],
        ]);

        $client = $this->createClient($stub);

        $found = $client->findOneBy(
            'node',
            'article',
            ['slug' => 'welcome'],
            ContentQuery::create()->sort('-created_at')->limit(20),
        );
        self::assertNotNull($found);
        self::assertSame('art_slug', $found->id);

        parse_str($stub->lastRequest()->getUri()->getQuery(), $params);
        self::assertSame([
            'filter' => ['slug' => 'welcome'],
            'sort' => '-created_at',
            'page' => ['limit' => '1'],
        ], $params);

        $missing = $client->findOneBy('node', 'article', ['slug' => 'missing']);
        self::assertNull($missing);
    }

    public function testCreateSendsJsonApiPayloadHeadersAndDryRunFlag(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(201, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_custom',
                'attributes' => ['title' => 'Created', 'state' => 'published'],
            ],
            'meta' => [
                'dry_run' => false,
                'diff' => ['before' => null, 'after' => ['fields' => ['title' => 'Created']]],
            ],
        ]);
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_dry',
                'attributes' => ['title' => 'Preview'],
            ],
            'meta' => [
                'dry_run' => true,
                'diff' => ['before' => null, 'after' => ['fields' => ['title' => 'Preview']]],
            ],
        ]);

        $client = $this->createClient($stub);

        $live = $client->create(
            entityType: 'node',
            bundle: 'article',
            fields: ['title' => 'Created'],
            state: 'published',
            id: 'art_custom',
            logMessage: 'Initial create',
            idempotencyKey: 'idem-create-1',
        );

        $liveReq = $stub->lastRequest();
        self::assertSame('POST', $liveReq->getMethod());
        self::assertSame('/api/v1/content/node/article', $liveReq->getUri()->getPath());
        self::assertSame('', $liveReq->getUri()->getQuery());
        self::assertSame('idem-create-1', $liveReq->getHeaderLine('Idempotency-Key'));
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'attributes' => [
                    'title' => 'Created',
                    'state' => 'published',
                ],
                'id' => 'art_custom',
            ],
            'meta' => [
                'log_message' => 'Initial create',
            ],
        ], json_decode((string) $liveReq->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertFalse($live->dryRun);
        self::assertSame('art_custom', $live->resource?->id);

        $dry = $client->create(
            entityType: 'node',
            bundle: 'article',
            fields: ['title' => 'Preview'],
            dryRun: true,
        );

        $dryReq = $stub->lastRequest();
        self::assertSame('dry_run=true', $dryReq->getUri()->getQuery());
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'attributes' => ['title' => 'Preview'],
            ],
        ], json_decode((string) $dryReq->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($dry->dryRun);
        self::assertSame(['before' => null, 'after' => ['fields' => ['title' => 'Preview']]], $dry->diff);
    }

    public function testUpdateSendsPatchWithJsonApiPayloadDryRunAndIdempotencyKey(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Updated'],
            ],
            'meta' => [
                'dry_run' => true,
                'diff' => ['before' => ['title' => 'Old'], 'after' => ['title' => 'Updated']],
            ],
        ]);

        $client = $this->createClient($stub);
        $result = $client->update(
            entityType: 'node',
            bundle: 'article',
            id: 'art_1',
            fields: ['title' => 'Updated'],
            logMessage: 'Edited title',
            dryRun: true,
            idempotencyKey: 'idem-patch-1',
        );

        $request = $stub->lastRequest();
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('/api/v1/content/node/article/art_1', $request->getUri()->getPath());
        self::assertSame('dry_run=true', $request->getUri()->getQuery());
        self::assertSame('idem-patch-1', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Updated'],
            ],
            'meta' => [
                'log_message' => 'Edited title',
            ],
        ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($result->dryRun);
        self::assertSame('Updated', $result->resource?->string('title'));
    }

    public function testUpdateLiveWithoutLogMessageOmitsMetaAndDryRunQuery(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Live'],
            ],
            'meta' => ['dry_run' => false, 'diff' => null],
        ]);

        $client = $this->createClient($stub);
        $result = $client->update('node', 'article', 'art_1', ['title' => 'Live']);

        $request = $stub->lastRequest();
        self::assertSame('', $request->getUri()->getQuery());
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Live'],
            ],
        ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertFalse($result->dryRun);
    }

    public function testDeleteSendsDeleteWithDryRunAndIdempotencyKey(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => null,
            'meta' => [
                'id' => 'art_1',
                'deleted' => false,
                'dry_run' => true,
                'diff' => ['before' => ['id' => 'art_1'], 'after' => null],
            ],
        ]);
        $stub->queueJson(200, [
            'data' => null,
            'meta' => [
                'id' => 'art_1',
                'deleted' => true,
                'dry_run' => false,
                'diff' => null,
            ],
        ]);

        $client = $this->createClient($stub);

        $dry = $client->delete('node', 'article', 'art_1', dryRun: true, idempotencyKey: 'idem-del-1');
        $dryReq = $stub->lastRequest();
        self::assertSame('DELETE', $dryReq->getMethod());
        self::assertSame('/api/v1/content/node/article/art_1', $dryReq->getUri()->getPath());
        self::assertSame('dry_run=true', $dryReq->getUri()->getQuery());
        self::assertSame('idem-del-1', $dryReq->getHeaderLine('Idempotency-Key'));
        self::assertSame('', (string) $dryReq->getBody());
        self::assertNull($dry->resource);
        self::assertTrue($dry->dryRun);
        self::assertFalse($dry->meta['deleted']);

        $live = $client->delete('node', 'article', 'art_1');
        self::assertSame('', $stub->lastRequest()->getUri()->getQuery());
        self::assertFalse($live->dryRun);
        self::assertTrue($live->meta['deleted']);
    }

    public function testRevisionsFetchesAndParsesRevisionRecords(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                [
                    'type' => 'entity-revision',
                    'id' => 'rev_2',
                    'attributes' => [
                        'entity_id' => 'art_1',
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'state' => 'published',
                        'fields' => ['title' => 'V2'],
                        'log_message' => 'Published',
                        'actor_id' => 'user_1',
                        'actor_type' => 'user',
                        'created_at' => '2026-02-02T10:00:00+00:00',
                    ],
                ],
                [
                    'type' => 'entity-revision',
                    'id' => 'rev_1',
                    'attributes' => [
                        'entity_id' => 'art_1',
                        'entity_type' => 'node',
                        'bundle' => 'article',
                        'state' => 'draft',
                        'fields' => ['title' => 'V1'],
                        'log_message' => 'Created',
                        'actor_id' => 'user_1',
                        'actor_type' => 'user',
                        'created_at' => '2026-02-01T10:00:00+00:00',
                    ],
                ],
            ],
            'meta' => ['entity_id' => 'art_1', 'count' => 2],
        ]);

        $client = $this->createClient($stub);
        $revisions = $client->revisions('node', 'article', 'art_1');

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/content/node/article/art_1/revisions', $request->getUri()->getPath());

        self::assertCount(2, $revisions);
        self::assertSame('rev_2', $revisions[0]->revisionId);
        self::assertSame('published', $revisions[0]->state);
        self::assertSame(['title' => 'V2'], $revisions[0]->fields);
        self::assertSame('rev_1', $revisions[1]->revisionId);
        self::assertSame('draft', $revisions[1]->state);
    }

    public function testRevisionsRejectsMalformedResponse(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['data' => 'not-a-list']);
        $stub->queueJson(200, ['data' => ['not-an-object']]);

        $client = $this->createClient($stub);

        try {
            $client->revisions('node', 'article', 'art_1');
            self::fail('Expected TransportException for non-list revisions data.');
        } catch (TransportException $e) {
            self::assertStringContainsString('revisions document requires a list "data"', $e->getMessage());
        }

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('revision entries must be objects');

        $client->revisions('node', 'article', 'art_1');
    }

    public function testTransitionPostsToTransitionsEndpoint(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Hello', 'state' => 'published'],
            ],
            'meta' => [
                'dry_run' => true,
                'diff' => ['before' => ['state' => 'draft'], 'after' => ['state' => 'published']],
            ],
        ]);
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Hello', 'state' => 'archived'],
            ],
            'meta' => ['dry_run' => false, 'diff' => null],
        ]);

        $client = $this->createClient($stub);

        $dry = $client->transition(
            entityType: 'node',
            bundle: 'article',
            id: 'art_1',
            targetState: 'published',
            logMessage: 'Dry publish',
            dryRun: true,
            idempotencyKey: 'idem-tr-1',
        );

        $dryReq = $stub->lastRequest();
        self::assertSame('POST', $dryReq->getMethod());
        self::assertSame('/api/v1/content/node/article/art_1/transitions', $dryReq->getUri()->getPath());
        self::assertSame('dry_run=true', $dryReq->getUri()->getQuery());
        self::assertSame('idem-tr-1', $dryReq->getHeaderLine('Idempotency-Key'));
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => [
                    'state' => 'published',
                    'log_message' => 'Dry publish',
                ],
            ],
        ], json_decode((string) $dryReq->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($dry->dryRun);
        self::assertSame('published', $dry->resource?->state());

        $live = $client->transition('node', 'article', 'art_1', 'archived');
        $liveReq = $stub->lastRequest();
        self::assertSame('', $liveReq->getUri()->getQuery());
        self::assertSame([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => [
                    'state' => 'archived',
                ],
            ],
        ], json_decode((string) $liveReq->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertFalse($live->dryRun);
        self::assertSame('archived', $live->resource?->state());
    }

    public function testPathSegmentsAreUrlEncodedAndValidated(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => ['type' => 'node--article', 'id' => 'id/with space'],
        ]);

        $client = $this->createClient($stub);
        $client->get(' node ', ' article ', ' id/with space ');

        self::assertSame('/api/v1/content/node/article/id%2Fwith%20space', $stub->lastRequest()->getUri()->getPath());

        try {
            $client->list('  ', 'article');
            self::fail('Expected InvalidArgumentException for empty entity type.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Entity type must not be empty.', $e->getMessage());
        }

        try {
            $client->list('node', '');
            self::fail('Expected InvalidArgumentException for empty bundle.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Bundle must not be empty.', $e->getMessage());
        }

        try {
            $client->get('node', 'article', ' ');
            self::fail('Expected InvalidArgumentException for empty entity ID.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Entity ID must not be empty.', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Target state must not be empty.');
        $client->transition('node', 'article', 'art_1', ' ');
    }

    #[DataProvider('dotSegmentProvider')]
    public function testRejectsDotSegmentsAcrossAllContentClientMethods(string $badSegment): void
    {
        $stub = new StubPsr18Client();
        $client = $this->createClient($stub);

        $calls = [
            'list entityType' => static fn(): mixed => $client->list($badSegment, 'article'),
            'list bundle' => static fn(): mixed => $client->list('node', $badSegment),
            'iterateAll entityType' => static fn(): mixed => iterator_to_array($client->iterateAll($badSegment, 'article')),
            'iterateAll bundle' => static fn(): mixed => iterator_to_array($client->iterateAll('node', $badSegment)),
            'get entityType' => static fn(): mixed => $client->get($badSegment, 'article', 'art_1'),
            'get bundle' => static fn(): mixed => $client->get('node', $badSegment, 'art_1'),
            'get id' => static fn(): mixed => $client->get('node', 'article', $badSegment),
            'findOneBy entityType' => static fn(): mixed => $client->findOneBy($badSegment, 'article', ['slug' => 'a']),
            'findOneBy bundle' => static fn(): mixed => $client->findOneBy('node', $badSegment, ['slug' => 'a']),
            'create entityType' => static fn(): mixed => $client->create($badSegment, 'article', ['title' => 'A']),
            'create bundle' => static fn(): mixed => $client->create('node', $badSegment, ['title' => 'A']),
            'update entityType' => static fn(): mixed => $client->update($badSegment, 'article', 'art_1', ['title' => 'A']),
            'update bundle' => static fn(): mixed => $client->update('node', $badSegment, 'art_1', ['title' => 'A']),
            'update id' => static fn(): mixed => $client->update('node', 'article', $badSegment, ['title' => 'A']),
            'delete entityType' => static fn(): mixed => $client->delete($badSegment, 'article', 'art_1'),
            'delete bundle' => static fn(): mixed => $client->delete('node', $badSegment, 'art_1'),
            'delete id' => static fn(): mixed => $client->delete('node', 'article', $badSegment),
            'revisions entityType' => static fn(): mixed => $client->revisions($badSegment, 'article', 'art_1'),
            'revisions bundle' => static fn(): mixed => $client->revisions('node', $badSegment, 'art_1'),
            'revisions id' => static fn(): mixed => $client->revisions('node', 'article', $badSegment),
            'transition entityType' => static fn(): mixed => $client->transition($badSegment, 'article', 'art_1', 'published'),
            'transition bundle' => static fn(): mixed => $client->transition('node', $badSegment, 'art_1', 'published'),
            'transition id' => static fn(): mixed => $client->transition('node', 'article', $badSegment, 'published'),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
                self::fail(sprintf('Expected InvalidArgumentException for %s with segment %s.', $label, $badSegment));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('relative path segment', $e->getMessage());
            }
        }

        self::assertCount(0, $stub->requests());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function dotSegmentProvider(): iterable
    {
        yield 'single dot' => ['.'];
        yield 'double dot' => ['..'];
        yield 'padded single dot' => [' . '];
        yield 'padded double dot' => [' .. '];
    }

    public function testTransitionDoesNotApplyDotSegmentCheckToTargetState(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['state' => '..'],
            ],
            'meta' => ['dry_run' => false, 'diff' => null],
        ]);

        $client = $this->createClient($stub);
        $result = $client->transition('node', 'article', 'art_1', '..');

        self::assertSame('..', $result->resource?->state());
        self::assertSame('/api/v1/content/node/article/art_1/transitions', $stub->lastRequest()->getUri()->getPath());
    }

    public function testEmptyCreateAndUpdateAttributesSerializeAsJsonObject(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(201, [
            'data' => ['type' => 'node--article', 'id' => 'art_empty', 'attributes' => []],
            'meta' => ['dry_run' => false, 'diff' => null],
        ]);
        $stub->queueJson(200, [
            'data' => ['type' => 'node--article', 'id' => 'art_empty', 'attributes' => []],
            'meta' => ['dry_run' => false, 'diff' => null],
        ]);

        $client = $this->createClient($stub);

        $client->create('node', 'article', []);
        self::assertSame(
            '{"data":{"type":"node--article","attributes":{}}}',
            (string) $stub->requests()[0]->getBody(),
        );

        $client->update('node', 'article', 'art_empty', []);
        self::assertSame(
            '{"data":{"type":"node--article","id":"art_empty","attributes":{}}}',
            (string) $stub->requests()[1]->getBody(),
        );
    }
}
