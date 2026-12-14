<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Tests\Problem;

use PhrameCms\Sdk\Problem\ProblemDetails;
use PhrameCms\Sdk\Problem\ValidationIssue;
use PHPUnit\Framework\TestCase;

final class ProblemDetailsTest extends TestCase
{
    public function testParsesFullProblemDetailsWithRuleAndKeywordIssues(): void
    {
        $problem = ProblemDetails::fromArray([
            'type' => 'https://phramecms.dev/problems/validation-error',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'Validation failed.',
            'instance' => '/api/v1/content/doc/guide',
            'errors' => [
                'not-an-array',
                ['path' => 'ignored', 'message' => ''],
                ['path' => 'missing-message'],
                ['path' => 'attributes.slug', 'message' => 'Must be unique.', 'rule' => 'unique'],
                ['path' => 'attributes.weight', 'message' => 'Must be an integer.', 'rule' => '', 'keyword' => 'type'],
                ['message' => 'Root error without path.', 'keyword' => ''],
            ],
            'errors_by_path' => [
                '' => ['Root error without path.'],
                'attributes.slug' => ['Must be unique.', '', 123],
                'attributes.empty' => ['', null],
                'attributes.bad' => 'not-an-array',
                0 => ['ignored-int-key'],
            ],
            'allowed_methods' => ['GET', '', 42, 'POST'],
            'trace_id' => 'trace-123',
        ], 422, 'corr-abc');

        self::assertSame('https://phramecms.dev/problems/validation-error', $problem->type);
        self::assertSame('Unprocessable Content', $problem->title);
        self::assertSame(422, $problem->status);
        self::assertSame('Validation failed.', $problem->detail);
        self::assertSame('/api/v1/content/doc/guide', $problem->instance);
        self::assertSame('corr-abc', $problem->correlationId);
        self::assertSame([
            '' => ['Root error without path.'],
            'attributes.slug' => ['Must be unique.'],
        ], $problem->errorsByPath);
        self::assertSame(['GET', 'POST'], $problem->allowedMethods);
        self::assertSame(['trace_id' => 'trace-123'], $problem->extensions);
        self::assertCount(3, $problem->errors);
        self::assertEquals(new ValidationIssue('attributes.slug', 'Must be unique.', 'unique'), $problem->errors[0]);
        self::assertEquals(new ValidationIssue('attributes.weight', 'Must be an integer.', 'type'), $problem->errors[1]);
        self::assertEquals(new ValidationIssue('', 'Root error without path.', null), $problem->errors[2]);
    }

    public function testFallsBackGracefullyOnMissingFieldsAndOutOfRangeStatus(): void
    {
        $problem = ProblemDetails::fromArray([
            'status' => 999,
            'type' => '',
            'title' => '',
            'detail' => '',
            'instance' => '',
            'errors' => 'invalid',
            'errors_by_path' => 'invalid',
            'allowed_methods' => 'invalid',
        ], 503, 'corr-fallback');

        self::assertSame('about:blank', $problem->type);
        self::assertSame('Service Unavailable', $problem->title);
        self::assertSame(503, $problem->status);
        self::assertNull($problem->detail);
        self::assertNull($problem->instance);
        self::assertSame([], $problem->errors);
        self::assertSame([], $problem->errorsByPath);
        self::assertSame([], $problem->allowedMethods);
        self::assertSame([], $problem->extensions);
        self::assertSame('corr-fallback', $problem->correlationId);

        self::assertSame(500, ProblemDetails::fromArray(['status' => 99], 500)->status);
        self::assertSame(100, ProblemDetails::fromArray(['status' => 100], 500)->status);
        self::assertSame(599, ProblemDetails::fromArray(['status' => 599], 500)->status);
        self::assertSame(500, ProblemDetails::fromArray(['status' => 600], 500)->status);
        self::assertSame(500, ProblemDetails::fromArray(['status' => '404'], 500)->status);
    }

    public function testDefaultTitleCoversCommonHttpStatuses(): void
    {
        self::assertSame('Bad Request', ProblemDetails::defaultTitle(400));
        self::assertSame('Unauthorized', ProblemDetails::defaultTitle(401));
        self::assertSame('Forbidden', ProblemDetails::defaultTitle(403));
        self::assertSame('Not Found', ProblemDetails::defaultTitle(404));
        self::assertSame('Method Not Allowed', ProblemDetails::defaultTitle(405));
        self::assertSame('Conflict', ProblemDetails::defaultTitle(409));
        self::assertSame('Unprocessable Content', ProblemDetails::defaultTitle(422));
        self::assertSame('Too Many Requests', ProblemDetails::defaultTitle(429));
        self::assertSame('Internal Server Error', ProblemDetails::defaultTitle(500));
        self::assertSame('Bad Gateway', ProblemDetails::defaultTitle(502));
        self::assertSame('Service Unavailable', ProblemDetails::defaultTitle(503));
        self::assertSame('Gateway Timeout', ProblemDetails::defaultTitle(504));
        self::assertSame('HTTP Error', ProblemDetails::defaultTitle(418));
    }

    public function testFallbackFactoryNormalizesEmptyDetail(): void
    {
        $problem = ProblemDetails::fallback(502, '', 'corr-1');

        self::assertSame('about:blank', $problem->type);
        self::assertSame('Bad Gateway', $problem->title);
        self::assertSame(502, $problem->status);
        self::assertNull($problem->detail);
        self::assertSame('corr-1', $problem->correlationId);
    }
}
