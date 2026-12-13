# Changelog


All notable changes to `nvl/metafields` are documented here.

## [Unreleased]

## [8.2.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- add suite-wide PostgreSQL morph safety, batch APIs, caching, and orphan/retention lifecycle
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.4.1] - 2026-12-07

### Changed

- `MetafieldSet::$ownerType` is the registered owner alias, as in `MetafieldsSynced`, instead of the owner's morph class (a model class name without a morph map).
- Value `set`, `sync` and `delete` reject owners registered with `runtime_status => planned` with `InvalidMetafieldMutationException`. Definitions may still be assigned to them.
- Updating a definition `assignment` keeps the stored `displayOrder`, `isRequired`, `isActive` and `uiConfig` when they are omitted, like `ownerScopes`, instead of resetting them to their creation defaults.

### Fixed

- Reference-list items and reference-list defaults (array or JSON string) are stored trimmed, like single references, and UUID reference identifiers are stored lower-cased. A padded list item or an upper-case UUID on a PostgreSQL `uuid` key no longer made every `MetafieldReader::forOwners()` batch containing the owner fail as an unavailable reference. Integer list items are stored as strings. Values stored earlier are not rewritten.
- JSON, array and reference-list values and defaults given as JSON strings are rejected when the string itself exceeds `limits.maximum_json_bytes`; whitespace padding could store text far beyond the limit.
- `MetafieldReader::forOwner()` rejects an unsupported locale, as `forOwners()` does.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Fixed

- SQLite numeric Metafield filters now apply the same numeric grammar as PostgreSQL: surrounding whitespace (space, tab, newline, vertical tab, form feed, carriage return) is ignored, so a stored `"5\n"` compares as 5, while text such as `+` or `1..2` is skipped instead of being cast to a number.
- Definition and assignment `displayOrder` reject values above 2147483647, which their integer columns cannot store.
- Float and decimal values, defaults and filter values longer than 1000 characters or with an exponent of four or more digits are rejected; PostgreSQL could not cast them to NUMERIC, so one such stored value made every numeric `whereNvlMetafield` filter on that definition fail with SQLSTATE 22003. Numeric filters on both databases also skip legacy stored text outside these bounds.
- Definition defaults are validated and stored in the canonical form owner values use: a padded reference identifier such as `" 12 "` is stored as `"12"`, and a blank numeric default clears the default.
- Owner values, defaults, filter comparison text and definition titles, descriptions and hints reject NUL bytes and invalid UTF-8 with a validation error. PostgreSQL silently truncated text at a NUL byte (a filter for `"a\0b"` matched `"a"`) and refused invalid UTF-8 with a raw SQLSTATE 22021 error.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Added

- `2026_11_16_120000_nvl_metafields_limit_assignment_uniqueness_to_active_rows.php` replaces the unconditional `(definition_id, owner_type)` assignment uniqueness with a PostgreSQL/SQLite partial unique index over active rows, so deleted assignment generations can sit beside their active replacement.
- `LegacyMetafieldAdoptionAdapter::assertCheckpoint()` re-maps the committed source prefix of a step and refuses to resume when a staged row or definition copy behind the cursor is missing or differs. Resuming an `nvl:adopt metafields` run requires the Core release that calls it.

### Changed

- Definition updates reject a `namespace` or `key` change, and an `assignment.ownerType` change, while the definition has values. Omitted fields keep their stored values.
- Definition input rejects a combined `namespace.key` handle longer than 255 characters, including catalog imports.
- Legacy adoption checks assignment identity collisions only among active rows and adopts deleted assignment generations with their IDs. Updating a definition's assignment restores the active row, or else the newest deleted generation, for that owner type.

### Fixed

- Integer and padded reference IDs are normalized to their canonical string once, before validation and storage. They no longer persist as a null `referenced_id`.
- `jsonPropertySchema[*].isRequired` accepts `1` and `'1'` as required, matching its boolean validation.
- A blank optional integer, decimal or float value is stored as null. Numeric `whereNvlMetafield()` comparisons skip stored text that is not a number instead of raising a PostgreSQL cast error.
- A reference-list default supplied as a JSON string has every target checked, like an array default.
- Catalog imports accept integer and numeric-string reference IDs in `referenceMap` and keep repeated reference-list defaults such as `[A, B, A]`.

<!-- NVL GENERATED CHANGES START -->
### Changed

- implement the Final spec audit for one release
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Added

- `nvl:adopt metafields plan|apply|verify|activate <manifest.json>` adopts the legacy Metafield graph: definitions with their source-locale copy, then assignments, values and value translations. A definition and its copy always commit in the same batch. The manifest holds `locale` plus the `LegacyMetafieldImporter` source options. Adoption runs through nvl:adopt with reviewed, checkpointed batches and an explicit activate step. Committed batches survive a failure. Keep writers stopped until verify and activate pass.

### Changed

- Metafield value translations declare `RelatedTranslationDeletedRowPolicy::KeepHistory`, keeping cleared translations as history now that Translatable's default Reject policy refuses a deleted blocker. Requires the Translatable release that adds the policy.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Import legacy metafields, limit assignments to declared owner scopes, and restore cleared values while retaining history.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-13

