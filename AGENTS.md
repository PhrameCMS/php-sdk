# AGENTS.md — `phramecms/php-sdk`

## Module Scope
`phramecms/php-sdk` is the official, standalone, framework-agnostic PHP 8.5 client library for the PhrameCMS HTTP API (`phramecms/api`).

- **Namespaces**: `PhrameCms\Sdk\` -> `src/`, `PhrameCms\Sdk\Tests\` -> `tests/`.
- **Core Runtime Dependencies**: Strictly limited to `php: ^8.5`, `psr/http-client: ^1.0`, `psr/http-factory: ^1.0`, and `psr/http-message: ^2.0`.
- **Wire Protocol**:
  - Content, Config, and Schema endpoints exchange `application/vnd.api+json` (JSON:API documents); `/api/v1/openapi.json` returns `application/json`.
  - Error responses follow RFC 9457 `application/problem+json` with `X-Correlation-Id` propagation and structured `errors` entries on `422`.
  - Mutations support `Idempotency-Key` headers and Bearer token authentication (`Authorization: Bearer <token>`).

## Non-Goals (Strict Boundaries)
- **Zero framework lock-in in `require`**: NEVER add Symfony, Laravel, Guzzle, or any concrete HTTP/framework package to `composer.json` `require`. Optional framework adapters (such as `PhrameCmsBundle`) belong in `suggest` and `require-dev` only.
- **No direct dependency on PhrameCMS server modules**: Do NOT require `phramecms/core`, `phramecms/api`, `phramecms/entity`, or any server-side module. This SDK talks strictly over HTTP via PSR-18/PSR-17.
- **No external network calls in unit tests**: All tests in `tests/` MUST run completely offline using in-memory PSR-18 stubs.
- **Secret hygiene**: Never log, print, or include raw Bearer tokens in exception messages or test fixtures.

## Coding Standards & Verification
- PHP `^8.5` with `declare(strict_types=1);` in every PHP file.
- Immutable `final readonly` DTOs for configuration, wire responses, and RFC 9457 Problem Details.
- Strict JSON handling (`JSON_THROW_ON_ERROR`) and explicit RFC 9457 status-to-exception mapping (`401`/`403`/`404`/`409`/`422`/other `4xx`/`5xx`).
- Before pushing any branch, run:
  ```bash
  composer validate --strict --no-check-publish && composer check
  ```
  `composer check` runs `@lint`, `@stan` (PHPStan level `max` + `spaze/phpstan-disallowed-calls`), `@cs:check` (`@PER-CS` + strict rules), and `@test` (PHPUnit). CI additionally runs Gitleaks, `composer audit`, and Infection mutation testing (min MSI 70%).
