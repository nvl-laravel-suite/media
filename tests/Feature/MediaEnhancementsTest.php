<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Nvl\Media\Enums\MediaMultipartStatus;
use Nvl\Media\Enums\MediaOwnerSlotOperationStatus;
use Nvl\Media\Enums\MediaOwnerSlotOperationType;
use Nvl\Media\Enums\MediaVisibility;
use Nvl\Media\Models\Media;
use Nvl\Media\Models\MediaAssociation;
use Nvl\Media\Models\MediaMultipartUpload;
use Nvl\Media\Models\MediaOwnerSlotOperation;
use Nvl\Media\Tests\Fixtures\DeletingMediaOwner;
use Nvl\Media\Tests\Fixtures\StandaloneMediaOwner;

beforeEach(function (): void {
    if (! Schema::hasTable('standalone_media_owners')) {
        Schema::create('standalone_media_owners', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }
});

it('cleans associations via DeletesMediaAssociationsOnOwnerDelete and prunes orphans while preserving media assets', function (): void {
    $media = Media::factory()->create();
    $deletingOwner = DeletingMediaOwner::query()->create(['name' => 'AutoDetach']);
    $autoAssociation = MediaAssociation::query()->create([
        'media_id' => $media->id,
        'associable_type' => $deletingOwner->getMorphClass(),
        'associable_id' => (string) $deletingOwner->getKey(),
        'collection' => 'gallery',
    ]);

    $deletingOwner->delete();
    expect(MediaAssociation::query()->whereKey($autoAssociation->id)->exists())->toBeFalse();
    expect(Media::query()->whereKey($media->id)->exists())->toBeTrue();

    // Orphaned association whose owner was deleted directly in DB.
    $orphanOwner = StandaloneMediaOwner::query()->create(['name' => 'Orphan']);
    $orphanAssociation = MediaAssociation::query()->create([
        'media_id' => $media->id,
        'associable_type' => $orphanOwner->getMorphClass(),
        'associable_id' => (string) $orphanOwner->getKey(),
        'collection' => 'gallery',
    ]);
    DB::table('standalone_media_owners')->where('id', $orphanOwner->id)->delete();

    expect(Artisan::call('nvl:media:prune-orphans', ['--dry-run' => true]))->toBe(0);
    expect(Artisan::output())->toContain('found 1 orphaned media association');
    expect(MediaAssociation::query()->whereKey($orphanAssociation->id)->exists())->toBeTrue();

    expect(Artisan::call('nvl:media:prune-orphans'))->toBe(0);
    expect(MediaAssociation::query()->whereKey($orphanAssociation->id)->exists())->toBeFalse();
    expect(Media::query()->whereKey($media->id)->exists())->toBeTrue();

    $doctorExit = Artisan::call('nvl:media:doctor', ['--json' => true]);
    expect(in_array($doctorExit, [0, 1], true))->toBeTrue();
    expect(json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR))->toBeArray()->toHaveKey('checks');
});

it('exposes MassPrunable scopes on MediaOwnerSlotOperation and MediaMultipartUpload', function (): void {
    $oldOp = MediaOwnerSlotOperation::query()->create([
        'idempotency_key' => (string) Str::uuid(),
        'owner_type' => StandaloneMediaOwner::class,
        'owner_id' => '1',
        'slot' => 'avatar',
        'operation' => MediaOwnerSlotOperationType::Replace,
        'request_hash' => hash('sha256', 'old'),
        'status' => MediaOwnerSlotOperationStatus::Completed,
    ]);
    DB::table($oldOp->getTable())->where('id', $oldOp->id)->update(['updated_at' => now()->subDays(20)]);

    $pendingOp = MediaOwnerSlotOperation::query()->create([
        'idempotency_key' => (string) Str::uuid(),
        'owner_type' => StandaloneMediaOwner::class,
        'owner_id' => '1',
        'slot' => 'avatar',
        'operation' => MediaOwnerSlotOperationType::Replace,
        'request_hash' => hash('sha256', 'pending'),
        'status' => MediaOwnerSlotOperationStatus::Processing,
    ]);
    DB::table($pendingOp->getTable())->where('id', $pendingOp->id)->update(['updated_at' => now()->subDays(20)]);

    expect((new MediaOwnerSlotOperation)->prunable()->pluck('id')->all())->toBe([$oldOp->id]);

    $abortedUpload = MediaMultipartUpload::query()->create([
        'disk' => 'local',
        'object_key' => 'uploads/aborted.bin',
        'object_key_hash' => hash('sha256', 'uploads/aborted.bin'),
        'display_filename' => 'aborted.bin',
        'canonical_extension' => 'bin',
        'declared_mime' => 'application/octet-stream',
        'expected_size' => 1024,
        'expected_checksum' => hash('sha256', 'payload'),
        'visibility' => MediaVisibility::Private,
        'expires_at' => now()->subDays(40),
        'part_size' => 1024,
        'expected_parts' => 1,
        'minimum_part_size' => 1024,
        'maximum_part_size' => 1024,
        'maximum_parts' => 1,
        'status' => MediaMultipartStatus::Aborted,
    ]);
    DB::table($abortedUpload->getTable())->where('id', $abortedUpload->id)->update(['updated_at' => now()->subDays(40)]);

    $pendingCleanupUpload = MediaMultipartUpload::query()->create([
        'disk' => 'local',
        'object_key' => 'uploads/pending.bin',
        'object_key_hash' => hash('sha256', 'uploads/pending.bin'),
        'display_filename' => 'pending.bin',
        'canonical_extension' => 'bin',
        'declared_mime' => 'application/octet-stream',
        'expected_size' => 1024,
        'expected_checksum' => hash('sha256', 'payload2'),
        'visibility' => MediaVisibility::Private,
        'expires_at' => now()->subDays(40),
        'part_size' => 1024,
        'expected_parts' => 1,
        'minimum_part_size' => 1024,
        'maximum_part_size' => 1024,
        'maximum_parts' => 1,
        'status' => MediaMultipartStatus::Failed,
        'failure_code' => 'provider_initiation_cleanup_pending',
    ]);
    DB::table($pendingCleanupUpload->getTable())->where('id', $pendingCleanupUpload->id)->update(['updated_at' => now()->subDays(40)]);

    expect((new MediaMultipartUpload)->prunable()->pluck('id')->all())->toBe([$abortedUpload->id]);
});