### Fixed

- Harden stored-value query predicates across SQLite and PostgreSQL, tighten JSON property schema and definition mutation guards, and isolate Doctor schema probes safely.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-11

### Fixed

- Resolve a reference list in one admitted query and verify loaded value and definition locale rows in one admitted query per read, instead of one ownership check per reference and locale row; default accessors verify the loaded graph once per call.
- Normalize registered owners and read host ownership declarations once per registry state, recomputing when configuration, code registrations or shared owner identities change.
- Apply the JSON depth, item and byte limits to structured values and defaults supplied as JSON strings, which previously bypassed the depth and item bounds.
- Reject infinite, not-a-number and overflowing float values and defaults; they were stored and then failed to read.
- Reject reference identifiers an integer target key cannot hold (non-numeric, signed, zero-padded or out-of-range) as validation failures instead of sending them to the database.
- Report a namespace and key already held by another active definition as a validation failure on create and rename instead of a raw unique-constraint exception; a concurrent race is still decided by the unique index.
- Report a malformed definition identifier as not found on update, archive and delete instead of a PostgreSQL type error.
- Compare stored text exactly in `whereNvlMetafield` `=` and `!=` including case and trailing spaces.
- Delete a definition's values in batches of 100 when cascading, instead of binding every value identifier in one statement.

### Removed

- Remove the unreferenced internal `MetafieldValueSerializer` and `OwnerMetafieldBooleanFilter` helpers; use `whereNvlMetafield` for stored boolean comparisons.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden input, reference reads and stored-value filters
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Fixed

- Add an explicit, default-denied purge-before-owner-deletion lifecycle with bounded hydration, exact transaction/source checks, retained owner/value policies, localized history cleanup and outer-commit events.
- Add definition-leading value lookup support through a non-destructive forward migration and bounded, explicitly authorized owner-reference diagnostics.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.

## [6.1.0] - 2026-10-23

<!-- NVL GENERATED CHANGES START -->
### Changed

- expose safe host APIs and harden package boundaries
<!-- NVL GENERATED CHANGES END -->

## [6.0.1] - 2026-10-21

### Changed

- Share configured definition registration, queue capture and native backfill. Isolate retained legacy field guards while preserving typed references and catalog identity.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime. Require Core >=6.0.1 for the shared model, queue or compatibility implementation.

## [6.0.0] - 2026-10-20

### Changed

- Resolve configured definition/value subclasses and exact host resources; enforce canonical definition, owner and reference ownership during native adoption and reads/writes. Keep shared source catalogs explicit and reference mappings complete.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Added

- Added focused injectable contracts for all 14 selected public workflows, with native signatures and conditional defaults preserving host bindings.

- Bounded authorized many-owner DTO reads, grouped canonical/reference admission and explicit query-free SQL policy contracts.
- Exact native identity object maps and payload ceilings, preserving existing single-owner APIs.
- Prefixed `whereNvlMetafield` stored-scalar filtering with exact portable owner correlations and retained host scopes/selections.

### Changed

- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Preserve host routing through a gated plain provider and namespaced route families.
- Use Laravel morph identity for owner values without changing host morph maps.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/metafields` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.0.1] - 2026-09-22

### Added

- Published the existing `ImportPlatformMetafieldDefinitionData` contract in
  the generated TypeScript declarations.
- Added opt-in tenant ownership for the complete definition/value graph,
  reviewed split adoption, canonical owner/reference enforcement, and Doctor
  readiness checks while preserving disabled standalone installs.
- Added concrete platform definition grants and independent tenant imports with
  exact revision/idempotency checks, total reference remapping, copied locale and
  schema data, immutable provenance, and revocation-safe committed copies.

## [2.0.0] - 2026-08-29

### Changed

- Established authorized definition/value Actions and `HasMetafields` owner
  relations as the 2.0 consumer boundary; direct consumer Metafields-model
  queries and relation aggregates now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Consolidated the final definition/value schema into create migrations and removed obsolete base-copy columns.
- Standardized localized definition and value tables as `metafields_definitions_i18n` and `metafields_i18n`.
- Added the documented `metafields-migrations` publish tag.
- Moved owner-value locks inside retryable transactions, required revisions for existing-resource mutations, and kept cleared-value recreation reachable without hidden revisions.
- Added active-definition scopes, stable owner morph aliases, and ambiguity checks for duplicate owner models.
- Added fail-closed reference authorization and identifier-only reference-list API serialization.
- Split definition creation and update DTOs and reduced the definition display DTO to output concerns.
- Hardened configurable validation, management API throttling, schema indexes, and doctor diagnostics.
- Rejected application morph-map and inheritance-ambiguous owner registrations before they can corrupt polymorphic resolution.
- Kept owner field reads lock-free while retaining explicit row locks inside mutation transactions.
- Bounded bulk synchronization and structured definition metadata, and removed test/build files from release archives.

## [1.0.0] - 2026-08-08

- Added registered owners and references with string-compatible identifiers.
- Added typed definition and value Actions, optimistic concurrency, and patch/replace synchronization.
- Added bounded structured validation and eligible localized definitions and values.
- Removed commerce-specific enums, access classes, and model assumptions.
