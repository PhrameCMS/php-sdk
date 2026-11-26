<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Symfony;

use PhrameCms\Sdk\Client\ConfigClient;
use PhrameCms\Sdk\Client\ContentClient;
use PhrameCms\Sdk\Client\SchemaClient;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Contract\ContentClientInterface;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\Contract\SchemaClientInterface;
use PhrameCms\Sdk\Http\HttpTransport;
use PhrameCms\Sdk\PhrameClient;

final readonly class AutowiredSdkConsumer
{
    public function __construct(
        public PhrameClientInterface $clientInterface,
        public PhrameClient $client,
        public ContentClientInterface $contentClientInterface,
        public ContentClient $contentClient,
        public ConfigClientInterface $configClientInterface,
        public ConfigClient $configClient,
        public SchemaClientInterface $schemaClientInterface,
        public SchemaClient $schemaClient,
        public ClientConfig $config,
        public HttpTransportInterface $transportInterface,
        public HttpTransport $transport,
    ) {}
}
