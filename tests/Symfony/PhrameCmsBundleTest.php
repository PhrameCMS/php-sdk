<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Symfony;

use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Tests\Support\StubPsr18Client;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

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
