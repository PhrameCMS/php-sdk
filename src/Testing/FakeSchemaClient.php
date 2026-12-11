<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Testing;

use PhrameCms\Sdk\Client\PathSegment;
use PhrameCms\Sdk\Contract\SchemaClientInterface;
use PhrameCms\Sdk\Exception\NotFoundException;
use PhrameCms\Sdk\Model\BundleSchema;
use PhrameCms\Sdk\Problem\ProblemDetails;

final class FakeSchemaClient implements SchemaClientInterface
{
    /** @var array<string, BundleSchema> */
    private array $schemas = [];

    /** @var array<string, mixed> */
    private array $openApiSpec = [
        'openapi' => '3.1.0',
        'info' => [
            'title' => 'PhrameCMS Fake API',
            'version' => '1.0.0',
        ],
        'paths' => [],
    ];

    public function seed(BundleSchema $schema): void
    {
        $key = self::schemaKey($schema->entityType, $schema->bundle);
        $this->schemas[$key] = $schema;
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function seedOpenApi(array $spec): void
    {
        $this->openApiSpec = $spec;
    }

    /**
     * @return list<BundleSchema>
     */
    public function index(): array
    {
        return array_values($this->schemas);
    }

    /**
     * @return list<BundleSchema>
     */
    public function entityType(string $entityType): array
    {
        PathSegment::validate($entityType, 'Parameter "entityType"');

        return array_values(array_filter(
            $this->schemas,
            static fn(BundleSchema $schema): bool => $schema->entityType === $entityType,
        ));
    }

    public function bundle(string $entityType, string $bundle): BundleSchema
    {
        PathSegment::validate($entityType, 'Parameter "entityType"');
        PathSegment::validate($bundle, 'Parameter "bundle"');

        $key = self::schemaKey($entityType, $bundle);
        if (!isset($this->schemas[$key])) {
            throw new NotFoundException(
                ProblemDetails::fallback(
                    status: 404,
                    detail: sprintf('Schema for "%s--%s" not found.', $entityType, $bundle),
                ),
                404,
            );
        }

        return $this->schemas[$key];
    }

    /**
     * @return array<string, mixed>
     */
    public function openApi(): array
    {
        return $this->openApiSpec;
    }

    private static function schemaKey(string $entityType, string $bundle): string
    {
        return sprintf('%s--%s', $entityType, $bundle);
    }
}
