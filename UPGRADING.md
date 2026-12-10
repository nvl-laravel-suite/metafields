# Upgrading NVL Metafields

## Major 8

Major 8 targets PHP 8.4 and Laravel 13, removes the retired `nvl/ownership` integration, and retains the native service architecture introduced in family 7. Upgrade required NVL peers together to `^8.0`.

## NVL Light: family 7

Light requires PHP 8.4 and Laravel 13. Replace retired package Actions, transport DTOs, HTTP endpoints and generated frontend types with host-owned adapters around the native services documented in [README.md](README.md). Models remain ordinary Eloquent models; domain operations retain their documented policies, validation, locks and lifecycle guarantees. Pass explicit admitted actors and configure optional integrations deliberately.

Upgrade the selected family together. Preserve stored identities, migration ownership, source connections, queue state and operation recovery journals. Review and apply the relevant storage/adoption procedure before accepting writes; installing new code alone does not migrate existing data.

Apply `2026_11_01_183342_nvl_metafields_index_definition_owner_type.php` to the canonical Metafields connection. It adds non-unique definition-first lookup support without changing owner uniqueness or retained rows, honors configured table names, and skips already-covered indexes. The index remains on rollback. Remove it through a reviewed schema change.

Before permanently deleting a registered owner, adopt the explicit `MetafieldValues::purgeBeforeOwnerDeletion($owner, $actor)` lifecycle. This requires a dedicated `metafields.purge` grant, `PurgeOwnerValues`, normal owner mutation and every retained definition's `DeleteOwnerValue` policy. Host implementations matching `MetafieldAbility` must decide the new capability deliberately. Start a transaction on the exact owner/value source, invoke the service while the owner still exists (soft-deleted owners are supported), and permanently delete the owner within that same transaction. If host deletion is refused or cancelled, throw so the transaction rolls back. Do not call this for ordinary soft deletion or commit cleanup before later deleting the owner. Aliases and independent transactions do not provide atomicity. Existing raw deletion hooks and mass SQL deletes bypass this contract; no automatic destructive hooks are installed.

Bind `MetafieldDiagnosticAccess` explicitly to permit the bounded Doctor reference sample for `SystemActor::Background`; its default skips inspection. This read-only seam does not invoke global Gate hooks for a background enum. Use the sample to identify unresolved visible references before reusing historical keys. It retains host scopes and never proves global orphan absence or grants permission to purge by a raw identifier. Keep previously orphaned identities quarantined for reviewed host recovery; do not recreate records or grant background authority merely to bypass these checks.

Host policies and model observers must preserve the writer PDO and transaction boundary. Lifecycle cleanup checks that boundary after authorization and immediately before deletion SQL; it never reconnects a disconnected source or commits or replaces the host's transaction. A changed source fails closed. The host must abort its original deletion transaction on failure.

Value writes now require the owner authorization boundary as well as `metafields.write`. Grant `MutateOwner` and, for clears, `DeleteOwnerValue` through `MetafieldAuthorization` or `authorization.owner_ability`; the default adapter requires the owner's `update` policy. Policies receive canonical persisted owners, with write checks inside the owner lock.

Each sync item must explicitly select `value`, `translations`, or true `clear`. Remove conflicting keys instead of supplying unused nulls. Neutral nullable fields accept explicit `value => null`; missing values never clear a field. Supply `expected_revision` for existing rows and `translation_mode` only alongside `translations`. No schema migration is required for these changes.

Legacy Metafield adoption can now run as `php artisan nvl:adopt metafields plan|apply|verify|activate <manifest.json>`. The manifest is a JSON object with `locale` plus the source options `LegacyMetafieldImporter` takes (`connection`, `owner_types`, `owner_morphs`, `owner_ids`, `reference_types`, `reference_ids`). Enable `nvl-core.adoption.migrations.enabled` and migrate the core adoption tables on the Metafields connection first. Adoption runs through nvl:adopt with reviewed, checkpointed batches and an explicit activate step. Committed batches survive a failure. Keep writers stopped until verify and activate pass. `LegacyMetafieldImporter::plan()`, `apply()` and `verify()` keep their behaviour and signatures.

### Unreleased

