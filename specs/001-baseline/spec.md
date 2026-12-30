# Spec baseline — RuntimeEnvBundle

**Package**: `nowo-tech/runtime-env-bundle`  
**Last audited**: 2026-12-30 (1.10.1)  
**Inventory**: [`code-inventory.md`](code-inventory.md)  
**Worker audit**: [`docs/FRANKENPHP-WORKER-AUDIT.md`](../../docs/FRANKENPHP-WORKER-AUDIT.md)

## Goal

Allow selected application environment variables to be stored in the database (encrypted at rest with DoctrineEncryptBundle), edited via admin CRUD, and read at runtime without restarting FrankenPHP workers — including when the kernel is **not** reset between requests (`resetKernel=false` / no `services_resetter`).

## Out of scope (v1)

- Replacing bootstrap `.env` (`DATABASE_URL`, encryptor keys, etc.)
- Mutating `$_ENV` / `putenv`
- Compile-time `%env(...)%` container parameters from DB values

## User Stories

### US-01 — Operator edits a runtime variable

**As an** administrator, **I want** to create, update, and delete encrypted environment variables in the admin panel **so that** integrations can change without redeploying.

**Acceptance**

1. CRUD create/update/delete uses Symfony Forms with CSRF (`RuntimeEnvVariableType`, `RuntimeEnvDeleteType`).
2. Panel access is gated by `security.access_roles` (REQ-UI-002) unless `allow_unauthenticated` is enabled for demos.
3. List UI masks values; decrypted values are not logged.

### US-02 — Application reads worker-safe values

**As a** developer, **I want** `RuntimeEnvBag` and Twig `runtime_env()` **so that** request handlers read DB-backed values without mutating process env, even when FrankenPHP does not reset the kernel between requests.

**Acceptance**

1. `RuntimeEnvBag` memoizes enabled variables for the current main request (`RequestStack` + `WeakReference`) and implements `ResetInterface` / `kernel.reset`.
2. A new main request (or post-write / `reset()`) returns updated values from the database without requiring `services_resetter`.
3. Repository reads refresh managed entities (`Query::HINT_REFRESH`) and recover a closed EntityManager via `ManagerRegistry`.
4. PHPStan FrankenPHP worker ruleset is clean for `src/`.

### US-03 — Integrator configures encryption and table prefix

**As an** integrator, **I want** configurable `table_prefix` and DoctrineEncrypt `#[Encrypted]` values **so that** multi-tenant schemas and key management stay host-owned.

## Functional requirements

### Bundle, configuration and routing

| ID | Requirement |
| --- | --- |
| FR-BUNDLE-001 | Bundle boots via `NowoRuntimeEnvBundle` and Flex recipe defaults. |
| FR-CFG-001 | Configuration tree exposes enabled, table_prefix, panel, security, web_ui, templates. |
| FR-CFG-002 | Extension registers parameters, services, and Doctrine mapping. |
| FR-DI-001 | `services.yaml` wires form types and tagged services. |
| FR-DI-002 | `TwigPathsPass` registers Twig namespace `NowoRuntimeEnvBundle`. |
| FR-RT-001 | Route type `nowo_runtime_env` loads panel routes when enabled. |

### Admin UI

| ID | Requirement |
| --- | --- |
| FR-UI-001 | Admin CRUD controller (`#[Route]` attributes) at configurable `web_ui.path_prefix`, paginated list (`web_ui.list_page_size`). |
| FR-UI-002 | Create/edit form maps to `RuntimeEnvVariable`. |
| FR-UI-003 | Twig templates use UiKit-friendly markup and form loops (REQ-TWIG-003/005). |
| FR-UI-004 | Delete uses CSRF-only `RuntimeEnvDeleteType`. |
| FR-TWIG-001 | Twig function `runtime_env()`. |
| FR-I18N-001 | Translations for en, es, it, fr, pt, de, nl. |
| FR-CONC-001 | 1.9 (REQ-RUNTIME-003 rule 4): the manage page's edit form carries the row version (`row_version`, read from the database) in a hidden unmapped field; the save checks and advances it with one atomic compare-and-set in the same transaction as the write (transaction-doctrine runner, which repairs the nesting level after a failure). A stale page answers 409 `X-Error-Code: RUNTIME_ENV_STALE_EDIT`, writes nothing and shows a translated flash. Every other write of a variable (ORM `postUpdate`, the runtime-setting store, the description edit) advances the version. |

### Persistence

