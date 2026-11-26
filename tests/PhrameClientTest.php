<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\Client\ConfigClient;
use PhrameCms\Sdk\Client\ContentClient;
use PhrameCms\Sdk\Client\SchemaClient;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Contract\ContentClientInterface;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\Contract\SchemaClientInterface;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\PhrameClient;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\TestCase;

final class PhrameClientTest extends TestCase
{
    public function testCreateBuildsClientWithWorkingTransportAndSubClients(): void
    {
        $stub = new StubPsr18Client();
        $stub->queueJson(200, ['data' => []]);
        $stub->queueJson(200, ['data' => [['type' => 'config', 'id' => 'site.settings']]]);
        $stub->queueJson(200, ['openapi' => '3.1.0'], ['Content-Type' => 'application/json']);
        $stub->queueJson(200, [
            'data' => [
                ['type' => 'node--article', 'id' => 'art_1', 'attributes' => ['title' => 'Hello']],
            ],
            'meta' => ['total' => 1, 'limit' => 50, 'offset' => 0],
        ]);

        $config = new ClientConfig('https://cms.example.test', token: 'tok_abc');
        $factory = new Psr17Factory();
        $client = PhrameClient::create($config, $stub, $factory, $factory);

        self::assertInstanceOf(PhrameClientInterface::class, $client);
        self::assertSame($config, $client->config());
        self::assertInstanceOf(ConfigClientInterface::class, $client->configs());
        self::assertInstanceOf(SchemaClientInterface::class, $client->schemas());
        self::assertInstanceOf(ContentClientInterface::class, $client->content());

        $response = $client->transport()->request('GET', '/api/v1/schema');
        self::assertSame(200, $response->statusCode);
        self::assertSame('Bearer tok_abc', $stub->lastRequest()->getHeaderLine('Authorization'));

        $configs = $client->configs()->list();
        self::assertCount(1, $configs);
        self::assertSame('site.settings', $configs[0]->name);

        $openApi = $client->schemas()->openApi();
        self::assertSame('3.1.0', $openApi['openapi']);

        $collection = $client->content()->list('node', 'article');
        self::assertCount(1, $collection->items);
        self::assertSame('Hello', $collection->items[0]->string('title'));
    }

    public function testConstructorAllowsCustomSubClientsAndRemainsBackwardsCompatible(): void
    {
        $stub = new StubPsr18Client();
        $config = new ClientConfig('https://cms.example.test');
        $factory = new Psr17Factory();
        $transport = new HttpTransport($config, $stub, $factory, $factory);

        $defaultClient = new PhrameClient($config, $transport);
        self::assertInstanceOf(ConfigClient::class, $defaultClient->configs());
        self::assertInstanceOf(SchemaClient::class, $defaultClient->schemas());
        self::assertInstanceOf(ContentClient::class, $defaultClient->content());

        $customConfigs = new ConfigClient($transport);
        $customSchemas = new SchemaClient($transport);
        $customContent = new ContentClient($transport);
        $customClient = new PhrameClient($config, $transport, $customConfigs, $customSchemas, $customContent);
        self::assertSame($customConfigs, $customClient->configs());
        self::assertSame($customSchemas, $customClient->schemas());
        self::assertSame($customContent, $customClient->content());
    }
}
