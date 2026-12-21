<?php

declare(strict_types=1);

namespace WpTexy;

use function apply_filters;
use function array_filter;
use function array_values;
use function function_exists;
use function is_array;
use function is_string;

/**
 * Effective list of Texy post types.
 *
 * The only place that combines the settings with the `wp_texy_post_types`
 * filter. Used by Plugin (editors, metabox, rendering) and the public API.
 */
final class PostTypes
{
    public const FILTER = 'wp_texy_post_types';

    /**
     * @return list<string>
     */
    public static function effective(Settings $settings): array
    {
        $defaults = $settings->postTypes();

        if (!function_exists('apply_filters')) {
            return $defaults;
        }

        $types = apply_filters(self::FILTER, $defaults);

        if (!is_array($types)) {
            return $defaults;
        }

        $filtered = array_values(array_filter($types, 'is_string'));

        return $filtered === [] ? $defaults : $filtered;
    }
}
