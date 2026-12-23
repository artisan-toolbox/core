# Changelog

## [1.7.0] - 2026-12-23

### Features

- **Add key/value conversions, formatting, and text helpers** (`f77557b`)
  Adds backed-enum helpers that map backing values to labels, produce key/value rows with configurable field names, and expose case payloads for enums that implement Laravel’s Arrayable contract. Enums can override labels, filter cases by backing value, preserve declaration order, or sort results numerically or by locale. Locale-aware sorting uses app.locale and requires Intl.

Registers Laravel macros without replacing existing methods or macros. Collection::toKeyValueFromArray() creates a reindexed list of key/value rows without mutating the source. Collection::toKeyValueFromObject() preserves the original collection keys, reads values from nested Laravel data paths, and can retain or rename additional properties. Both default to key and value as field names and reject identical names.

Adds Number::spellCurrency() for localized currency wording, including cents, translation fallbacks, and Spanish masculine number forms. Number::roundAsMultipleOf() rounds decimals to a specified step and rounding mode, then applies optional bounds. It requires BCMath and returns BcMath\Number; because bounds are applied after rounding, a returned bound need not be a multiple of the step. Also adds the applyMask() and personalName() string helpers and registers a singleton-backed Regex facade.

Documents the collection conversion helpers and adds tests for enum labels, filtering, payload conversion, locale and precision-sensitive sorting, invalid inputs, and collection conversion behavior. The type coverage check now verifies native types by reflection before crediting source traits omitted by Pest and fails if required types are missing. No breaking public API changes or migrations are shown.

## [1.6.1] - 2026-12-09

### Refactoring

- **Limit S3 bucket versioning to enabling and suspending** (`8cf64ce`)
  Breaking change: `core:s3-versioning` now requires an explicit `enable` or `suspend` action. Running it without an action no longer shows status. The `status`, `list`, `summary`, and `prune` actions and the `--prefix`, `--depth`, `--queued`, `--connection`, `--queue`, and `--apply` options have been removed. The remaining actions accept `--disk` and otherwise use `core.s3_versioning.disk`, which defaults to `s3`. They require a writable, unscoped Laravel S3 disk with a bucket name, credentials, and no root or prefix. The `league/flysystem-aws-s3-v3` adapter remains an optional Composer dependency at the unchanged suggested range of `^3.25.1`, but is required to run the command. Suspension preserves existing versions and is rejected if versioning has never been enabled or the bucket reports an unknown status. Versioning updates now include a `Content-MD5` checksum of the exact SDK-generated XML for compatibility with S3-compatible providers that require it. The development guide now documents only the supported actions and their disk requirements.

The `S3Versioning` facade, its underlying storage service and container binding, and the `PruneS3Versions` job have been removed. This also removes synchronous and queued pruning, the `ObjectVersion` and `RetentionReport` data types, and the internal pagination and prune-checkpoint helpers. Before upgrading, remove pruning schedules and dispatches and let pending pruning jobs finish or remove them from the queue. Remove the obsolete `s3_versioning.edited_days` and `s3_versioning.deleted_days` settings and migrate code that references the removed APIs. Use your storage provider to inspect object versions and manage retention.

## [Unreleased]

### Features

- Convert collection entries and object properties into key/value rows with `toKeyValueFromArray()` and `toKeyValueFromObject()`. Choose the output field names and copy extra object properties when needed.
- Implement `ArrayableEnum` with `HasArrayableEnum` to produce maps of backed enum labels, collections of key/value rows, or custom array payloads. Filter by backing value and sort using the application locale or numeric ordering.
- Spell currency amounts with `Number::spellCurrency()` and round decimal values to a multiple with `Number::roundAsMultipleOf()`. Currency spelling requires Intl and decimal rounding requires BCMath.
- Provide Spanish (`es`) translations for currency spelling, Brazilian document and phone validation messages, and the package placeholder message.
- Apply character masks and format personal names using `Str` and `Stringable` macros. Use the `Regex` facade or service to extract hashtags, check common text formats, and filter characters.

