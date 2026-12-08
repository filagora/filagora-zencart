<?php

declare(strict_types=1);

use Filagora\Cms\BlockTypes\BlockTypeRegistry;
use Filagora\Cms\BlockTypes\Fields\Field;
use Filagora\Cms\BlockTypes\Fields\Items;

/** @param list<Field> $fields @return list<Field> every icon class field, however deep */
function iconFields(array $fields): array
{
    $found = [];

    foreach ($fields as $field) {
        if ($field->key === 'icon_class') {
            $found[] = $field;
        } elseif ($field instanceof Items) {
            array_push($found, ...iconFields($field->fields));
        }
    }

    return $found;
}

it('says where an icon class comes from, on every block that asks for one', function () {
    $count = 0;

    foreach (app(BlockTypeRegistry::class)->all() as $key => $type) {
        foreach (iconFields($type->fields) as $field) {
            expect($field->help)->toContain('fontawesome.com/search')->toContain('fa-solid fa-users');
            $count++;
        }
    }

    expect($count)->toBeGreaterThan(4);
});
