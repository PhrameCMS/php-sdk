<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Symfony;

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
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class PhrameCmsBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('base_uri')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('token')
                    ->defaultNull()
                ->end()
                ->scalarNode('http_client')
                    ->defaultNull()
                ->end()
                ->scalarNode('user_agent')
                    ->defaultValue(ClientConfig::DEFAULT_USER_AGENT)
                    ->cannotBeEmpty()
                ->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $httpClientId = is_string($config['http_client'])
            ? $config['http_client']
            : 'phrame_cms.psr18_client';

        $services = $container->services();

        $services->set('phrame_cms.config', ClientConfig::class)
            ->args([
                $config['base_uri'],
                $config['token'],
                $config['user_agent'],
            ]);
        $services->alias(ClientConfig::class, 'phrame_cms.config');

        $services->set('phrame_cms.psr18_client', Psr18Client::class)
            ->args([
                service('http_client')->nullOnInvalid(),
            ]);

        $services->set('phrame_cms.transport', HttpTransport::class)
            ->args([
                service('phrame_cms.config'),
                service($httpClientId),
                service('phrame_cms.psr18_client'),
                service('phrame_cms.psr18_client'),
            ]);
        $services->alias(HttpTransport::class, 'phrame_cms.transport');
        $services->alias(HttpTransportInterface::class, 'phrame_cms.transport');

        $services->set('phrame_cms.content_client', ContentClient::class)
            ->args([
                service('phrame_cms.transport'),
            ]);
        $services->alias(ContentClient::class, 'phrame_cms.content_client');
        $services->alias(ContentClientInterface::class, 'phrame_cms.content_client');

        $services->set('phrame_cms.config_client', ConfigClient::class)
            ->args([
                service('phrame_cms.transport'),
            ]);
        $services->alias(ConfigClient::class, 'phrame_cms.config_client');
        $services->alias(ConfigClientInterface::class, 'phrame_cms.config_client');

        $services->set('phrame_cms.schema_client', SchemaClient::class)
            ->args([
                service('phrame_cms.transport'),
            ]);
        $services->alias(SchemaClient::class, 'phrame_cms.schema_client');
        $services->alias(SchemaClientInterface::class, 'phrame_cms.schema_client');

        $services->set('phrame_cms.client', PhrameClient::class)
            ->args([
                service('phrame_cms.config'),
                service('phrame_cms.transport'),
                service('phrame_cms.config_client'),
                service('phrame_cms.schema_client'),
                service('phrame_cms.content_client'),
            ]);
        $services->alias(PhrameClient::class, 'phrame_cms.client');
        $services->alias(PhrameClientInterface::class, 'phrame_cms.client');
    }
}
