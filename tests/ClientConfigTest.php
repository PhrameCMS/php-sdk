<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests;

use InvalidArgumentException;
use PhrameCms\Sdk\ClientConfig;
use PHPUnit\Framework\TestCase;

final class ClientConfigTest extends TestCase
{
    public function testNormalizesBaseUriAndDefaults(): void
    {
        $config = new ClientConfig('  https://cms.example.test///  ');

        self::assertSame('https://cms.example.test', $config->baseUri);
        self::assertNull($config->token);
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
}
