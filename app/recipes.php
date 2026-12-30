<?php

/**
 * Recipes: custom post type, taxonomies and the data helpers the
 * archive-recipe / single-recipe views read from.
 *
 * Data model (one Recipe post per recipe):
 *   title        → post title
 *   intro        → post excerpt
 *   photo        → featured image
 *   category     → "recipe_category" terms (the section it belongs to: Pasta, Main Dishes…)
 *   pinned       → the "Pinned" recipe_category term. Pinned recipes lead the archive.
 *                  Pinning is an editor decision; visitors cannot change it.
 *   tags         → "recipe_tag" terms (any number). These are the archive filter chips.
 *   servings     → meta "recipe_servings" (optional number)
 *   times/level  → meta "recipe_prep_time", "recipe_cook_time", "recipe_total_time", "recipe_level" (optional text)
 *   ingredients  → meta "recipe_ingredients" (plain text, one per line)
 *   method       → meta "recipe_steps" (plain text, one step per line)
 *   notes        → meta "recipe_notes" (plain text, one note per line)
 *
 * Ingredient / method syntax:
 *   - One entry per line. Blank lines are ignored.
 *   - A line starting with "# " is a sub-heading ("# Marinade").
 *   - In ingredients, wrap any amount that should scale with the servings
 *     control in curly braces: "{2 1/2} lb short ribs", "{1}–{2} tsp salt".
 *     Whole numbers, decimals and fractions (1/2, 1 1/2, ½, 2½) all work.
 *     Numbers left outside braces are never touched ("1 (15 oz) can").
 *
 * The fields are edited through the ACF group in acf-json/group_recipe.json but
 * are plain post meta, so the front end does not depend on ACF.
 */

namespace App;

/* -------------------------------------------------------------------------
 | Config
 | ---------------------------------------------------------------------- */

const RECIPE_POST_TYPE = 'recipe';
const RECIPE_CATEGORY_TAX = 'recipe_category';
const RECIPE_TAG_TAX = 'recipe_tag';
const RECIPE_PINNED_SLUG = 'pinned';
const RECIPE_ARCHIVE_SLUG = 'recipes';
const RECIPE_REWRITE_VERSION = '1'; // bump to flush rewrite rules once after a deploy

const RECIPE_META = [
    'servings' => 'recipe_servings',
    'prep_time' => 'recipe_prep_time',
    'cook_time' => 'recipe_cook_time',
    'total_time' => 'recipe_total_time',
    'level' => 'recipe_level',
    'ingredients' => 'recipe_ingredients',
    'steps' => 'recipe_steps',
    'notes' => 'recipe_notes',
    'icon' => 'recipe_icon',
];

/** The Photos gallery: attachment ids, in the order set in the editor. */
const RECIPE_PHOTOS_META = 'recipe_photos';

/** Sanity limit for one icon's SVG code. */
const RECIPE_SVG_MAX_BYTES = 100 * KB_IN_BYTES;

/** Words that are set in bold together with the amount in front of them. */
const RECIPE_UNITS = 'lbs?|pounds?|oz|ounces?|g|kg|ml|l|cups?|tbsp|tbs|tablespoons?|tsp|teaspoons?|cloves?|sprigs?|cans?|packets?|packages?|sticks?|pinch(?:es)?|quarts?|pints?|slices?|pieces?|bunch(?:es)?|stalks?|heads?|inch(?:es)?';

/** Spelled-out units that switch between singular and plural as the amount is rescaled. */
const RECIPE_UNIT_PLURALS = [
    'cup' => 'cups', 'tablespoon' => 'tablespoons', 'teaspoon' => 'teaspoons', 'pound' => 'pounds',
    'ounce' => 'ounces', 'clove' => 'cloves', 'sprig' => 'sprigs', 'can' => 'cans', 'packet' => 'packets',
    'package' => 'packages', 'stick' => 'sticks', 'pinch' => 'pinches', 'quart' => 'quarts', 'pint' => 'pints',
    'slice' => 'slices', 'piece' => 'pieces', 'bunch' => 'bunches', 'stalk' => 'stalks', 'head' => 'heads',
];

/* -------------------------------------------------------------------------
 | Post type + taxonomies
 | ---------------------------------------------------------------------- */

