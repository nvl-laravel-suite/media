# Command reference

All Media commands return `0` on success and non-zero when validation, diagnostics, storage, processing, or safety checks fail.

## `nvl:media:doctor`

Read-only installation and deployment diagnostics:

```bash
php artisan nvl:media:doctor
php artisan nvl:media:doctor --production --strict
php artisan nvl:media:doctor --strict --format=json
```

- `--production`: forces production checks outside production; without it the doctor detects the application environment, as uploads do. Production checks enforce production schema/index, disk, remote-source, scanner, lock, queue, optional-dependency, delivery-policy and multipart requirements.
- `--strict`: treats failed warnings as failures.
- `--format=text|json`: human table or machine-readable output.

Checks package tables/columns/indexes, allowlisted disks and exception-enabled writes, representative live Media object paths under the configured root folder, delivery modes and lifetime bounds, optional S3 dependencies, image drivers/encoders, durable queue timing, remote cURL/bounds, multi-node locks, authorization/scanner bindings, and multipart recovery/attestation. Soft-deleted Media rows are diagnostic tombstones and do not participate in `storage.persisted_paths`, because canonical deletion may intentionally remove their objects. Disabled multipart is valid; enabled multipart must use a recoverable gateway, central locks, and scanner attestation. Run it after configuration cache is built and before accepting traffic. The provider registers no HTTP routes; Doctor does not certify authentication or authorization in consumer endpoints. Test those in the host application.

## `nvl:media:adopt-spatie`

Maps a staged Spatie-style media table into package media, association, translation, and variation rows. It is a non-mutating dry run unless `--apply` is explicit:

```bash
php artisan nvl:media:adopt-spatie --source=media_spatie_legacy --format=json
php artisan nvl:media:adopt-spatie \
  --source=media_spatie_legacy \
  --translations=media_translations_legacy \
  --variations=media_variations_legacy \
  --uploader-type='App\Models\User' \
  --apply
```

- `--source=`: staged legacy media table. It must differ from the configured canonical media table.
- `--translations=` / `--variations=`: optional staged companion tables with `id` and `media_id`; variations must expose a persisted `storage_path` or `path`.
- `--uploader-type=`: fallback morph type only when a legacy row already has `uploaded_by` but no type.
- `--locale=en`: fallback locale for translation rows without one.
- `--apply`: insert deterministic, idempotent target rows. The source tables are never changed or dropped.
- `--format=text|json`: reconciliation table or machine-readable result.

The importer accepts UUID identifiers directly and derives stable UUIDs for integer/string legacy keys. It maps `model_type`, `model_id`, and `collection_name` into package associations; carries lifecycle, visibility, uploader, metadata, translations, and variations; computes missing digests from backing objects; and reconciles source versus matched target counts. Apply is refused when any row cannot map or any original/variation object is missing.

Standard Spatie paths map to `<legacy id>/<file_name>`. If adopted rows already store complete disk-relative folders, set `NVL_MEDIA_ROOT_FOLDER=` before dry-run. If the desired target uses the default `media` prefix, move and verify the physical objects first rather than changing metadata alone.

## `nvl:media:reconcile`

Storage and delivery verification. It is read-only by default:

```bash
php artisan nvl:media:reconcile --disk=s3 --sample=250
php artisan nvl:media:reconcile --production --disk=s3 --orphans
php artisan nvl:media:reconcile --disk=s3 --live-write --cleanup
php artisan nvl:media:reconcile --disk=s3 --cleanup-orphans --older-than=1440
php artisan nvl:media:reconcile --production --disk=s3 --cleanup-orphans --older-than=1440 --force
```

