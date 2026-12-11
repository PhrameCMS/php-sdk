<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Http;

use JsonException;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\AuthenticationException;
use PhrameCms\Sdk\Exception\AuthorizationException;
use PhrameCms\Sdk\Exception\ConflictException;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Exception\ValidationException;
use PhrameCms\Sdk\Problem\ProblemDetails;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class HttpTransport implements HttpTransportInterface
{
    public function __construct(
        private ClientConfig $config,
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * @param array<string, mixed>  $query
     * @param ?array<string, mixed> $body
     * @param array<string, string> $headers
     */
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
        $uri = $this->buildUri($path, $query);
        $request = $this->requestFactory->createRequest(strtoupper($method), $uri)
            ->withHeader('User-Agent', $this->config->userAgent);

        if ($accept !== null) {
            $this->assertSingleLineHeader('Accept', $accept);
            $trimmedAccept = trim($accept);
            if ($trimmedAccept !== '') {
                $request = $request->withHeader('Accept', $trimmedAccept);
            }
        }

        $trimmedContentType = null;
        if ($contentType !== null) {
            $this->assertSingleLineHeader('Content-Type', $contentType);
            $candidateContentType = trim($contentType);
            if ($candidateContentType !== '') {
                $trimmedContentType = $candidateContentType;
            }
        }

        if ($this->config->token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $this->config->token);
        }

        $sentCorrelationId = $this->extractHeaderValue($headers, self::CORRELATION_ID_HEADER);
        if ($sentCorrelationId === null) {
            $sentCorrelationId = $this->config->resolveCorrelationId();
            if ($sentCorrelationId !== null) {
                $request = $request->withHeader(self::CORRELATION_ID_HEADER, $sentCorrelationId);
            }
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $this->assertSingleLineHeader(self::IDEMPOTENCY_KEY_HEADER, $idempotencyKey);
            $trimmedIdempotencyKey = trim($idempotencyKey);
            if ($trimmedIdempotencyKey === '') {
                throw new TransportException(
                    sprintf('Header "%s" must not be whitespace-only.', self::IDEMPOTENCY_KEY_HEADER),
                );
            }

            $request = $request->withHeader(self::IDEMPOTENCY_KEY_HEADER, $trimmedIdempotencyKey);
        }

        foreach ($headers as $name => $value) {
            $this->assertSingleLineHeader($name, $value);
            if (strtolower($name) === strtolower(self::CORRELATION_ID_HEADER) && trim($value) === '') {
                continue;
            }

            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            try {
                $encoded = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $e) {
                throw new TransportException(
                    sprintf('Failed to encode JSON request body: %s', $e->getMessage()),
                    0,
                    $e,
                );
            }

            if ($trimmedContentType !== null) {
                $request = $request->withHeader('Content-Type', $trimmedContentType);
            }

            $request = $request->withBody($this->streamFactory->createStream($encoded));
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new TransportException(
                sprintf('HTTP transport request failed: %s', $e->getMessage()),
                0,
                $e,
            );
        }

        return $this->handleResponse($response, $sentCorrelationId);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildUri(string $path, array $query): string
    {
        $normalizedPath = '/' . ltrim($path, '/');
        $uri = $this->config->baseUri . $normalizedPath;

        if ($query !== []) {
            $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            if ($queryString !== '') {
                $separator = str_contains($uri, '?') ? '&' : '?';
                $uri .= $separator . $queryString;
            }
        }

        return $uri;
    }

    private function handleResponse(ResponseInterface $response, ?string $sentCorrelationId): ResponseData
    {
        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();
        $responseCorrelationId = trim($response->getHeaderLine(self::CORRELATION_ID_HEADER));
        $correlationId = $responseCorrelationId !== '' ? $responseCorrelationId : $sentCorrelationId;

        if ($statusCode < 200 || $statusCode >= 300) {
            throw $this->buildApiException($statusCode, $rawBody, $correlationId);
        }

        $headers = $this->normalizeHeaders($response->getHeaders());

        if ($statusCode === 204 || trim($rawBody) === '') {
            return new ResponseData(
                statusCode: $statusCode,
                headers: $headers,
                body: [],
                correlationId: $correlationId,
            );
        }

        $decoded = $this->decodeJsonObject($rawBody);

        return new ResponseData(
            statusCode: $statusCode,
            headers: $headers,
            body: $decoded,
            correlationId: $correlationId,
        );
    }

    private function buildApiException(int $statusCode, string $rawBody, ?string $correlationId): ApiException
    {
        $problem = $this->parseProblemDetails($statusCode, $rawBody, $correlationId);

        return match ($statusCode) {
            401 => new AuthenticationException($problem, $statusCode),
            403 => new AuthorizationException($problem, $statusCode),
            404 => new NotFoundException($problem, $statusCode),
            409 => new ConflictException($problem, $statusCode),
            422 => new ValidationException($problem, $statusCode),
            default => new ApiException($problem, $statusCode),
        };
    }

    private function parseProblemDetails(int $statusCode, string $rawBody, ?string $correlationId): ProblemDetails
    {
        $trimmed = trim($rawBody);
        if ($trimmed === '') {
            return ProblemDetails::fallback($statusCode, null, $correlationId);
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ProblemDetails::fallback(
                status: $statusCode,
                detail: substr($trimmed, 0, 200),
                correlationId: $correlationId,
            );
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return ProblemDetails::fallback(
                status: $statusCode,
                detail: substr($trimmed, 0, 200),
                correlationId: $correlationId,
            );
        }

        /** @var array<string, mixed> $decoded */
        return ProblemDetails::fromArray($decoded, $statusCode, $correlationId);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $rawBody): array
    {
        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TransportException(
                sprintf('Malformed JSON response body: %s', $e->getMessage()),
                0,
                $e,
            );
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new TransportException('Expected JSON object response body.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<array-key, array<array-key, string>> $rawHeaders
     *
     * @return array<string, list<string>>
     */
    private function normalizeHeaders(array $rawHeaders): array
    {
        $normalized = [];
        foreach ($rawHeaders as $name => $values) {
            $normalized[(string) $name] = array_values($values);
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $headers
     */
    private function extractHeaderValue(array $headers, string $target): ?string
    {
        $needle = strtolower($target);
        $matched = null;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === $needle) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $matched = $trimmed;
                }
            }
        }

        return $matched;
    }

    private function assertSingleLineHeader(string $name, string $value): void
    {
        if (preg_match('/[\r\n]/', $name) === 1 || preg_match('/[\r\n]/', $value) === 1) {
            throw new TransportException(sprintf('Header "%s" contains invalid newline characters.', $name));
        }
    }
}
