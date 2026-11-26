<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class StubPsr18Client implements ClientInterface
{
    /** @var list<ResponseInterface|ClientExceptionInterface> */
    private array $queue = [];

    /** @var list<RequestInterface> */
    private array $requests = [];

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function queueResponse(int $status, string $body = '', array $headers = []): void
    {
        $this->queue[] = new Response($status, $headers, $body);
    }

    /**
     * @param array<string, mixed>               $payload
     * @param array<string, string|list<string>> $headers
     */
    public function queueJson(int $status, array $payload, array $headers = []): void
    {
        $headers['Content-Type'] ??= $status >= 400 ? 'application/problem+json' : 'application/vnd.api+json';
        $this->queue[] = new Response(
            $status,
            $headers,
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    public function queueException(ClientExceptionInterface $exception): void
    {
        $this->queue[] = $exception;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->queue === []) {
            throw new RuntimeException('StubPsr18Client has no queued responses.');
        }

        $next = array_shift($this->queue);

        if ($next instanceof ClientExceptionInterface) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<RequestInterface>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): RequestInterface
    {
        if ($this->requests === []) {
            throw new RuntimeException('No requests have been recorded.');
        }

        return $this->requests[array_key_last($this->requests)];
    }
}