- `--disk=`: disk to inspect; defaults to `nvl-media.disk`.
- `--sample=50`: maximum media records to inspect; must be positive.
- `--public-private-routes` / `--routes`: probe the effective delivery URL contract for each sampled original and variation, including direct, authenticated, signed application and provider temporary modes. It does not make HTTP requests to verify endpoint responses.
- `--include-trashed`: include soft-deleted media.
- `--orphans`: inventory paginated objects below the selected disk prefix (`root_folders[disk]`, then `root_folder`) and admitted owner partition that are not referenced by live media.
- `--cleanup-orphans`: explicitly delete only age-eligible orphan candidates.
- `--older-than=<minutes>`: minimum candidate age in minutes; recent objects remain protected. Defaults to `nvl-media.reconciliation.orphan_age_minutes` (1440).
- `--force`: required with `--cleanup-orphans` in production.
- `--require-records`: fail when the selected disk has no rows.
- `--production`: enables route verification and record requirement, prohibits live-write probes, and requires `--force` for orphan cleanup.
- `--live-write`: create/read/delete a temporary health object. Never combine with production.
- `--cleanup`: explicitly remove the temporary probe.
- `--no-write`: assert read-only operation; incompatible with `--live-write` and `--cleanup-orphans`.

Whole-disk orphan deletion is always refused when no disk/owner prefix exists. Root-level Media still supports record-based checks and deletion. `restrict_to_root=false` permits read-only whole-disk orphan inventory.

Capability URL probes use `SystemActor::Background` with the disk's validated `maximum_ttl`; the host must explicitly authorize Download for that actor. They never fetch the remote URL. Disabled visibility/mode policies fail the probe, including for persisted records.

Use live writes only in a controlled non-production probe. Reconciliation remains read-only unless `--live-write` or `--cleanup-orphans` is explicit. Objects with unavailable/unreliable age metadata are always retained and reported. Objects referenced only by soft-deleted media are cleanup candidates, but their database tombstones remain for diagnosis.

### Missing-binary incident recovery

A strict Doctor failure for a live row in `storage.persisted_paths` is a data incident, not
permission to delete database records. Start with read-only diagnostics:

```bash
php artisan nvl:media:doctor --strict --format=json
php artisan nvl:media:reconcile --production --disk=private
```

Replace `private` with the affected row's disk. Verify that disk's
`root_folders` entry or `root_folder` fallback, the row's persisted folder and
hash, backups or object-store history, and every association/current use. Restore
the original object whenever possible. An intentional relocation must use the
Media relocation or migration API; never update a persisted path directly. If
the binary is unrecoverable, require an explicit business decision before
removing associations or the media record. Never automate
`nvl:media:reconcile --cleanup-orphans` as a replacement for legacy cleanup.

## `nvl:media:multipart:prune`

Idempotently aborts unfinished provider uploads that require cleanup and records their persisted session as `aborted`:

```bash
php artisan nvl:media:multipart:prune
php artisan nvl:media:multipart:prune --limit=500
```

- `--limit=500`: maximum cleanup candidates processed in one invocation.

Candidates include expired `initiated`/`completing` sessions, legacy sessions already marked `expired`, and failed initiations whose provider cleanup remains pending. Successful cleanup clears encrypted provider state and records the terminal reason. Run this on a schedule wherever multipart sessions are enabled and the configured recoverable gateway and central lock store are available. Provider cleanup failures remain retryable, are logged, and produce a non-zero exit status.

The host owns that schedule. When `nvl-media.multipart.enabled=true`, use:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('nvl:media:multipart:prune')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();
```

Configure Laravel's scheduler mutex cache to use one shared lock store across
every application node. Multipart schedule readiness is irrelevant while
multipart is disabled.

## `nvl:media:owner-slots:prune`

Deletes only completed or failed owner-slot idempotency rows older than the
retention cutoff, using deterministic bounded database chunks:

```bash
php artisan nvl:media:owner-slots:prune
php artisan nvl:media:owner-slots:prune --days=7 --chunk=500
```

- `--days=`: retention cutoff in days; defaults to
  `nvl-media.owner_slots.idempotency.retention_days` and is bounded to 1-36,500.
- `--chunk=`: rows per delete chunk; defaults to
  `nvl-media.owner_slots.idempotency.prune_chunk` and cannot exceed 1,000.
- `--force`: in production only, permits `--days` shorter than configured
  retention. It is unnecessary for normal configured-retention pruning.

Processing rows are never deleted. The host owns the schedule; use one shared
scheduler lock in multi-node deployments:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('nvl:media:owner-slots:prune')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();
```

## `nvl:media:regenerate`

Regenerates the variations each matching media record resolves, exactly as upload and replacement do: enabled global presets and the `optimized` output conversion, then the slot and model conversions of its associations, then the definitions persisted with its upload, which win. Records the configured image driver cannot decode (SVG and ICO under GD) are skipped on both paths:

