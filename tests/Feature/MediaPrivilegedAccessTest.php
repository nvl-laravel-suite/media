<?php

declare(strict_types=1);
use Nvl\Media\Enums\MediaAbility;
use Nvl\Media\Models\Media;
use Nvl\Media\Services\MediaAccessService;
use Nvl\Media\Services\MediaPrivilegedAccess;
use Nvl\Media\Tests\Stubs\TestFallbackPermissionMediaUser;
use Nvl\Media\Tests\Stubs\TestPermissionMediaUser;

test('privileged access falls back to an explicitly implemented permission method', function (): void {
    config()->set('nvl-media.authorization.spatie_permission.enabled', true);
    config()->set('nvl-media.authorization.spatie_permission.global_roles', []);
    config()->set('nvl-media.authorization.spatie_permission.global_permission', '');
    config()->set('nvl-media.authorization.spatie_permission.ability_permissions.delete', 'media.delete-any');
    $actor = new TestFallbackPermissionMediaUser;
    expect(app(MediaPrivilegedAccess::class)->allows($actor, MediaAbility::Delete))->toBeTrue();
});
test('default bridge refuses even a namespaced cross-owner grant', function (): void {
    expect(config('nvl-media.authorization.spatie_permission.enabled'))->toBeFalse();
    $actor = (new TestPermissionMediaUser)->withMediaPermissions(['nvl.media.manage']);
    expect(app(MediaPrivilegedAccess::class)->allows($actor, MediaAbility::Delete))->toBeFalse();
});
test('explicit bridge requires namespaced grants rather than generic media permissions', function (): void {
    config(['nvl-media.authorization.spatie_permission.enabled' => true]);
    $actor = TestPermissionMediaUser::query()->create(['name' => 'Actor', 'email' => 'permission@example.test', 'password' => 'test'])->withMediaPermissions(['media.manage']);
    $privateMedia = new Media(['is_public' => false, 'uploaded_by' => 'other-owner', 'uploaded_by_type' => 'other-user']);
    expect(app(MediaAccessService::class)->allows($actor, MediaAbility::Delete, $privateMedia))->toBeFalse();
    $actor->withMediaPermissions(['nvl.media.manage']);
    expect(app(MediaAccessService::class)->allows($actor, MediaAbility::Delete, $privateMedia))->toBeTrue();
});
test('spatie privileged access never grants finalize_scan even with global role or permission', function (): void {
    config([
        'nvl-media.authorization.spatie_permission.enabled' => true,
        'nvl-media.authorization.spatie_permission.global_roles' => ['super-admin'],
        'nvl-media.authorization.spatie_permission.global_permission' => 'nvl.media.manage',
        'nvl-media.authorization.spatie_permission.ability_permissions.finalize_scan' => 'nvl.media.finalize-scan',
    ]);
    $actor = TestPermissionMediaUser::query()->create([
        'name' => 'Admin Uploader',
        'email' => 'admin-scan@example.test',
        'password' => 'test',
    ])->withMediaRoles(['super-admin'])->withMediaPermissions(['nvl.media.manage', 'nvl.media.finalize-scan']);
    $pendingMedia = new Media(['is_public' => false, 'uploaded_by' => (string) $actor->getKey(), 'uploaded_by_type' => $actor->getMorphClass()]);

    expect(app(MediaPrivilegedAccess::class)->allows($actor, MediaAbility::FinalizeScan))->toBeFalse()
        ->and(app(MediaAccessService::class)->allows($actor, MediaAbility::FinalizeScan, $pendingMedia))->toBeFalse();
});