### Breaking changes

- Keep `core:s3-versioning enable` and `core:s3-versioning suspend` as bucket utilities. Remove the `status`, `list`, `summary`, and `prune` actions, the `S3Versioning` facade, and the `PruneS3Versions` job. Before upgrading, remove pruning schedules, dispatches, and the `edited_days` and `deleted_days` configuration keys. Let pending pruning jobs finish or remove them from the queue. Use your storage provider to inspect versions and manage retention.

## [1.6.0] - 2026-12-04

### Features

- Manage bucket versioning and object history on Laravel S3 disks through the `S3Versioning` facade and the `core:s3-versioning` command. Preview and schedule retention for overwritten and deleted objects using provider timestamps. A long-running multipart upload can make its predecessor eligible as soon as the upload completes on AWS.
- Expire current S3 delete markers after the configured deletion window once every older entry for the key has been removed. Keep current data versions available.
- Run S3 retention with `PruneS3Versions` through Laravel queues. Set a folder depth to distribute the sweep across child prefixes, and use the synchronous command to preview totals.

## [1.5.0] - 2026-11-27

### Features

- Parse, validate, and format CPF and numeric or alphanumeric CNPJ with `Document`. Validation checks canonical formatting and check digits. `unmask()` returns an uppercase string with leading zeros preserved.
- Use `Phone` to parse and format Brazilian landline, mobile, international, service, and short-code numbers. Both value objects can generate structurally valid test values with `fake()`.
- Add `DocumentRule` and `PhoneRule` in Laravel. Pass enum cases to restrict the allowed types. Use Laravel's `required` and `nullable` rules to control whether an input is optional.

## [1.4.2] - 2026-11-20

### Continuous Integration

- **Test Core on PHP 8.6** (`c6d535b`)
  Add PHP 8.6 to the CI matrix alongside PHP 8.5. Both versions are tested on Ubuntu and Windows with Composer’s prefer-lowest and prefer-stable dependency resolution. Update the pinned artisan-toolbox/maintainer CI setup action from 1.14.2 to 1.14.4. This expands compatibility coverage without changing Core’s PHP requirement or requiring users to migrate.

## [1.4.1] - 2026-11-20

### Features

- **Configure Maintainer AI models and locales** (`20091f8`)
  Set separate AI models for commit messages, release type suggestions, release notes, and changelog updates. All four default to `gpt-6.2-sol` and can be overridden with `MAINTAINER_AI_COMMIT_MESSAGE_MODEL`, `MAINTAINER_AI_RELEASE_TYPE_SUGGESTION_MODEL`, `MAINTAINER_AI_RELEASE_NOTES_MODEL`, and `MAINTAINER_AI_RELEASE_CHANGELOG_UPDATE_MODEL`, respectively. Configure the local feedback language with `MAINTAINER_AI_LOCAL_FEEDBACK_LOCALE`, which is unset by default, and the project language with `MAINTAINER_AI_PROJECT_LOCALE`, which defaults to `en`. The default fix pipeline now runs Rector followed by Pint and no longer runs the Vite Plus fix step. The default test pipeline now runs PHPStan, Pint, and Pest, without Vite Plus checks, Vite Plus tests, or Vue type checking. Workflows that still need the removed checks must run them separately. Pest runs in parallel by default on non-Windows platforms and serially on Windows; set `MAINTAINER_PEST_PARALLEL=false` to keep serial execution on non-Windows platforms.

### Continuous Integration

- **Standardize CI setup and quality checks with Maintainer** (`8336453`)
  Includes the changes introduced by commit 8336453: ci: Standardize CI setup and quality checks with Maintainer.

## [1.4.0] - 2026-11-19

### Features

- **Update README badges and requirements note** (`c7871d9`)
  Refreshes README visuals and installation guidance. Specifically, updates GitHub badges and adjusts the README requirements text to include a clearer note about required versions/requirements by directing readers to the existing requirements section (via the current requirements link) rather than repeating explicit version constraints in the intro. User impact: documentation-only improvements; no runtime or config behavior changes.

