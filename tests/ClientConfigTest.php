<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests;

use InvalidArgumentException;
use PhrameCms\Sdk\ClientConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;

final class ClientConfigTest extends TestCase
{
    public function testNormalizesBaseUriAndDefaults(): void
    {
        $config = new ClientConfig('  https://cms.example.test///  ');

        self::assertSame('https://cms.example.test', $config->baseUri);
        self::assertNull($config->token);
        self::assertSame('phramecms-php-sdk/0.2', ClientConfig::DEFAULT_USER_AGENT);
        self::assertSame(ClientConfig::DEFAULT_USER_AGENT, $config->userAgent);
        self::assertNull($config->correlationIdProvider);
        self::assertNull($config->resolveCorrelationId());
    }

    public function testEmptyTokenNormalizesToNull(): void
    {
        $config = new ClientConfig('http://127.0.0.1:8080', token: '');

        self::assertNull($config->token);
    }

    public function testAcceptsCallableCorrelationIdProvider(): void
    {
        $config = new ClientConfig(
            baseUri: 'https://cms.example.test',
            token: 'tok_test_123',
            userAgent: 'custom-app/2.0',
            correlationIdProvider: static fn(): string => '  corr-42  ',
        );

        self::assertSame('tok_test_123', $config->token);
        self::assertSame('custom-app/2.0', $config->userAgent);
        self::assertSame('corr-42', $config->resolveCorrelationId());
    }

    public function testCorrelationIdProviderReturningBlankOrNewlineReturnsNull(): void
    {
        $blank = new ClientConfig('https://cms.example.test', correlationIdProvider: static fn(): string => '   ');
        $newline = new ClientConfig('https://cms.example.test', correlationIdProvider: static fn(): string => "bad\r\nid");

        self::assertNull($blank->resolveCorrelationId());
        self::assertNull($newline->resolveCorrelationId());
    }

    public function testRejectsInvalidBaseUri(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('ftp://cms.example.test');
    }

    public function testRejectsEmptyBaseUri(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('   ');
    }

    public function testRejectsWhitespaceToken(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('https://cms.example.test', token: '   ');
    }

    public function testRejectsNewlineInToken(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('https://cms.example.test', token: "tok\nInjected: yes");
    }

    public function testRejectsBlankUserAgent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('https://cms.example.test', userAgent: '  ');
    }

    public function testRejectsNewlineInUserAgent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig('https://cms.example.test', userAgent: "agent\r\nX-Evil: 1");
    }

    #[DataProvider('malformedBaseUriProvider')]
    public function testRejectsBaseUriWithQueryFragmentOrNewlines(string $baseUri): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ClientConfig($baseUri);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function malformedBaseUriProvider(): iterable
    {
        yield 'query string' => ['https://cms.example.test?foo=bar'];
        yield 'empty query marker' => ['https://cms.example.test?'];
        yield 'fragment' => ['https://cms.example.test#section'];
        yield 'empty fragment marker' => ['https://cms.example.test#'];
        yield 'embedded crlf' => ["https://cms.example.test/api\r\nX-Inject: 1"];
        yield 'trailing lf' => ["https://cms.example.test\n"];
        yield 'trailing cr' => ["https://cms.example.test\r"];
    }

    public function testDebugInfoRedactsTokenAndPreservesNull(): void
    {
        $provider = static fn(): string => 'corr-1';
        $withToken = new ClientConfig(
            baseUri: 'https://cms.example.test',
            token: 'tok_secret_debug_value',
            userAgent: 'custom/1.0',
            correlationIdProvider: $provider,
        );

        $debug = $withToken->__debugInfo();
        self::assertSame('https://cms.example.test', $debug['baseUri']);
        self::assertSame('[REDACTED]', $debug['token']);
        self::assertSame('custom/1.0', $debug['userAgent']);
        self::assertNotNull($debug['correlationIdProvider']);
        self::assertStringNotContainsString('tok_secret_debug_value', print_r($withToken, true));

        $withoutToken = new ClientConfig('https://cms.example.test', token: null);
        self::assertNull($withoutToken->__debugInfo()['token']);

        $emptyToken = new ClientConfig('https://cms.example.test', token: '');
        self::assertNull($emptyToken->__debugInfo()['token']);
    }

    public function testConstructorRedactsTokenInExceptionStackTrace(): void
    {
        $secret = 'tok_sensitive_trace_secret';
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new ClientConfig('https://cms.example.test', token: $secret, userAgent: '   ');
            self::fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString($secret, (string) $e);

            $constructorFrame = null;
            foreach ($e->getTrace() as $frame) {
                if (($frame['class'] ?? null) === ClientConfig::class && $frame['function'] === '__construct') {
                    $constructorFrame = $frame;
                    break;
                }
            }

            self::assertNotNull($constructorFrame);
            self::assertArrayHasKey('args', $constructorFrame);
            self::assertInstanceOf(SensitiveParameterValue::class, $constructorFrame['args'][1] ?? null);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }
}
