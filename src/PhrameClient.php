<?php

declare(strict_types=1);

namespace PhrameCms\Sdk;

use PhrameCms\Sdk\Client\ConfigClient;
use PhrameCms\Sdk\Client\ContentClient;
use PhrameCms\Sdk\Client\SchemaClient;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Contract\ContentClientInterface;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\Contract\SchemaClientInterface;
use PhrameCms\Sdk\Http\HttpTransport;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class PhrameClient implements PhrameClientInterface
{
    private ConfigClientInterface $configs;

    private SchemaClientInterface $schemas;

    private ContentClientInterface $content;

    public function __construct(
        private ClientConfig $config,
        private HttpTransportInterface $transport,
        ?ConfigClientInterface $configs = null,
        ?SchemaClientInterface $schemas = null,
        ?ContentClientInterface $content = null,
    ) {
        $this->configs = $configs ?? new ConfigClient($transport);
        $this->schemas = $schemas ?? new SchemaClient($transport);
        $this->content = $content ?? new ContentClient($transport);
    }

    public static function create(
        ClientConfig $config,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
    ): self {
        return new self(
            config: $config,
            transport: new HttpTransport($config, $httpClient, $requestFactory, $streamFactory),
        );
    }

    public function configs(): ConfigClientInterface
    {
        return $this->configs;
    }

    public function schemas(): SchemaClientInterface
    {
        return $this->schemas;
    }

    public function config(): ClientConfig
    {
        return $this->config;
    }

    public function transport(): HttpTransportInterface
    {
        return $this->transport;
    }

    public function content(): ContentClientInterface
    {
        return $this->content;
    }
}
