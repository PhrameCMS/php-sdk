<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Symfony;

use Closure;
use PhrameCms\Sdk\Symfony\PhrameCmsBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

final class TestPhrameKernel extends Kernel
{
    /**
     * @param array<string, mixed>              $phrameCmsConfig
     * @param ?Closure(ContainerBuilder): void  $containerConfigurer
     */
    public function __construct(
        private readonly string $cacheBaseDir,
        private readonly array $phrameCmsConfig,
        private readonly ?Closure $containerConfigurer = null,
    ) {
        parent::__construct('test', true);
    }

    /**
     * @return iterable<int, BundleInterface>
     */
    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new PhrameCmsBundle(),
        ];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test-secret',
                'http_method_override' => false,
                'handle_all_throwables' => true,
            ]);

            $container->loadFromExtension('phrame_cms', $this->phrameCmsConfig);

            $container->register(AutowiredSdkConsumer::class, AutowiredSdkConsumer::class)
                ->setAutowired(true)
                ->setPublic(true);

            if ($this->containerConfigurer !== null) {
                ($this->containerConfigurer)($container);
            }
        });
    }

    public function getCacheDir(): string
    {
        return $this->cacheBaseDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->cacheBaseDir . '/log';
    }
}