### Fixes

- **Remove temp type coverage report without bootstrapping** (`f416849`)
  Eliminates the temporary type coverage report generation that previously required bootstrapping a Laravel application. This reduces CI/test complexity and improves reliability by ensuring type coverage checks run without spinning up the framework. User impact is limited to the test/quality pipeline: developers will see type-coverage failures without the added bootstrap overhead. No production APIs or configuration changes are implied by this commit.

### Maintenance

- **Stabilize CI matrix and add distribution smoke test** (`cc64f81`)
  Updates the GitHub Actions workflow (`.github/workflows/tests.yml`) to improve CI stability and coverage of distribution artifacts. Key changes:
- Adds `workflow_dispatch` to allow manual triggering.
- Sets job `timeout-minutes` to 20.
- Changes strategy `fail-fast` from `true` to `false` so one failing matrix entry does not abort others.
- Disables checkout credential persistence (`actions/checkout` with `persist-credentials: false`) for better security.
- Bumps `shivammathur/setup-php` to v2.40.0 while keeping the same PHP matrix.
- Refactors Composer setup into clearer steps: (1) require `laravel/framework` and `orchestra/testbench` per matrix, (2) run `composer update` at the selected stability, (3) run `composer run prepare`.
- Adds a Linux-only distribution smoke test (`composer test:distribution`) when `matrix.stability == 'prefer-stable'`, validating that the packaged/distribution build can be installed and used.
Compatibility/migration: No user-facing API changes, but CI behavior changes may affect developer workflows (e.g., failures are less likely to abort the whole matrix, and a new distribution install test runs under the specified stability condition).

## [1.3.0] - 2026-11-18

### Documentation

- **Self-contain Boost conditional payload example with prerequisites** (`b33e210`)
  Updated `CHANGELOG.md` (under `Unreleased`) and the Boost skill documentation to make the “conditional payload example” self-contained. The documentation now explicitly states the Laravel and PHP prerequisites needed to understand and use the example. This is documentation-only: no code behavior, API surface, configuration keys, or commands were changed, so there are no runtime compatibility impacts. The change primarily improves clarity for users following the example and reduces the likelihood of setup confusion.

- **Clarify core-development instructions and refine PHP example payload** (`b33e210`)
  Refreshed `SKILL.md` documentation for core development with clearer setup expectations and a more explicit example. Step 1 now instructs confirming the application uses PHP 8.5 and Laravel 13, and it adds guidance to run `composer require artisan-toolbox/core` from the application root if Core is missing. The PHP example payload was adjusted to use `name` as the literal `'Ada'` (instead of `$user->name`), and to change the `email` example to use `sift_when(false, ...)` with a closure returning `'ada@example.com'`. The documentation explicitly notes the resulting payload is `['name' => 'Ada']` and that the email closure remains unevaluated. This does not alter any implementation or configuration behavior—only how the example and prerequisites are documented, improving correctness and reducing confusion for readers.

### Build

- **Bump Core reported version to 1.3.0** (`b33e210`)
  Updated the `Core::VERSION` constant in `src/Core.php` from `1.2.1` to `1.3.0`. This change only affects the reported/library version value; no other behavior or public APIs are modified in this fragment. User impact is limited to version identification (e.g., diagnostic/version checks). Any breaking implications would depend on additional release changes outside this specific fragment, but within this fragment compatibility is not altered beyond the version string.

## [1.2.1] - 2026-11-06

### Maintenance

- **Update package links and contact email** (`7f7000e`)
  Updates repository documentation/contact information by changing the security reporting contact email to the new address (`contact@atb.dev.br`) and aligning package/documentation links to the new `https://atb.dev.br/...` domain. This is documentation-only (no runtime/API behavior changes), but it can impact users or tooling that rely on the old email or link destinations (e.g., docs/badge link consumers or users bookmarking the previous domain). No migration is required for code, though users may want to update any hardcoded references to the old domain/email.

