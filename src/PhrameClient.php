<?php

declare(strict_types=1);

namespace PhrameCms\Sdk;

use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\Http\HttpTransport;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class PhrameClient implements PhrameClientInterface
{
    public function __construct(
        private ClientConfig $config,
        private HttpTransportInterface $transport,
    ) {}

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

    public function config(): ClientConfig
    {
        return $this->config;
    }

    public function transport(): HttpTransportInterface
    {
        return $this->transport;
    }
}