Apply `2026_11_16_120000_nvl_metafields_limit_assignment_uniqueness_to_active_rows.php` on the canonical Metafields connection. On PostgreSQL and SQLite it drops `metafield_definition_assignments_unique` and creates `nvl_metafields_active_assignment_identity_unique` on `(definition_id, owner_type) WHERE deleted_at IS NULL`. Existing rows are unchanged. Rollback refuses while deleted and active assignment generations share an owner type; resolve that history first.

Definition updates now refuse to change `namespace`, `key` or `assignment.ownerType` while the definition has values, with a validation error on that field. Renaming would break handle callers, and moving the owner type would orphan stored values. Omit those fields, or send their current values, to keep them. To move or rename a field that has values, create a new definition and migrate the values in host code.

Definition input also refuses a `namespace.key` handle longer than 255 characters. Catalog imports apply the same limit. Shorten existing requests that relied on the database to reject the handle.

Reference values supplied as integers or padded strings are stored as their trimmed string ID. Blank optional numbers are stored as null. Values written before this release with a null `referenced_id` cannot be recovered by the package; set them again. Stored blank numeric text no longer matches numeric `whereNvlMetafield()` comparisons on SQLite, where it used to compare as zero.

Custom adapters for `nvl:adopt` are unaffected by this package. The bundled Metafield adapter implements `assertCheckpoint()`, so resuming a failed `apply --run` checks that every staged row behind each checkpoint still matches. Restore a missing or changed staged row, or start a new run on a clean target, when a resume reports that a checkpoint is not staged.

## Historical upgrade notes

The following sections describe pre-Light releases and their old APIs, compatibility windows and commands. They remain useful for understanding existing installations, but are not Light setup instructions. The old Tenancy bridge, DTO/Action contracts, package HTTP and type generation are retired in Light.

## 6.0.1 consolidation patch

This package requires Core 6.0.1 or later and, when installed, Ownership 6.0.1 or later. Ownership remains optional. Update the installed NVL dependency closure together so Composer can select compatible patches.

This patch introduces no schema migration or data conversion. Keep existing model subclasses, ownership declarations, adoption cursors and queued payloads. Existing source transactions, immutable owner checks and legacy exception contracts are retained. Deploy with the normal configuration-cache rebuild and worker restart; a completed adoption does not need to be repeated.

## Major 6 ownership rollout

Resolve configured definition/value subclasses and exact host resources; enforce canonical definition, owner and reference ownership during native adoption and reads/writes. Keep shared source catalogs explicit and reference mappings complete.

Upgrade the selected NVL dependency closure together to `^6.0`. Ordinary unowned hosts retain the default unscoped declarations and need no ownership context. For isolation, use the installed Ownership README and UPGRADING guide, exact configured subclasses and reviewed adoption before accepting traffic. Disabling or removing Ownership is not rollback; Core retains durable denial guards. Keep existing tenant IDs and migration history. The explicit Tenancy bridge remains deprecated through major 6; its retirement is a separate reviewed migration no earlier than major 7.


## Consumer contracts, committed events and runtime policy (5.x)

Prefer focused public interfaces in constructor injection; native implementations remain container defaults and host prebindings win. Returned models are documented identity/data handles: use package contracts for reads/writes and capability-specific batch readers instead of direct package queries. Enable the shipped Core PHPStan include in your host; do not invoke the suite workbench static audit command in a consumer.

Events now carry immutable schemaVersion=1 and scalar/DTO snapshots. Replace model-bearing event fields with the IDs listed in [events](docs/events.md); load only through an authorized public reader when needed. Only six declared legacy `*Event` names are retained as PHP aliases for major 5, removal no earlier than major 6. Migrate exact imports/listeners/fakes to canonical names, replace suffix wildcard patterns explicitly, drain old queued payloads, rebuild event caches and restart workers. Framework Verified/PasswordReset remain native classes. Source-connection callbacks are process-local after-commit publication, not a durable outbox or exactly-once delivery.

Package failures have a marker and optional response metadata. Opt into Core's JSON renderer deliberately; preserve existing host handlers and request-locale selection. Missing required host adapters produce `binding_required`/500; genuine configured authorization denial retains native handling. See the README error table and required-bindings section where applicable.

