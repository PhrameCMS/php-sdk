<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Model;

final readonly class PageMeta
{
    private const array RESERVED_KEYS = ['total', 'limit', 'offset'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public int $total,
        public int $limit,
        public int $offset,
        public array $extra = [],
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $total = isset($data['total']) && is_int($data['total']) ? $data['total'] : 0;
        $limit = isset($data['limit']) && is_int($data['limit']) ? $data['limit'] : 0;
        $offset = isset($data['offset']) && is_int($data['offset']) ? $data['offset'] : 0;

        $extra = [];
        foreach ($data as $key => $value) {
            if (in_array($key, self::RESERVED_KEYS, true)) {
                continue;
            }

            $extra[$key] = $value;
        }

        return new self(
            total: $total,
            limit: $limit,
            offset: $offset,
            extra: $extra,
        );
    }
}
