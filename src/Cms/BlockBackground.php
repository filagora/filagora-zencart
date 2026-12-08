<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Cms;

use Filagora\Cms\BlockTypes\BlockType;
use Filagora\Cms\BlockTypes\Fields\Field;

/**
 * The background choice at the end of every block form on zen-cart.com, stored as `background`.
 */
final class BlockBackground
{
    /** The choice that leaves the block's own design. */
    public const AS_IS = 'default';

    /** The types whose own theme already chooses the background. */
    public const THEMED = ['cta_band'];

    public static function apply(BlockType $type): BlockType
    {
        if (in_array($type->key, self::THEMED, true)) {
            return $type;
        }

        return $type->withFields([
            ...$type->fields,
            Field::select('background', 'Background', [self::AS_IS => 'As is', 'white' => 'White', 'none' => 'None'], self::AS_IS),
        ]);
    }
}