- **Merge dependabot GitHub Actions update** (`ccbee01`)
  Merges a Dependabot pull request updating the GitHub Actions workflow’s pinned PHP setup action revision (specifically the `shivammathur/setup-php` step). This affects CI only by changing the underlying action revision used to install/setup PHP during workflow runs. There are no changes to application code or API surface; compatibility impact is limited to the CI environment used for tests/builds.

- **Bump shivammathur/setup-php from 2.37.2 to 2.40.0** (`59f31e2`)
  Updates the GitHub Actions workflow dependency `shivammathur/setup-php` from version 2.37.2 to 2.40.0 (still within the same major/v2 line). This modifies CI behavior only by using the newer action implementation for provisioning PHP in the “Setup PHP” step. This does not change project runtime code, but it may affect CI execution details (e.g., how PHP is downloaded/configured) and therefore could influence the test/build environment without requiring any application migration.

## [Unreleased]

- Test PHP 8.5 and 8.6 in CI with the Maintainer 1.14.4 setup action.

- Pin the Maintainer CI action and Composer constraint to 1.14.3. Run the short Pest suite serially by default and allow two workers on Unix.

- Require Maintainer 1.14.2. Use its root GitHub Action to set up PHP and Composer, validate the manifest, and resolve dependencies with download caching. Run PHPStan, Pint, and Pest through Maintainer's strict quality check in `composer test` and GitHub Actions. The workflow preserves the run for each pushed commit so Maintainer can verify the exact release commit.
- Require Larastan 3.12.1 or later in the 3.x series for development. Its PHPStan requirement includes the Turbo PHPDoc fix on every operating system.
- Run each GitHub Actions matrix entry independently and report Composer setup failures in separate steps.
- Fail the type coverage check when Pest omits a source file. Verify that a clean Laravel 13 application discovers Core and receives the Boost skill from the package archive.
- Remove the temporary type coverage report without bootstrapping a Laravel application.
- Make the Boost skill’s conditional payload example self-contained and state its Laravel and PHP prerequisites.

### Documentation

- Update documentation links and managed README badges to `https://atb.dev.br`, and use `contact@atb.dev.br` for public package contact metadata.

## [1.2.0] - 2026-11-04

### Fixes

- **Add Maintainer as runtime dependency and manage README head** (`7f3d2e9`)
  Introduces `artisan-toolbox/maintainer` as a required runtime dependency (moved from dev-only usage to `require`), so consumers can resolve the Core service without needing development dependencies. Also updates README header management so the README head metadata is controlled programmatically (including the new badge/header structure). Why it matters: production installs that previously lacked dev dependencies now have the needed contracts available, preventing resolution failures in consumer environments. User impact: production footprint may slightly increase, and installations must satisfy the newer dependency constraints. Migration/compatibility: ensure your deployment environment is compatible with the updated `artisan-toolbox/maintainer` version constraints now required at runtime.

### Documentation

- **Clarify sift_when closure timing and update sidebar** (`edad839`)
  Expands and clarifies the documentation for `sift_when` behavior—specifically when closures execute—along with terminology and guidance updates in the documentation navigation/sidebar. This includes clarifications about conditional execution timing so readers understand what runs when `sift_when()` is called versus when iteration occurs (e.g., differences between eager arrays and lazy generators). User impact: documentation only; no code/runtime behavior is changed. Compatibility/migration: none required, but readers should adjust expectations based on the clarified closure-timing guidance.

### Code Style

- **Standardize README badges and update header badges** (`4e9cbe0`)
  Updates the README badge formatting and the header badge presentation to a consistent, standardized layout. This improves visual clarity and ensures the badge set remains aligned with the project’s branding/metadata expectations. User impact is limited to documentation appearance; no runtime behavior or APIs are changed. Compatibility/migration: none required.

### Maintenance

- **Bump artisan-toolbox maintainer maintainer and simplify rector sets** (`855c423`)
  Adjusts tooling/dependency maintenance by bumping the `artisan-toolbox/maintainer` maintainer tooling reference and simplifying Rector configuration sets. This is intended to keep the development/tooling ecosystem current and reduce or streamline which Rector sets are applied. User impact is indirect (developer workflow/tooling quality); no package runtime APIs are intended to change. Compatibility/migration: none for end users; developers may see different Rector set coverage when running refactors.

