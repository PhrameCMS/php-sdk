<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;

interface HttpTransportInterface
{
    public const string JSON_API_MEDIA_TYPE = 'application/vnd.api+json';

    public const string JSON_MEDIA_TYPE = 'application/json';

    public const string CORRELATION_ID_HEADER = 'X-Correlation-Id';

    public const string IDEMPOTENCY_KEY_HEADER = 'Idempotency-Key';

    /**
     * @param array<string, mixed>  $query
     * @param ?array<string, mixed> $body
     * @param array<string, string> $headers
     *
     * @throws TransportException
     * @throws ApiException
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
    ): ResponseData;
}
