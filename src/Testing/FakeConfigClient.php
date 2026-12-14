<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Testing;

use Closure;
use PhrameCms\Sdk\Client\PathSegment;
use PhrameCms\Sdk\Contract\ConfigClientInterface;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Model\ConfigChange;
use PhrameCms\Sdk\Model\ConfigDiff;
use PhrameCms\Sdk\Model\ConfigDocument;
use PhrameCms\Sdk\Model\ConfigMutationResult;
use PhrameCms\Sdk\Model\ConfigSummary;
use PhrameCms\Sdk\Problem\ProblemDetails;

final class FakeConfigClient implements ConfigClientInterface
{
    /** @var array<string, ConfigDocument> */
    private array $configs = [];

    /** @var array<string, array<string, mixed>> */
    private array $baseline = [];

    private int $snapshotSequence = 0;

    /**
     * @param ?(Closure(array<string, mixed>): void) $mutationRecorder
     */
    public function __construct(
        private readonly ?Closure $mutationRecorder = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function seed(string $name, array $data, ?string $hash = null): void
    {
        $resolvedHash = $hash ?? self::computeHash($data);
        $this->configs[$name] = new ConfigDocument(
            name: $name,
            data: $data,
            hash: $resolvedHash,
        );
        $this->baseline[$name] = $data;
    }

    /**
     * @return list<ConfigSummary>
     */
    public function list(?string $prefix = null): array
    {
        $names = array_keys($this->configs);
        sort($names);

        $summaries = [];
        foreach ($names as $name) {
            if ($prefix !== null && !str_starts_with($name, $prefix)) {
                continue;
            }

            $doc = $this->configs[$name];
            $summaries[] = new ConfigSummary(
                name: $doc->name,
                type: 'config',
                attributes: $doc->data,
                meta: $doc->hash !== null ? ['hash' => $doc->hash] : [],
            );
        }

        return $summaries;
    }

    public function get(string $name): ConfigDocument
    {
        PathSegment::validate($name, 'Parameter "name"');
        if (!isset($this->configs[$name])) {
            throw self::notFound($name);
        }

        return $this->configs[$name];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function set(
        string $name,
        array $data,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult {
        PathSegment::validate($name, 'Parameter "name"');
        $existing = $this->configs[$name] ?? null;
        $changed = $existing === null || $existing->data !== $data;

        if ($existing === null) {
            $diff = new ConfigDiff(
                empty: false,
                created: [new ConfigChange(name: $name, before: null, after: $data)],
            );
        } elseif ($changed) {
            $diff = new ConfigDiff(
                empty: false,
                updated: [new ConfigChange(name: $name, before: $existing->data, after: $data)],
            );
        } else {
            $diff = new ConfigDiff(empty: true);
        }

        if (!$dryRun) {
            $this->configs[$name] = new ConfigDocument(
                name: $name,
                data: $data,
                hash: self::computeHash($data),
            );
            $this->recordMutation([
                'operation' => 'config.set',
                'name' => $name,
                'data' => $data,
                'reason' => $reason,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        $snapshotId = (!$dryRun && $changed) ? sprintf('snap-%d', ++$this->snapshotSequence) : null;

        return new ConfigMutationResult(
            name: $name,
            changed: $changed,
            deleted: false,
            dryRun: $dryRun,
            snapshotId: $snapshotId,
            diff: $diff,
            data: $data,
            meta: [
                'dry_run' => $dryRun,
                'changed' => $changed,
                'deleted' => false,
                'snapshot_id' => $snapshotId,
            ],
        );
    }

    public function delete(
        string $name,
        ?string $reason = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): ConfigMutationResult {
        PathSegment::validate($name, 'Parameter "name"');
        if (!isset($this->configs[$name])) {
            throw self::notFound($name);
        }

        $existing = $this->configs[$name];
        $diff = new ConfigDiff(
            empty: false,
            deleted: [new ConfigChange(name: $name, before: $existing->data, after: null)],
        );

        if (!$dryRun) {
            unset($this->configs[$name]);
            $this->recordMutation([
                'operation' => 'config.delete',
                'name' => $name,
                'reason' => $reason,
                'idempotencyKey' => $idempotencyKey,
            ]);
        }

        $deleted = !$dryRun;
        $snapshotId = $deleted ? sprintf('snap-%d', ++$this->snapshotSequence) : null;

        return new ConfigMutationResult(
            name: $name,
            changed: $deleted,
            deleted: $deleted,
            dryRun: $dryRun,
            snapshotId: $snapshotId,
            diff: $diff,
            data: null,
            meta: [
                'name' => $name,
                'dry_run' => $dryRun,
                'changed' => $deleted,
                'deleted' => $deleted,
                'snapshot_id' => $snapshotId,
            ],
        );
    }

    public function diff(
        ?string $prefix = null,
        ?string $snapshotId = null,
    ): ConfigDiff {
        $allNames = array_values(array_unique([
            ...array_keys($this->baseline),
            ...array_keys($this->configs),
        ]));
        sort($allNames);

        $created = [];
        $updated = [];
        $deleted = [];

        foreach ($allNames as $name) {
            if ($prefix !== null && !str_starts_with($name, $prefix)) {
                continue;
            }

            $inBaseline = array_key_exists($name, $this->baseline);
            $inCurrent = isset($this->configs[$name]);

            if (!$inBaseline && $inCurrent) {
                $created[] = new ConfigChange(name: $name, before: null, after: $this->configs[$name]->data);
            } elseif ($inBaseline && !$inCurrent) {
                $deleted[] = new ConfigChange(name: $name, before: $this->baseline[$name], after: null);
            } elseif ($inBaseline && $inCurrent && $this->configs[$name]->data !== $this->baseline[$name]) {
                $updated[] = new ConfigChange(
                    name: $name,
                    before: $this->baseline[$name],
                    after: $this->configs[$name]->data,
                );
            }
        }

        $empty = $created === [] && $updated === [] && $deleted === [];

        return new ConfigDiff(
            empty: $empty,
            created: $created,
            updated: $updated,
            deleted: $deleted,
        );
    }

    /**
     * @param array<string, mixed> $mutation
     */
    private function recordMutation(array $mutation): void
    {
        if ($this->mutationRecorder !== null) {
            ($this->mutationRecorder)($mutation);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function computeHash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function notFound(string $name): NotFoundException
    {
        return new NotFoundException(
            ProblemDetails::fallback(
                status: 404,
                detail: sprintf('Configuration "%s" not found.', $name),
            ),
            404,
        );
    }
}
