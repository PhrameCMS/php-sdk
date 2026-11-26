<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use PhrameCms\Sdk\Exception\ApiException;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\ConfigDiff;
use PhrameCms\Sdk\Model\ConfigDocument;
use PhrameCms\Sdk\Model\ConfigMutationResult;
use PhrameCms\Sdk\Model\ConfigSummary;

interface ConfigClientInterface
{
    /**
     * @return list<ConfigSummary>
     *
     * @throws TransportException
     * @throws ApiException
     */
    public function list(?string $prefix = null): array;

    /**
     * @throws TransportException
     * @throws ApiException
     */
    public function get(string $name): ConfigDocument;

    /**
     * @param array<string, mixed> $data
     *
     * @throws TransportException
     * @throws ApiException
     */
    public function set(
        string $name,
        array $data,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult;

    /**
     * @throws TransportException
     * @throws ApiException
     */
    public function delete(
        string $name,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult;

    /**
     * @throws TransportException
     * @throws ApiException
     */
    public function diff(
        ?string $prefix = null,
        ?string $snapshotId = null,
        ?string $directory = null,
    ): ConfigDiff;
}
