<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Client;

use InvalidArgumentException;

/**
 * @internal
 */
final class PathSegment
{
    private function __construct() {}

    public static function validate(string $value, string $label, bool $trim = false): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $label));
        }

        if ($trimmed === '.' || $trimmed === '..') {
            throw new InvalidArgumentException(
                sprintf('%s must not be a relative path segment ("." or "..").', $label),
            );
        }

        return $trim ? $trimmed : $value;
    }

    public static function encode(string $value, string $label, bool $trim = false): string
    {
        return rawurlencode(self::validate($value, $label, $trim));
    }
}
