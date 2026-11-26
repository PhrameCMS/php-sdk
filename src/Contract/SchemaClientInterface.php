<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\BundleSchema;

interface SchemaClientInterface
{
    /**
     * @return list<BundleSchema>
     *
     * @throws TransportException
     * @throws ApiException
     */
    public function index(): array;

    /**
     * @return list<BundleSchema>
     *
     * @throws TransportException
     * @throws ApiException
     */
    public function entityType(string $entityType): array;

    /**
     * @throws TransportException
     * @throws ApiException
     */
    public function bundle(string $entityType, string $bundle): BundleSchema;

    /**
     * @return array<string, mixed>
     *
     * @throws TransportException
     * @throws ApiException
     */
    public function openApi(): array;
}