add_action('init', function () {
    register_post_type(RECIPE_POST_TYPE, [
        'labels' => [
            'name' => 'Recipes',
            'singular_name' => 'Recipe',
            'add_new' => 'Add Recipe',
            'add_new_item' => 'Add New Recipe',
            'edit_item' => 'Edit Recipe',
            'new_item' => 'New Recipe',
            'view_item' => 'View Recipe',
            'view_items' => 'View Recipes',
            'search_items' => 'Search Recipes',
            'not_found' => 'No recipes found',
            'not_found_in_trash' => 'No recipes in trash',
            'all_items' => 'All Recipes',
            'archives' => 'Recipes',
            'menu_name' => 'Recipes',
            'featured_image' => 'Photo',
            'set_featured_image' => 'Set photo',
            'remove_featured_image' => 'Remove photo',
            'use_featured_image' => 'Use as photo',
        ],
        'description' => 'Recipes shown on the Recipes archive.',
        'public' => true,
        'show_ui' => true,
        'show_in_menu' => true,
        'show_in_nav_menus' => false,
        'show_in_rest' => false, // classic edit screen so ACF + meta boxes render normally
        'exclude_from_search' => false,
        'has_archive' => RECIPE_ARCHIVE_SLUG,
        'rewrite' => ['slug' => RECIPE_ARCHIVE_SLUG, 'with_front' => true, 'feeds' => false],
        'menu_icon' => 'dashicons-carrot',
        'menu_position' => 22,
        'hierarchical' => false,
        'supports' => ['title', 'excerpt', 'thumbnail', 'page-attributes'],
        'capability_type' => 'post',
        'map_meta_cap' => true,
    ]);

    // Both taxonomies only drive the archive (filter chips, pinning, "More …");
    // they have no term pages of their own.
    $taxonomy = [
        'public' => false,
        'show_ui' => true,
        'show_admin_column' => true,
        'show_in_nav_menus' => false,
        'show_in_rest' => false,
        'show_tagcloud' => false,
        'rewrite' => false,
        'query_var' => false,
    ];

    register_taxonomy(RECIPE_CATEGORY_TAX, RECIPE_POST_TYPE, [
        'labels' => [
            'name' => 'Recipe Categories',
            'singular_name' => 'Recipe Category',
            'menu_name' => 'Categories',
            'all_items' => 'All Categories',
            'edit_item' => 'Edit Category',
            'add_new_item' => 'Add New Category',
            'search_items' => 'Search Categories',
        ],
        'description' => 'The section a recipe belongs to. Tick "Pinned" to keep a recipe at the top of the Recipes page.',
        'hierarchical' => true,
    ] + $taxonomy);

    register_taxonomy(RECIPE_TAG_TAX, RECIPE_POST_TYPE, [
        'labels' => [
            'name' => 'Recipe Tags',
            'singular_name' => 'Recipe Tag',
            'menu_name' => 'Tags',
            'all_items' => 'All Tags',
            'edit_item' => 'Edit Tag',
            'add_new_item' => 'Add New Tag',
            'search_items' => 'Search Tags',
        ],
        'description' => 'A recipe can have any number of tags. Tags are the filter buttons on the Recipes page.',
        'hierarchical' => false,
    ] + $taxonomy);

    // The Pinned category has to exist for editors to tick it.
    if (is_admin() && ! wp_doing_ajax() && ! term_exists(RECIPE_PINNED_SLUG, RECIPE_CATEGORY_TAX)) {
        wp_insert_term('Pinned', RECIPE_CATEGORY_TAX, [
            'slug' => RECIPE_PINNED_SLUG,
            'description' => 'Recipes in this category are pinned to the top of the Recipes page.',
        ]);
    }

}, 11);

/**
 * The theme has no activation step on deploy, so flush the rewrite rules once,
 * after every post type has been registered.
 */
add_action('init', function () {
    if (get_option('lm_recipes_rewrite_version') !== RECIPE_REWRITE_VERSION) {
        flush_rewrite_rules(false);
        update_option('lm_recipes_rewrite_version', RECIPE_REWRITE_VERSION, true);
    }
}, 999);

/**
 * The archive lists every recipe (filtering happens in the browser).
 */
add_action('pre_get_posts', function ($q) {
    if (is_admin() || ! $q->is_main_query() || ! $q->is_post_type_archive(RECIPE_POST_TYPE)) {
        return;
    }

    $q->set('posts_per_page', -1);
    $q->set('orderby', ['menu_order' => 'ASC', 'title' => 'ASC']);
    $q->set('no_found_rows', true);
});

