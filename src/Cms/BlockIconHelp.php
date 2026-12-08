<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Cms;

use Filagora\Cms\BlockTypes\BlockType;
use Filagora\Cms\BlockTypes\Fields\Field;
use Filagora\Cms\BlockTypes\Fields\Items;
use Filagora\Cms\BlockTypes\Fields\ScalarField;

/**
 * Tells editors where an icon class comes from: zen-cart.com loads the free Font Awesome icons.
 */
final class BlockIconHelp
{
    private const HELP = 'A Font Awesome free icon: find one at fontawesome.com/search and copy its two class names, for example fa-solid fa-users.';

    public static function apply(BlockType $type): BlockType
    {
        return $type->withFields(self::fields($type->fields));
    }

    /**
     * @param  list<Field>  $fields
     * @return list<Field>
     */
    private static function fields(array $fields): array
    {
        return array_map(static fn (Field $field): Field => match (true) {
            $field instanceof Items => $field->withFields(self::fields($field->fields)),
            $field instanceof ScalarField && $field->key === 'icon_class' => $field->withHelp(self::HELP),
            default => $field,
        }, $fields);
    }
}