## Unreleased

### Fixes

- Install Maintainer as a runtime dependency so consumers can resolve the Core service without installing development dependencies.

### Documentation

- Standardize README badges for release status, compatibility, CI, and documentation.
- Add the Core logo and manage the README header with Maintainer.
- Make the Sift guide visible in the documentation sidebar and clarify when conditional closures run, how nested generators behave, and why numeric keys are preserved.

## [1.1.0] - 2026-09-04

### Features

- **Add conditional sift macros and sift_when helper** (`e7c7865`)
  Introduces a new conditional iterable building feature centered on `sift()` macros and a `sift_when()` helper.

What changed:
- Adds a new internal marker/sentinel mechanism:
  - New `ArtisanToolbox\Core\Support\SiftMarker` singleton used to mark values for exclusion.
  - New `ArtisanToolbox\Core\Support\Sifter` utility implementing the recursive “sift” logic:
    - `toArray(iterable)` filters out `SiftMarker` instances and recursively transforms nested arrays/collections/lazy collections/traversables.
    - `collection(Collection)` and `lazyCollection(LazyCollection)` return filtered/mapped new instances with recursive handling.
- Registers new public Laravel macros in `CoreServiceProvider::boot()`:
  - `Illuminate\Support\Arr::sift()` => returns `Sifter::toArray($items)`.
  - `Illuminate\Support\Collection::sift()` => returns `Sifter::collection($this)`.
  - `Illuminate\Support\LazyCollection::sift()` => returns `Sifter::lazyCollection($this)`.
- Adds a new helper file autoloaded by Composer:
  - `src/helpers.php` is added to `autoload.files` so the namespaced helper `ArtisanToolbox\Core\sift_when(bool $condition, mixed $value): mixed` is available at Composer autoload time.
  - `sift_when(false, ...)` returns `SiftMarker::instance()` so values are excluded by `Arr::sift`/`Collection::sift`/`LazyCollection::sift`.
  - `sift_when(true, $value)` returns `$value` directly; if `$value` is a `Closure`, it is executed immediately when the helper is called.

Documentation and developer workflow:
- Updates `CHANGELOG.md` and `README.md` with usage examples showing how to combine `Arr::sift()` / `Collection->sift()` / `LazyCollection->sift()` with `ArtisanToolbox\Core\sift_when()` to build conditional arrays and lazy iterables without mutating sources.
- Updates the core development skills guide (`resources/boost/.../SKILL.md`) with a new step explaining conditional array building and key/type preservation.
- Updates library version constant: `Core::VERSION` is bumped from `1.0.0` to `1.1.0`.

Why it matters / user impact:
- Enables expressive, conditional construction of arrays/collections/lazy collections that:
  - Exclude values marked by `sift_when(false, ...)`.
  - Preserve keys for sifted iterables.
  - Skip closures when their condition is false; closures with a true condition run immediately when the helper is called. LazyCollection sources remain lazy until iterated.
  - Recursively sifts nested supported iterable types (arrays, `Collection`, `LazyCollection`, and other traversables).

Compatibility / migration notes:
- Macro registration may conflict with other packages that already define `sift` macros on `Arr`, `Collection`, or `LazyCollection` (Laravel macro behavior determines whether this overwrites/overlaps).
- Any consumers relying on `Core::VERSION` string checks will now see `1.1.0`.
- Adds `src/helpers.php` to Composer `autoload.files`, making the namespaced helper available when Composer loads the package.
- Project configuration/workflow changes are also included in this release cycle:
  - `.gitignore` now ignores `config/maintainer.php` and `config/maintainer_secrets.php` (may affect developer workflows expecting to commit those files).

