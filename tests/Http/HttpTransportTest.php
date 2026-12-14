<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\AuthenticationException;
use PhrameCms\Sdk\Exception\AuthorizationException;
use PhrameCms\Sdk\Exception\ConflictException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\PhrameException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Exception\ValidationException;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class HttpTransportTest extends TestCase
{
    public function testInjectsHeadersSerializesQueryAndParsesJsonApiResponse(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            200,
            ['data' => [['id' => '1', 'type' => 'doc--guide']]],
            ['X-Correlation-Id' => 'server-corr-99', 'ETag' => '"abc"'],
        );

        $transport = $this->createTransport($stub, new ClientConfig(
            baseUri: 'https://cms.example.test/',
            token: 'secret-agent-token',
            userAgent: 'docs-site/1.0',
            correlationIdProvider: static fn(): string => 'client-corr-1',
        ));

        $response = $transport->request(
            method: 'post',
            path: 'api/v1/content/doc/guide',
            query: ['filter' => ['state' => 'published'], 'page' => ['limit' => 10]],
            body: ['data' => ['type' => 'doc--guide', 'attributes' => ['title' => 'Hello']]],
            headers: ['X-Custom' => 'value'],
            idempotencyKey: 'idem-123',
        );

        $request = $stub->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://cms.example.test/api/v1/content/doc/guide?filter%5Bstate%5D=published&page%5Blimit%5D=10',
            (string) $request->getUri(),
        );
        self::assertSame('Bearer secret-agent-token', $request->getHeaderLine('Authorization'));
        self::assertSame('docs-site/1.0', $request->getHeaderLine('User-Agent'));
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Accept'));
        self::assertSame(HttpTransportInterface::JSON_API_MEDIA_TYPE, $request->getHeaderLine('Content-Type'));
        self::assertSame('client-corr-1', $request->getHeaderLine('X-Correlation-Id'));
        self::assertSame('idem-123', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame('value', $request->getHeaderLine('X-Custom'));
        self::assertSame(
            '{"data":{"type":"doc--guide","attributes":{"title":"Hello"}}}',
            (string) $request->getBody(),
        );

        self::assertSame(200, $response->statusCode);
        self::assertSame('server-corr-99', $response->correlationId);
        self::assertSame('"abc"', $response->header('etag'));
        self::assertNull($response->header('X-Missing'));
        self::assertSame(['data' => [['id' => '1', 'type' => 'doc--guide']]], $response->body);
    }

    public function testOmitsAuthAndContentTypeWhenTokenAndBodyAreNull(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['openapi' => '3.1.0'], ['Content-Type' => 'application/json']);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $response = $transport->request(
            method: 'GET',
            path: '/api/v1/openapi.json?existing=1',
            query: ['format' => 'json'],
            accept: HttpTransportInterface::JSON_MEDIA_TYPE,
        );

        $request = $stub->lastRequest();

        self::assertSame('https://cms.example.test/api/v1/openapi.json?existing=1&format=json', (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertFalse($request->hasHeader('Content-Type'));
        self::assertFalse($request->hasHeader('X-Correlation-Id'));
        self::assertFalse($request->hasHeader('Idempotency-Key'));
        self::assertSame(HttpTransportInterface::JSON_MEDIA_TYPE, $request->getHeaderLine('Accept'));
        self::assertSame(['openapi' => '3.1.0'], $response->body);
        self::assertNull($response->correlationId);
    }

    public function testExplicitCorrelationHeaderOverridesProviderAndFallsBackWhenServerOmitsIt(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(204);

        $transport = $this->createTransport($stub, new ClientConfig(
            baseUri: 'https://cms.example.test',
            correlationIdProvider: static fn(): string => 'provider-corr',
        ));

        $response = $transport->request(
            method: 'DELETE',
            path: '/api/v1/content/doc/guide/1',
            headers: ['x-correlation-id' => 'explicit-corr'],
        );

        self::assertSame('explicit-corr', $stub->lastRequest()->getHeaderLine('X-Correlation-Id'));
        self::assertSame(204, $response->statusCode);
        self::assertSame([], $response->body);
        self::assertSame('explicit-corr', $response->correlationId);
    }

    /**
     * @param class-string<ApiException> $expectedClass
     */
    #[DataProvider('problemStatusProvider')]
    public function testMapsRfc9457StatusCodesToTypedExceptions(int $status, string $expectedClass): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(
            $status,
            [
                'type' => 'https://phramecms.dev/problems/test',
                'title' => 'Test Error',
                'status' => $status,
                'detail' => 'Detailed failure message.',
                'instance' => '/api/v1/test',
            ],
            ['X-Correlation-Id' => 'corr-' . $status],
        );

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('GET', '/api/v1/test');
            self::fail('Expected ApiException to be thrown.');
        } catch (ApiException $e) {
            self::assertSame($expectedClass, $e::class);
            self::assertInstanceOf(PhrameException::class, $e);
            self::assertSame($status, $e->statusCode());
            self::assertSame($status, $e->getCode());
            self::assertSame('corr-' . $status, $e->correlationId());
            self::assertSame('Detailed failure message.', $e->problem()->detail);
            self::assertSame('/api/v1/test', $e->problem()->instance);
            self::assertStringContainsString((string) $status, $e->getMessage());
            self::assertStringContainsString('Detailed failure message.', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: class-string<ApiException>}>
     */
    public static function problemStatusProvider(): iterable
    {
        yield '401 Unauthorized' => [401, AuthenticationException::class];
        yield '403 Forbidden' => [403, AuthorizationException::class];
        yield '404 Not Found' => [404, NotFoundException::class];
        yield '409 Conflict' => [409, ConflictException::class];
        yield '422 Validation' => [422, ValidationException::class];
        yield '500 Internal Server Error' => [500, ApiException::class];
        yield '503 Service Unavailable' => [503, ApiException::class];
    }

    public function testHydratesTypedValidationIssuesOn422(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(422, [
            'type' => 'https://phramecms.dev/problems/validation-error',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'Invalid payload.',
            'errors' => [
                ['path' => 'attributes.title', 'message' => 'Required field missing.', 'keyword' => 'required'],
                ['path' => 'attributes.slug', 'message' => 'Invalid pattern.', 'rule' => 'pattern'],
            ],
            'errors_by_path' => [
                'attributes.title' => ['Required field missing.'],
                'attributes.slug' => ['Invalid pattern.'],
            ],
        ]);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('POST', '/api/v1/content/doc/guide', body: ['data' => []]);
            self::fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertCount(2, $e->issues());
            self::assertSame('attributes.title', $e->issues()[0]->path);
            self::assertSame('required', $e->issues()[0]->rule);
            self::assertSame('attributes.slug', $e->issues()[1]->path);
            self::assertSame('pattern', $e->issues()[1]->rule);
            self::assertSame([
                'attributes.title' => ['Required field missing.'],
                'attributes.slug' => ['Invalid pattern.'],
            ], $e->errorsByPath());
        }
    }

    public function testHandlesNonJsonAndEmptyErrorBodiesWithoutCrashing(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(502, '<html><body>Bad Gateway</body></html>', ['Content-Type' => 'text/html']);
        $stub->queueResponse(500, '');
        $stub->queueResponse(400, '["not-an-object"]');

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('GET', '/api/v1/content/doc/guide');
            self::fail('Expected ApiException for 502 HTML.');
        } catch (ApiException $e) {
            self::assertSame(502, $e->statusCode());
            self::assertSame('Bad Gateway', $e->problem()->title);
            self::assertSame('<html><body>Bad Gateway</body></html>', $e->problem()->detail);
        }

        try {
            $transport->request('GET', '/api/v1/content/doc/guide');
            self::fail('Expected ApiException for empty 500.');
        } catch (ApiException $e) {
            self::assertSame(500, $e->statusCode());
            self::assertSame('Internal Server Error', $e->problem()->title);
            self::assertNull($e->problem()->detail);
            self::assertSame('PhrameCMS API error (500 Internal Server Error)', $e->getMessage());
        }

        try {
            $transport->request('GET', '/api/v1/content/doc/guide');
            self::fail('Expected ApiException for JSON list error body.');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode());
            self::assertSame('Bad Request', $e->problem()->title);
            self::assertSame('["not-an-object"]', $e->problem()->detail);
        }
    }

    public function testThrowsTransportExceptionOnMalformedJsonSuccessBody(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(200, '{invalid-json');

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Malformed JSON response body');

        $transport->request('GET', '/api/v1/content/doc/guide');
    }

    public function testThrowsTransportExceptionOnNonObjectJsonSuccessBody(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(200, '["unexpected","list"]');

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Expected JSON object response body.');

        $transport->request('GET', '/api/v1/content/doc/guide');
    }

    public function testWrapsPsr18ClientExceptionInTransportException(): void
    {
        $stub = new StubPsr18Client();
        $clientError = new class ('Connection refused') extends RuntimeException implements ClientExceptionInterface {};
        $stub->queueException($clientError);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('GET', '/api/v1/content/doc/guide');
            self::fail('Expected TransportException.');
        } catch (TransportException $e) {
            self::assertInstanceOf(PhrameException::class, $e);
            self::assertSame($clientError, $e->getPrevious());
            self::assertStringContainsString('Connection refused', $e->getMessage());
        }
    }

    public function testThrowsTransportExceptionOnUnencodableRequestBody(): void
    {
        $stub = new StubPsr18Client();
        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Failed to encode JSON request body');

        $transport->request('POST', '/api/v1/content/doc/guide', body: ['invalid' => "\xB1\x31"]);
    }

    public function testRejectsNewlineInCustomHeaderOrIdempotencyKey(): void
    {
        $stub = new StubPsr18Client();
        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('POST', '/api/v1/content/doc/guide', idempotencyKey: "key\r\nX-Inject: 1");
            self::fail('Expected TransportException for newline in idempotencyKey.');
        } catch (TransportException $e) {
            self::assertStringContainsString('invalid newline characters', $e->getMessage());
        }

        try {
            $transport->request('GET', '/api/v1/content/doc/guide', headers: ['X-Custom' => "value\r\nX-Inject: 1"]);
            self::fail('Expected TransportException for newline in custom header value.');
        } catch (TransportException $e) {
            self::assertStringContainsString('Header "X-Custom" contains invalid newline characters.', $e->getMessage());
        }

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('invalid newline characters');

        $transport->request('GET', '/api/v1/content/doc/guide', headers: ["X-Bad\nName" => 'value']);
    }

    #[DataProvider('non2xxBoundaryStatusProvider')]
    public function testTreats1xxAnd3xxBoundaryStatusesAsApiExceptions(int $status): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse($status, '');

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('GET', '/api/v1/content/doc/guide');
            self::fail(sprintf('Expected ApiException for HTTP %d.', $status));
        } catch (ApiException $e) {
            self::assertSame($status, $e->statusCode());
        }
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function non2xxBoundaryStatusProvider(): iterable
    {
        yield '199 below 2xx' => [199];
        yield '300 Multiple Choices' => [300];
        yield '304 Not Modified' => [304];
    }

    public function testHandlesEmpty200BodyWhitespace200BodyAnd299SuccessBoundary(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(200, '');
        $stub->queueResponse(200, "   \r\n\t  ");
        $stub->queueResponse(204, '{"ignored":true}');
        $stub->queueJson(299, ['ok' => true]);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $empty = $transport->request('GET', '/api/v1/test');
        self::assertSame(200, $empty->statusCode);
        self::assertSame([], $empty->body);

        $whitespace = $transport->request('GET', '/api/v1/test');
        self::assertSame(200, $whitespace->statusCode);
        self::assertSame([], $whitespace->body);

        $noContent = $transport->request('DELETE', '/api/v1/test');
        self::assertSame(204, $noContent->statusCode);
        self::assertSame([], $noContent->body);

        $upper2xx = $transport->request('GET', '/api/v1/test');
        self::assertSame(299, $upper2xx->statusCode);
        self::assertSame(['ok' => true], $upper2xx->body);
    }

    public function testTruncatesNonJsonAndListErrorBodiesTo200Characters(): void
    {
        $longText = '  ' . str_repeat('E', 250) . '  ';
        $longListJson = json_encode(array_fill(0, 40, 'entry_value'), JSON_THROW_ON_ERROR);
        self::assertGreaterThan(200, strlen($longListJson));

        $stub = new StubPsr18Client();
        $stub->queueResponse(502, $longText, ['Content-Type' => 'text/plain']);
        $stub->queueResponse(400, '  ' . $longListJson . '  ', ['Content-Type' => 'application/json']);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        try {
            $transport->request('GET', '/api/v1/test');
            self::fail('Expected ApiException for long plain-text 502.');
        } catch (ApiException $e) {
            self::assertSame(str_repeat('E', 200), $e->problem()->detail);
        }

        try {
            $transport->request('GET', '/api/v1/test');
            self::fail('Expected ApiException for long JSON list 400.');
        } catch (ApiException $e) {
            self::assertSame(substr($longListJson, 0, 200), $e->problem()->detail);
        }
    }

    public function testRejectsNewlineInAcceptHeader(): void
    {
        $stub = new StubPsr18Client();
        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Header "Accept" contains invalid newline characters.');

        $transport->request('GET', '/api/v1/content/doc/guide', accept: "application/json\r\nX-Inject: 1");
    }

    public function testRejectsNewlineInContentTypeHeader(): void
    {
        $stub = new StubPsr18Client();
        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Header "Content-Type" contains invalid newline characters.');

        $transport->request(
            'POST',
            '/api/v1/content/doc/guide',
            body: ['data' => []],
            contentType: "application/json\nX-Inject: 1",
        );
    }

    public function testTrimsAndOmitsBlankAcceptAndContentTypeHeaders(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['ok' => true]);
        $stub->queueJson(200, ['ok' => true]);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $transport->request(
            'POST',
            '/api/v1/content/doc/guide',
            body: ['data' => []],
            accept: '  application/json  ',
            contentType: '  application/vnd.api+json  ',
        );

        $first = $stub->requests()[0];
        self::assertSame('application/json', $first->getHeaderLine('Accept'));
        self::assertSame('application/vnd.api+json', $first->getHeaderLine('Content-Type'));

        $transport->request(
            'POST',
            '/api/v1/content/doc/guide',
            body: ['data' => []],
            accept: '   ',
            contentType: '   ',
        );

        $second = $stub->requests()[1];
        self::assertFalse($second->hasHeader('Accept'));
        self::assertFalse($second->hasHeader('Content-Type'));
    }

    public function testBlankCustomCorrelationIdDoesNotOverwriteProviderAndIsNotSent(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueResponse(204);
        $stub->queueResponse(204);
        $stub->queueResponse(204);

        $withProvider = $this->createTransport($stub, new ClientConfig(
            baseUri: 'https://cms.example.test',
            correlationIdProvider: static fn(): string => 'provider-corr',
        ));

        $firstResponse = $withProvider->request(
            method: 'DELETE',
            path: '/api/v1/content/doc/guide/1',
            headers: ['x-correlation-id' => '   '],
        );

        self::assertSame('provider-corr', $stub->requests()[0]->getHeaderLine('X-Correlation-Id'));
        self::assertSame('provider-corr', $firstResponse->correlationId);

        $mixedResponse = $withProvider->request(
            method: 'DELETE',
            path: '/api/v1/content/doc/guide/1',
            headers: ['x-correlation-id' => 'explicit-corr', 'X-Correlation-Id' => '   '],
        );

        self::assertSame('explicit-corr', $stub->requests()[1]->getHeaderLine('X-Correlation-Id'));
        self::assertSame('explicit-corr', $mixedResponse->correlationId);

        $withoutProvider = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));
        $secondResponse = $withoutProvider->request(
            method: 'DELETE',
            path: '/api/v1/content/doc/guide/1',
            headers: ['X-Correlation-Id' => ''],
        );

        self::assertFalse($stub->requests()[2]->hasHeader('X-Correlation-Id'));
        self::assertNull($secondResponse->correlationId);
    }

    public function testRejectsNewlineInBlankCorrelationIdHeader(): void
    {
        $stub = new StubPsr18Client();
        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('invalid newline characters');

        $transport->request('GET', '/api/v1/content/doc/guide', headers: ['X-Correlation-Id' => "\r\n"]);
    }

    public function testTrimsIdempotencyKeyAndRejectsWhitespaceOnlyKey(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['ok' => true]);
        $stub->queueJson(200, ['ok' => true]);

        $transport = $this->createTransport($stub, new ClientConfig('https://cms.example.test'));

        $transport->request('POST', '/api/v1/content/doc/guide', idempotencyKey: '  idem-trimmed  ');
        self::assertSame('idem-trimmed', $stub->requests()[0]->getHeaderLine('Idempotency-Key'));

        $transport->request('POST', '/api/v1/content/doc/guide', idempotencyKey: '');
        self::assertFalse($stub->requests()[1]->hasHeader('Idempotency-Key'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Header "Idempotency-Key" must not be whitespace-only.');

        $transport->request('POST', '/api/v1/content/doc/guide', idempotencyKey: '   ');
    }

    private function createTransport(StubPsr18Client $stub, ClientConfig $config): HttpTransport
    {
        $factory = new Psr17Factory();

        return new HttpTransport($config, $stub, $factory, $factory);
    }
}