| ID | Requirement |
| --- | --- |
| FR-ORM-001 | Metadata listener applies `table_prefix` to the variables table. |
| FR-ORM-002 | Entity value column uses `#[Encrypted]`. |
| FR-REP-001 | Repository interface for find/save/remove. |
| FR-REP-002 | Doctrine ORM repository: `ManagerRegistry` per call, closed-EM recovery, `HINT_REFRESH` reads (FR-WORKER-002). |
| FR-ORM-003 | 1.5: `database.entity_manager` / `database.transaction`, after-commit `RuntimeEnvVariableChangedEvent`. |

### Runtime read and write

| ID | Requirement |
| --- | --- |
| FR-RT-002 | `RuntimeEnvBag` read API + request-scoped memoization + reset (FR-WORKER-001). |
| FR-RT-003 | `RuntimeEnvWriter` persists and invalidates the bag. |
| FR-WORKER-001 | Bag memoization is bound to the current main request so scenario B (`resetKernel=false`) never serves a previous request’s map. |
| FR-WORKER-002 | Repository does not depend on DoctrineBundle’s `kernel.reset` for freshness or closed-EM recovery. |
| FR-WORKER-003 | Access subscriber never reuses another request’s security token when no firewall matched the current request. |

### Security

| ID | Requirement |
| --- | --- |
| FR-SEC-001 | Access subscriber denies unauthorized panel requests after the firewall (priority 7; FR-WORKER-003). |
| FR-SEC-002 | Pluggable `RuntimeEnvAccessCheckerInterface`. |
| FR-SEC-003 | Allow-all checker for demos. |
| FR-SEC-004 | Role-based checker (REQ-UI-002). |

### Runtime settings

| ID | Requirement |
| --- | --- |
| FR-RS-001 | 1.6 (`runtime_setting.enabled`, off by default): `RuntimeEnvSettingStore` implements nowo-tech/runtime-setting-contract's source and writer on the variables table (env-variable ids only), bound to the ports only when nothing else is. |
| FR-RS-002 | 1.6: values encrypted in the entity's `#[Encrypted]` format; reads through DBAL on every call (no identity map). |
| FR-RS-003 | 1.6: a never-reused `env` version token in `{prefix}_versions`, changed in the same transaction as every write (store, 1.5 writer, admin UI, purge), also for an identical write; rotation with current + previous + expiry; conditional purge. |
| FR-RS-004 | 1.6: admin edits of registered writable settings go through `RuntimeSettingUpdater` (same validator and rules as the command; actor `user:<identifier>`). |
| FR-RS-005 | 1.6: key columns get a binary NO PAD collation on MySQL / MariaDB in the generated schema; fetched rows re-checked with `===`. |
| FR-RS-006 | 1.6: storage failures on the bundle's routes answer 503 (transient) or 409 (unique conflict). |

### Read-only query providers (1.10)

FR-PRV-001 to FR-PRV-010 are defined in [`002-dbal-query-provider`](../002-dbal-query-provider/spec.md): opt-in providers that read a runtime setting from one configured, read-only DBAL query. The SQL is validated when the container is built, failures name only the provider and the rule, provider-backed settings cannot be written, and reads keep no state between requests.

## Acceptance (v1)

1. CRUD create/update/delete with CSRF and REQ-UI-002 roles
2. Values encrypted via `#[Encrypted]`
3. `RuntimeEnvBag` returns updated values after write on next load; `reset()` clears memoization; a new main request reloads without `reset()`
4. Cross-worker visibility without reset (integration tests on SQLite)
5. PHPStan FrankenPHP worker ruleset clean

## Success criteria

- **SC-001**: Every file of `git ls-files src` is mapped in [`code-inventory.md`](code-inventory.md): 69/69 files (57 PHP classes and 12 configuration, translation, template and style files).
- **SC-002**: 100% line coverage of the PHP code, enforced by the CI coverage job (PHP 8.2, Symfony 7.4).
- **SC-003**: PHPStan (level 8, FrankenPHP worker rules), PHP-CS-Fixer, Rector (dry run) and Igor report no errors.
- **SC-004**: The database tests run on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16, with DBAL 4 and DBAL 3, with no skipped test.

## Validation commands

```bash
make qa                     # code style and tests
make phpstan                # static analysis
make test-coverage          # PHPUnit with coverage
make igor                   # worker-state audit
make validate-translations  # translation key parity
make release-check          # full pre-release chain
git ls-files src | wc -l    # must equal the inventory total (69)
```
