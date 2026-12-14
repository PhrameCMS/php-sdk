<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Testing;

use InvalidArgumentException;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\ConflictException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;
use PhrameCms\Sdk\Model\BundleSchema;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Query\ContentQuery;
use PhrameCms\Sdk\Testing\FakeConfigClient;
use PhrameCms\Sdk\Testing\FakePhrameClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;

final class FakePhrameClientTest extends TestCase
{
    public function testDefaultConfigAndTransportBehavior(): void
    {
        $client = new FakePhrameClient();

        self::assertSame(FakePhrameClient::DEFAULT_BASE_URI, $client->config()->baseUri);
        self::assertNull($client->config()->token);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('GET /api/v1/content/node/article');

        $client->transport()->request('get', '/api/v1/content/node/article');
    }

    public function testCustomConfigAndCustomTransport(): void
    {
        $config = new ClientConfig('https://custom.example.test', 'token-123');
        $transport = new class implements HttpTransportInterface {
            public function request(
                string $method,
                string $path,
                array $query = [],
                ?array $body = null,
                array $headers = [],
                ?string $accept = self::JSON_API_MEDIA_TYPE,
                ?string $contentType = self::JSON_API_MEDIA_TYPE,
                ?string $idempotencyKey = null,
            ): ResponseData {
                return new ResponseData(200, [], ['ok' => true]);
            }
        };

        $client = new FakePhrameClient($config, $transport);

        self::assertSame($config, $client->config());
        self::assertSame($transport, $client->transport());
        self::assertSame(['ok' => true], $client->transport()->request('GET', '/ping')->body);
    }

    public function testWithResourceInfersTypeRejectsInvalidTypeAndSupportsExplicitOverride(): void
    {
        $client = (new FakePhrameClient())
            ->withResources(
                new ResourceObject('node--article', 'a1', ['title' => 'First']),
                new ResourceObject('node--article', 'a2', ['title' => 'Second']),
            )
            ->withResource(
                new ResourceObject('custom-type', 'p1', ['title' => 'Explicit']),
                entityType: 'node',
                bundle: 'page',
            );

        self::assertCount(2, $client->content()->list('node', 'article')->items);
        self::assertSame('Explicit', $client->content()->get('node', 'page', 'p1')->resource->string('title'));

        $this->expectException(InvalidArgumentException::class);
        $client->withResource(new ResourceObject('invalid-type', 'bad-1'));
    }

    public function testWithResourceRejectsEmptyEntityTypeOrBundleInType(): void
    {
        $client = new FakePhrameClient();

        $this->expectException(InvalidArgumentException::class);
        $client->withResource(new ResourceObject('--article', 'bad-2'));
    }

    public function testContentListFiltersSortPaginationLinksSparseFieldsAndIncludes(): void
    {
        $org = new ResourceObject('group--org', 'org-1', ['name' => 'Phrame Org', 'tier' => 'core']);
        $author = new ResourceObject(
            type: 'user--user',
            id: 'usr-1',
            attributes: ['name' => 'Ada', 'email' => 'ada@example.test'],
            relationships: [
                'organization' => [
                    'data' => ['type' => 'group--org', 'id' => 'org-1'],
                ],
            ],
        );
        $tagPhp = new ResourceObject('taxonomy_term--tag', 'tag-php', ['label' => 'PHP']);
        $tagCms = new ResourceObject('taxonomy_term--tag', 'tag-cms', ['label' => 'CMS']);

        $client = (new FakePhrameClient())->withResources(
            $org,
            $author,
            $tagPhp,
            $tagCms,
            new ResourceObject(
                type: 'node--article',
                id: 'art-1',
                attributes: ['title' => 'Beta Guide', 'state' => 'published', 'priority' => 20, 'featured' => true],
                relationships: [
                    'author' => ['data' => ['type' => 'user--user', 'id' => 'usr-1']],
                    'tags' => ['data' => [
                        ['type' => 'taxonomy_term--tag', 'id' => 'tag-php'],
                        ['type' => 'taxonomy_term--tag', 'id' => 'tag-cms'],
                    ]],
                ],
            ),
            new ResourceObject(
                type: 'node--article',
                id: 'art-2',
                attributes: ['title' => 'Alpha Guide', 'state' => 'published', 'priority' => 10, 'featured' => true],
                relationships: [
                    'author' => ['data' => ['type' => 'user--user', 'id' => 'usr-1']],
                    'tags' => ['data' => [
                        ['type' => 'taxonomy_term--tag', 'id' => 'tag-php'],
                    ]],
                    'missing' => ['data' => ['type' => 'user--user', 'id' => 'does-not-exist']],
                ],
            ),
            new ResourceObject(
                type: 'node--article',
                id: 'art-3',
                attributes: ['title' => 'Gamma Draft', 'state' => 'draft', 'priority' => 10, 'featured' => false],
                relationships: [
                    'author' => ['data' => null],
                ],
            ),
            new ResourceObject(
                type: 'node--article',
                id: 'art-4',
                attributes: ['title' => 'Delta Notes', 'state' => 'published', 'priority' => 30, 'featured' => false],
            ),
            new ResourceObject(
                type: 'node--article',
                id: 'art-5',
                attributes: ['title' => 'Epsilon No Priority', 'state' => 'published', 'featured' => false],
            ),
        );

        // Empty bundle
        $empty = $client->content()->list('node', 'unknown');
        self::assertSame([], $empty->items);
        self::assertSame(0, $empty->meta->total);
        self::assertSame(0, $empty->meta->limit);
        self::assertSame(0, $empty->meta->offset);
        self::assertNull($empty->links->prev);
        self::assertNull($empty->links->next);
        self::assertSame('/api/v1/content/node/unknown?page[limit]=0&page[offset]=0', $empty->links->first);
        self::assertSame('/api/v1/content/node/unknown?page[limit]=0&page[offset]=0', $empty->links->last);

        // Scalar filter + sort + pagination + includes + sparse fields
        $query = ContentQuery::create()
            ->filter('state', 'published')
            ->sort('priority')
            ->sort('-title')
            ->limit(2)
            ->offset(0)
            ->include('author.organization', 'tags', 'missing', 'nonexistent')
            ->sparseFields('node--article', ['title', 'priority'])
            ->sparseFields('user--user', ['name']);

        $page1 = $client->content()->list('node', 'article', $query);

        self::assertSame(4, $page1->meta->total);
        self::assertSame(2, $page1->meta->limit);
        self::assertSame(0, $page1->meta->offset);
        self::assertSame(['art-2', 'art-1'], array_map(static fn(ResourceObject $r): string => $r->id, $page1->items));
        self::assertSame(['title' => 'Alpha Guide', 'priority' => 10], $page1->items[0]->attributes);
        self::assertSame([], $page1->items[0]->relationships);
        self::assertNull($page1->links->prev);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=2', $page1->links->next);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=0', $page1->links->first);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=2', $page1->links->last);

