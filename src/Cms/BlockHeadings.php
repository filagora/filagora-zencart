<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Cms;

use Filagora\Cms\BlockTypes\BlockType;
use Filagora\Cms\BlockTypes\Fields\Field;

/**
 * The heading, sub-heading and heading alignment every block form on zen-cart.com starts with.
 * A type that already had a `title` keeps that key, as one of the two: the page heroes' title is
 * their heading, any other title is a sub-heading. The new values are `heading` or `subheading`,
 * and `heading_align`.
 */
final class BlockHeadings
{
    /** The types whose title is the page's main heading. */
    public const PAGE_HEROES = ['home_hero', 'about_hero', 'services_hero', 'donation_hero', 'promo_hero'];

    /** The choice that leaves the headings where the block's design puts them. */
    public const ALIGN_AS_DESIGNED = 'default';

    private const HEADING = 'Heading (h1)';

    private const SUBHEADING = 'Sub-heading (h2)';

    public static function titleIsHeading(string $type): bool
    {
        return in_array($type, self::PAGE_HEROES, true);
    }

    public static function apply(BlockType $type): BlockType
    {
        $title = null;
        $own = [];

        foreach ($type->fields as $field) {
            if ($field->key === 'title') {
                $title = $field;
            } else {
                // The panels' `subtitle` is a line of text under the title, not a heading.
                $own[] = $field->key === 'subtitle' ? $field->relabel('Tagline') : $field;
            }
        }

        $hero = self::titleIsHeading($type->key);

        return $type->withFields([
            $title !== null && $hero ? $title->relabel(self::HEADING) : Field::text('heading', self::HEADING),
            $title !== null && ! $hero ? $title->relabel(self::SUBHEADING) : Field::text('subheading', self::SUBHEADING),
            Field::select('heading_align', 'Heading alignment', [
                self::ALIGN_AS_DESIGNED => 'As the block is designed',
                'left' => 'Left',
                'center' => 'Centre',
                'right' => 'Right',
            ], self::ALIGN_AS_DESIGNED),
            ...$own,
        ]);
    }
}
