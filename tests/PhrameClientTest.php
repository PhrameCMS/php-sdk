<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\PhrameClient;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\TestCase;

final class PhrameClientTest extends TestCase
{
    public function testCreateBuildsClientWithWorkingTransport(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['data' => []]);

        $config = new ClientConfig('https://cms.example.test', token: 'tok_abc');
        $factory = new Psr17Factory();
        $client = PhrameClient::create($config, $stub, $factory, $factory);

        self::assertInstanceOf(PhrameClientInterface::class, $client);
        self::assertSame($config, $client->config());

        $response = $client->transport()->request('GET', '/api/v1/schemas');

        self::assertSame(200, $response->statusCode);
        self::assertSame('Bearer tok_abc', $stub->lastRequest()->getHeaderLine('Authorization'));
    }
}
