<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Client;

use InvalidArgumentException;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\ConfigDiff;
use PhrameCms\Sdk\Model\ConfigDocument;
use PhrameCms\Sdk\Model\ConfigMutationResult;
use PhrameCms\Sdk\Model\ConfigSummary;

final readonly class ConfigClient implements ConfigClientInterface
{
    public function __construct(
        private HttpTransportInterface $transport,
    ) {}

    public function list(?string $prefix = null): array
    {
        $query = $prefix !== null ? ['prefix' => $prefix] : [];
        $response = $this->transport->request('GET', '/api/v1/config', query: $query);

        $items = $response->body['data'] ?? null;
        if (!is_array($items)) {
            throw new TransportException('Configuration list response is missing a valid "data" array.');
        }

        $summaries = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new TransportException('Configuration list entry must be a JSON object.');
            }

            $summaries[] = ConfigSummary::fromResource($item);
        }

        return $summaries;
    }

    public function get(string $name): ConfigDocument
    {
        $response = $this->transport->request('GET', '/api/v1/config/' . self::encodeSegment($name, 'name'));

        return ConfigDocument::fromResponse($response);
    }

    public function set(
        string $name,
        array $data,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult {
        $encodedName = self::encodeSegment($name, 'name');
        $query = $dryRun ? ['dry_run' => 'true'] : [];

        $body = [
            'data' => [
                'type' => 'config',
                'id' => $name,
                'attributes' => $data,
            ],
        ];

        if ($reason !== null) {
            $body['meta'] = ['reason' => $reason];
        }

        $response = $this->transport->request(
            method: 'PUT',
            path: '/api/v1/config/' . $encodedName,
            query: $query,
            body: $body,
            idempotencyKey: $idempotencyKey,
        );

        return ConfigMutationResult::fromResponse($response, $name);
    }

    public function delete(
        string $name,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult {
        $encodedName = self::encodeSegment($name, 'name');
        $query = [];

        if ($dryRun) {
            $query['dry_run'] = 'true';
        }

        if ($reason !== null) {
            $query['reason'] = $reason;
        }

        $response = $this->transport->request(
            method: 'DELETE',
            path: '/api/v1/config/' . $encodedName,
            query: $query,
            idempotencyKey: $idempotencyKey,
        );

        return ConfigMutationResult::fromResponse($response, $name);
    }

    public function diff(
        ?string $prefix = null,
        ?string $snapshotId = null,
        ?string $directory = null,
    ): ConfigDiff {
        $query = [];

        if ($prefix !== null) {
            $query['prefix'] = $prefix;
        }

        if ($snapshotId !== null) {
            $query['snapshot_id'] = $snapshotId;
        }

        if ($directory !== null) {
            $query['directory'] = $directory;
        }

        $response = $this->transport->request('GET', '/api/v1/config/diff', query: $query);

        return ConfigDiff::fromResponse($response);
    }

    private static function encodeSegment(string $value, string $parameter): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Parameter "%s" must not be empty.', $parameter));
        }

        return rawurlencode($value);
    }
}
