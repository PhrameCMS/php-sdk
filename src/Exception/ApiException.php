<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Exception;

use PhrameCms\Sdk\Problem\ProblemDetails;
use RuntimeException;
use Throwable;

class ApiException extends RuntimeException implements PhrameException
{
    public function __construct(
        public readonly ProblemDetails $problem,
        public readonly int $statusCode,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message ?? self::formatMessage($problem, $statusCode);

        parent::__construct($resolvedMessage, $statusCode, $previous);
    }

    public function problem(): ProblemDetails
    {
        return $this->problem;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function correlationId(): ?string
    {
        return $this->problem->correlationId;
    }

    private static function formatMessage(ProblemDetails $problem, int $statusCode): string
    {
        $base = sprintf('PhrameCMS API error (%d %s)', $statusCode, $problem->title);

        if ($problem->detail !== null) {
            return $base . ': ' . $problem->detail;
        }

        return $base;
    }
}