```bash
php artisan nvl:media:regenerate --dry-run
php artisan nvl:media:regenerate --preset=thumb --preset=medium --disk=s3 --force
php artisan nvl:media:regenerate --preset=thumb --sync --force
```

- `--type=image`: media type filter; images are the conversion-capable default.
- `--disk=`: storage disk filter.
- `--preset=*`: one or more variation labels, such as a global preset, `optimized`, a slot or model conversion, or an upload definition; each is resolved with the precedence above, and a named global preset is regenerated even when disabled. Omitted means every definition the record resolves.
- `--after=Y-m-d`, `--before=Y-m-d`: inclusive created-at bounds.
- `--dry-run`: count and report without dispatching or writing.
- `--sync`: process inline; intended for small controlled batches.
- `--force`: skip confirmation.

Without `--sync`, one batch job is dispatched and it creates unique per-media/per-label jobs. With `--sync`, the command fails when no matching record resolves any of the requested labels. Monitor failed jobs and worker storage/memory. Run `doctor` first whenever encoder or queue configuration changed.

## `nvl:media:migrate-disk`

Moves objects between disks and updates media disk metadata, or rewrites folder metadata only:

```bash
php artisan nvl:media:migrate-disk --from=public --to=s3 --dry-run
php artisan nvl:media:migrate-disk --from=public --to=s3
php artisan nvl:media:migrate-disk --from=old --to=s3 --records-only --dry-run
php artisan nvl:media:migrate-disk --column=folder --from=legacy --to=library --on-disk=s3 --records-only --dry-run
```

- `--from=`, `--to=`: source/destination disk or folder-prefix value.
- `--column=disk|folder`: migration dimension.
- `--on-disk=`: optional disk scope for folder-prefix migrations.
- `--associable-type=*`, `--collection=*`: repeatable association filters.
- `--records-only`: update database metadata without physical copy; use only after an independently verified external copy. Required for folder migrations.
- `--dry-run`: inspect scope without writes.
- `--from-path=`: retained as a rejected legacy option; physical moves require a configured source disk.

Destination policies must admit each selected record's current visibility. Cross-disk copies stream data and verify the copied object before changing database metadata; canonical storage, visibility, revision and variation snapshots are rechecked under locks before the metadata swap. Without a surrounding transaction, sources are deleted inside the metadata transaction and any failure restores them. Run inside a caller's transaction, the command deletes sources only after that transaction commits, and deletes destination copies it created if that transaction rolls back. `--records-only` skips byte verification/copy and requires an independently verified destination copy. Association filters select media rows, not individual associations; shared rows move globally. Back up metadata, run dry-run, reconcile the source, perform the migration, then reconcile the destination.

Disk migration applies the destination disk root to originals and variations when roots differ, verifies copied bytes, and updates path metadata together with the disk. Equal roots preserve existing paths. Keep the source root configured until migration completes; `--records-only` assumes an external copy into the destination layout.

Folder migration (`--column=folder --records-only`) only replaces the exact `folder` prefix on each selected row, under that row's mutation lock. It never moves, copies or verifies objects, and it does not rewrite persisted paths: an original with a stored `storage_path` (written when native Ownership is active) and every variation keep their current object keys. An original without a stored path is read from the new folder afterwards, so either its object already exists there, or the folder change is matched by a root-folder change that leaves the resulting key unchanged (for example moving a `media/` prefix from `folder` into `root_folders`). Variation objects stay at their stored keys, so keep them in place; a later regeneration writes new variation objects next to the record's current original path and removes the superseded ones.

## Safe production sequence

```bash
php artisan nvl:media:doctor --production --strict --format=json
php artisan nvl:media:reconcile --production --disk=public --orphans
php artisan nvl:media:migrate-disk --from=public --to=s3 --dry-run
php artisan nvl:media:migrate-disk --from=public --to=s3
php artisan nvl:media:reconcile --production --disk=s3 --orphans
php artisan nvl:media:regenerate --disk=s3 --dry-run
php artisan nvl:media:regenerate --disk=s3 --force
```

Do not combine an object migration, naming-pattern change, full regeneration, and legacy cleanup into one irreversible deployment.
