<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Client;

use InvalidArgumentException;
use PhrameCms\Sdk\Contract\HttpTransportInterface;
use PhrameCms\Sdk\Contract\SchemaClientInterface;
use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Http\ResponseData;
use PhrameCms\Sdk\Model\BundleSchema;

final readonly class SchemaClient implements SchemaClientInterface
{
    public function __construct(
        private HttpTransportInterface $transport,
    ) {}

    public function index(): array
    {
        $response = $this->transport->request('GET', '/api/v1/schema');

        return self::parseCollection($response);
    }

    public function entityType(string $entityType): array
    {
        $response = $this->transport->request(
            'GET',
            '/api/v1/schema/entities/' . self::encodeSegment($entityType, 'entityType'),
        );

        return self::parseCollection($response);
    }

    public function bundle(string $entityType, string $bundle): BundleSchema
    {
        $path = sprintf(
            '/api/v1/schema/entities/%s/%s',
            self::encodeSegment($entityType, 'entityType'),
            self::encodeSegment($bundle, 'bundle'),
        );

        $response = $this->transport->request('GET', $path);

        return BundleSchema::fromResponse($response);
    }

    public function openApi(): array
    {
        $response = $this->transport->request(
            method: 'GET',
            path: '/api/v1/openapi.json',
            accept: HttpTransportInterface::JSON_MEDIA_TYPE,
        );

        return $response->body;
    }

    /**
     * @return list<BundleSchema>
     */
    private static function parseCollection(ResponseData $response): array
    {
        $items = $response->body['data'] ?? null;
        if (!is_array($items)) {
            throw new TransportException('Schema collection response is missing a valid "data" array.');
        }

        $links = is_array($response->body['links'] ?? null)
            ? self::normalizeMap($response->body['links'])
            : [];

        $schemas = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new TransportException('Schema collection entry must be a JSON object.');
            }

            $schemas[] = BundleSchema::fromResource(
                resource: $item,
                links: $links,
                correlationId: $response->correlationId,
            );
        }

        return $schemas;
    }

    private static function encodeSegment(string $value, string $parameter): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Parameter "%s" must not be empty.', $parameter));
        }

        return rawurlencode($value);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalizeMap(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
