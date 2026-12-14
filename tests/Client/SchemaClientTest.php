<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Client;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\Client\SchemaClient;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\AuthenticationException;
use PhrameCms\Sdk\Exception\AuthorizationException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\Model\BundleSchema;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaClientTest extends TestCase
{
    private function createClient(StubPsr18Client $stub, ?string $token = 'tok_schema'): SchemaClient
    {
        $factory = new Psr17Factory();
        $config = new ClientConfig('https://cms.example.test', token: $token);
        $transport = new HttpTransport($config, $stub, $factory, $factory);

        return new SchemaClient($transport);
    }

    public function testIndexReturnsBundleSchemasFromJsonApiDocument(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            [
                'data' => [
                    [
                        'type' => 'entity-schema',
                        'id' => 'node.article',
                        'attributes' => [
                            'entity_type' => 'node',
                            'bundle' => 'article',
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['title' => ['type' => 'string']],
                                'required' => ['title'],
                                'x-phrame-label-template' => '{title}',
                            ],
                        ],
                        'meta' => ['revision' => 1],
                    ],
                    [
                        'type' => 'entity-schema',
                        'id' => 'profile.person',
                        'attributes' => [
                            'entity_type' => 'profile',
                            'bundle' => 'person',
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['first_name' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
                'meta' => ['schemas' => []],
                'links' => ['self' => '/api/v1/schema'],
            ],
            ['X-Correlation-Id' => 'corr-schema-idx'],
        );

        $client = $this->createClient($stub);
        $schemas = $client->index();

        self::assertCount(2, $schemas);
        self::assertContainsOnlyInstancesOf(BundleSchema::class, $schemas);
        self::assertSame('node.article', $schemas[0]->id);
        self::assertSame('node', $schemas[0]->entityType);
        self::assertSame('article', $schemas[0]->bundle);
        self::assertSame('{title}', $schemas[0]->schema['x-phrame-label-template']);
        self::assertSame(['revision' => 1], $schemas[0]->meta);
        self::assertSame(['self' => '/api/v1/schema'], $schemas[0]->links);
        self::assertSame('corr-schema-idx', $schemas[0]->correlationId);
        self::assertSame('profile.person', $schemas[1]->id);
        self::assertSame([], $schemas[1]->meta);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/schema', $request->getUri()->getPath());
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Accept'));
    }

    public function testEntityTypeFetchesAndUrlEncodesEntityType(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                [
                    'type' => 'entity-schema',
                    'id' => 'node/v1.article',
                    'attributes' => [
                        'entity_type' => 'node/v1',
                        'bundle' => 'article',
                        'schema' => ['type' => 'object'],
                    ],
                ],
            ],
            'links' => ['self' => '/api/v1/schema/entities/node%2Fv1'],
        ]);

        $client = $this->createClient($stub);
        $schemas = $client->entityType('node/v1');

        self::assertCount(1, $schemas);
        self::assertSame('node/v1.article', $schemas[0]->id);
        self::assertSame('node/v1', $schemas[0]->entityType);
        self::assertSame('article', $schemas[0]->bundle);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/schema/entities/node%2Fv1', $request->getUri()->getPath());
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Accept'));
    }

    public function testBundleReturnsSingleBundleSchemaWithUrlEncoding(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            [
                'data' => [
                    'type' => 'entity-schema',
                    'id' => 'profile.person',
                    'attributes' => [
                        'entity_type' => 'profile',
                        'bundle' => 'person/v1',
                        'schema' => [
                            'type' => 'object',
                            'required' => ['first_name', 'last_name'],
                            'x-phrame-label-template' => '{first_name} {last_name}',
                        ],
                    ],
                ],
                'links' => ['self' => '/api/v1/schema/entities/profile/person%2Fv1'],
            ],
            ['X-Correlation-Id' => 'corr-bundle-1'],
        );

        $client = $this->createClient($stub);
        $bundle = $client->bundle('profile', 'person/v1');

        self::assertInstanceOf(BundleSchema::class, $bundle);
        self::assertSame('profile.person', $bundle->id);
        self::assertSame('profile', $bundle->entityType);
        self::assertSame('person/v1', $bundle->bundle);
        self::assertSame(['first_name', 'last_name'], $bundle->schema['required']);
        self::assertSame('{first_name} {last_name}', $bundle->schema['x-phrame-label-template']);
        self::assertSame(['self' => '/api/v1/schema/entities/profile/person%2Fv1'], $bundle->links);
        self::assertSame('corr-bundle-1', $bundle->correlationId);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/schema/entities/profile/person%2Fv1', $request->getUri()->getPath());
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Accept'));
    }

    public function testOpenApiUsesPlainJsonAcceptAndWorksWithAndWithoutBearerToken(): void
    {
        $payload = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'PhrameCMS API', 'version' => '1.0.0'],
            'paths' => ['/api/v1/config' => []],
        ];

        $publicStub = new StubPsr18Client();
        $publicStub->queueJson(200, $payload, ['Content-Type' => 'application/json']);
        $publicClient = $this->createClient($publicStub, token: null);

        $publicSpec = $publicClient->openApi();
        self::assertSame($payload, $publicSpec);

        $publicRequest = $publicStub->lastRequest();
        self::assertSame('GET', $publicRequest->getMethod());
        self::assertSame('/api/v1/openapi.json', $publicRequest->getUri()->getPath());
        self::assertSame(HttpTransportInterface::JSON_MEDIA_TYPE, $publicRequest->getHeaderLine('Accept'));
        self::assertSame('', $publicRequest->getHeaderLine('Authorization'));

        $authStub = new StubPsr18Client();
        $authStub->queueJson(200, $payload, ['Content-Type' => 'application/json']);
        $authClient = $this->createClient($authStub, token: 'tok_private');

        $authSpec = $authClient->openApi();
        self::assertSame($payload, $authSpec);

        $authRequest = $authStub->lastRequest();
        self::assertSame(HttpTransportInterface::JSON_MEDIA_TYPE, $authRequest->getHeaderLine('Accept'));
        self::assertSame('Bearer tok_private', $authRequest->getHeaderLine('Authorization'));
    }

    public function testErrorResponsesMapToRfc9457Exceptions(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(401, ['title' => 'Unauthorized', 'status' => 401]);
        $stub->queueJson(403, ['title' => 'Forbidden', 'status' => 403, 'detail' => 'Missing schema.read scope.']);
        $stub->queueJson(404, ['title' => 'Not Found', 'status' => 404, 'detail' => 'Unknown bundle.']);

        $client = $this->createClient($stub);

        try {
            $client->openApi();
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->statusCode());
        }

        try {
            $client->index();
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $e) {
            self::assertSame(403, $e->statusCode());
        }

        try {
            $client->bundle('node', 'missing');
            self::fail('Expected NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }
    }

    public function testEmptyEntityTypeThrowsInvalidArgumentException(): void
    {
        $client = $this->createClient(new StubPsr18Client());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Parameter "entityType" must not be empty.');

        $client->entityType('');
    }

    public function testEmptyBundleThrowsInvalidArgumentException(): void
    {
        $client = $this->createClient(new StubPsr18Client());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Parameter "bundle" must not be empty.');

        $client->bundle('node', '  ');
    }

    #[DataProvider('dotSegmentProvider')]
    public function testRejectsDotSegmentsAcrossSchemaClientMethods(string $badSegment): void
    {
        $stub = new StubPsr18Client();
        $client = $this->createClient($stub);

        $calls = [
            'entityType' => [
                static fn(): mixed => $client->entityType($badSegment),
                'Parameter "entityType" must not be a relative path segment',
            ],
            'bundle entityType' => [
                static fn(): mixed => $client->bundle($badSegment, 'article'),
                'Parameter "entityType" must not be a relative path segment',
            ],
            'bundle bundle' => [
                static fn(): mixed => $client->bundle('node', $badSegment),
                'Parameter "bundle" must not be a relative path segment',
            ],
        ];

        foreach ($calls as $label => [$call, $expectedMessage]) {
            try {
                $call();
                self::fail(sprintf('Expected InvalidArgumentException for SchemaClient %s (%s).', $label, $badSegment));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($expectedMessage, $e->getMessage());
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

    public function testMalformedResponsesThrowTransportException(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['data' => 'invalid']);
        $stub->queueJson(200, ['data' => ['invalid-item']]);
        $stub->queueJson(200, ['data' => 'invalid']);
        $stub->queueJson(200, ['data' => ['id' => '']]);
        $stub->queueJson(200, ['data' => ['id' => 'node.article', 'attributes' => 'invalid']]);
        $stub->queueJson(200, ['data' => ['id' => 'node.article', 'attributes' => ['bundle' => 'article']]]);
        $stub->queueJson(200, ['data' => ['id' => 'node.article', 'attributes' => ['entity_type' => 'node']]]);

        $client = $this->createClient($stub);

        $cases = [
            static fn(): mixed => $client->index(),
            static fn(): mixed => $client->index(),
            static fn(): mixed => $client->bundle('node', 'article'),
            static fn(): mixed => $client->bundle('node', 'article'),
            static fn(): mixed => $client->bundle('node', 'article'),
            static fn(): mixed => $client->bundle('node', 'article'),
            static fn(): mixed => $client->bundle('node', 'article'),
        ];

        foreach ($cases as $index => $call) {
            try {
                $call();
                self::fail(sprintf('Expected TransportException for case %d.', $index));
            } catch (TransportException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
