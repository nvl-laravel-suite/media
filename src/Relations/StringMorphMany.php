<?php

declare(strict_types=1);

namespace Nvl\Media\Relations;

use Illuminate\Database\Eloquent\Model;
use Nvl\Support\Relations\StringMorphMany as BaseStringMorphMany;

/**
 * A morph-many relation whose foreign identifier is normalized to text.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BaseStringMorphMany<TRelatedModel, TDeclaringModel>
 */
final class StringMorphMany extends BaseStringMorphMany {}
