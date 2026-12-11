<?php

declare(strict_types=1);

use Filagora\Cms\BlockTypes\BlockTypeRegistry;
use Filagora\Cms\BlockTypes\Fields\Field;
use Filagora\Cms\BlockTypes\Fields\Items;
use Filagora\Cms\BlockTypes\Fields\Media;

/** planning #72: a provider's logo is picked from the media library, and Logo HTML says it is advanced. */
function providerItemFields(): array
{
    $items = collect(app(BlockTypeRegistry::class)->get('provider_grid')->fields)->first(fn (Field $f): bool => $f instanceof Items);

    return collect($items->fields)->keyBy('key')->all();
}

it('picks the provider logo from the media library', function () {
    $logo = providerItemFields()['image_asset_id'] ?? null;

    expect($logo)->toBeInstanceOf(Media::class)
        ->and($logo->assetKey)->toBe('image_asset_id')
        ->and($logo->urlKey)->toBe('image_url');
});

it('keeps a logo saved as an address showing until a library image replaces it', function () {
    $logo = providerItemFields()['image_asset_id'];

    expect($logo->normalize(['image_url' => ' https://example.test/logo.png ']))
        ->toBe(['image_asset_id' => null, 'image_url' => 'https://example.test/logo.png'])
        ->and($logo->hydrate(['image_url' => 'https://example.test/logo.png'])['image_url'])->toBe('https://example.test/logo.png');
});

it('marks Logo HTML as advanced and says when to leave it blank', function () {
    $html = providerItemFields()['logo_html'];

    expect($html->label)->toContain('advanced')->and($html->help)->toContain('Leave this blank');
});
