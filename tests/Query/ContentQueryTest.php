<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Query;

use InvalidArgumentException;
use PhrameCms\Sdk\Query\ContentQuery;
use PHPUnit\Framework\TestCase;

final class ContentQueryTest extends TestCase
{
    public function testEmptyQueryProducesEmptyParamsAndDefaultGetters(): void
    {
        $query = ContentQuery::create();

        self::assertSame([], $query->getFilters());
        self::assertSame([], $query->getSort());
        self::assertNull($query->getLimit());
        self::assertNull($query->getOffset());
        self::assertSame([], $query->getSparseFields());
        self::assertSame([], $query->getInclude());
        self::assertSame([], $query->toQueryParams());
    }

    public function testFluentBuilderIsImmutableAndSerializesAllParameters(): void
    {
        $base = ContentQuery::create();

        $query = $base
            ->filter(' state ', 'published')
            ->filter('featured', true)
            ->filter('archived', false)
            ->filter('views', 100)
            ->filter('score', 4.5)
            ->filters([
                'title' => ['contains' => 'Guide'],
                'category' => 'news',
            ])
            ->sort('created_at', descending: true)
            ->sort('-updated_at')
            ->sort('+title')
            ->sort('slug')
            ->limit(25)
            ->offset(50)
            ->sparseFields(' node--article ', [' title ', 'slug', 'title'])
            ->sparseFields('profile--author', ['display_name'])
            ->include(' author ', 'tags', 'author');

        // Base instance remains unmodified
        self::assertSame([], $base->toQueryParams());

        self::assertSame([
            'state' => 'published',
            'featured' => true,
            'archived' => false,
            'views' => 100,
            'score' => 4.5,
            'title' => ['contains' => 'Guide'],
            'category' => 'news',
        ], $query->getFilters());
        self::assertSame(['-created_at', '-updated_at', 'title', 'slug'], $query->getSort());
        self::assertSame(25, $query->getLimit());
        self::assertSame(50, $query->getOffset());
        self::assertSame([
            'node--article' => ['title', 'slug'],
            'profile--author' => ['display_name'],
        ], $query->getSparseFields());
        self::assertSame(['author', 'tags'], $query->getInclude());

        self::assertSame([
            'filter' => [
                'state' => 'published',
                'featured' => 'true',
                'archived' => 'false',
                'views' => 100,
                'score' => 4.5,
                'title' => ['contains' => 'Guide'],
                'category' => 'news',
            ],
            'sort' => '-created_at,-updated_at,title,slug',
            'page' => [
                'limit' => 25,
                'offset' => 50,
            ],
            'fields' => [
                'node--article' => 'title,slug',
                'profile--author' => 'display_name',
            ],
            'include' => 'author,tags',
        ], $query->toQueryParams());
    }

    public function testNormalizesNestedBooleansInFilterMaps(): void
    {
        $query = ContentQuery::create()
            ->filter('featured', ['eq' => true])
            ->filter('archived', ['neq' => false])
            ->filter('flags', ['in' => [true, false, 'custom']]);

        self::assertSame([
            'featured' => ['eq' => true],
            'archived' => ['neq' => false],
            'flags' => ['in' => [true, false, 'custom']],
        ], $query->getFilters());

        self::assertSame([
            'filter' => [
                'featured' => ['eq' => 'true'],
                'archived' => ['neq' => 'false'],
                'flags' => ['in' => ['true', 'false', 'custom']],
            ],
        ], $query->toQueryParams());
    }

    public function testLimitAndOffsetCanBeSetIndependently(): void
    {
        $limitOnly = ContentQuery::create()->limit(1);
        self::assertSame(['page' => ['limit' => 1]], $limitOnly->toQueryParams());

        $offsetOnly = ContentQuery::create()->offset(0);
        self::assertSame(['page' => ['offset' => 0]], $offsetOnly->toQueryParams());
    }

    public function testSortHandlesPrefixedFieldWithDescendingTrueWithoutDoubleDash(): void
    {
        $query = ContentQuery::create()
            ->sort('-created_at', descending: true)
            ->sort('+title', descending: true);

        self::assertSame(['-created_at', '-title'], $query->getSort());
        self::assertSame(['sort' => '-created_at,-title'], $query->toQueryParams());
    }

    public function testFilterRejectsEmptyField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Filter field must not be empty.');

        ContentQuery::create()->filter('   ', 'published');
    }

    public function testSortRejectsEmptyField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sort field must not be empty.');

        ContentQuery::create()->sort(' - ');
    }

    public function testLimitRejectsZero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Limit must be at least 1, got 0.');

        ContentQuery::create()->limit(0);
    }

    public function testOffsetRejectsNegativeValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Offset must be non-negative, got -1.');

        ContentQuery::create()->offset(-1);
    }

    public function testSparseFieldsRejectsEmptyResourceType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sparse fieldset resource type must not be empty.');

        ContentQuery::create()->sparseFields(' ', ['title']);
    }

    public function testSparseFieldsRejectsEmptyFieldList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sparse fieldset must contain at least one field.');

        ContentQuery::create()->sparseFields('node--article', []);
    }

    public function testSparseFieldsRejectsBlankFieldName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sparse fieldset field names must not be empty.');

        ContentQuery::create()->sparseFields('node--article', ['title', '  ']);
    }

    public function testIncludeRejectsBlankRelationshipName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Included relationship name must not be empty.');

        ContentQuery::create()->include('author', ' ');
    }
}