        // Included deduplication and sparse fields on included resources
        self::assertCount(4, $page1->included);
        $includedAuthor = $page1->findIncluded('user--user', 'usr-1');
        self::assertNotNull($includedAuthor);
        self::assertSame(['name' => 'Ada'], $includedAuthor->attributes);
        $includedOrg = $page1->findIncluded('group--org', 'org-1');
        self::assertNotNull($includedOrg);
        self::assertSame('Phrame Org', $includedOrg->string('name'));
        self::assertNotNull($page1->findIncluded('taxonomy_term--tag', 'tag-php'));
        self::assertNotNull($page1->findIncluded('taxonomy_term--tag', 'tag-cms'));

        // Page 2 links (last page)
        $page2 = $client->content()->list('node', 'article', $query->offset(2));
        self::assertSame(['art-4', 'art-5'], array_map(static fn(ResourceObject $r): string => $r->id, $page2->items));
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=0', $page2->links->prev);
        self::assertNull($page2->links->next);

        // Middle page links on 5 items with limit 2 (offsets 0, 2, 4)
        $middlePage = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->sort('id')->limit(2)->offset(2),
        );
        self::assertSame(['art-3', 'art-4'], array_map(static fn(ResourceObject $r): string => $r->id, $middlePage->items));
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=0', $middlePage->links->prev);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=4', $middlePage->links->next);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=4', $middlePage->links->last);
    }

    public function testContentListFilterOperatorsAndMultiSort(): void
    {
        $client = (new FakePhrameClient())->withResources(
            new ResourceObject('node--article', 'a1', ['title' => 'Alpha', 'score' => 10, 'state' => 'published']),
            new ResourceObject('node--article', 'a2', ['title' => 'Beta Guide', 'score' => 20, 'state' => 'published']),
            new ResourceObject('node--article', 'a3', ['title' => 'Gamma Guide', 'score' => 20, 'state' => 'draft']),
            new ResourceObject('node--article', 'a4', ['title' => 'Delta', 'score' => 30, 'state' => 'archived']),
            new ResourceObject('node--article', 'a5', ['title' => 'No Score', 'state' => 'draft']),
        );

        // List membership filter
        $listMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('state', ['published', 'archived'])->sort('id'),
        );
        self::assertSame(['a1', 'a2', 'a4'], array_map(static fn(ResourceObject $r): string => $r->id, $listMatch->items));

        // eq & neq
        $eqMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('id', ['eq' => 'a2']),
        );
        self::assertSame(['a2'], array_map(static fn(ResourceObject $r): string => $r->id, $eqMatch->items));

        $neqMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('state', ['neq' => 'published'])->sort('id'),
        );
        self::assertSame(['a3', 'a4', 'a5'], array_map(static fn(ResourceObject $r): string => $r->id, $neqMatch->items));

        // gt, gte, lt, lte (with boundary assertions)
        $gtMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('score', ['gt' => 20]),
        );
        self::assertSame(['a4'], array_map(static fn(ResourceObject $r): string => $r->id, $gtMatch->items));

        $rangeMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('score', ['gte' => 20, 'lte' => 30])->sort('score')->sort('-title'),
        );
        self::assertSame(['a3', 'a2', 'a4'], array_map(static fn(ResourceObject $r): string => $r->id, $rangeMatch->items));

        $ltMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('score', ['lt' => 20]),
        );
        self::assertSame(['a1'], array_map(static fn(ResourceObject $r): string => $r->id, $ltMatch->items));

        // in & contains & unknown operator
        $inMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('state', ['in' => ['draft', 'archived']])->sort('id'),
        );
        self::assertSame(['a3', 'a4', 'a5'], array_map(static fn(ResourceObject $r): string => $r->id, $inMatch->items));

        $containsMatch = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('title', ['contains' => 'Guide'])->sort('id'),
        );
        self::assertSame(['a2', 'a3'], array_map(static fn(ResourceObject $r): string => $r->id, $containsMatch->items));

        $unknownOp = $client->content()->list(
            'node',
            'article',
            ContentQuery::create()->filter('title', ['regex' => '.*']),
        );
        self::assertSame([], $unknownOp->items);
    }

    public function testIterateAllFindOneByAndGet(): void
    {
        $client = (new FakePhrameClient())->withResources(
            new ResourceObject('node--article', 'a1', ['title' => 'One', 'slug' => 'one', 'extra' => 'x']),
            new ResourceObject('node--article', 'a2', ['title' => 'Two', 'slug' => 'two', 'extra' => 'y']),
            new ResourceObject('node--article', 'a3', ['title' => 'Three', 'slug' => 'three', 'extra' => 'z']),
        );

        $allIds = [];
        foreach ($client->content()->iterateAll('node', 'article', ContentQuery::create()->sort('id')->limit(2)) as $item) {
            $allIds[] = $item->id;
        }
        self::assertSame(['a1', 'a2', 'a3'], $allIds);

        $offsetIds = [];
        foreach ($client->content()->iterateAll('node', 'article', ContentQuery::create()->sort('id')->limit(2)->offset(1)) as $item) {
            $offsetIds[] = $item->id;
        }
        self::assertSame(['a2', 'a3'], $offsetIds);

        self::assertSame([], iterator_to_array($client->content()->iterateAll('node', 'missing')));

        // findOneBy
        $found = $client->content()->findOneBy('node', 'article', ['slug' => 'two']);
        self::assertNotNull($found);
        self::assertSame('a2', $found->id);
        self::assertNull($client->content()->findOneBy('node', 'article', ['slug' => 'none']));

        // get with sparse fields and includes
        $author = new ResourceObject('profile--author', 'auth-1', ['display_name' => 'Ada', 'email' => 'ada@example.test']);
        $client
            ->withResource($author)
            ->withResource(new ResourceObject(
                type: 'node--article',
                id: 'a-rel',
                attributes: ['title' => 'With Author', 'extra' => 'hidden'],
                relationships: ['author' => ['data' => ['type' => 'profile--author', 'id' => 'auth-1']]],
            ));

        $doc = $client->content()->get(
            'node',
            'article',
            'a-rel',
            ContentQuery::create()
                ->include('author')
                ->sparseFields('node--article', ['title'])
                ->sparseFields('profile--author', ['display_name']),
        );
        self::assertInstanceOf(ResourceDocument::class, $doc);
        self::assertSame(['title' => 'With Author'], $doc->resource->attributes);
        self::assertSame([], $doc->resource->relationships);
        self::assertCount(1, $doc->included);
        $includedAuthor = $doc->findIncluded('profile--author', 'auth-1');
        self::assertNotNull($includedAuthor);
        self::assertSame(['display_name' => 'Ada'], $includedAuthor->attributes);
        self::assertSame(['self' => '/api/v1/content/node/article/a-rel'], $doc->links);

        // get without query
        $plain = $client->content()->get('node', 'article', 'a1');
        self::assertSame('One', $plain->resource->string('title'));
        self::assertSame([], $plain->included);
        self::assertSame(['self' => '/api/v1/content/node/article/a1'], $plain->links);

        // get missing throws NotFoundException
        $this->expectException(NotFoundException::class);
        $client->content()->get('node', 'article', 'missing-id');
    }

    public function testContentMutationsDryRunRevisionsAndRecordedMutations(): void
    {
        $client = new FakePhrameClient();

        // Dry-run create makes zero state changes
        $dryCreate = $client->content()->create(
            entityType: 'node',
            bundle: 'article',
            fields: ['title' => 'Dry Run Draft'],
            state: 'draft',
            dryRun: true,
        );
        self::assertTrue($dryCreate->dryRun);
        self::assertTrue($dryCreate->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryCreate->meta);
        self::assertNotNull($dryCreate->resource);
        self::assertSame('article-1', $dryCreate->resource->id);
        self::assertSame('2026-01-01T00:00:00+00:00', $dryCreate->resource->createdAt());
        self::assertSame('2026-01-01T00:00:00+00:00', $dryCreate->resource->updatedAt());
        self::assertSame('fake-actor', $dryCreate->resource->createdBy());
        self::assertSame('fake-actor', $dryCreate->resource->updatedBy());
        self::assertSame('rev-1', $dryCreate->resource->revisionId());
        self::assertSame('Dry Run Draft', $dryCreate->resource->displayLabel());
        self::assertSame([
            'after' => [
                'title' => 'Dry Run Draft',
                'state' => 'draft',
                'created_at' => '2026-01-01T00:00:00+00:00',
                'updated_at' => '2026-01-01T00:00:00+00:00',
                'created_by' => 'fake-actor',
                'updated_by' => 'fake-actor',
            ],
        ], $dryCreate->diff);
        self::assertSame([], $client->content()->list('node', 'article')->items);
        self::assertSame([], $client->recordedMutations());

        // Live create (auto ID + default draft state)
        $created = $client->content()->create(
            entityType: 'node',
            bundle: 'article',
            fields: ['title' => 'Hello World'],
            logMessage: 'Initial draft',
            idempotencyKey: 'key-create-1',
        );
        self::assertFalse($created->dryRun);
        self::assertFalse($created->meta['dry_run']);
        self::assertNotNull($created->resource);
        self::assertSame('article-1', $created->resource->id);
        self::assertSame('draft', $created->resource->state());
        self::assertSame('rev-1', $created->resource->revisionId());
        self::assertSame('Hello World', $created->resource->displayLabel());

        // Dry-run update makes zero state changes
        $dryUpdate = $client->content()->update(
            entityType: 'node',
            bundle: 'article',
            id: 'article-1',
            fields: ['title' => 'Preview Title'],
            dryRun: true,
        );
        self::assertTrue($dryUpdate->dryRun);
        self::assertTrue($dryUpdate->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryUpdate->meta);
        self::assertNotNull($dryUpdate->resource);
        self::assertSame('Preview Title', $dryUpdate->resource->string('title'));
        self::assertSame('rev-2', $dryUpdate->resource->revisionId());
        self::assertSame('Preview Title', $dryUpdate->resource->displayLabel());
        self::assertSame('Hello World', $client->content()->get('node', 'article', 'article-1')->resource->string('title'));
        self::assertCount(1, $client->recordedMutations());

        // Live update
        $updated = $client->content()->update(
            entityType: 'node',
            bundle: 'article',
            id: 'article-1',
            fields: ['title' => 'Updated Title'],
            logMessage: 'Refined headline',
            idempotencyKey: 'key-update-1',
        );
        self::assertFalse($updated->dryRun);
        self::assertFalse($updated->meta['dry_run']);
        self::assertNotNull($updated->resource);
        self::assertSame('Updated Title', $updated->resource->string('title'));
        self::assertSame('rev-2', $updated->resource->revisionId());
        self::assertSame('Updated Title', $updated->resource->displayLabel());
        self::assertSame('Updated Title', $client->content()->get('node', 'article', 'article-1')->resource->string('title'));

        // Dry-run transition makes zero state changes
        $dryTransition = $client->content()->transition(
            entityType: 'node',
            bundle: 'article',
            id: 'article-1',
            targetState: 'published',
            dryRun: true,
        );
        self::assertTrue($dryTransition->dryRun);
        self::assertTrue($dryTransition->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryTransition->meta);
        self::assertNotNull($dryTransition->resource);
        self::assertSame('rev-3', $dryTransition->resource->revisionId());
        self::assertSame(['state' => ['before' => 'draft', 'after' => 'published']], $dryTransition->diff);
        self::assertSame('draft', $client->content()->get('node', 'article', 'article-1')->resource->state());

        // Live transition
        $transitioned = $client->content()->transition(
            entityType: 'node',
            bundle: 'article',
            id: 'article-1',
            targetState: 'published',
            logMessage: 'Publish article',
            idempotencyKey: 'key-transition-1',
        );
        self::assertFalse($transitioned->dryRun);
        self::assertFalse($transitioned->meta['dry_run']);
        self::assertNotNull($transitioned->resource);
        self::assertSame('published', $transitioned->resource->state());
        self::assertSame('rev-3', $transitioned->resource->revisionId());
        self::assertSame('published', $client->content()->get('node', 'article', 'article-1')->resource->state());

        // Revisions recorded for create + update + transition (newest-first)
        $revisions = $client->content()->revisions('node', 'article', 'article-1');
        self::assertCount(3, $revisions);
        self::assertSame('rev-3', $revisions[0]->revisionId);
        self::assertSame('published', $revisions[0]->state);
        self::assertSame('Publish article', $revisions[0]->logMessage);
        self::assertSame('2026-01-01T00:00:00+00:00', $revisions[0]->createdAt);
        self::assertSame('rev-2', $revisions[1]->revisionId);
        self::assertSame('Refined headline', $revisions[1]->logMessage);
        self::assertSame('rev-1', $revisions[2]->revisionId);
        self::assertSame('draft', $revisions[2]->state);
        self::assertSame('Initial draft', $revisions[2]->logMessage);

        // Dry-run delete preserves resource and returns resource: null (matching live api)
        $dryDelete = $client->content()->delete('node', 'article', 'article-1', dryRun: true);
        self::assertTrue($dryDelete->dryRun);
        self::assertNull($dryDelete->resource);
        self::assertSame('article-1', $dryDelete->meta['id']);
        self::assertTrue($dryDelete->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryDelete->meta);
        self::assertFalse($dryDelete->meta['deleted']);
        self::assertSame('article-1', $client->content()->get('node', 'article', 'article-1')->resource->id);

        // Live delete removes resource and clears revisions
        $deleted = $client->content()->delete('node', 'article', 'article-1', idempotencyKey: 'key-delete-1');
        self::assertFalse($deleted->dryRun);
        self::assertNull($deleted->resource);
        self::assertSame('article-1', $deleted->meta['id']);
        self::assertFalse($deleted->meta['dry_run']);
        self::assertTrue($deleted->meta['deleted']);
        self::assertSame([], $client->content()->list('node', 'article')->items);

        try {
            $client->content()->revisions('node', 'article', 'article-1');
            self::fail('Expected NotFoundException for revisions after delete.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        // Recorded mutations inspect and clear
        /** @var list<array<string, mixed>> $mutations */
        $mutations = $client->recordedMutations();
        self::assertCount(4, $mutations);
        self::assertSame(
            ['content.create', 'content.update', 'content.transition', 'content.delete'],
            array_column($mutations, 'operation'),
        );
        self::assertSame('key-create-1', $mutations[0]['idempotencyKey']);
        self::assertSame('key-delete-1', $mutations[3]['idempotencyKey']);

        $client->clearRecordedMutations();
        self::assertSame([], $client->recordedMutations());
    }

    public function testContentMutationMissingIdThrowsNotFoundException(): void
    {
        $client = new FakePhrameClient();

        try {
            $client->content()->update('node', 'article', 'missing', ['title' => 'Nope']);
            self::fail('Expected NotFoundException for update.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        try {
            $client->content()->transition('node', 'article', 'missing', 'published');
            self::fail('Expected NotFoundException for transition.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        try {
            $client->content()->delete('node', 'article', 'missing');
            self::fail('Expected NotFoundException for delete.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        try {
            $client->content()->revisions('node', 'article', 'missing');
            self::fail('Expected NotFoundException for revisions.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        // Seeded resource without mutations has empty revisions list
        $client->withResource(new ResourceObject('node--article', 'seeded-1', ['title' => 'Seeded']));
        self::assertSame([], $client->content()->revisions('node', 'article', 'seeded-1'));
    }

    public function testConfigOperationsDryRunDiffAndNotFound(): void
    {
        $client = (new FakePhrameClient())
            ->withConfig('site.settings', ['name' => 'Phrame'], 'custom-hash')
            ->withConfig('mail.transport', ['dsn' => 'null://default'])
            ->withConfig('site.theme', ['active' => 'default']);

        // List all sorted + list by prefix
        $all = $client->configs()->list();
        self::assertSame(['mail.transport', 'site.settings', 'site.theme'], array_map(static fn($s): string => $s->name, $all));
        self::assertSame(['hash' => 'custom-hash'], $all[1]->meta);

        $siteOnly = $client->configs()->list('site.');
        self::assertSame(['site.settings', 'site.theme'], array_map(static fn($s): string => $s->name, $siteOnly));

        // Get
        $doc = $client->configs()->get('site.settings');
        self::assertSame(['name' => 'Phrame'], $doc->data);
        self::assertSame('custom-hash', $doc->hash);

        // Diff is initially empty
        self::assertTrue($client->configs()->diff()->empty);

        // Dry-run set makes zero state changes
        $drySet = $client->configs()->set('site.settings', ['name' => 'Preview'], dryRun: true);
        self::assertTrue($drySet->dryRun);
        self::assertTrue($drySet->changed);
        self::assertNull($drySet->snapshotId);
        self::assertTrue($drySet->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $drySet->meta);
        self::assertNull($drySet->meta['snapshot_id']);
        self::assertArrayNotHasKey('snapshotId', $drySet->meta);
        self::assertSame(['name' => 'Phrame'], $client->configs()->get('site.settings')->data);
        self::assertSame([], $client->recordedMutations());

        // Live set update
        $updated = $client->configs()->set('site.settings', ['name' => 'Phrame Pro'], reason: 'Rebrand', idempotencyKey: 'cfg-1');
        self::assertFalse($updated->dryRun);
        self::assertTrue($updated->changed);
        self::assertFalse($updated->deleted);
        self::assertSame('snap-1', $updated->snapshotId);
        self::assertFalse($updated->meta['dry_run']);
        self::assertSame('snap-1', $updated->meta['snapshot_id']);
        self::assertNotNull($updated->diff);
        self::assertCount(1, $updated->diff->updated);
        self::assertSame(['name' => 'Phrame Pro'], $client->configs()->get('site.settings')->data);

        // Live set identical data -> changed = false, empty diff, no snapshot
        $noop = $client->configs()->set('site.settings', ['name' => 'Phrame Pro']);
        self::assertFalse($noop->changed);
        self::assertNull($noop->snapshotId);
        self::assertNull($noop->meta['snapshot_id']);
        self::assertTrue($noop->diff?->empty);

        // Live set new config
        $created = $client->configs()->set('site.analytics', ['enabled' => true]);
        self::assertTrue($created->changed);
        self::assertSame('snap-2', $created->snapshotId);
        self::assertNotNull($created->diff);
        self::assertCount(1, $created->diff->created);

        // Dry-run delete preserves config and reports changed: false, deleted: false
        $dryDelete = $client->configs()->delete('site.theme', dryRun: true);
        self::assertTrue($dryDelete->dryRun);
        self::assertFalse($dryDelete->changed);
        self::assertFalse($dryDelete->deleted);
        self::assertNull($dryDelete->snapshotId);
        self::assertSame('site.theme', $dryDelete->meta['name']);
        self::assertTrue($dryDelete->meta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryDelete->meta);
        self::assertNull($dryDelete->meta['snapshot_id']);
        self::assertFalse($dryDelete->meta['changed']);
        self::assertFalse($dryDelete->meta['deleted']);
        self::assertSame(['active' => 'default'], $client->configs()->get('site.theme')->data);

        // Live delete removes config and reports changed: true, deleted: true
        $deleted = $client->configs()->delete('site.theme', reason: 'Cleanup', idempotencyKey: 'cfg-del-1');
        self::assertFalse($deleted->dryRun);
        self::assertTrue($deleted->changed);
        self::assertTrue($deleted->deleted);
        self::assertSame('snap-3', $deleted->snapshotId);
        self::assertSame('site.theme', $deleted->meta['name']);
        self::assertFalse($deleted->meta['dry_run']);
        self::assertSame('snap-3', $deleted->meta['snapshot_id']);
        self::assertTrue($deleted->meta['changed']);
        self::assertTrue($deleted->meta['deleted']);

        // Diff captures created, updated, deleted and respects prefix
        $diff = $client->configs()->diff();
        self::assertFalse($diff->empty);
        self::assertSame(['site.analytics'], array_map(static fn($c): string => $c->name, $diff->created));
        self::assertSame(['site.settings'], array_map(static fn($c): string => $c->name, $diff->updated));
        self::assertSame(['site.theme'], array_map(static fn($c): string => $c->name, $diff->deleted));

        $mailDiff = $client->configs()->diff(prefix: 'mail.', snapshotId: 'snap_001');
        self::assertTrue($mailDiff->empty);

        $fakeDiffParams = array_map(
            static fn(ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(FakeConfigClient::class, 'diff'))->getParameters(),
        );
        self::assertSame(['prefix', 'snapshotId'], $fakeDiffParams);

        // Recorded mutations
        self::assertSame(
            ['config.set', 'config.set', 'config.set', 'config.delete'],
            array_column($client->recordedMutations(), 'operation'),
        );

        // Missing config throws NotFoundException for get and delete
        try {
            $client->configs()->get('site.theme');
            self::fail('Expected NotFoundException on get.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        $this->expectException(NotFoundException::class);
        $client->configs()->delete('nonexistent.config');
    }

    public function testSchemaOperationsAndOpenApi(): void
    {
        $articleSchema = new BundleSchema(
            id: 'node--article',
            entityType: 'node',
            bundle: 'article',
            schema: ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]],
        );
        $pageSchema = new BundleSchema(
            id: 'node--page',
            entityType: 'node',
            bundle: 'page',
            schema: ['type' => 'object'],
        );
        $tagSchema = new BundleSchema(
            id: 'taxonomy_term--tag',
            entityType: 'taxonomy_term',
            bundle: 'tag',
            schema: ['type' => 'object'],
        );

        $client = new FakePhrameClient();
        self::assertSame('3.1.0', $client->schemas()->openApi()['openapi']);

        $client
            ->withSchema($articleSchema)
            ->withSchema($pageSchema)
            ->withSchema($tagSchema)
            ->withOpenApi(['openapi' => '3.1.0', 'info' => ['title' => 'Custom Spec']]);

        self::assertCount(3, $client->schemas()->index());
        self::assertSame([$articleSchema, $pageSchema], $client->schemas()->entityType('node'));
        self::assertSame([$tagSchema], $client->schemas()->entityType('taxonomy_term'));
        self::assertSame($articleSchema, $client->schemas()->bundle('node', 'article'));
        self::assertSame(['openapi' => '3.1.0', 'info' => ['title' => 'Custom Spec']], $client->schemas()->openApi());

        $this->expectException(NotFoundException::class);
        $client->schemas()->bundle('node', 'missing');
    }

    public function testCreateWithDuplicateExplicitIdThrowsConflictException(): void
    {
        $client = (new FakePhrameClient())->withResource(
            new ResourceObject('node--article', 'art_dup', ['title' => 'Original']),
        );

        try {
            $client->content()->create('node', 'article', ['title' => 'Overwrite'], id: 'art_dup');
            self::fail('Expected ConflictException on live duplicate ID create.');
        } catch (ConflictException $e) {
            self::assertSame(409, $e->statusCode());
            self::assertStringContainsString('art_dup', $e->getMessage());
        }

        try {
            $client->content()->create('node', 'article', ['title' => 'Dry Overwrite'], id: 'art_dup', dryRun: true);
            self::fail('Expected ConflictException on dry-run duplicate ID create.');
        } catch (ConflictException $e) {
            self::assertSame(409, $e->statusCode());
        }

        self::assertSame('Original', $client->content()->get('node', 'article', 'art_dup')->resource->string('title'));
        self::assertSame([], $client->recordedMutations());
    }

    #[DataProvider('invalidSegmentProvider')]
    public function testFakeClientsRejectEmptyAndDotSegments(string $badSegment): void
    {
        $client = new FakePhrameClient();

        $calls = [
            'content.list entityType' => static fn(): mixed => $client->content()->list($badSegment, 'article'),
            'content.list bundle' => static fn(): mixed => $client->content()->list('node', $badSegment),
            'content.iterateAll entityType' => static fn(): mixed => iterator_to_array($client->content()->iterateAll($badSegment, 'article')),
            'content.iterateAll bundle' => static fn(): mixed => iterator_to_array($client->content()->iterateAll('node', $badSegment)),
            'content.get entityType' => static fn(): mixed => $client->content()->get($badSegment, 'article', 'a1'),
            'content.get bundle' => static fn(): mixed => $client->content()->get('node', $badSegment, 'a1'),
            'content.get id' => static fn(): mixed => $client->content()->get('node', 'article', $badSegment),
            'content.findOneBy entityType' => static fn(): mixed => $client->content()->findOneBy($badSegment, 'article', ['slug' => 'x']),
            'content.findOneBy bundle' => static fn(): mixed => $client->content()->findOneBy('node', $badSegment, ['slug' => 'x']),
            'content.create entityType' => static fn(): mixed => $client->content()->create($badSegment, 'article', ['title' => 'A']),
            'content.create bundle' => static fn(): mixed => $client->content()->create('node', $badSegment, ['title' => 'A']),
            'content.update entityType' => static fn(): mixed => $client->content()->update($badSegment, 'article', 'a1', ['title' => 'A']),
            'content.update bundle' => static fn(): mixed => $client->content()->update('node', $badSegment, 'a1', ['title' => 'A']),
            'content.update id' => static fn(): mixed => $client->content()->update('node', 'article', $badSegment, ['title' => 'A']),
            'content.delete entityType' => static fn(): mixed => $client->content()->delete($badSegment, 'article', 'a1'),
            'content.delete bundle' => static fn(): mixed => $client->content()->delete('node', $badSegment, 'a1'),
            'content.delete id' => static fn(): mixed => $client->content()->delete('node', 'article', $badSegment),
            'content.revisions entityType' => static fn(): mixed => $client->content()->revisions($badSegment, 'article', 'a1'),
            'content.revisions bundle' => static fn(): mixed => $client->content()->revisions('node', $badSegment, 'a1'),
            'content.revisions id' => static fn(): mixed => $client->content()->revisions('node', 'article', $badSegment),
            'content.transition entityType' => static fn(): mixed => $client->content()->transition($badSegment, 'article', 'a1', 'published'),
            'content.transition bundle' => static fn(): mixed => $client->content()->transition('node', $badSegment, 'a1', 'published'),
            'content.transition id' => static fn(): mixed => $client->content()->transition('node', 'article', $badSegment, 'published'),
            'config.get' => static fn(): mixed => $client->configs()->get($badSegment),
            'config.set' => static fn(): mixed => $client->configs()->set($badSegment, ['k' => 'v']),
            'config.delete' => static fn(): mixed => $client->configs()->delete($badSegment),
            'schema.entityType' => static fn(): mixed => $client->schemas()->entityType($badSegment),
            'schema.bundle entityType' => static fn(): mixed => $client->schemas()->bundle($badSegment, 'article'),
            'schema.bundle bundle' => static fn(): mixed => $client->schemas()->bundle('node', $badSegment),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
                self::fail(sprintf('Expected InvalidArgumentException for %s with segment %s.', $label, $badSegment));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidSegmentProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'single dot' => ['.'];
        yield 'double dot' => ['..'];
        yield 'padded single dot' => [' . '];
        yield 'padded double dot' => [' .. '];
    }

    public function testFakeContentTrimsSegmentsAndValidatesTargetStateSeparately(): void
    {
        $client = new FakePhrameClient();
        $created = $client->content()->create(' node ', ' article ', ['title' => 'Trimmed'], id: 'a1');
        self::assertSame('node--article', $created->resource?->type);

        $doc = $client->content()->get(' node ', ' article ', ' a1 ');
        self::assertSame('a1', $doc->resource->id);
        self::assertSame('/api/v1/content/node/article/a1', $doc->links['self']);

        $client->content()->update(' node ', ' article ', ' a1 ', ['title' => 'Trimmed V2']);
        self::assertSame('Trimmed V2', $client->content()->get('node', 'article', 'a1')->resource->string('title'));

        $transitioned = $client->content()->transition(' node ', ' article ', ' a1 ', '..');
        self::assertSame('..', $transitioned->resource?->state());

        $listed = $client->content()->list(' node ', ' article ');
        self::assertCount(1, $listed->items);
        self::assertSame('/api/v1/content/node/article?page[limit]=1&page[offset]=0', $listed->links->self);

        $revisions = $client->content()->revisions(' node ', ' article ', ' a1 ');
        self::assertCount(3, $revisions);

        $deleted = $client->content()->delete(' node ', ' article ', ' a1 ');
        self::assertTrue($deleted->meta['deleted']);
        self::assertSame([], $client->content()->list('node', 'article')->items);

        $client->content()->create('node', 'article', ['title' => 'State Check'], id: 'a2');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Target state must not be empty.');
        $client->content()->transition('node', 'article', 'a2', '   ');
    }

    public function testContentListSortsIntegersAndFloatsNumerically(): void
    {
        $client = (new FakePhrameClient())->withResources(
            new ResourceObject('node--article', 'n10', ['rank' => 10]),
            new ResourceObject('node--article', 'n2', ['rank' => 2]),
            new ResourceObject('node--article', 'n1_5', ['rank' => 1.5]),
            new ResourceObject('node--article', 'n2_5', ['rank' => 2.5]),
            new ResourceObject('node--article', 'n10_2', ['rank' => 10.2]),
        );

        $asc = $client->content()->list('node', 'article', ContentQuery::create()->sort('rank'));
        self::assertSame(
            ['n1_5', 'n2', 'n2_5', 'n10', 'n10_2'],
            array_map(static fn(ResourceObject $r): string => $r->id, $asc->items),
        );

        $desc = $client->content()->list('node', 'article', ContentQuery::create()->sort('-rank'));
        self::assertSame(
            ['n10_2', 'n10', 'n2_5', 'n2', 'n1_5'],
            array_map(static fn(ResourceObject $r): string => $r->id, $desc->items),
        );
    }

    public function testFakeContentPreservesExplicitSystemAttributesAndFallsBackDisplayLabel(): void
    {
        $client = new FakePhrameClient();

        $created = $client->content()->create(
            entityType: 'node',
            bundle: 'article',
            fields: [
                'title' => '',
                'created_at' => '2026-05-01T08:00:00+00:00',
                'updated_at' => '2026-05-01T09:00:00+00:00',
                'created_by' => 'usr_custom',
                'updated_by' => 'usr_custom',
            ],
            id: 'art_custom_meta',
        );

        self::assertNotNull($created->resource);
        self::assertSame('2026-05-01T08:00:00+00:00', $created->resource->createdAt());
        self::assertSame('2026-05-01T09:00:00+00:00', $created->resource->updatedAt());
        self::assertSame('usr_custom', $created->resource->createdBy());
        self::assertSame('usr_custom', $created->resource->updatedBy());
        self::assertSame('art_custom_meta', $created->resource->displayLabel());

        $updatedWithCustom = $client->content()->update(
            entityType: 'node',
            bundle: 'article',
            id: 'art_custom_meta',
            fields: [
                'updated_at' => '2026-05-02T10:00:00+00:00',
                'updated_by' => 'usr_editor',
            ],
        );

        self::assertNotNull($updatedWithCustom->resource);
        self::assertSame('2026-05-01T08:00:00+00:00', $updatedWithCustom->resource->createdAt());
        self::assertSame('2026-05-02T10:00:00+00:00', $updatedWithCustom->resource->updatedAt());
        self::assertSame('usr_custom', $updatedWithCustom->resource->createdBy());
        self::assertSame('usr_editor', $updatedWithCustom->resource->updatedBy());
        self::assertSame('art_custom_meta', $updatedWithCustom->resource->displayLabel());

        $updatedDefault = $client->content()->update(
            entityType: 'node',
            bundle: 'article',
            id: 'art_custom_meta',
            fields: ['title' => 'Named Now'],
        );

        self::assertNotNull($updatedDefault->resource);
        self::assertSame('2026-01-01T00:00:00+00:00', $updatedDefault->resource->updatedAt());
        self::assertSame('fake-actor', $updatedDefault->resource->updatedBy());
        self::assertSame('Named Now', $updatedDefault->resource->displayLabel());

        $transitioned = $client->content()->transition(
            entityType: 'node',
            bundle: 'article',
            id: 'art_custom_meta',
            targetState: 'published',
        );

        self::assertNotNull($transitioned->resource);
        self::assertSame('2026-01-01T00:00:00+00:00', $transitioned->resource->updatedAt());
        self::assertSame('fake-actor', $transitioned->resource->updatedBy());
        self::assertSame('Named Now', $transitioned->resource->displayLabel());
    }
}
