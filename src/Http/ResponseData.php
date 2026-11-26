<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Http;

final readonly class ResponseData
{
    /**
     * @param array<string, list<string>> $headers
     * @param array<string, mixed>        $body
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public array $body,
        public ?string $correlationId = null,
    ) {}

    public function header(string $name): ?string
    {
        $needle = strtolower($name);

        foreach ($this->headers as $headerName => $values) {
            if (strtolower($headerName) === $needle && $values !== []) {
                return implode(', ', $values);
            }
        }

        return null;
    }
}