Factories ship in runtime package mappings for host tests. Ordinary make may persist parents; withoutParents()->make creates detached fixtures. Supply persisted native owners/parents and active tenants explicitly, retain source revisions, and never treat a factory row as a real storage/provider/workflow effect. Core's optional installer publishes common config without enabling features; strict Doctor and explicit deployment cache/worker steps belong in the host release process. The PHP 8.4/Laravel 13 local Dagger release gate and fresh public Composer installation passed for 5.0.0. Additional compatibility legs need separate evidence; hosts must verify their own adoption.


## Bounded authorized batch reads

Replace per-owner read loops with the bound `ListAuthorizedOwnersMetafieldsContract`.
Bind a query-free `MetafieldBatchAuthorization` SQL adapter explicitly; single-owner
Gate callbacks cannot prove batch visibility and raise an actionable package
exception. An active authorization implementation that also implements the batch
contract is compatible; explicit host bindings take precedence.

The reader reloads owners with host scopes and active tenant boundaries. Result
keys use native morph types and normalized keys as JSON objects, with order separate.
Absent/deleted owners, foreign storage and denied/missing stored or default references
fail closed. Assignment aliases and existing single-owner APIs retain their semantics.

Respect the 100-input, 100-definition-per-type, 10,000-value, 1,000-reference and
ten-locale ceilings. `whereNvlMetafield` compares stored scalar values only;
missing/default-only fields never match. Legacy filters remain available. New host
filters admit live owners only. Removing global scopes or using `withTrashed()`
does not remove native `SoftDeletes` exclusion; custom deleted-at columns are honored.
Non-SoftDeletes owners retain their existing behavior. Caller OR predicates stay
inside the mandatory guards, and UNION queries fail before definition lookup.
Host filters require active assigned filterable definitions and an explicit SQL policy;
localized/reference/structured comparisons reject unsupported adapters. SQLite
execution and PostgreSQL SQL generation are covered; native execution
on supported versions remains a family release gate.

## Tenant ownership adoption

Tenancy remains disabled by default. Register every concrete owner and reference
target as a Foundation tenant resource, take a pre-cutover backup, and review
shared legacy definitions before preparing the `metafields` adapter. Shared
definitions are copied per canonical owner tenant with assignments, locale rows,
defaults, archived/deleted history, and remapped values; ambiguous or unmapped
references deny activation.

Run expand, bounded backfill, verify, and activate under maintenance. Source or
schema repair that preserves the prepared mapping may resume. If any assignment,
split, destination UUID, or target tenant changes, restore and create a new
reviewed prepare. Never claim that removing tenant columns is rollback after
tenant-local duplicate handles exist. Platform grants authorize copy only and
must never be used as live definition/reference access.

## Upgrading to 1.0

Version 1.0 replaces fixed owner enums and consumer access classes with explicit registries and Actions.

1. Set `nvl-metafields.migrations.enabled=false` for existing tables.
2. Run `php artisan nvl:metafields:doctor --strict --format=json`.
3. Register unique owner-model aliases and stable reference aliases.
4. Bind `MetafieldAuthorization` and `MetafieldReferenceAuthorization`, or configure their Gate abilities.
5. Convert incompatible polymorphic owner identifiers to the registered morph aliases in an application-owned bridge.
6. Move textual localized values into dedicated translation rows.
7. Replace direct row writes with create/update DTOs and Actions. Supply expected revisions for definition updates/deletes and existing value updates/clears.
8. Replace the legacy owner-value index with `metafields_owner_definition_unique` ordered by owner type, owner identifier, and definition identifier.

Validate row counts, handles, assignments, references, localized values, and rollback before enabling management routes.

## Shared owner registry compatibility

Declare owner classes in `nvl-core.owners`, for example `'owners' => [Article::class]`, and reference the same model class from each package capability. Laravel's `getMorphClass()` is the stored owner identity: it returns the host-authored morph alias or the FQCN when no map exists. Core declarations and package allowlists do not add or enforce a host morph map and do not grant authorization.