Tests:
- Adds `tests/Feature/ArrSiftTest.php` verifying macro registration, conditional inclusion/exclusion, closure evaluation only when conditions are true, recursive marker discarding across supported nested iterables (including generators), key preservation, non-mutation behavior for `Collection->sift()`, and lazy behavior for `LazyCollection->sift()` and nested iterables.

### Maintenance

- **Add configDirectories to PHPStan configDirectories** (`4b6742e`)
  Updates phpstan.neon.dist to add a `parameters.configDirectories` entry pointing at `config`, allowing PHPStan to load additional PHPStan configuration fragments from that directory (while keeping `config` in the existing `paths`). This impacts the way PHPStan aggregates/merges configuration sources, which can change analysis results if new config fragments exist under `config`. No runtime code paths, public APIs, or commands are changed; this is strictly a static analysis configuration/workflow improvement.

## [1.0.0] - 2026-08-18

### Features

- **Implement Versionable in Core** (`270bf4c`)
  Adds a Versionable contract/implementation to the Core so the package can represent and work with version metadata in a standardized way. This matters for downstream tooling and skills that need consistent version handling. User impact is limited to enabling this new core capability; no user-facing breaking behavior is described, but integrations may be able to rely on the new Versionable behavior going forward.

- **Add Translated cast and update middleware namespace** (`fe833d6`)
  Introduces a translated cast (supporting translating/casting localized values) and updates the middleware namespace wiring so middleware resolution aligns with the intended application structure. This improves i18n/translation ergonomics and fixes/clarifies middleware loading behavior. Compatibility impact depends on how existing code references middleware namespaces and how translated casting is used; consumers should verify any custom middleware or casting usage still aligns with the updated namespace/cast behavior.

- **Remove update-changelog workflows** (`b9ce060`)
  Removes previously existing GitHub workflows related to updating/generating changelogs. This matters because release note generation is likely centralized elsewhere (e.g., the release configuration) and the removed workflows should no longer run. User impact is CI/release process related: maintainers should ensure changelog updates continue via the new intended mechanism and that any references to the removed workflows are updated.

- **Add Inertia cross-domain visit middleware** (`b1c55ef`)
  Adds middleware to support Inertia cross-domain visits, enabling navigation behavior to work correctly when crossing domains. This matters for apps integrating Inertia in multi-domain setups, reducing broken navigation/session flows. User impact: apps can adopt the new middleware to improve cross-domain correctness; compatibility depends on how middleware is registered—verify registration points in your app and middleware stack.

### Documentation

- **Update README and documentation links for clarity** (`0b31e30`)
  Updates README and documentation links to be clearer and more directly usable. This improves onboarding and reduces friction when navigating project docs. No runtime/API behavior changes; users primarily benefit from more accurate documentation navigation.

- **Update README badges to reference 1.x branch workflows** (`1a00211`)
  Adjusts README badges so they reference 1.x branch CI/workflow targets rather than other branches. This matters to ensure users see the correct build status for the major version line. No code behavior changes, but it improves trust/clarity of CI signals.

- **Update README badges for consistency and clarity** (`f3a1f79`)
  Further refines README badges to ensure consistency and clearer presentation of status information. This is documentation-only and does not affect runtime behavior; it helps users quickly interpret repository health indicators.

### Code Style

- **Use Laravel attribute imports for core command** (`9198fb0`)
  Refactors the core command to use Laravel attribute imports (cleaner/modern attribute usage) rather than older import patterns. This is a code-style/ergonomics change with minimal runtime impact, but it may affect compatibility for tooling or PHP/Laravel versions if attribute usage differs; consumers should not need migration unless they fork/customize the command class.

### Build

- **Require PHP 8.5, Laravel 13, and Pest 5** (`3a1fbc0`)
  Updates project/dependency requirements to require PHP 8.5, Laravel 13, and Pest 5. This is a significant compatibility change: it sets the minimum supported runtime/framework/tooling versions. Users/migrators should ensure their environments match (or plan upgrades) before installing/upgrading, and verify that their tests and integrations are compatible with the newer versions.

### Maintenance

- **Initial commit** (`3058079`)
  Includes the changes introduced by commit 3058079: Initial commit.
