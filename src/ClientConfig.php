<?php

declare(strict_types=1);

namespace PhrameCms\Sdk;

use Closure;
use InvalidArgumentException;

final readonly class ClientConfig
{
    public const string DEFAULT_USER_AGENT = 'phramecms-php-sdk/0.1';

    public string $baseUri;

    public ?string $token;

    public string $userAgent;

    /** @var ?(Closure(): string) */
    public ?Closure $correlationIdProvider;

    /**
     * @param ?(callable(): string) $correlationIdProvider
     */
    public function __construct(
        string $baseUri,
        ?string $token = null,
        string $userAgent = self::DEFAULT_USER_AGENT,
        ?callable $correlationIdProvider = null,
    ) {
        $trimmedBaseUri = rtrim(trim($baseUri), '/');
        $parsed = parse_url($trimmedBaseUri);

        if (
            $trimmedBaseUri === ''
            || $parsed === false
            || !isset($parsed['scheme'], $parsed['host'])
            || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)
        ) {
            throw new InvalidArgumentException('ClientConfig baseUri must be a valid http or https URI.');
        }

        if ($token !== null) {
            if ($token === '') {
                $token = null;
            } elseif (trim($token) === '' || preg_match('/[\r\n]/', $token) === 1) {
                throw new InvalidArgumentException('ClientConfig token must not be whitespace-only or contain newlines.');
            }
        }

        $trimmedUserAgent = trim($userAgent);
        if ($trimmedUserAgent === '' || preg_match('/[\r\n]/', $trimmedUserAgent) === 1) {
            throw new InvalidArgumentException('ClientConfig userAgent must be a non-empty single-line header value.');
        }

        $this->baseUri = $trimmedBaseUri;
        $this->token = $token;
        $this->userAgent = $trimmedUserAgent;
        $this->correlationIdProvider = $correlationIdProvider !== null
            ? $correlationIdProvider(...)
            : null;
    }

    public function resolveCorrelationId(): ?string
    {
        if ($this->correlationIdProvider === null) {
            return null;
        }

        $correlationId = trim(($this->correlationIdProvider)());

        if ($correlationId === '' || preg_match('/[\r\n]/', $correlationId) === 1) {
            return null;
        }

        return $correlationId;
    }
}
