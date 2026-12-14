<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Contract;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\AuthenticationException;
use PhrameCms\Sdk\Exception\AuthorizationException;
use PhrameCms\Sdk\Exception\ConflictException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\ValidationException;
use PhrameCms\Sdk\Model\BundleSchema;
use PhrameCms\Sdk\Model\ConfigChange;
use PhrameCms\Sdk\Model\ConfigDiff;
use PhrameCms\Sdk\Model\ConfigDocument;
use PhrameCms\Sdk\Model\ConfigSummary;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PhrameCms\Sdk\PhrameClient;
use PhrameCms\Sdk\Problem\ValidationIssue;
use PhrameCms\Sdk\Query\ContentQuery;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\TestCase;

final class ApiPayloadContractTest extends TestCase
{
    private const string FIXTURES_DIR = __DIR__ . '/fixtures';

    private function createClient(StubPsr18Client $stub, ?string $token = 'contract-test-token'): PhrameClient
    {
        $factory = new Psr17Factory();

        return PhrameClient::create(
            config: new ClientConfig(
                baseUri: 'https://cms.example.test',
                token: $token,
            ),
            httpClient: $stub,
            requestFactory: $factory,
            streamFactory: $factory,
        );
    }

    private function loadFixture(string $filename): string
    {
        $path = self::FIXTURES_DIR . '/' . $filename;
        self::assertFileExists($path);

        $contents = file_get_contents($path);
        self::assertIsString($contents);

        // Ensure fixture is syntactically valid JSON.
        json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $contents;
    }

