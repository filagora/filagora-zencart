<?php

declare(strict_types=1);

use Filagora\Cms\BlockTypes\BlockTypeRegistry;
use Filagora\Cms\BlockTypes\Fields\Field;
use Filagora\ZenCart\Cms\BlockHeadings;

/** @return array<string, string> key => label, in form order */
function blockFormLabels(string $type): array
{
    $labels = [];

    foreach (app(BlockTypeRegistry::class)->get($type)->fields as $field) {
        $labels[$field->key] = $field->label;
    }

    return $labels;
}

it('starts every block form with a heading, a sub-heading and their alignment', function () {
    foreach (app(BlockTypeRegistry::class)->all() as $key => $type) {
        $first = array_map(fn (Field $field): string => $field->label, array_slice($type->fields, 0, 3));

        expect($first)->toBe(['Heading (h1)', 'Sub-heading (h2)', 'Heading alignment'], $key);
    }
});

it('uses a page hero\'s title as its heading', function (string $type) {
    expect(array_slice(array_keys(blockFormLabels($type)), 0, 3))->toBe(['title', 'subheading', 'heading_align'])
        ->and(blockFormLabels($type))->not->toHaveKey('heading')
        ->and(BlockHeadings::titleIsHeading($type))->toBeTrue();
})->with(BlockHeadings::PAGE_HEROES);

it('uses any other block\'s title as its sub-heading', function (string $type) {
    expect(array_slice(array_keys(blockFormLabels($type)), 0, 3))->toBe(['heading', 'title', 'heading_align'])
        ->and(blockFormLabels($type))->not->toHaveKey('subheading')
        ->and(BlockHeadings::titleIsHeading($type))->toBeFalse();
})->with(['hero', 'cta_band', 'accordion_list', 'donation_method', 'provider_grid', 'home_value_grid']);

it('gives a block with no title both headings', function (string $type) {
    expect(array_slice(array_keys(blockFormLabels($type)), 0, 3))->toBe(['heading', 'subheading', 'heading_align']);
})->with(['raw_html', 'image', 'gallery', 'card_grid', 'feature_list', 'embed', 'divider']);

it('calls the second title of the two panels a tagline', function () {
    expect(blockFormLabels('split_info_panel')['subtitle'])->toBe('Tagline')
        ->and(blockFormLabels('checklist_callout')['subtitle'])->toBe('Tagline');
});

it('keeps a block saved before the headings existed as it was, with them blank', function () {
    $type = app(BlockTypeRegistry::class)->get('accordion_list');
    $saved = $type->normalize($type->hydrate(['title' => 'Questions', 'body' => 'Text']));

    expect($saved)->toMatchArray(['heading' => '', 'title' => 'Questions', 'heading_align' => 'default', 'body' => 'Text']);
});
