<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Testing;

use InvalidArgumentException;
use PhrameCms\Sdk\ClientConfig;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Contract\PhrameClientInterface;
use PhrameCms\Sdk\Model\BundleSchema;
use PhrameCms\Sdk\Model\ResourceObject;

final class FakePhrameClient implements PhrameClientInterface
{
    public const string DEFAULT_BASE_URI = 'https://fake.phramecms.test';

    private readonly ClientConfig $config;

    private readonly HttpTransportInterface $transport;

    private readonly FakeContentClient $content;

    private readonly FakeConfigClient $configs;

    private readonly FakeSchemaClient $schemas;

    /** @var list<array<string, mixed>> */
    private array $recordedMutations = [];

    public function __construct(
        ?ClientConfig $config = null,
        ?HttpTransportInterface $transport = null,
    ) {
        $this->config = $config ?? new ClientConfig(self::DEFAULT_BASE_URI);
        $this->transport = $transport ?? new FakeHttpTransport();
        $recorder = $this->recordMutation(...);
        $this->content = new FakeContentClient($recorder);
        $this->configs = new FakeConfigClient($recorder);
        $this->schemas = new FakeSchemaClient();
    }

    public function withResource(
        ResourceObject $resource,
        ?string $entityType = null,
        ?string $bundle = null,
    ): self {
        if ($entityType === null || $bundle === null) {
            $parts = explode('--', $resource->type, 2);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new InvalidArgumentException(sprintf(
                    'Cannot infer entityType and bundle from resource type "%s"; expected "<entityType>--<bundle>".',
                    $resource->type,
                ));
            }

            $entityType ??= $parts[0];
            $bundle ??= $parts[1];
        }

        $this->content->seed($resource, $entityType, $bundle);

        return $this;
    }

    public function withResources(ResourceObject ...$resources): self
    {
        foreach ($resources as $resource) {
            $this->withResource($resource);
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function withConfig(string $name, array $data, ?string $hash = null): self
    {
        $this->configs->seed($name, $data, $hash);

        return $this;
    }

    public function withSchema(BundleSchema $schema): self
    {
        $this->schemas->seed($schema);

        return $this;
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function withOpenApi(array $spec): self
    {
        $this->schemas->seedOpenApi($spec);

        return $this;
    }

    public function content(): FakeContentClient
    {
        return $this->content;
    }

    public function configs(): FakeConfigClient
    {
        return $this->configs;
    }

    public function schemas(): FakeSchemaClient
    {
        return $this->schemas;
    }

    public function config(): ClientConfig
    {
        return $this->config;
    }

    public function transport(): HttpTransportInterface
    {
        return $this->transport;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recordedMutations(): array
    {
        return $this->recordedMutations;
    }

    public function clearRecordedMutations(): void
    {
        $this->recordedMutations = [];
    }

    /**
     * @param array<string, mixed> $mutation
     */
    private function recordMutation(array $mutation): void
    {
        $this->recordedMutations[] = $mutation;
    }
}
