<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Problem;

final readonly class ProblemDetails
{
    private const array RESERVED_MEMBERS = [
        'type',
        'title',
        'status',
        'detail',
        'instance',
        'errors',
        'errors_by_path',
        'allowed_methods',
    ];

    /**
     * @param list<ValidationIssue>       $errors
     * @param array<string, mixed>        $extensions
     * @param array<string, list<string>> $errorsByPath
     * @param list<string>                $allowedMethods
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public ?string $detail = null,
        public ?string $instance = null,
        public array $errors = [],
        public ?string $correlationId = null,
        public array $extensions = [],
        public array $errorsByPath = [],
        public array $allowedMethods = [],
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload, int $fallbackStatus, ?string $correlationId = null): self
    {
        $type = isset($payload['type']) && is_string($payload['type']) && $payload['type'] !== ''
            ? $payload['type']
            : 'about:blank';

        $status = isset($payload['status']) && is_int($payload['status']) && $payload['status'] >= 100 && $payload['status'] <= 599
            ? $payload['status']
            : $fallbackStatus;

        $title = isset($payload['title']) && is_string($payload['title']) && $payload['title'] !== ''
            ? $payload['title']
            : self::defaultTitle($status);

        $detail = isset($payload['detail']) && is_string($payload['detail']) && $payload['detail'] !== ''
            ? $payload['detail']
            : null;

        $instance = isset($payload['instance']) && is_string($payload['instance']) && $payload['instance'] !== ''
            ? $payload['instance']
            : null;

        $errors = self::parseErrors($payload['errors'] ?? null);
        $errorsByPath = self::parseErrorsByPath($payload['errors_by_path'] ?? null);
        $allowedMethods = self::parseAllowedMethods($payload['allowed_methods'] ?? null);

        $extensions = [];
        foreach ($payload as $key => $value) {
            if (in_array($key, self::RESERVED_MEMBERS, true)) {
                continue;
            }

            $extensions[$key] = $value;
        }

        return new self(
            type: $type,
            title: $title,
            status: $status,
            detail: $detail,
            instance: $instance,
            errors: $errors,
            correlationId: $correlationId,
            extensions: $extensions,
            errorsByPath: $errorsByPath,
            allowedMethods: $allowedMethods,
        );
    }

    public static function fallback(
        int $status,
        ?string $detail = null,
        ?string $correlationId = null,
    ): self {
        return new self(
            type: 'about:blank',
            title: self::defaultTitle($status),
            status: $status,
            detail: $detail !== null && $detail !== '' ? $detail : null,
            instance: null,
            errors: [],
            correlationId: $correlationId,
        );
    }

    public static function defaultTitle(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            422 => 'Unprocessable Content',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => 'HTTP Error',
        };
    }

    /**
     * @return list<ValidationIssue>
     */
    private static function parseErrors(mixed $rawErrors): array
    {
        if (!is_array($rawErrors)) {
            return [];
        }

        $issues = [];
        foreach ($rawErrors as $item) {
            if (!is_array($item)) {
                continue;
            }

            $message = isset($item['message']) && is_string($item['message']) ? $item['message'] : null;
            if ($message === null || $message === '') {
                continue;
            }

            $path = isset($item['path']) && is_string($item['path']) ? $item['path'] : '';

            $rule = null;
            if (isset($item['rule']) && is_string($item['rule']) && $item['rule'] !== '') {
                $rule = $item['rule'];
            } elseif (isset($item['keyword']) && is_string($item['keyword']) && $item['keyword'] !== '') {
                $rule = $item['keyword'];
            }

            $issues[] = new ValidationIssue(
                path: $path,
                message: $message,
                rule: $rule,
            );
        }

        return $issues;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parseErrorsByPath(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $grouped = [];
        foreach ($raw as $path => $messages) {
            if (!is_string($path) || !is_array($messages)) {
                continue;
            }

            $validMessages = [];
            foreach ($messages as $message) {
                if (is_string($message) && $message !== '') {
                    $validMessages[] = $message;
                }
            }

            if ($validMessages !== []) {
                $grouped[$path] = $validMessages;
            }
        }

        return $grouped;
    }

    /**
     * @return list<string>
     */
    private static function parseAllowedMethods(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $methods = [];
        foreach ($raw as $method) {
            if (is_string($method) && $method !== '') {
                $methods[] = $method;
            }
        }

        return $methods;
    }
}
