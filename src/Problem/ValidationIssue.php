<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Problem;

final readonly class ValidationIssue
{
    public function __construct(
        public string $path,
        public string $message,
        public ?string $rule = null,
    ) {}
}
