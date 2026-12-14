<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Model;

use PhrameCms\Sdk\Exception\TransportException;
use PhrameCms\Sdk\Model\MutationResult;
use PhrameCms\Sdk\Model\PageLinks;
use PhrameCms\Sdk\Model\PageMeta;
use PhrameCms\Sdk\Model\ResourceCollection;
use PhrameCms\Sdk\Model\ResourceDocument;
use PhrameCms\Sdk\Model\ResourceObject;
use PhrameCms\Sdk\Model\RevisionRecord;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class ResourceObjectTest extends TestCase
{
    public function testResourceObjectFromArrayAndTypedGetters(): void
    {
        $resource = ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_1',
            'attributes' => [
                'title' => 'Hello World',
                'subtitle' => null,
                'views' => 42,
                'featured' => true,
                'tags' => ['php', 'cms'],
                'state' => 'published',
                'created_at' => '2026-01-10T12:00:00+00:00',
                'updated_at' => '2026-01-11T15:30:00+00:00',
                'created_by' => 'usr_author',
                'updated_by' => 'usr_editor',
            ],
            'relationships' => [
                'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_1']],
            ],
            'meta' => [
                'revision_id' => 'rev_1',
                'display_label' => 'Hello World',
            ],
        ]);

        self::assertSame('node--article', $resource->type);
        self::assertSame('art_1', $resource->id);
        self::assertTrue($resource->hasAttribute('title'));
        self::assertTrue($resource->hasAttribute('subtitle'));
        self::assertFalse($resource->hasAttribute('missing'));
        self::assertSame('Hello World', $resource->string('title'));
        self::assertSame('Hello World', $resource->nullableString('title'));
        self::assertNull($resource->nullableString('subtitle'));
        self::assertNull($resource->nullableString('missing'));
        self::assertSame(42, $resource->int('views'));
        self::assertTrue($resource->bool('featured'));
        self::assertSame(['php', 'cms'], $resource->array('tags'));
        self::assertSame('published', $resource->state());
        self::assertSame('2026-01-10T12:00:00+00:00', $resource->createdAt());
        self::assertSame('2026-01-11T15:30:00+00:00', $resource->updatedAt());
        self::assertSame('usr_author', $resource->createdBy());
        self::assertSame('usr_editor', $resource->updatedBy());
        self::assertSame('rev_1', $resource->revisionId());
        self::assertSame('Hello World', $resource->displayLabel());
        self::assertSame(['author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_1']]], $resource->relationships);
        self::assertSame(['revision_id' => 'rev_1', 'display_label' => 'Hello World'], $resource->meta);
    }

    public function testResourceObjectDefaultsOptionalMembersToEmptyArrays(): void
    {
        $resource = ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_minimal',
        ]);

        self::assertSame([], $resource->attributes);
        self::assertSame([], $resource->relationships);
        self::assertSame([], $resource->meta);
        self::assertNull($resource->state());
        self::assertNull($resource->createdAt());
        self::assertNull($resource->updatedAt());
        self::assertNull($resource->createdBy());
        self::assertNull($resource->updatedBy());
        self::assertNull($resource->revisionId());
        self::assertNull($resource->displayLabel());

        $nullMeta = ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_null_meta',
            'meta' => [
                'revision_id' => null,
                'display_label' => null,
            ],
        ]);
        self::assertNull($nullMeta->revisionId());
        self::assertNull($nullMeta->displayLabel());
    }

    public function testResourceObjectRejectsMissingType(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('non-empty string "type"');

        ResourceObject::fromArray(['type' => ' ', 'id' => 'art_1']);
    }

    public function testResourceObjectRejectsMissingId(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('non-empty string "id"');

        ResourceObject::fromArray(['type' => 'node--article', 'id' => '   ']);
    }

    public function testResourceObjectRejectsInvalidAttributesMember(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('member "attributes" must be an object');

        ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_1',
            'attributes' => 'invalid',
        ]);
    }

    public function testTypedGettersThrowOnMissingOrWrongType(): void
    {
        $resource = ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_1',
            'attributes' => [
                'str' => 123,
                'num' => '123',
                'flag' => 1,
                'list' => 'not-array',
            ],
        ]);

        try {
            $resource->string('missing');
            self::fail('Expected UnexpectedValueException for missing attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "missing" is missing.', $e->getMessage());
        }

        try {
            $resource->string('str');
            self::fail('Expected UnexpectedValueException for non-string attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "str" must be a string, got int.', $e->getMessage());
        }

        try {
            $resource->nullableString('str');
            self::fail('Expected UnexpectedValueException for non-string nullableString attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "str" must be a string or null, got int.', $e->getMessage());
        }

        try {
            $resource->int('num');
            self::fail('Expected UnexpectedValueException for non-int attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "num" must be an int, got string.', $e->getMessage());
        }

        try {
            $resource->bool('flag');
            self::fail('Expected UnexpectedValueException for non-bool attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "flag" must be a bool, got int.', $e->getMessage());
        }

        try {
            $resource->array('list');
            self::fail('Expected UnexpectedValueException for non-array attribute.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Attribute "list" must be an array, got string.', $e->getMessage());
        }

        $badMeta = ResourceObject::fromArray([
            'type' => 'node--article',
            'id' => 'art_bad_meta',
            'meta' => [
                'revision_id' => 123,
                'display_label' => ['invalid'],
            ],
        ]);

        try {
            $badMeta->revisionId();
            self::fail('Expected UnexpectedValueException for non-string meta revision_id.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Meta "revision_id" must be a string or null, got int.', $e->getMessage());
        }

        try {
            $badMeta->displayLabel();
            self::fail('Expected UnexpectedValueException for non-string meta display_label.');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('Meta "display_label" must be a string or null, got array.', $e->getMessage());
        }
    }

    public function testResourceCollectionDeserializesMetaLinksAndFindsIncluded(): void
    {
        $collection = ResourceCollection::fromDocument([
            'data' => [
                [
                    'type' => 'node--article',
                    'id' => 'art_1',
                    'attributes' => ['title' => 'First'],
                ],
            ],
            'included' => [
                [
                    'type' => 'profile--author',
                    'id' => 'auth_alice',
                    'attributes' => ['display_name' => 'Alice'],
                ],
                [
                    'type' => 'taxonomy--tag',
                    'id' => 'tag_php',
                    'attributes' => ['label' => 'PHP'],
                ],
            ],
            'meta' => [
                'total' => 10,
                'limit' => 2,
                'offset' => 4,
                'cursor' => 'abc',
            ],
            'links' => [
                'self' => '/api/v1/content/node/article?page[limit]=2&page[offset]=4',
                'first' => '/api/v1/content/node/article?page[limit]=2&page[offset]=0',
                'prev' => '/api/v1/content/node/article?page[limit]=2&page[offset]=2',
                'next' => '/api/v1/content/node/article?page[limit]=2&page[offset]=6',
                'last' => '/api/v1/content/node/article?page[limit]=2&page[offset]=8',
            ],
        ]);

        self::assertCount(1, $collection->items);
        self::assertSame('art_1', $collection->items[0]->id);
        self::assertCount(2, $collection->included);

        $author = $collection->findIncluded('profile--author', 'auth_alice');
        self::assertNotNull($author);
        self::assertSame('Alice', $author->string('display_name'));

        $tag = $collection->findIncluded('taxonomy--tag', 'tag_php');
        self::assertNotNull($tag);
        self::assertSame('PHP', $tag->string('label'));

        self::assertNull($collection->findIncluded('profile--author', 'auth_bob'));
        self::assertNull($collection->findIncluded('taxonomy--tag', 'auth_alice'));

        self::assertSame(10, $collection->meta->total);
        self::assertSame(2, $collection->meta->limit);
        self::assertSame(4, $collection->meta->offset);
        self::assertSame(['cursor' => 'abc'], $collection->meta->extra);

        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=4', $collection->links->self);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=0', $collection->links->first);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=2', $collection->links->prev);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=6', $collection->links->next);
        self::assertSame('/api/v1/content/node/article?page[limit]=2&page[offset]=8', $collection->links->last);
    }

    public function testResourceCollectionRejectsMalformedPayloads(): void
    {
        try {
            ResourceCollection::fromDocument(['data' => ['type' => 'node--article', 'id' => '1']]);
            self::fail('Expected TransportException for non-list data.');
        } catch (TransportException $e) {
            self::assertStringContainsString('list "data"', $e->getMessage());
        }

        try {
            ResourceCollection::fromDocument(['data' => ['not-an-object']]);
            self::fail('Expected TransportException for scalar data item.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"data" items must be objects', $e->getMessage());
        }

        try {
            ResourceCollection::fromDocument(['data' => [], 'included' => 'bad']);
            self::fail('Expected TransportException for non-list included.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"included" member must be a list', $e->getMessage());
        }

        try {
            ResourceCollection::fromDocument(['data' => [], 'included' => [123]]);
            self::fail('Expected TransportException for non-object included item.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"included" items must be objects', $e->getMessage());
        }
    }

    public function testPageMetaAndPageLinksHandleMissingAndInvalidFields(): void
    {
        $meta = PageMeta::fromArray(['total' => '5', 'extraKey' => 'value']);
        self::assertSame(0, $meta->total);
        self::assertSame(0, $meta->limit);
        self::assertSame(0, $meta->offset);
        self::assertSame(['extraKey' => 'value'], $meta->extra);

        $links = PageLinks::fromArray(['self' => '', 'next' => 123, 'first' => '/first']);
        self::assertNull($links->self);
        self::assertSame('/first', $links->first);
        self::assertNull($links->prev);
        self::assertNull($links->next);
        self::assertNull($links->last);
    }

    public function testRevisionRecordFromArrayAndTypeValidation(): void
    {
        $revision = RevisionRecord::fromArray([
            'type' => 'entity-revision',
            'id' => 'rev_10',
            'attributes' => [
                'entity_id' => 'art_1',
                'entity_type' => 'node',
                'bundle' => 'article',
                'state' => 'published',
                'fields' => ['title' => 'Published Title'],
                'log_message' => 'Published article',
                'actor_id' => 'user_1',
                'actor_type' => 'user',
                'created_at' => '2026-02-01T10:00:00+00:00',
            ],
        ]);

        self::assertSame('rev_10', $revision->revisionId);
        self::assertSame('art_1', $revision->entityId);
        self::assertSame('node', $revision->entityType);
        self::assertSame('article', $revision->bundle);
        self::assertSame('published', $revision->state);
        self::assertSame(['title' => 'Published Title'], $revision->fields);
        self::assertSame('Published article', $revision->logMessage);
        self::assertSame('user_1', $revision->actorId);
        self::assertSame('user', $revision->actorType);
        self::assertSame('2026-02-01T10:00:00+00:00', $revision->createdAt);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Expected revision resource type "entity-revision", got "node--article".');

        RevisionRecord::fromArray([
            'type' => 'node--article',
            'id' => 'art_1',
        ]);
    }

    public function testMutationResultHandlesLiveDryRunDeleteAndInvalidData(): void
    {
        $dryRun = MutationResult::fromDocument([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_dry',
                'attributes' => ['title' => 'Preview'],
            ],
            'meta' => [
                'dry_run' => true,
                'diff' => [
                    'before' => null,
                    'after' => ['fields' => ['title' => 'Preview']],
                ],
            ],
        ]);

        self::assertNotNull($dryRun->resource);
        self::assertSame('art_dry', $dryRun->resource->id);
        self::assertTrue($dryRun->dryRun);
        self::assertSame(['before' => null, 'after' => ['fields' => ['title' => 'Preview']]], $dryRun->diff);
        self::assertTrue($dryRun->meta['dry_run']);

        $deleted = MutationResult::fromDocument([
            'data' => null,
            'meta' => [
                'id' => 'art_1',
                'deleted' => true,
                'dry_run' => false,
                'diff' => null,
            ],
        ]);

        self::assertNull($deleted->resource);
        self::assertFalse($deleted->dryRun);
        self::assertNull($deleted->diff);
        self::assertTrue($deleted->meta['deleted']);

        $emptyDoc = MutationResult::fromDocument([]);
        self::assertNull($emptyDoc->resource);
        self::assertFalse($emptyDoc->dryRun);
        self::assertNull($emptyDoc->diff);
        self::assertSame([], $emptyDoc->meta);

        $nonBoolDryRun = MutationResult::fromDocument([
            'meta' => ['dry_run' => 'true', 'diff' => 'invalid'],
        ]);
        self::assertFalse($nonBoolDryRun->dryRun);
        self::assertNull($nonBoolDryRun->diff);

        try {
            MutationResult::fromDocument(['data' => 'not-an-object']);
            self::fail('Expected TransportException for scalar mutation data.');
        } catch (TransportException $e) {
            self::assertStringContainsString('mutation "data" member must be an object or null', $e->getMessage());
        }

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('mutation "data" member must be an object or null');

        MutationResult::fromDocument(['data' => ['invalid-list']]);
    }

    public function testResourceDocumentDeserializesIncludedLinksMetaAndFindsIncluded(): void
    {
        $document = ResourceDocument::fromDocument([
            'data' => [
                'type' => 'node--article',
                'id' => 'art_1',
                'attributes' => ['title' => 'Single'],
            ],
            'included' => [
                [
                    'type' => 'profile--author',
                    'id' => 'auth_alice',
                    'attributes' => ['display_name' => 'Alice'],
                ],
                [
                    'type' => 'taxonomy--tag',
                    'id' => 'tag_php',
                    'attributes' => ['label' => 'PHP'],
                ],
            ],
            'links' => [
                'self' => '/api/v1/content/node/article/art_1',
            ],
            'meta' => [
                'version' => '1.0',
            ],
        ]);

        self::assertSame('art_1', $document->resource->id);
        self::assertSame('Single', $document->resource->string('title'));
        self::assertCount(2, $document->included);

        $author = $document->findIncluded('profile--author', 'auth_alice');
        self::assertNotNull($author);
        self::assertSame('Alice', $author->string('display_name'));

        $tag = $document->findIncluded('taxonomy--tag', 'tag_php');
        self::assertNotNull($tag);
        self::assertSame('PHP', $tag->string('label'));

        self::assertNull($document->findIncluded('profile--author', 'auth_bob'));
        self::assertNull($document->findIncluded('taxonomy--tag', 'auth_alice'));
        self::assertSame(['self' => '/api/v1/content/node/article/art_1'], $document->links);
        self::assertSame(['version' => '1.0'], $document->meta);

        $minimal = ResourceDocument::fromDocument([
            'data' => ['type' => 'node--article', 'id' => 'art_min'],
            'included' => null,
        ]);
        self::assertSame([], $minimal->included);
        self::assertSame([], $minimal->links);
        self::assertSame([], $minimal->meta);
    }

    public function testResourceDocumentRejectsMalformedPayloads(): void
    {
        try {
            ResourceDocument::fromDocument(['data' => []]);
            self::fail('Expected TransportException for list data.');
        } catch (TransportException $e) {
            self::assertStringContainsString('object "data" member', $e->getMessage());
        }

        try {
            ResourceDocument::fromDocument(['data' => 'not-an-object']);
            self::fail('Expected TransportException for non-array data.');
        } catch (TransportException $e) {
            self::assertStringContainsString('object "data" member', $e->getMessage());
        }

        try {
            ResourceDocument::fromDocument([
                'data' => ['type' => 'node--article', 'id' => '1'],
                'included' => 'bad',
            ]);
            self::fail('Expected TransportException for non-list included.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"included" member must be a list', $e->getMessage());
        }

        try {
            ResourceDocument::fromDocument([
                'data' => ['type' => 'node--article', 'id' => '1'],
                'included' => ['key' => ['type' => 'a--b', 'id' => '1']],
            ]);
            self::fail('Expected TransportException for associative included.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"included" member must be a list', $e->getMessage());
        }

        try {
            ResourceDocument::fromDocument([
                'data' => ['type' => 'node--article', 'id' => '1'],
                'included' => [123],
            ]);
            self::fail('Expected TransportException for non-object included item.');
        } catch (TransportException $e) {
            self::assertStringContainsString('"included" items must be objects', $e->getMessage());
        }
    }
}