Legacy alias references remain read compatibility during major 5 and remain deprecated in major 6. A legacy configured alias must agree with the model's current `getMorphClass()`; mismatches are diagnostics and require a host decision. Doctor can inspect declared package owner columns for stored-versus-current identities without rewriting them. If the host introduces or changes its morph map, review and convert only the affected stored columns and reconcile host relationships before cutover. No automatic owner-data conversion or `nvl:owners:upgrade` is provided. Rebuild configuration caches and restart workers after the coordinated change.

## Shared Doctor integration

The loaded package provider now contributes its existing inspection checks to Core's `nvl:doctor --strict --format=json`. In family 7, register `Nvl\Support\Providers\DoctorServiceProvider` in the host first; it is not auto-discovered. The package command remains available. The shared gate fails errors and, in strict mode, warnings; no data upgrade is required for diagnostics.

## Next major: isolated schema identities

This is a breaking schema identity change. Back up storage and migration history, pause writes/workers, install this code with automatic package migrations disabled, and select one owner for migrations (vendor or published).

The `nvl:schema:*` commands ship through the 6.x line only. Family 7 does not register them, so complete this step before upgrading to 7.

```sh
php artisan nvl:doctor --strict --format=json
php artisan nvl:schema:upgrade --package=metafields --claim-legacy --migration-owner=vendor --dry-run --format=json
php artisan nvl:schema:upgrade --package=metafields --claim-legacy --migration-owner=vendor --format=json
```

The command validates released columns and relational keys plus creating migration history, renames owned legacy tables to the effective `tables.*` targets and rewrites exact package migration identities while retaining batches and unrelated host records. It refuses foreign/incomplete shapes and conflicting targets. Explicit old table mappings retain those names; remove them when choosing new defaults. A second run is empty.

Declare each published path and canonical identity explicitly in `nvl-core.migrations.published`; retimestamped history also needs an exact `legacy` mapping. Use `--migration-owner=vendor` after manually archiving declared copies outside loaded paths, or `--migration-owner=published` after manually replacing executable copies with current migration code and disabling vendor loading. The plan verifies ownership and preserves batches; checksums do not automatically claim files. Modified host copies remain host-owned. No migration files or stored morph types are rewritten.

DDL transactions are per connection. Inspect dry-run warnings for split storage; after a failure, inspect completed steps before resuming. Schema-qualified rename targets require an explicit host schema move first. Re-enable your selected migration owner, run `nvl:schema:preflight` with the same selected paths and connection, then migrate remaining package changes and rerun Doctor before resuming writes. See the suite upgrade guide for shared owner/locale inputs, Core option defaults and one-major deprecation rules.

## Tagged consumer PHP boundary

Use source `@api` workflows, extension contracts, and value types for application integration. Direct use of untagged implementations or `@internal` members is unsupported. This classification keeps existing concrete Action signatures and runtime behavior; it does not authorize package model persistence, ad hoc queries, relation traversal, or generic model serialization. Returned models are identity/result handles with only the explicitly declared in-memory read fields described in the README.

`HasMetafields::metafields()` are internal storage or lifecycle seams. Migrate direct traversal, eager/lazy loading, and aggregate queries to the package authorized read Actions or explicit C1 host scopes/adapters. Native host queries and opted-in Translatable behavior remain supported.

`OwnerMetafieldField::fromAssignment` is an internal projector. Use `ListAuthorizedOwnerMetafieldsAction` for an authorized owner read or the bounded `ListAuthorizedOwnersMetafieldsContract` for owner lists rather than reading assignment/definition/value relationships yourself.

## Major 5 workflow injection

Replace host constructor dependencies on selected concrete Actions with their focused `Nvl\Metafields\Contracts\*Contract` equivalents listed in the README. Existing equivalent workflow contracts are reused. Native concrete constructors, qualifiers, argument defaults, result types, and execution behavior remain compatible. Internal package Action/service chains retain their existing concrete dependencies.

Default workflow registrations use `bindIf`, retaining host interfaces/instances registered before discovery. Register substitutes at the interface key; newly resolved host services receive late replacements. Substituting a workflow does not exercise the native authorization, storage, or lifecycle invariants, which require the owning integration coverage.

The six existing mutation interfaces and C1 batched reader are reused. Their native value/owner/revision semantics remain in the implementations; formerly unconditional mutation interface defaults become conditional.
