<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Exception;

use PhrameCms\Sdk\Problem\ProblemDetails;
use PhrameCms\Sdk\Problem\ValidationIssue;
use Throwable;

final class ValidationException extends ApiException
{
    /** @var list<ValidationIssue> */
    public readonly array $issues;

    /**
     * @param ?list<ValidationIssue> $issues
     */
    public function __construct(
        ProblemDetails $problem,
        int $statusCode = 422,
        ?array $issues = null,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $this->issues = $issues ?? $problem->errors;

        parent::__construct($problem, $statusCode, $message, $previous);
    }

    /**
     * @return list<ValidationIssue>
     */
    public function issues(): array
    {
        return $this->issues;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errorsByPath(): array
    {
        return $this->problem->errorsByPath;
    }
}