    public function testContentCollectionContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('content-collection.json'),
            headers: [
                'Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE,
                'X-Correlation-Id' => 'corr-content-list',
            ],
        );

        $client = $this->createClient($stub);
        $query = ContentQuery::create()
            ->filter('state', 'published')
            ->sort('-created_at')
            ->include('author', 'tags')
            ->limit(2)
            ->offset(2);

        $collection = $client->content()->list('node', 'article', $query);

        self::assertInstanceOf(ResourceCollection::class, $collection);
        self::assertCount(2, $collection->items);
        self::assertContainsOnlyInstancesOf(ResourceObject::class, $collection->items);

        $first = $collection->items[0];
        self::assertSame('node--article', $first->type);
        self::assertSame('art_03', $first->id);
        self::assertSame('Headless PHP with PhrameCMS', $first->string('title'));
        self::assertSame('headless-php-with-phramecms', $first->string('slug'));
        self::assertSame('Consume the JSON:API endpoints from any PSR-18 client.', $first->nullableString('summary'));
        self::assertSame(6, $first->int('reading_time'));
        self::assertTrue($first->bool('featured'));
        self::assertSame(['tag_php', 'tag_api'], $first->array('tags'));
        self::assertSame('published', $first->state());
        self::assertSame('2026-03-10T09:15:00+00:00', $first->createdAt());
        self::assertSame('2026-03-12T14:30:00+00:00', $first->updatedAt());
        self::assertSame('usr_editor', $first->createdBy());
        self::assertSame('usr_editor', $first->updatedBy());
        self::assertSame('rev_03_b', $first->revisionId());
        self::assertSame('Headless PHP with PhrameCMS', $first->displayLabel());
        self::assertSame('usr_editor', $first->string('created_by'));
        self::assertSame('usr_editor', $first->string('updated_by'));
        self::assertSame([
            'author' => [
                'data' => ['type' => 'profile--author', 'id' => 'auth_01'],
            ],
            'tags' => [
                'data' => [
                    ['type' => 'taxonomy_term--tag', 'id' => 'tag_php'],
                    ['type' => 'taxonomy_term--tag', 'id' => 'tag_api'],
                ],
            ],
        ], $first->relationships);
        self::assertSame([
            'revision_id' => 'rev_03_b',
            'display_label' => 'Headless PHP with PhrameCMS',
        ], $first->meta);

        $second = $collection->items[1];
        self::assertSame('art_04', $second->id);
        self::assertNull($second->nullableString('summary'));
        self::assertFalse($second->bool('featured'));

        self::assertCount(3, $collection->included);
        $author = $collection->findIncluded('profile--author', 'auth_01');
        self::assertNotNull($author);
        self::assertSame('Ada Lovelace', $author->string('display_name'));
        self::assertSame('rev_auth_01', $author->revisionId());
        self::assertSame('rev_auth_01', $author->meta['revision_id']);

        $phpTag = $collection->findIncluded('taxonomy_term--tag', 'tag_php');
        self::assertNotNull($phpTag);
        self::assertSame('PHP 8.5', $phpTag->string('name'));

        $apiTag = $collection->findIncluded('taxonomy_term--tag', 'tag_api');
        self::assertNotNull($apiTag);
        self::assertSame('JSON:API', $apiTag->string('name'));
        self::assertNull($collection->findIncluded('taxonomy_term--tag', 'missing'));

        self::assertSame(5, $collection->meta->total);
        self::assertSame(2, $collection->meta->limit);
        self::assertSame(2, $collection->meta->offset);
        self::assertSame([], $collection->meta->extra);

        $baseQuery = 'filter%5Bstate%5D=published&sort=-created_at&include=author%2Ctags';
        self::assertSame('/api/v1/content/node/article?' . $baseQuery . '&page%5Blimit%5D=2&page%5Boffset%5D=2', $collection->links->self);
        self::assertSame('/api/v1/content/node/article?' . $baseQuery . '&page%5Blimit%5D=2&page%5Boffset%5D=0', $collection->links->first);
        self::assertSame('/api/v1/content/node/article?' . $baseQuery . '&page%5Blimit%5D=2&page%5Boffset%5D=0', $collection->links->prev);
        self::assertSame('/api/v1/content/node/article?' . $baseQuery . '&page%5Blimit%5D=2&page%5Boffset%5D=4', $collection->links->next);
        self::assertSame('/api/v1/content/node/article?' . $baseQuery . '&page%5Blimit%5D=2&page%5Boffset%5D=4', $collection->links->last);
    }

    public function testContentItemContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('content-item.json'),
            headers: ['Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE],
        );

        $client = $this->createClient($stub);
        $document = $client->content()->get('node', 'article', 'art_03', ContentQuery::create()->include('author'));

        self::assertInstanceOf(ResourceDocument::class, $document);
        $resource = $document->resource;
        self::assertSame('node--article', $resource->type);
        self::assertSame('art_03', $resource->id);
        self::assertSame('Headless PHP with PhrameCMS', $resource->string('title'));
        self::assertSame('published', $resource->state());
        self::assertSame(6, $resource->int('reading_time'));
        self::assertTrue($resource->bool('featured'));
        self::assertSame([
            'author' => [
                'data' => ['type' => 'profile--author', 'id' => 'auth_01'],
            ],
        ], $resource->relationships);
        self::assertSame('rev_03_b', $resource->revisionId());
        self::assertSame('Headless PHP with PhrameCMS', $resource->displayLabel());
        self::assertSame('rev_03_b', $resource->meta['revision_id']);
        self::assertSame('Headless PHP with PhrameCMS', $resource->meta['display_label']);

        self::assertCount(1, $document->included);
        $author = $document->findIncluded('profile--author', 'auth_01');
        self::assertNotNull($author);
        self::assertSame('Ada Lovelace', $author->string('display_name'));
        self::assertSame('Principal systems architect.', $author->string('bio'));
        self::assertSame('rev_auth_01', $author->revisionId());
        self::assertSame('rev_auth_01', $author->meta['revision_id']);
        self::assertNull($document->findIncluded('profile--author', 'missing'));

        self::assertSame(['self' => '/api/v1/content/node/article/art_03'], $document->links);
        self::assertSame([], $document->meta);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/content/node/article/art_03', $request->getUri()->getPath());
        self::assertSame('include=author', $request->getUri()->getQuery());
    }

    public function testContentRevisionsContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('content-revisions.json'),
            headers: ['Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE],
        );

        $client = $this->createClient($stub);
        $revisions = $client->content()->revisions('node', 'article', 'art_03');

        self::assertCount(2, $revisions);
        self::assertContainsOnlyInstancesOf(RevisionRecord::class, $revisions);

        self::assertSame('rev_03_b', $revisions[0]->revisionId);
        self::assertSame('art_03', $revisions[0]->entityId);
        self::assertSame('node', $revisions[0]->entityType);
        self::assertSame('article', $revisions[0]->bundle);
        self::assertSame('published', $revisions[0]->state);
        self::assertSame([
            'title' => 'Headless PHP with PhrameCMS',
            'slug' => 'headless-php-with-phramecms',
            'reading_time' => 6,
        ], $revisions[0]->fields);
        self::assertSame('Published revised edition', $revisions[0]->logMessage);
        self::assertSame('usr_editor', $revisions[0]->actorId);
        self::assertSame('user', $revisions[0]->actorType);
        self::assertSame('2026-03-12T14:30:00+00:00', $revisions[0]->createdAt);

        self::assertSame('rev_03_a', $revisions[1]->revisionId);
        self::assertSame('draft', $revisions[1]->state);
        self::assertSame('agent_writer', $revisions[1]->actorId);
        self::assertSame('agent', $revisions[1]->actorType);
        self::assertSame('Initial draft', $revisions[1]->logMessage);
    }

    public function testContentMutationDryRunContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('content-mutation-dry-run.json'),
            headers: ['Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE],
        );

        $client = $this->createClient($stub);
        $result = $client->content()->create(
            entityType: 'node',
            bundle: 'article',
            fields: [
                'title' => 'Release Notes 0.2',
                'slug' => 'release-notes-0-2',
                'featured' => false,
            ],
            state: 'draft',
            dryRun: true,
            idempotencyKey: 'idem-dry-create-1',
        );

        self::assertInstanceOf(MutationResult::class, $result);
        self::assertTrue($result->dryRun);
        self::assertInstanceOf(ResourceObject::class, $result->resource);
        self::assertSame('node--article', $result->resource->type);
        self::assertSame('ent_dry_run_preview', $result->resource->id);
        self::assertSame('Release Notes 0.2', $result->resource->string('title'));
        self::assertSame('draft', $result->resource->state());
        self::assertSame('rev_dry_run_preview', $result->resource->revisionId());
        self::assertSame('rev_dry_run_preview', $result->resource->meta['revision_id']);

        self::assertIsArray($result->diff);
        self::assertNull($result->diff['before']);
        self::assertIsArray($result->diff['after']);
        self::assertSame('ent_dry_run_preview', $result->diff['after']['id']);
        self::assertSame('node', $result->diff['after']['entity_type']);
        self::assertSame('article', $result->diff['after']['bundle']);
        self::assertTrue($result->meta['dry_run']);

        $request = $stub->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/api/v1/content/node/article', $request->getUri()->getPath());
        self::assertSame('dry_run=true', $request->getUri()->getQuery());
        self::assertSame('idem-dry-create-1', $request->getHeaderLine('Idempotency-Key'));
    }

    public function testConfigListContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('config-list.json'),
            headers: ['Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE],
        );

        $client = $this->createClient($stub);
        $summaries = $client->configs()->list();

        self::assertCount(3, $summaries);
        self::assertContainsOnlyInstancesOf(ConfigSummary::class, $summaries);
        self::assertSame(
            ['entity.bundle.node.article', 'site.settings', 'site.theme'],
            array_map(static fn(ConfigSummary $s): string => $s->name, $summaries),
        );
        self::assertSame('config', $summaries[0]->type);
        self::assertSame([], $summaries[0]->attributes);
        self::assertSame([], $summaries[0]->meta);
    }

    public function testConfigItemContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('config-item.json'),
            headers: [
                'Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE,
                'X-Correlation-Id' => 'corr-config-item',
            ],
        );

        $client = $this->createClient($stub);
        $document = $client->configs()->get('site.settings');

        self::assertInstanceOf(ConfigDocument::class, $document);
        self::assertSame('site.settings', $document->name);
        self::assertSame([
            'name' => 'PhrameCMS Docs',
            'locale' => 'en',
            'timezone' => 'UTC',
            'maintenance_mode' => false,
        ], $document->data);
        self::assertSame(
            'sha256:9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
            $document->hash,
        );
        self::assertSame(['self' => '/api/v1/config/site.settings'], $document->links);
        self::assertSame('corr-config-item', $document->correlationId);
    }

    public function testConfigDiffContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('config-diff.json'),
            headers: [
                'Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE,
                'X-Correlation-Id' => 'corr-config-diff',
            ],
        );

        $client = $this->createClient($stub);
        $diff = $client->configs()->diff();

        self::assertInstanceOf(ConfigDiff::class, $diff);
        self::assertFalse($diff->empty);
        self::assertCount(1, $diff->created);
        self::assertCount(1, $diff->updated);
        self::assertCount(1, $diff->deleted);
        self::assertContainsOnlyInstancesOf(ConfigChange::class, $diff->created);
        self::assertContainsOnlyInstancesOf(ConfigChange::class, $diff->updated);
        self::assertContainsOnlyInstancesOf(ConfigChange::class, $diff->deleted);

        self::assertSame('site.analytics', $diff->created[0]->name);
        self::assertNull($diff->created[0]->before);
        self::assertSame(['enabled' => true, 'provider' => 'plausible'], $diff->created[0]->after);

        self::assertSame('site.settings', $diff->updated[0]->name);
        self::assertSame(['name' => 'PhrameCMS Docs', 'locale' => 'en'], $diff->updated[0]->before);
        self::assertSame(['name' => 'PhrameCMS Portal', 'locale' => 'en'], $diff->updated[0]->after);

        self::assertSame('site.legacy_banner', $diff->deleted[0]->name);
        self::assertSame(['visible' => true], $diff->deleted[0]->before);
        self::assertNull($diff->deleted[0]->after);

        self::assertSame(['self' => '/api/v1/config/diff'], $diff->links);
        self::assertSame('corr-config-diff', $diff->correlationId);
    }

    public function testSchemaBundleContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('schema-bundle.json'),
            headers: [
                'Content-Type' => HttpTransportInterface::JSON_API_MEDIA_TYPE,
                'X-Correlation-Id' => 'corr-schema-bundle',
            ],
        );

        $client = $this->createClient($stub);
        $bundleSchema = $client->schemas()->bundle('node', 'article');

        self::assertInstanceOf(BundleSchema::class, $bundleSchema);
        self::assertSame('node.article', $bundleSchema->id);
        self::assertSame('node', $bundleSchema->entityType);
        self::assertSame('article', $bundleSchema->bundle);
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $bundleSchema->schema['$schema']);
        self::assertSame('Article', $bundleSchema->schema['title']);
        self::assertSame('object', $bundleSchema->schema['type']);
        self::assertFalse($bundleSchema->schema['additionalProperties']);
        self::assertSame('{title}', $bundleSchema->schema['x-phrame-label-template']);
        self::assertSame(['title', 'slug'], $bundleSchema->schema['required']);
        self::assertIsArray($bundleSchema->schema['properties']);
        self::assertArrayHasKey('title', $bundleSchema->schema['properties']);
        self::assertArrayHasKey('tags', $bundleSchema->schema['properties']);
        self::assertSame(['self' => '/api/v1/schema/entities/node/article'], $bundleSchema->links);
        self::assertSame('corr-schema-bundle', $bundleSchema->correlationId);
    }

    public function testOpenApiContract(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 200,
            body: $this->loadFixture('openapi.json'),
            headers: ['Content-Type' => HttpTransportInterface::JSON_MEDIA_TYPE],
        );

        $client = $this->createClient($stub, token: null);
        $spec = $client->schemas()->openApi();

        self::assertSame('3.1.0', $spec['openapi']);
        self::assertSame(['title' => 'PhrameCMS API', 'version' => '0.1.0'], $spec['info']);
        self::assertSame([['url' => '/']], $spec['servers']);
        self::assertIsArray($spec['paths']);
        self::assertArrayHasKey('/api/v1/content/node/article', $spec['paths']);
        self::assertArrayHasKey('/api/v1/config', $spec['paths']);
        self::assertArrayHasKey('/api/v1/schema', $spec['paths']);
        self::assertArrayHasKey('/api/v1/openapi.json', $spec['paths']);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['securitySchemes']);
        self::assertArrayHasKey('bearerAuth', $spec['components']['securitySchemes']);
        self::assertIsArray($spec['components']['schemas']);
        self::assertArrayHasKey('ProblemDetails', $spec['components']['schemas']);
        self::assertArrayHasKey('ResourceObject', $spec['components']['schemas']);
        self::assertArrayHasKey('JsonApiDocument', $spec['components']['schemas']);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/openapi.json', $request->getUri()->getPath());
        self::assertSame(HttpTransportInterface::JSON_MEDIA_TYPE, $request->getHeaderLine('Accept'));
    }

    public function testProblem401ContractMapsToAuthenticationException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 401,
            body: $this->loadFixture('problem-401.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'WWW-Authenticate' => 'Bearer',
                'X-Correlation-Id' => 'corr-401',
            ],
        );

        $client = $this->createClient($stub, token: null);

        try {
            $client->content()->list('node', 'article');
            self::fail('Expected AuthenticationException.');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->statusCode());
            self::assertSame('corr-401', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/unauthorized', $e->problem()->type);
            self::assertSame('Unauthorized', $e->problem()->title);
            self::assertSame(401, $e->problem()->status);
            self::assertSame('Authentication required.', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article', $e->problem()->instance);
            self::assertSame([], $e->problem()->errors);
        }
    }

    public function testProblem403ContractMapsToAuthorizationException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 403,
            body: $this->loadFixture('problem-403.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => 'corr-403',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->content()->create('node', 'article', ['title' => 'Blocked']);
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(403, $e->statusCode());
            self::assertSame('corr-403', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/forbidden', $e->problem()->type);
            self::assertSame('Forbidden', $e->problem()->title);
            self::assertSame(403, $e->problem()->status);
            self::assertSame('Actor lacks required permission "entity.node.article.create".', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article', $e->problem()->instance);
        }
    }

    public function testProblem404ContractMapsToNotFoundException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 404,
            body: $this->loadFixture('problem-404.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => 'corr-404',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->content()->get('node', 'article', 'art_missing');
            self::fail('Expected NotFoundException.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
            self::assertSame('corr-404', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/not-found', $e->problem()->type);
            self::assertSame('Not Found', $e->problem()->title);
            self::assertSame(404, $e->problem()->status);
            self::assertSame('Entity "art_missing" was not found.', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article/art_missing', $e->problem()->instance);
        }
    }

    public function testProblem409ContractMapsToConflictException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 409,
            body: $this->loadFixture('problem-409.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => 'corr-409',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->content()->create('node', 'article', ['title' => 'Duplicate'], id: 'art_03');
            self::fail('Expected ConflictException.');
        } catch (ConflictException $e) {
            self::assertSame(409, $e->statusCode());
            self::assertSame('corr-409', $e->correlationId());
            self::assertSame('about:blank', $e->problem()->type);
            self::assertSame('Conflict', $e->problem()->title);
            self::assertSame(409, $e->problem()->status);
            self::assertSame('Entity "art_03" already exists.', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article', $e->problem()->instance);
        }
    }

    public function testProblem422ContractMapsToValidationExceptionWithIssues(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 422,
            body: $this->loadFixture('problem-422.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => 'corr-422',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->content()->create('node', 'article', ['slug' => 'INVALID SLUG']);
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertSame('corr-422', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/validation-error', $e->problem()->type);
            self::assertSame('Unprocessable Content', $e->problem()->title);
            self::assertSame(422, $e->problem()->status);
            self::assertSame('Validation failed for bundle "node.article".', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article', $e->problem()->instance);

            $issues = $e->issues();
            self::assertCount(2, $issues);
            self::assertContainsOnlyInstancesOf(ValidationIssue::class, $issues);

            self::assertSame('fields.title', $issues[0]->path);
            self::assertSame('The property "title" is required.', $issues[0]->message);
            self::assertSame('required', $issues[0]->rule);

            self::assertSame('fields.slug', $issues[1]->path);
            self::assertSame('String does not match pattern "^[a-z0-9-]+$".', $issues[1]->message);
            self::assertSame('pattern', $issues[1]->rule);

            self::assertSame([
                'fields.title' => ['The property "title" is required.'],
                'fields.slug' => ['String does not match pattern "^[a-z0-9-]+$".'],
            ], $e->errorsByPath());
            self::assertSame($e->errorsByPath(), $e->problem()->errorsByPath);
        }
    }

    public function testProblem405ContractMapsToApiExceptionWithAllowedMethods(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 405,
            body: $this->loadFixture('problem-405.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'Allow' => 'GET, POST',
                'X-Correlation-Id' => 'corr-405',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->transport()->request('DELETE', '/api/v1/content/node/article');
            self::fail('Expected ApiException.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::class, $e::class);
            self::assertSame(405, $e->statusCode());
            self::assertSame('corr-405', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/method-not-allowed', $e->problem()->type);
            self::assertSame('Method Not Allowed', $e->problem()->title);
            self::assertSame(['GET', 'POST'], $e->problem()->allowedMethods);
            self::assertSame([], $e->problem()->extensions);
        }
    }

    public function testProblem500ContractMapsToBaseApiException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(
            status: 500,
            body: $this->loadFixture('problem-500.json'),
            headers: [
                'Content-Type' => 'application/problem+json',
                'X-Correlation-Id' => 'corr-500',
            ],
        );

        $client = $this->createClient($stub);

        try {
            $client->content()->list('node', 'article');
            self::fail('Expected ApiException.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::class, $e::class);
            self::assertSame(500, $e->statusCode());
            self::assertSame('corr-500', $e->correlationId());
            self::assertSame('https://phramecms.dev/problems/internal-server-error', $e->problem()->type);
            self::assertSame('Internal Server Error', $e->problem()->title);
            self::assertSame(500, $e->problem()->status);
            self::assertSame('An internal server error occurred.', $e->problem()->detail);
            self::assertSame('/api/v1/content/node/article', $e->problem()->instance);
        }
    }
}
