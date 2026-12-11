<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Symfony;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Tests\Support\CombinedPsr18Psr17Client;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use SplFileInfo;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PhrameCmsBundleTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        $filesystem = new Filesystem();
        foreach ($this->tempDirs as $dir) {
            $filesystem->remove($dir);
        }
        $this->tempDirs = [];
    }

    public function testBootsWithDefaultConfigurationAndAutowiresAllServices(): void
    {
        $kernel = $this->createKernel([
            'base_uri' => 'https://cms.example.test',
        ]);
        $kernel->boot();

        $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);
        self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);

        self::assertSame($consumer->client, $consumer->clientInterface);
        self::assertSame($consumer->contentClient, $consumer->contentClientInterface);
        self::assertSame($consumer->configClient, $consumer->configClientInterface);
        self::assertSame($consumer->schemaClient, $consumer->schemaClientInterface);
        self::assertSame($consumer->transport, $consumer->transportInterface);

        self::assertSame($consumer->config, $consumer->client->config());
        self::assertSame($consumer->transport, $consumer->client->transport());
        self::assertSame($consumer->contentClient, $consumer->client->content());
        self::assertSame($consumer->configClient, $consumer->client->configs());
        self::assertSame($consumer->schemaClient, $consumer->client->schemas());

        self::assertSame('https://cms.example.test', $consumer->config->baseUri);
        self::assertNull($consumer->config->token);
        self::assertSame(ClientConfig::DEFAULT_USER_AGENT, $consumer->config->userAgent);

        $kernel->shutdown();
    }

    public function testDefaultPsr18ClientWiresContainerHttpClientService(): void
    {
        $capturedRequest = null;

        $kernel = $this->createKernel(
            phrameCmsConfig: [
                'base_uri' => 'https://default-http.example.test',
            ],
            containerConfigurer: static function (ContainerBuilder $container): void {
                $container->register('app.mock_http_client', MockHttpClient::class)
                    ->setPublic(true);
                $container->setAlias('http_client', 'app.mock_http_client');
            },
        );
        $kernel->boot();

        $mockHttpClient = $kernel->getContainer()->get('app.mock_http_client');
        self::assertInstanceOf(MockHttpClient::class, $mockHttpClient);
        $mockHttpClient->setResponseFactory(
            static function (string $method, string $url) use (&$capturedRequest): MockResponse {
                $capturedRequest = $method . ' ' . $url;

                return new MockResponse(
                    json_encode(['data' => [], 'meta' => ['total' => 0, 'limit' => 25, 'offset' => 0]], JSON_THROW_ON_ERROR),
                    [
                        'http_code' => 200,
                        'response_headers' => ['content-type' => 'application/vnd.api+json'],
                    ],
                );
            },
        );

        $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);
        self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);

        $collection = $consumer->clientInterface->content()->list('node', 'article');
        self::assertSame([], $collection->items);
        self::assertSame('GET https://default-http.example.test/api/v1/content/node/article', $capturedRequest);

        $kernel->shutdown();
    }

    public function testCustomHttpClientServiceIdAndOptionsExecuteRealRequest(): void
    {
        $kernel = $this->createKernel(
            phrameCmsConfig: [
                'base_uri' => 'https://api.example.test/',
                'token' => 'demo-bearer-value',
                'user_agent' => 'custom-app/2.1',
                'http_client' => 'app.stub_psr18_client',
            ],
            containerConfigurer: static function (ContainerBuilder $container): void {
                $container->register('app.stub_psr18_client', StubPsr18Client::class)
                    ->setPublic(true);
            },
        );
        $kernel->boot();

        $stubHttpClient = $kernel->getContainer()->get('app.stub_psr18_client');
        self::assertInstanceOf(StubPsr18Client::class, $stubHttpClient);

        $stubHttpClient->queueJson(200, [
            'data' => [
                [
                    'type' => 'node--article',
                    'id' => 'art-1',
                    'attributes' => [
                        'title' => 'Booted via Symfony Bundle',
                        'state' => 'published',
                    ],
                ],
            ],
            'meta' => [
                'total' => 1,
                'limit' => 25,
                'offset' => 0,
            ],
            'links' => [
                'self' => '/api/v1/content/node/article',
            ],
        ]);

        $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);
        self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);

        $collection = $consumer->clientInterface->content()->list('node', 'article');

        self::assertCount(1, $collection->items);
        self::assertSame('art-1', $collection->items[0]->id);
        self::assertSame('Booted via Symfony Bundle', $collection->items[0]->string('title'));

        $request = $stubHttpClient->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://api.example.test/api/v1/content/node/article', (string) $request->getUri());
        self::assertSame('Bearer demo-bearer-value', $request->getHeaderLine('Authorization'));
        self::assertSame('custom-app/2.1', $request->getHeaderLine('User-Agent'));
        self::assertSame('application/vnd.api+json', $request->getHeaderLine('Accept'));

        $kernel->shutdown();
    }

    public function testBlankHttpClientFallsBackToDefaultPsr18Client(): void
    {
        foreach (['', '   '] as $blankClient) {
            $kernel = $this->createKernel([
                'base_uri' => 'https://cms.example.test',
                'http_client' => $blankClient,
            ]);
            $kernel->boot();

            $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);
            self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);
            self::assertSame('https://cms.example.test', $consumer->config->baseUri);

            $httpClientProp = new ReflectionProperty($consumer->transport, 'httpClient');
            self::assertInstanceOf(Psr18Client::class, $httpClientProp->getValue($consumer->transport));

            $kernel->shutdown();
        }
    }

    public function testCustomHttpClientWithContainerPsr17FactoriesWiresThemAndDropsPsr18Client(): void
    {
        $kernel = $this->createKernel(
            phrameCmsConfig: [
                'base_uri' => 'https://api.example.test',
                'http_client' => 'app.stub_psr18_client',
            ],
            containerConfigurer: static function (ContainerBuilder $container): void {
                $container->register('app.stub_psr18_client', StubPsr18Client::class)
                    ->setPublic(true);
                $container->register('app.psr17_factory', Psr17Factory::class)
                    ->setPublic(true);
                $container->setAlias(RequestFactoryInterface::class, 'app.psr17_factory');
                $container->setAlias(StreamFactoryInterface::class, 'app.psr17_factory');
                $container->addCompilerPass(new class implements CompilerPassInterface {
                    public function process(ContainerBuilder $container): void
                    {
                        $container->setParameter(
                            'test.has_psr18_client',
                            $container->hasDefinition('phrame_cms.psr18_client'),
                        );
                    }
                }, PassConfig::TYPE_BEFORE_REMOVING);
            },
        );
        $kernel->boot();

        self::assertFalse($kernel->getContainer()->getParameter('test.has_psr18_client'));

        $factory = $kernel->getContainer()->get('app.psr17_factory');
        $stubHttpClient = $kernel->getContainer()->get('app.stub_psr18_client');
        $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);

        self::assertInstanceOf(Psr17Factory::class, $factory);
        self::assertInstanceOf(StubPsr18Client::class, $stubHttpClient);
        self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);

        $requestFactoryProp = new ReflectionProperty($consumer->transport, 'requestFactory');
        $streamFactoryProp = new ReflectionProperty($consumer->transport, 'streamFactory');
        self::assertSame($factory, $requestFactoryProp->getValue($consumer->transport));
        self::assertSame($factory, $streamFactoryProp->getValue($consumer->transport));

        $stubHttpClient->queueJson(200, ['data' => [], 'meta' => ['total' => 0, 'limit' => 25, 'offset' => 0]]);
        $collection = $consumer->clientInterface->content()->list('node', 'article');
        self::assertSame([], $collection->items);

        $kernel->shutdown();
    }

    public function testCombinedCustomPsr18AndPsr17ClientWiresItselfAndDropsPsr18Client(): void
    {
        $kernel = $this->createKernel(
            phrameCmsConfig: [
                'base_uri' => 'https://combined.example.test',
                'http_client' => 'app.combined_client',
            ],
            containerConfigurer: static function (ContainerBuilder $container): void {
                $container->register('app.combined_client', CombinedPsr18Psr17Client::class)
                    ->setPublic(true);
                $container->addCompilerPass(new class implements CompilerPassInterface {
                    public function process(ContainerBuilder $container): void
                    {
                        $container->setParameter(
                            'test.has_psr18_client',
                            $container->hasDefinition('phrame_cms.psr18_client'),
                        );
                    }
                }, PassConfig::TYPE_BEFORE_REMOVING);
            },
        );
        $kernel->boot();

        self::assertFalse($kernel->getContainer()->getParameter('test.has_psr18_client'));

        $combined = $kernel->getContainer()->get('app.combined_client');
        $consumer = $kernel->getContainer()->get(AutowiredSdkConsumer::class);
        self::assertInstanceOf(CombinedPsr18Psr17Client::class, $combined);
        self::assertInstanceOf(AutowiredSdkConsumer::class, $consumer);

        $requestFactoryProp = new ReflectionProperty($consumer->transport, 'requestFactory');
        $streamFactoryProp = new ReflectionProperty($consumer->transport, 'streamFactory');
        self::assertSame($combined, $requestFactoryProp->getValue($consumer->transport));
        self::assertSame($combined, $streamFactoryProp->getValue($consumer->transport));

        $combined->stub->queueJson(200, ['data' => [], 'meta' => ['total' => 0, 'limit' => 25, 'offset' => 0]]);
        $collection = $consumer->clientInterface->content()->list('node', 'article');
        self::assertSame([], $collection->items);
        self::assertSame('https://combined.example.test/api/v1/content/node/article', (string) $combined->stub->lastRequest()->getUri());

        $kernel->shutdown();
    }

    public function testMissingBaseUriThrowsInvalidConfigurationException(): void
    {
        $kernel = $this->createKernel([]);

        $this->expectException(InvalidConfigurationException::class);

        $kernel->boot();
    }

    public function testEmptyBaseUriThrowsInvalidConfigurationException(): void
    {
        $kernel = $this->createKernel([
            'base_uri' => '',
        ]);

        $this->expectException(InvalidConfigurationException::class);

        $kernel->boot();
    }

    public function testEmptyUserAgentThrowsInvalidConfigurationException(): void
    {
        $kernel = $this->createKernel([
            'base_uri' => 'https://cms.example.test',
            'user_agent' => '',
        ]);

        $this->expectException(InvalidConfigurationException::class);

        $kernel->boot();
    }

    public function testCoreSdkFilesHaveZeroSymfonyReferences(): void
    {
        $rootDir = dirname(__DIR__, 2);
        $srcDir = $rootDir . '/src';
        $symfonyDir = $srcDir . '/Symfony';

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        $checkedFiles = 0;

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            if (str_starts_with($path, $symfonyDir . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Symfony\\',
                $contents,
                sprintf('Core SDK file "%s" must not reference Symfony classes.', $path),
            );
            $checkedFiles++;
        }

        self::assertGreaterThan(0, $checkedFiles);

        $composerJson = file_get_contents($rootDir . '/composer.json');
        self::assertIsString($composerJson);
        /** @var array{require: array<string, string>} $composerData */
        $composerData = json_decode($composerJson, true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($composerData['require']) as $package) {
            self::assertStringNotContainsString(
                'symfony/',
                $package,
                sprintf('Runtime require must not include Symfony package "%s".', $package),
            );
        }
    }

    /**
     * @param array<string, mixed>                        $phrameCmsConfig
     * @param ?\Closure(ContainerBuilder): void           $containerConfigurer
     */
    private function createKernel(array $phrameCmsConfig, ?\Closure $containerConfigurer = null): TestPhrameKernel
    {
        $tempDir = sys_get_temp_dir() . '/phrame-sdk-bundle-test-' . bin2hex(random_bytes(8));
        $this->tempDirs[] = $tempDir;

        return new TestPhrameKernel($tempDir, $phrameCmsConfig, $containerConfigurer);
    }
}
