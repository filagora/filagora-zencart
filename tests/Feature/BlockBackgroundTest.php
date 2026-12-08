<?php

declare(strict_types=1);

use Filagora\Cms\BlockTypes\BlockTypeRegistry;
use Filagora\Cms\BlockTypes\Fields\Field;
use Filagora\Cms\BlockTypes\Fields\ScalarField;

it('ends every block form with the background choice, except the band that has its own theme', function () {
    foreach (app(BlockTypeRegistry::class)->all() as $key => $type) {
        $last = $type->fields[array_key_last($type->fields)];

        if ($key === 'cta_band') {
            expect(array_map(fn (Field $field): string => $field->key, $type->fields))->not->toContain('background');

            continue;
        }

        assert($last instanceof ScalarField);

        expect($last->key)->toBe('background', $key)
            ->and($last->options)->toBe(['default' => 'As is', 'white' => 'White', 'none' => 'None'])
            ->and($last->default)->toBe('default');
    }
});
