<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Client;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\Client\ConfigClient;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\AuthenticationException;
use PhrameCms\Sdk\Exception\AuthorizationException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Exception\ValidationException;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\Http\ResponseData;
use PhrameCms\Sdk\Model\ConfigChange;
use PhrameCms\Sdk\Model\ConfigDiff;
use PhrameCms\Sdk\Model\ConfigDocument;
use PhrameCms\Sdk\Model\ConfigMutationResult;
use PhrameCms\Sdk\Model\ConfigSummary;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;

final class ConfigClientTest extends TestCase
{
    private function createClient(StubPsr18Client $stub, ?string $token = 'tok_cfg'): ConfigClient
    {
        $factory = new Psr17Factory();
        $config = new ClientConfig('https://cms.example.test', token: $token);
        $transport = new HttpTransport($config, $stub, $factory, $factory);

        return new ConfigClient($transport);
    }

    public function testListReturnsConfigSummariesWithoutAndWithPrefix(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => ['label' => 'Site Settings'],
                    'meta' => ['hash' => 'sha256-aaa'],
                ],
                [
                    'id' => 'site.theme',
                ],
            ],
            'meta' => ['count' => 2],
            'links' => ['self' => '/api/v1/config'],
        ]);
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'config', 'id' => 'site.settings'],
            ],
            'meta' => ['count' => 1],
        ]);

        $client = $this->createClient($stub);

        $all = $client->list();
        self::assertCount(2, $all);
        self::assertContainsOnlyInstancesOf(ConfigSummary::class, $all);
        self::assertSame('site.settings', $all[0]->name);
        self::assertSame('config', $all[0]->type);
        self::assertSame(['label' => 'Site Settings'], $all[0]->attributes);
        self::assertSame(['hash' => 'sha256-aaa'], $all[0]->meta);
        self::assertSame('site.theme', $all[1]->name);
        self::assertSame('config', $all[1]->type);
        self::assertSame([], $all[1]->attributes);
        self::assertSame([], $all[1]->meta);

        $firstRequest = $stub->requests()[0];
        self::assertSame('GET', $firstRequest->getMethod());
        self::assertSame('/api/v1/config', $firstRequest->getUri()->getPath());
        self::assertSame('', $firstRequest->getUri()->getQuery());
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $firstRequest->getHeaderLine('Accept'));

        $filtered = $client->list('site.');
        self::assertCount(1, $filtered);
        self::assertSame('site.settings', $filtered[0]->name);

        $secondRequest = $stub->requests()[1];
        self::assertSame('prefix=site.', $secondRequest->getUri()->getQuery());
    }

    public function testGetReturnsConfigDocumentWithHashLinksAndCorrelationId(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            [
                'data' => [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => ['name' => 'PhrameCMS', 'locale' => 'en'],
                    'meta' => ['hash' => 'sha256-1234', 'version' => 2],
                ],
                'links' => ['self' => '/api/v1/config/site.settings'],
            ],
            ['X-Correlation-Id' => 'corr-cfg-get'],
        );

        $client = $this->createClient($stub);
        $doc = $client->get('site.settings');

        self::assertInstanceOf(ConfigDocument::class, $doc);
        self::assertSame('site.settings', $doc->name);
        self::assertSame(['name' => 'PhrameCMS', 'locale' => 'en'], $doc->data);
        self::assertSame('sha256-1234', $doc->hash);
        self::assertSame(['hash' => 'sha256-1234', 'version' => 2], $doc->meta);
        self::assertSame(['self' => '/api/v1/config/site.settings'], $doc->links);
        self::assertSame('corr-cfg-get', $doc->correlationId);

        $request = $stub->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/config/site.settings', $request->getUri()->getPath());
    }

    public function testGetUrlEncodesSpecialCharactersAndHandlesMissingOptionalMeta(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'config',
                'id' => 'site/settings',
            ],
        ]);
        $stub->queueJson(200, [
            'data' => [
                'type' => 'config',
                'id' => ' site.settings ',
            ],
        ]);

        $client = $this->createClient($stub);
        $doc = $client->get('site/settings');

        self::assertSame('/api/v1/config/site%2Fsettings', $stub->lastRequest()->getUri()->getPath());
        self::assertSame('site/settings', $doc->name);
        self::assertSame([], $doc->data);
        self::assertNull($doc->hash);
        self::assertSame([], $doc->meta);
        self::assertSame([], $doc->links);

        $paddedDoc = $client->get(' site.settings ');
        self::assertSame('/api/v1/config/%20site.settings%20', $stub->lastRequest()->getUri()->getPath());
        self::assertSame(' site.settings ', $paddedDoc->name);
    }

    public function testSetSendsJsonApiEnvelopeWithDryRunReasonAndIdempotencyKey(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            [
                'data' => [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => ['name' => 'PhrameCMS v2', 'locale' => 'da'],
                ],
                'meta' => [
                    'changed' => true,
                    'dry_run' => true,
                    'snapshot_id' => null,
                    'diff' => [
                        'created' => [],
                        'updated' => [
                            [
                                'name' => 'site.settings',
                                'before' => ['name' => 'PhrameCMS', 'locale' => 'en'],
                                'after' => ['name' => 'PhrameCMS v2', 'locale' => 'da'],
                            ],
                        ],
                        'deleted' => [],
                    ],
                ],
                'links' => ['self' => '/api/v1/config/site.settings'],
            ],
            ['X-Correlation-Id' => 'corr-set-dry'],
        );

        $client = $this->createClient($stub);
        $result = $client->set(
            name: 'site.settings',
            data: ['name' => 'PhrameCMS v2', 'locale' => 'da'],
            reason: 'Preview locale update',
            dryRun: true,
            idempotencyKey: 'idem-set-1',
        );

        self::assertInstanceOf(ConfigMutationResult::class, $result);
        self::assertSame('site.settings', $result->name);
        self::assertTrue($result->changed);
        self::assertFalse($result->deleted);
        self::assertTrue($result->dryRun);
        self::assertNull($result->snapshotId);
        self::assertSame(['name' => 'PhrameCMS v2', 'locale' => 'da'], $result->data);
        self::assertSame(['self' => '/api/v1/config/site.settings'], $result->links);
        self::assertSame('corr-set-dry', $result->correlationId);

        self::assertInstanceOf(ConfigDiff::class, $result->diff);
        self::assertFalse($result->diff->empty);
        self::assertCount(0, $result->diff->created);
        self::assertCount(1, $result->diff->updated);
        self::assertCount(0, $result->diff->deleted);
        self::assertSame('site.settings', $result->diff->updated[0]->name);
        self::assertSame(['name' => 'PhrameCMS', 'locale' => 'en'], $result->diff->updated[0]->before);
        self::assertSame(['name' => 'PhrameCMS v2', 'locale' => 'da'], $result->diff->updated[0]->after);

        $request = $stub->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/api/v1/config/site.settings', $request->getUri()->getPath());
        self::assertSame('dry_run=true', $request->getUri()->getQuery());
        self::assertSame('idem-set-1', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                'data' => [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => ['name' => 'PhrameCMS v2', 'locale' => 'da'],
                ],
                'meta' => ['reason' => 'Preview locale update'],
            ],
            json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testSetWithoutOptionalArgumentsOmitsDryRunMetaAndIdempotencyKey(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'config',
                'id' => 'site/theme',
                'attributes' => ['primary' => 'indigo'],
            ],
            'meta' => [
                'changed' => true,
                'dry_run' => false,
                'snapshot_id' => 'snap_001',
                'diff' => null,
            ],
        ]);

        $client = $this->createClient($stub);
        $result = $client->set('site/theme', ['primary' => 'indigo']);

        self::assertSame('site/theme', $result->name);
        self::assertTrue($result->changed);
        self::assertFalse($result->deleted);
        self::assertFalse($result->dryRun);
        self::assertSame('snap_001', $result->snapshotId);
        self::assertNull($result->diff);

        $request = $stub->lastRequest();
        self::assertSame('/api/v1/config/site%2Ftheme', $request->getUri()->getPath());
        self::assertSame('', $request->getUri()->getQuery());
        self::assertSame('', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame(
            [
                'data' => [
                    'type' => 'config',
                    'id' => 'site/theme',
                    'attributes' => ['primary' => 'indigo'],
                ],
            ],
            json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testSetWithEmptyDataSerializesAttributesAsJsonObject(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => [
                'type' => 'config',
                'id' => 'site.empty',
                'attributes' => [],
            ],
            'meta' => [
                'changed' => true,
                'dry_run' => false,
                'snapshot_id' => 'snap_empty',
                'diff' => null,
            ],
        ]);

        $client = $this->createClient($stub);
        $client->set('site.empty', []);

        self::assertSame(
            '{"data":{"type":"config","id":"site.empty","attributes":{}}}',
            (string) $stub->lastRequest()->getBody(),
        );
    }

    public function testDeleteSupportsDryRunReasonIdempotencyKeyAndLiveDeletion(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, [
            'data' => null,
            'meta' => [
                'name' => 'site.theme',
                'deleted' => false,
                'dry_run' => true,
                'snapshot_id' => null,
                'diff' => [
                    'created' => [],
                    'updated' => [],
                    'deleted' => [
                        ['name' => 'site.theme', 'before' => ['primary' => 'indigo'], 'after' => null],
                    ],
                ],
            ],
        ]);
        $stub->queueJson(200, [
            'data' => null,
            'meta' => [
                'deleted' => true,
                'dry_run' => false,
                'snapshot_id' => 'snap_002',
                'diff' => [
                    'created' => [],
                    'updated' => [],
                    'deleted' => [
                        ['name' => 'site/theme', 'before' => ['primary' => 'indigo'], 'after' => null],
                    ],
                ],
            ],
        ]);

        $client = $this->createClient($stub);

        $dryResult = $client->delete(
            name: 'site.theme',
            reason: 'Dry delete',
            dryRun: true,
            idempotencyKey: 'idem-del-1',
        );

        self::assertSame('site.theme', $dryResult->name);
        self::assertFalse($dryResult->changed);
        self::assertFalse($dryResult->deleted);
        self::assertTrue($dryResult->dryRun);
        self::assertNull($dryResult->snapshotId);
        self::assertNull($dryResult->data);
        self::assertInstanceOf(ConfigDiff::class, $dryResult->diff);
        self::assertFalse($dryResult->diff->empty);
        self::assertCount(1, $dryResult->diff->deleted);
        self::assertSame('site.theme', $dryResult->diff->deleted[0]->name);
        self::assertSame(['primary' => 'indigo'], $dryResult->diff->deleted[0]->before);
        self::assertNull($dryResult->diff->deleted[0]->after);

        $dryRequest = $stub->requests()[0];
        self::assertSame('DELETE', $dryRequest->getMethod());
        self::assertSame('/api/v1/config/site.theme', $dryRequest->getUri()->getPath());
        self::assertSame('dry_run=true&reason=Dry%20delete', $dryRequest->getUri()->getQuery());
        self::assertSame('idem-del-1', $dryRequest->getHeaderLine('Idempotency-Key'));
        self::assertSame('', (string) $dryRequest->getBody());

        $liveResult = $client->delete('site/theme');
        self::assertSame('site/theme', $liveResult->name);
        self::assertTrue($liveResult->changed);
        self::assertTrue($liveResult->deleted);
        self::assertFalse($liveResult->dryRun);
        self::assertSame('snap_002', $liveResult->snapshotId);

        $liveRequest = $stub->requests()[1];
        self::assertSame('/api/v1/config/site%2Ftheme', $liveRequest->getUri()->getPath());
        self::assertSame('', $liveRequest->getUri()->getQuery());
        self::assertSame('', $liveRequest->getHeaderLine('Idempotency-Key'));
    }

    public function testDiffSupportsQueryParametersAndParsesAllChangeCategories(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            [
                'data' => null,
                'meta' => [
                    'empty' => false,
                    'diff' => [
                        'created' => [
                            ['name' => 'site.new', 'before' => null, 'after' => ['enabled' => true]],
                        ],
                        'updated' => [
                            ['name' => 'site.settings', 'before' => ['name' => 'Old'], 'after' => ['name' => 'New']],
                        ],
                        'deleted' => [
                            ['name' => 'site.old', 'before' => ['legacy' => true], 'after' => null],
                        ],
                    ],
                ],
                'links' => ['self' => '/api/v1/config/diff'],
            ],
            ['X-Correlation-Id' => 'corr-diff-1'],
        );
        $stub->queueJson(200, [
            'data' => null,
            'meta' => [
                'diff' => [
                    'created' => [],
                    'updated' => [],
                    'deleted' => [],
                ],
            ],
        ]);

        $client = $this->createClient($stub);

        $diff = $client->diff(prefix: 'site.', snapshotId: 'snap_001');
        self::assertFalse($diff->empty);
        self::assertCount(1, $diff->created);
        self::assertCount(1, $diff->updated);
        self::assertCount(1, $diff->deleted);
        self::assertContainsOnlyInstancesOf(ConfigChange::class, $diff->created);
        self::assertSame('site.new', $diff->created[0]->name);
        self::assertNull($diff->created[0]->before);
        self::assertSame(['enabled' => true], $diff->created[0]->after);
        self::assertSame('site.settings', $diff->updated[0]->name);
        self::assertSame('site.old', $diff->deleted[0]->name);
        self::assertSame(['self' => '/api/v1/config/diff'], $diff->links);
        self::assertSame('corr-diff-1', $diff->correlationId);

        $firstRequest = $stub->requests()[0];
        self::assertSame('GET', $firstRequest->getMethod());
        self::assertSame('/api/v1/config/diff', $firstRequest->getUri()->getPath());
        self::assertSame('prefix=site.&snapshot_id=snap_001', $firstRequest->getUri()->getQuery());

        $emptyDiff = $client->diff();
        self::assertTrue($emptyDiff->empty);
        self::assertSame([], $emptyDiff->created);
        self::assertSame([], $emptyDiff->updated);
        self::assertSame([], $emptyDiff->deleted);
        self::assertSame('', $stub->requests()[1]->getUri()->getQuery());

        $interfaceParams = array_map(
            static fn(ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(ConfigClientInterface::class, 'diff'))->getParameters(),
        );
        self::assertSame(['prefix', 'snapshotId'], $interfaceParams);

        $clientParams = array_map(
            static fn(ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(ConfigClient::class, 'diff'))->getParameters(),
        );
        self::assertSame(['prefix', 'snapshotId'], $clientParams);
    }

    public function testErrorResponsesMapToSpecificRfc9457Exceptions(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(401, ['title' => 'Unauthorized', 'status' => 401, 'detail' => 'Missing bearer token.']);
        $stub->queueJson(403, ['title' => 'Forbidden', 'status' => 403, 'detail' => 'Missing config.write scope.']);
        $stub->queueJson(404, ['title' => 'Not Found', 'status' => 404, 'detail' => 'Configuration "site.missing" was not found.']);
        $stub->queueJson(422, [
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'Validation failed.',
            'errors' => [
                ['path' => 'data.id', 'message' => 'Resource ID mismatch.', 'rule' => 'const'],
            ],
        ]);

        $client = $this->createClient($stub);

        try {
            $client->list();
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->statusCode());
        }

        try {
            $client->set('site.settings', ['name' => 'No']);
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $e) {
            self::assertSame(403, $e->statusCode());
        }

        try {
            $client->get('site.missing');
            self::fail('Expected NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->statusCode());
        }

        try {
            $client->diff(snapshotId: 'a');
            self::fail('Expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertCount(1, $e->issues());
            self::assertSame('data.id', $e->issues()[0]->path);
        }
    }

    public function testEmptyNameThrowsInvalidArgumentException(): void
    {
        $client = $this->createClient(new StubPsr18Client());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Parameter "name" must not be empty.');

        $client->get('   ');
    }

    #[DataProvider('dotSegmentProvider')]
    public function testRejectsDotSegmentConfigNamesAcrossMethods(string $badName): void
    {
        $stub = new StubPsr18Client();
        $client = $this->createClient($stub);

        $calls = [
            'get' => static fn(): mixed => $client->get($badName),
            'set' => static fn(): mixed => $client->set($badName, ['k' => 'v']),
            'delete' => static fn(): mixed => $client->delete($badName),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
                self::fail(sprintf('Expected InvalidArgumentException for ConfigClient::%s(%s).', $label, $badName));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('Parameter "name" must not be a relative path segment', $e->getMessage());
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
        $stub->queueJson(200, ['data' => 'not-an-array']);
        $stub->queueJson(200, ['data' => ['bad-entry']]);
        $stub->queueJson(200, ['data' => [['type' => 'config', 'id' => '']]]);
        $stub->queueJson(200, ['data' => 'not-an-object']);
        $stub->queueJson(200, ['data' => ['type' => 'config']]);
        $stub->queueJson(200, ['meta' => ['diff' => ['created' => ['invalid']]]]);
        $stub->queueJson(200, ['meta' => ['diff' => ['created' => [['before' => null]]]]]);

        $client = $this->createClient($stub);

        $cases = [
            static fn(): mixed => $client->list(),
            static fn(): mixed => $client->list(),
            static fn(): mixed => $client->list(),
            static fn(): mixed => $client->get('site.settings'),
            static fn(): mixed => $client->get('site.settings'),
            static fn(): mixed => $client->diff(),
            static fn(): mixed => $client->diff(),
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

    public function testConfigMutationResultFallbackDefaults(): void
    {
        $empty = ConfigMutationResult::fromResponse(new ResponseData(200, [], []), 'fallback.config');
        self::assertSame('fallback.config', $empty->name);
        self::assertFalse($empty->changed);
        self::assertFalse($empty->deleted);
        self::assertFalse($empty->dryRun);
        self::assertNull($empty->snapshotId);
        self::assertNull($empty->diff);
        self::assertNull($empty->data);
        self::assertSame([], $empty->meta);
        self::assertSame([], $empty->links);

        $fromMeta = ConfigMutationResult::fromResponse(new ResponseData(200, [], [
            'data' => ['id' => ''],
            'meta' => [
                'name' => 'meta.config',
                'deleted' => 'yes',
                'changed' => 'yes',
                'dry_run' => 1,
                'snapshot_id' => '',
            ],
        ]), 'fallback.config');
        self::assertSame('meta.config', $fromMeta->name);
        self::assertFalse($fromMeta->deleted);
        self::assertFalse($fromMeta->changed);
        self::assertFalse($fromMeta->dryRun);
        self::assertNull($fromMeta->snapshotId);

        $emptyMetaName = ConfigMutationResult::fromResponse(new ResponseData(200, [], [
            'data' => ['id' => ''],
            'meta' => [
                'name' => '',
                'deleted' => true,
                'changed' => false,
            ],
        ]), 'fallback.name');
        self::assertSame('fallback.name', $emptyMetaName->name);
        self::assertTrue($emptyMetaName->deleted);
        self::assertFalse($emptyMetaName->changed);
    }
}