/**
 * Admin list: sort by title by default rather than by date.
 */
add_action('pre_get_posts', function ($q) {
    if (! is_admin() || ! $q->is_main_query() || $q->get('post_type') !== RECIPE_POST_TYPE || $q->get('orderby')) {
        return;
    }

    $q->set('orderby', 'title');
    $q->set('order', 'ASC');
});

/* -------------------------------------------------------------------------
 | Text helpers
 | ---------------------------------------------------------------------- */

/**
 * Normalise one line of recipe text: plain text, single spaces, no control characters.
 * Recipe text is stored as written and escaped where it is printed.
 */
function recipe_clean_line($value): string
{
    if (! is_scalar($value)) {
        return '';
    }

    $line = wp_check_invalid_utf8((string) $value);
    $line = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $line) ?? '';
    $line = preg_replace('/\s+/u', ' ', $line) ?? '';

    return trim($line);
}

/**
 * WordPress hands back titles and term names with entities (&amp;, &#8217;).
 * Decode them so the views can escape everything the same way.
 */
function recipe_text($value): string
{
    return trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * Split a stored field into its non-empty lines.
 *
 * @return string[]
 */
function recipe_lines($raw): array
{
    if (! is_string($raw) || $raw === '') {
        return [];
    }

    $lines = preg_split('/\R/u', $raw) ?: [];

    return array_values(array_filter(array_map(__NAMESPACE__ . '\\recipe_clean_line', $lines), fn ($l) => $l !== ''));
}

/**
 * Lines → groups. A "# Heading" line starts a new group.
 *
 * @return array<int, array{heading: string, items: string[]}>
 */
function recipe_groups($raw): array
{
    $groups = [];
    $current = null;

    foreach (recipe_lines($raw) as $line) {
        if (preg_match('/^#+\s*(.+)$/u', $line, $m)) {
            if ($current !== null) {
                $groups[] = $current;
            }
            $current = ['heading' => trim($m[1]), 'items' => []];

            continue;
        }

        $current ??= ['heading' => '', 'items' => []];
        $current['items'][] = $line;
    }

    if ($current !== null) {
        $groups[] = $current;
    }

    return array_values(array_filter($groups, fn ($g) => $g['items'] || $g['heading'] !== ''));
}

/**
 * "2 1/2", "2½", "1/3", "0.5", "3" → float. Null when it is not an amount.
 */
function recipe_qty_value(string $token): ?float
{
    $token = trim(strtr($token, [
        '½' => ' 1/2', '⅓' => ' 1/3', '⅔' => ' 2/3', '¼' => ' 1/4', '¾' => ' 3/4',
        '⅛' => ' 1/8', '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8', '⅕' => ' 1/5', '⅙' => ' 1/6',
        '⁄' => '/', ',' => '.',
    ]));

    if ($token === '' || ! preg_match('/^(?:(\d+(?:\.\d+)?)(?:\s+|$))?(?:(\d+)\s*\/\s*(\d+))?$/', $token, $m)) {
        return null;
    }

    $whole = isset($m[1]) && $m[1] !== '' ? (float) $m[1] : 0.0;
    $frac = ! empty($m[3]) ? ((float) $m[2]) / ((float) $m[3]) : 0.0;
    $value = $whole + $frac;

    return $value > 0 ? $value : null;
}

/**
 * 2.5 → "2½". Mirrors formatQty() in resources/js/modules/recipes.js.
 */
function recipe_format_qty(float $n): string
{
    if ($n <= 0) {
        return '';
    }

    $fractions = [
        [0.0, ''], [0.125, '⅛'], [0.25, '¼'], [1 / 3, '⅓'], [0.375, '⅜'], [0.5, '½'],
        [0.625, '⅝'], [2 / 3, '⅔'], [0.75, '¾'], [0.875, '⅞'], [1.0, ''],
    ];

    $whole = (int) floor($n + 1e-9);
    $rest = $n - $whole;
    $best = $fractions[0];
    foreach ($fractions as $f) {
        if (abs($rest - $f[0]) < abs($rest - $best[0]) - 1e-9) {
            $best = $f;
        }
    }
    if ($best[0] === 1.0) {
        $whole++;
    }

    $out = ($whole ? (string) $whole : '') . $best[1];

    // Too small for a kitchen fraction: fall back to a short decimal.
    return $out !== '' ? $out : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

/**
 * Remove the scaling braces: "{2 1/2} lb" → "2 1/2 lb".
 */
function recipe_plain_ingredient(string $line): string
{
    return preg_replace('/\{([^{}]*)\}/u', '$1', $line) ?? $line;
}

/**
 * A unit word → its singular and plural spelling, keeping the writer's capitals
 * ("Cup" → ["Cup", "Cups"]). Null for abbreviations, which never change (tsp, oz, lb).
 *
 * @return array{0: string, 1: string}|null
 */
function recipe_unit_forms(string $unit): ?array
{
    $lower = strtolower($unit);
    $upper = $unit !== $lower && $unit === strtoupper($unit);

    foreach (RECIPE_UNIT_PLURALS as $one => $many) {
        $suffix = substr($many, strlen($one));
        if ($lower === $one) {
            return [$unit, $unit . ($upper ? strtoupper($suffix) : $suffix)];
        }
        if ($lower === $many) {
            return [substr($unit, 0, -strlen($suffix)), $unit];
        }
    }

    return null;
}

/**
 * One ingredient line → safe HTML. Amounts in braces become
 * <span class="rd-qty" data-qty="2.5">2½</span> (rescaled by the servings control),
 * and each amount plus the unit after it is wrapped in <strong>. Spelled-out
 * units carry both spellings so "1 cup" can become "2 cups".
 */
function recipe_ingredient_html(string $line): string
{
    $qty = '\{[^{}]*\}';
    $pattern = '/(?<amount>' . $qty . '(?:\s?(?:–|—|-|to)\s?' . $qty . ')?)(?:(?<gap>[\s-])(?<unit>' . RECIPE_UNITS . ')\b(?<dot>\.?))?/ui';

    $html = '';
    $offset = 0;

    if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            [$chunk, $pos] = $match[0];
            $html .= esc_html(substr($line, $offset, $pos - $offset));
            $offset = $pos + strlen($chunk);

            $amounts = 0;
            $inner = preg_replace_callback('/\{([^{}]*)\}|[^{}]+/u', function ($m) use (&$amounts) {
                if (! isset($m[1])) {
                    return esc_html($m[0]);
                }

                $value = recipe_qty_value($m[1]);
                if ($value === null) {
                    return esc_html($m[1]);
                }

                $amounts++;

                return sprintf(
                    '<span class="rd-qty" data-qty="%s">%s</span>',
                    esc_attr(rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.')),
                    esc_html(recipe_format_qty($value))
                );
            }, $match['amount'][0]);

            $unit = $match['unit'][0] ?? '';
            if ($unit !== '') {
                $forms = recipe_unit_forms($unit);
                $inner .= esc_html($match['gap'][0]) . ($forms && $amounts
                    ? sprintf('<span class="rd-unit" data-one="%s" data-many="%s">%s</span>', esc_attr($forms[0]), esc_attr($forms[1]), esc_html($unit))
                    : esc_html($unit)) . esc_html($match['dot'][0] ?? '');
            }

            // Braces around something that is not a number are just dropped.
            $html .= $amounts ? '<strong class="rd-amt">' . $inner . '</strong>' : $inner;
        }
    }

    return $html . esc_html(substr($line, $offset));
}

/* -------------------------------------------------------------------------
 | Recipe data for the views
 | ---------------------------------------------------------------------- */

function recipe_archive_url(): string
{
    return (string) get_post_type_archive_link(RECIPE_POST_TYPE);
}

/**
 * Archive URL with a tag chip pre-selected.
 */
function recipe_tag_url(string $slug): string
{
    return recipe_archive_url() . '#tag=' . rawurlencode($slug);
}

/**
 * Terms of a recipe as [['name' => …, 'slug' => …], …].
 */
function recipe_terms(int $post_id, string $taxonomy): array
{
    $terms = get_the_terms($post_id, $taxonomy);
    if (! is_array($terms)) {
        return [];
    }

    return array_values(array_map(fn ($t) => ['name' => recipe_text($t->name), 'slug' => $t->slug, 'id' => $t->term_id], $terms));
}

function recipe_is_pinned(int $post_id): bool
{
    return has_term(RECIPE_PINNED_SLUG, RECIPE_CATEGORY_TAX, $post_id);
}

/**
 * The section a recipe belongs to (its first category that is not "Pinned").
 */
function recipe_section(int $post_id): ?array
{
    foreach (recipe_terms($post_id, RECIPE_CATEGORY_TAX) as $term) {
        if ($term['slug'] !== RECIPE_PINNED_SLUG) {
            return $term;
        }
    }

    return null;
}

/**
 * The <svg>…</svg> part of what was pasted or imported, unchanged, or '' when
 * it is not complete, well-formed SVG. The code is printed straight into the
 * page, so a half-pasted tag would otherwise break the layout around it.
 */
function recipe_icon_svg($raw): string
{
    $raw = is_string($raw) ? trim($raw) : '';
    $start = stripos($raw, '<svg');
    $end = strripos($raw, '</svg>');
    if ($start === false || $end === false || $end < $start || strlen($raw) > RECIPE_SVG_MAX_BYTES) {
        return '';
    }

    // Drop anything around the drawing (an XML declaration, a doctype, comments).
    $svg = substr($raw, $start, $end + 6 - $start);

    if (class_exists('\DOMDocument')) {
        $doc = new \DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && $doc->documentElement?->localName === 'svg';
        libxml_clear_errors();
        libxml_use_internal_errors($errors);
        if (! $ok) {
            return '';
        }
    }

    return $svg;
}

/**
 * The recipe's icon as SVG code, or null when it has none.
 */
function recipe_icon(int $post_id): ?string
{
    $svg = recipe_icon_svg(get_post_meta($post_id, RECIPE_META['icon'], true));

    return $svg !== '' ? $svg : null;
}

/**
 * Icon markup for a template: decorative, sized by the wrapper's CSS class.
 */
function recipe_icon_html(?string $svg, string $class): string
{
    return $svg ? '<span class="' . esc_attr($class) . '" aria-hidden="true">' . $svg . '</span>' : '';
}

/**
 * Stable placeholder stripe (1–4) for recipes without a photo.
 */
function recipe_tone(int $post_id): int
{
    return ($post_id % 4) + 1;
}

function recipe_meta(int $post_id, string $key): string
{
    return trim((string) get_post_meta($post_id, RECIPE_META[$key], true));
}

/**
 * Short line under a card title: time and servings when known,
 * otherwise what the recipe is made of.
 */
function recipe_summary(int $post_id): string
{
    $parts = [];

    // Cards get the short form: "About 4¼ hours • Serves 2 to 3".
    $time = recipe_stat_parts(recipe_meta($post_id, 'total_time') ?: recipe_meta($post_id, 'cook_time'))[0];
    if ($time !== '') {
        $parts[] = $time;
    }

    $serves = recipe_stat_parts(recipe_meta($post_id, 'servings'), true)[0];
    if ($serves !== '') {
        $parts[] = 'Serves ' . lcfirst($serves);
    }

    if (! $parts) {
        $ingredients = array_sum(array_map(fn ($g) => count($g['items']), recipe_groups(get_post_meta($post_id, RECIPE_META['ingredients'], true))));
        $steps = array_sum(array_map(fn ($g) => count($g['items']), recipe_groups(get_post_meta($post_id, RECIPE_META['steps'], true))));

        if ($ingredients) {
            $parts[] = sprintf(_n('%d ingredient', '%d ingredients', $ingredients, 'sage'), $ingredients);
        }
        if ($steps) {
            $parts[] = sprintf(_n('%d step', '%d steps', $steps, 'sage'), $steps);
        }
    }

    return implode(' • ', $parts);
}

/**
 * Split a time or "serves" line into the part to show large and the rest:
 *   "About 4¼ hours, 3 of them unattended in the oven" → ["About 4¼ hours", "3 of them unattended in the oven"]
 *   "8 to 10 (makes about 40 empanadas)"               → ["8 to 10", "makes about 40 empanadas"]
 * Nothing is dropped; the two parts together are the whole line.
 *
 * @return array{0: string, 1: string}
 */
function recipe_stat_parts(string $text, bool $serves = false): array
{
    $text = trim($text);
    $pattern = $serves
        ? '/^((?:about\s+)?\d+(?:\s*(?:to|-|–)\s*\d+)?)(?=[\s,;(]|$)\s*(.*)$/iu' // the head count, then whatever qualifies it
        : '/^(.+?)(?:[,;]\s+|\s+(?=\())(.+)$/u';                          // up to the first comma, semicolon or bracket

    if (! preg_match($pattern, $text, $m)) {
        return [$text, ''];
    }

    $rest = ltrim($m[2], ",; \t");
    // "(makes about 40 empanadas)" reads better without its brackets on a line of its own.
    if (preg_match('/^\(([^()]*)\)$/u', $rest, $inner)) {
        $rest = $inner[1];
    }

    return [trim($m[1]), $rest];
}

/**
 * The head count that the ingredient amounts are written for: the first number
 * in the "serves" line ("4 to 6" → 4), or 0 when there is none.
 */
function recipe_serves_number(string $text): int
{
    return preg_match('/\d+/', $text, $m) ? min((int) $m[0], 48) : 0;
}

/**
 * What a card on the archive (or in "More …") needs.
 */
function recipe_card(\WP_Post|int $post): array
{
    $post = get_post($post);
    $id = $post->ID;
    $tags = recipe_terms($id, RECIPE_TAG_TAX);
    $section = recipe_section($id);
    $title = recipe_text(get_the_title($post));

    $search = array_merge([$title], array_column($tags, 'name'), $section ? [$section['name']] : []);

    return [
        'id' => $id,
        'title' => $title,
        'url' => get_permalink($post),
        'pinned' => recipe_is_pinned($id),
        'tags' => $tags,
        'section' => $section,
        'summary' => recipe_summary($id),
        'tone' => recipe_tone($id),
        'has_photo' => has_post_thumbnail($id),
        'icon' => recipe_icon($id),
        'search' => function_exists('mb_strtolower') ? mb_strtolower(implode(' ', $search)) : strtolower(implode(' ', $search)),
    ];
}

/**
 * Everything the archive view prints: cards (pinned first) and the tag chips.
 *
 * @param  \WP_Post[]  $posts  The main query's posts.
 */
function recipes_archive_data(array $posts): array
{
    $cards = array_map(__NAMESPACE__ . '\\recipe_card', $posts);

    // Stable partition: pinned first, each half keeps the query order.
    $cards = array_merge(
        array_values(array_filter($cards, fn ($c) => $c['pinned'])),
        array_values(array_filter($cards, fn ($c) => ! $c['pinned']))
    );

    // Chips: every tag in use, most used first.
    $chips = [];
    foreach ($cards as $card) {
        foreach ($card['tags'] as $tag) {
            $chips[$tag['slug']] ??= ['name' => $tag['name'], 'slug' => $tag['slug'], 'count' => 0];
            $chips[$tag['slug']]['count']++;
        }
    }
    uasort($chips, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

    return ['cards' => $cards, 'chips' => array_values($chips)];
}

/**
 * The recipe's extra photos (the Photos gallery field), in the editor's order.
 * The link opens the full image; the viewer on the page uses the same sizes.
 *
 * @return array<int, array{id: int, url: string, srcset: string, width: int, height: int, alt: string}>
 */
function recipe_photos(int $post_id, string $title = ''): array
{
    $ids = array_unique(array_filter(array_map('intval', (array) get_post_meta($post_id, RECIPE_PHOTOS_META, true))));
    $photos = [];

    foreach ($ids as $id) {
        $full = wp_attachment_is_image($id) ? wp_get_attachment_image_src($id, 'full') : false;
        if (! $full) {
            continue;
        }

        $alt = recipe_text(get_post_meta($id, '_wp_attachment_image_alt', true));
        $photos[] = [
            'id' => $id,
            'url' => $full[0],
            'srcset' => (string) wp_get_attachment_image_srcset($id, 'full'),
            'width' => (int) $full[1],
            'height' => (int) $full[2],
            'alt' => $alt !== '' ? $alt : trim($title . ' photo ' . (count($photos) + 1)),
        ];
    }

    return $photos;
}

/**
 * Everything the single view prints.
 */
function recipe_data(\WP_Post|int $post): array
{
    $post = get_post($post);
    $id = $post->ID;

    $ingredients = recipe_groups(get_post_meta($id, RECIPE_META['ingredients'], true));
    $steps = recipe_groups(get_post_meta($id, RECIPE_META['steps'], true));
    $notes = recipe_lines(get_post_meta($id, RECIPE_META['notes'], true));

    $scalable = false;
    foreach ($ingredients as &$group) {
        $group['items'] = array_map(function ($line) use (&$scalable) {
            $html = recipe_ingredient_html($line);
            $scalable = $scalable || str_contains($html, 'data-qty=');

            return $html;
        }, $group['items']);
    }
    unset($group);

    $stats = [];
    foreach (['prep_time' => 'Prep', 'cook_time' => 'Cooking time', 'total_time' => 'Total', 'servings' => 'Serves', 'level' => 'Level'] as $key => $label) {
        $value = recipe_meta($id, $key);
        if ($value !== '') {
            [$headline, $detail] = recipe_stat_parts($value, $key === 'servings');
            $stats[] = ['label' => $label, 'value' => $headline, 'detail' => $detail];
        }
    }

    $section = recipe_section($id);

    return [
        'id' => $id,
        'title' => recipe_text(get_the_title($post)),
        'intro' => recipe_text($post->post_excerpt),
        'tags' => recipe_terms($id, RECIPE_TAG_TAX),
        'section' => $section,
        'pinned' => recipe_is_pinned($id),
        'stats' => $stats,
        'servings' => recipe_serves_number(recipe_meta($id, 'servings')),
        'scalable' => $scalable,
        'ingredients' => $ingredients,
        'ingredient_count' => array_sum(array_map(fn ($g) => count($g['items']), $ingredients)),
        'steps' => $steps,
        'step_count' => array_sum(array_map(fn ($g) => count($g['items']), $steps)),
        'notes' => $notes,
        'tone' => recipe_tone($id),
        'has_photo' => has_post_thumbnail($id),
        'icon' => recipe_icon($id),
        'photos' => recipe_photos($id, recipe_text(get_the_title($post))),
        'related' => recipe_related($id, $section),
    ];
}

/**
 * Up to three other recipes from the same section, closest by shared tags.
 */
function recipe_related(int $post_id, ?array $section, int $limit = 3): array
{
    if (! $section) {
        return [];
    }

    $posts = get_posts([
        'post_type' => RECIPE_POST_TYPE,
        'post_status' => 'publish',
        'numberposts' => -1,
        'post__not_in' => [$post_id],
        'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'],
        'tax_query' => [[
            'taxonomy' => RECIPE_CATEGORY_TAX,
            'field' => 'term_id',
            'terms' => [$section['id']],
        ]],
    ]);

    if (! $posts) {
        return [];
    }

    $mine = array_column(recipe_terms($post_id, RECIPE_TAG_TAX), 'slug');
    $scored = [];
    foreach ($posts as $i => $p) {
        $shared = count(array_intersect($mine, array_column(recipe_terms($p->ID, RECIPE_TAG_TAX), 'slug')));
        $scored[] = [-$shared, $i, $p];
    }
    usort($scored, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    return array_map(fn ($row) => recipe_card($row[2]), array_slice($scored, 0, $limit));
}

/* -------------------------------------------------------------------------
 | Admin: list table
 | ---------------------------------------------------------------------- */

add_filter('manage_' . RECIPE_POST_TYPE . '_posts_columns', function ($cols) {
    $out = [];
    foreach ($cols as $key => $label) {
        if ($key === 'date') {
            $out['recipe_contents'] = 'Contents';
        }
        $out[$key] = $label;
    }

    return $out;
});

add_action('manage_' . RECIPE_POST_TYPE . '_posts_custom_column', function ($col, $post_id) {
    if ($col !== 'recipe_contents') {
        return;
    }

    $icon = recipe_icon((int) $post_id);
    if ($icon) {
        echo recipe_icon_html($icon, 'recipe-admin-icon');
    }

    $summary = recipe_summary((int) $post_id);
    echo $summary !== '' ? esc_html($summary) : '<span class="description">—</span>';
    if (recipe_is_pinned((int) $post_id)) {
        echo ' <span class="dashicons dashicons-admin-post" title="Pinned" style="color:#007074"></span>';
    }
}, 10, 2);

/* -------------------------------------------------------------------------
 | Admin: icon field
 | ---------------------------------------------------------------------- */

// Refuse a paste that is not complete SVG, with a message on the field.
add_filter('acf/validate_value/key=field_recipe_icon', function ($valid, $value) {
    // The submitted value may still carry WordPress's added slashes.
    return $valid === true && trim((string) $value) !== '' && recipe_icon_svg($value) === '' && recipe_icon_svg(wp_unslash($value)) === ''
        ? 'This is not complete SVG code. Paste all of it, from the opening svg tag to the closing one.'
        : $valid;
}, 10, 2);

// Show the saved icon under the code box.
add_action('acf/render_field/key=field_recipe_icon', function ($field) {
    echo recipe_icon_html(recipe_icon_svg($field['value'] ?? ''), 'recipe-admin-icon recipe-admin-icon--preview');
});

add_action('admin_head', function () {
    if ((get_current_screen()->post_type ?? '') !== RECIPE_POST_TYPE) {
        return;
    }
    echo '<style>.recipe-admin-icon{display:inline-block;width:28px;height:28px;margin-right:8px;vertical-align:middle}'
        . '.recipe-admin-icon svg{display:block;width:100%;height:100%}'
        . '.recipe-admin-icon--preview{display:block;width:80px;height:80px;margin:10px 0 0;padding:8px;background:#f3f0ea;border:1px solid #c3c4c7}</style>';
});

/* -------------------------------------------------------------------------
 | Home Screen app
 |
 | The recipe pages can be added to a phone's Home Screen and then open as
 | their own app (no browser bars), starting on the Recipes page. The app is
 | still this website, so new recipes appear without reinstalling anything.
 |
 | - Icon: resources/static/recipes-app/icon-*.png (the chef robot on $light).
 | - Opened that way, <html> gets the class "is-standalone"; _recipes.scss uses
 |   it to drop the links out to the rest of the site. Scripts can test the
 |   same class. The server cannot tell the two apart, so there is no PHP check.
 | ---------------------------------------------------------------------- */

const RECIPE_APP_NAME = 'Recipes';
const RECIPE_APP_COLOR = '#e3d9cf'; // $light in globals/_variables.scss

function recipe_is_recipe_page(): bool
{
    return is_post_type_archive(RECIPE_POST_TYPE) || is_singular(RECIPE_POST_TYPE);
}

function recipe_app_icon_url(int $size): string
{
    return get_theme_file_uri('public/build/recipes-app/icon-' . $size . '.png');
}

/**
 * The web app manifest. Built here rather than kept as a file because the
 * Recipes URL differs between local (/index.php/recipes/) and production.
 */
function recipe_app_manifest(): array
{
    $start = recipe_archive_url();

    return [
        'id' => $start,
        'name' => RECIPE_APP_NAME,
        'short_name' => RECIPE_APP_NAME,
        'start_url' => $start,
        'scope' => $start, // the archive and every recipe under it
        'display' => 'standalone',
        'background_color' => RECIPE_APP_COLOR,
        'theme_color' => RECIPE_APP_COLOR,
        'icons' => [
            ['src' => recipe_app_icon_url(192), 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => recipe_app_icon_url(512), 'sizes' => '512x512', 'type' => 'image/png'],
        ],
    ];
}

add_action('rest_api_init', function () {
    register_rest_route('luke/v1', '/recipes-app-manifest', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            $response = new \WP_REST_Response(recipe_app_manifest());
            $response->header('Content-Type', 'application/manifest+json; charset=utf-8');

            return $response;
        },
    ]);
});

add_action('wp_head', function () {
    if (! recipe_is_recipe_page()) {
        return;
    }

    printf('<link rel="manifest" href="%s">' . "\n", esc_url(rest_url('luke/v1/recipes-app-manifest')));
    echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
    echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
    printf('<meta name="apple-mobile-web-app-title" content="%s">' . "\n", esc_attr(RECIPE_APP_NAME));
    echo '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
    printf('<meta name="theme-color" content="%s">' . "\n", esc_attr(RECIPE_APP_COLOR));
    printf('<link rel="apple-touch-icon" sizes="180x180" href="%s">' . "\n", esc_url(recipe_app_icon_url(180)));

    // In the head so the class is there before anything is drawn.
    echo "<script>(function(){try{if(window.navigator.standalone===true||window.matchMedia('(display-mode: standalone)').matches){document.documentElement.classList.add('is-standalone')}}catch(e){}})();</script>\n";
}, 5);

// The site icon would otherwise offer a second Home Screen icon on recipe pages.
add_filter('site_icon_meta_tags', function ($tags) {
    if (! recipe_is_recipe_page()) {
        return $tags;
    }

    return array_values(array_filter((array) $tags, fn ($tag) => ! str_contains((string) $tag, 'apple-touch-icon')));
});
