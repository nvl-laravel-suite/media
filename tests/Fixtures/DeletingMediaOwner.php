<?php

declare(strict_types=1);

namespace Nvl\Media\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Nvl\Media\Traits\DeletesMediaAssociationsOnOwnerDelete;

/**
 * Hard-deleting media owner exercising DeletesMediaAssociationsOnOwnerDelete.
 */
final class DeletingMediaOwner extends Model
{
    use DeletesMediaAssociationsOnOwnerDelete;

    protected $table = 'standalone_media_owners';

    /** @var list<string> */
    protected $fillable = ['name'];
}
