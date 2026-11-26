<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Testing;

use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;

final readonly class FakeHttpTransport implements HttpTransportInterface
{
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
        throw new TransportException(sprintf(
            'FakePhrameClient operates in-memory and does not execute HTTP transport requests (%s %s).',
            strtoupper($method),
            $path,
        ));
    }
}
