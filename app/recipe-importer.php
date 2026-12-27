<?php

/**
 * Recipe importer: Recipes → Import in the admin.
 *
 * Takes a JSON file (or pasted JSON) and creates one Recipe post per entry.
 * The file is either a list of recipes, an object with a "recipes" list, or a
 * single recipe object.
 *
 *   {
 *     "recipes": [
 *       {
 *         "title": "Rigatoni alla Vodka",          required
 *         "slug": "rigatoni-alla-vodka",           optional, defaults to the title
 *         "intro": "Creamy, a little spicy…",      optional → excerpt
 *         "category": "Pasta",                     optional, or "categories": ["Pasta"]
 *         "tags": ["Pasta", "Italian"],            optional, any number
 *         "pinned": true,                          optional → adds the Pinned category
 *         "servings": "4 to 6",                    optional, a number or a line of text
 *         "prep_time": "10 min", "cook_time": "25 min", "total_time": "35 min", "level": "Easy",
 *         "ingredients": [
 *           "{1} lb rigatoni",                     braces mark amounts that scale
 *           { "qty": 2, "unit": "tbsp", "item": "olive oil" },
 *           { "group": "Sauce", "items": ["{1/3} cup tomato paste", "{1/4} cup vodka"] }
 *         ],
 *         "steps": ["Boil the pasta.", { "group": "Sauce", "items": ["…"] }],
 *         "notes": ["Leftovers reheat best in a pan."],
 *         "image": "https://example.com/photo.jpg", optional → featured image
 *         "order": 0                                optional → menu order
 *       }
 *     ]
 *   }
 *
 * Recipes are matched to existing posts by slug, then by title. By default an
 * existing recipe is skipped; "update" overwrites only the fields the file contains.
 */

namespace App;

const RECIPE_IMPORT_MAX_BYTES = 5 * MB_IN_BYTES;
const RECIPE_IMPORT_MAX_RECIPES = 500;

/* -------------------------------------------------------------------------
 | Normalising the file
 | ---------------------------------------------------------------------- */

/**
 * Decode an import file into a list of raw recipe arrays.
 *
 * @return array|\WP_Error
 */
function recipe_import_decode(string $json)
{
    // Strip a UTF-8 BOM, which json_decode rejects.
    $json = preg_replace('/^\xEF\xBB\xBF/', '', $json) ?? $json;

    if (trim($json) === '') {
        return new \WP_Error('recipe_import_empty', 'The file is empty.');
    }

    $data = json_decode($json, true, 32);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return new \WP_Error('recipe_import_json', 'That is not valid JSON: ' . json_last_error_msg() . '.');
    }

    if (is_array($data) && isset($data['recipes'])) {
        $data = $data['recipes'];
    } elseif (is_array($data) && isset($data['title'])) {
        $data = [$data];
    }

    if (! is_array($data) || ! array_is_list($data) || ! $data) {
        return new \WP_Error('recipe_import_shape', 'No recipes found. The file should be a list of recipes or an object with a "recipes" list.');
    }

    if (count($data) > RECIPE_IMPORT_MAX_RECIPES) {
        return new \WP_Error('recipe_import_count', sprintf('The file has %d recipes; the limit is %d per import.', count($data), RECIPE_IMPORT_MAX_RECIPES));
    }

    return $data;
}

/**
 * A quantity from a structured ingredient → the braces syntax.
 * 2 → "{2}", "1 1/2" → "{1 1/2}", "2-3" → "{2}–{3}". Anything else is kept as written.
 */
function recipe_import_qty($qty): string
{
    if (is_int($qty) || is_float($qty)) {
        return $qty > 0 ? '{' . rtrim(rtrim(number_format((float) $qty, 4, '.', ''), '0'), '.') . '}' : '';
    }

    $qty = recipe_clean_line($qty);
    if ($qty === '') {
        return '';
    }

    if (recipe_qty_value($qty) !== null) {
        return '{' . $qty . '}';
    }

    if (preg_match('/^(.+?)\s*(?:–|—|-|to)\s*(.+)$/u', $qty, $m) && recipe_qty_value($m[1]) !== null && recipe_qty_value($m[2]) !== null) {
        return '{' . trim($m[1]) . '}–{' . trim($m[2]) . '}';
    }

    return $qty;
}

/**
 * One entry of an "ingredients" / "steps" / "notes" list → stored lines.
 *
 * @return string[]
 */
function recipe_import_entry($entry, bool $structured): array
{
    if (is_scalar($entry)) {
        $line = recipe_clean_line($entry);

        return $line === '' ? [] : [$line];
    }

    if (! is_array($entry)) {
        return [];
    }

    // { "group": "Marinade", "items": [...] } or { "heading": "Marinade" }
    $heading = $entry['group'] ?? $entry['heading'] ?? $entry['section'] ?? null;
    if ($heading !== null || isset($entry['items'])) {
        $lines = [];
        $heading = recipe_clean_line(ltrim((string) (is_scalar($heading) ? $heading : ''), "# \t"));
        if ($heading !== '') {
            $lines[] = '# ' . $heading;
        }
        foreach ((array) ($entry['items'] ?? []) as $item) {
            foreach (recipe_import_entry($item, $structured) as $line) {
                // A group cannot contain another heading.
                $lines[] = ltrim($line, "# \t");
            }
        }

        return array_values(array_filter($lines, fn ($l) => $l !== ''));
    }

    // { "text": "…" }
    $text = $entry['text'] ?? $entry['step'] ?? $entry['note'] ?? null;
    if (! $structured || (is_scalar($text) && ! isset($entry['item']) && ! isset($entry['name']) && ! isset($entry['ingredient']))) {
        $line = recipe_clean_line($text ?? '');

        return $line === '' ? [] : [$line];
    }

    // { "qty": 2, "unit": "tbsp", "item": "olive oil", "note": "plus more to serve" }
    $item = recipe_clean_line($entry['item'] ?? $entry['name'] ?? $entry['ingredient'] ?? '');
    $parts = array_filter([
        recipe_import_qty($entry['qty'] ?? $entry['quantity'] ?? $entry['amount'] ?? ''),
        recipe_clean_line($entry['unit'] ?? ''),
        $item,
    ], fn ($p) => $p !== '');

    $line = implode(' ', $parts);
    $note = recipe_clean_line($entry['note'] ?? $entry['notes'] ?? '');
    if ($note !== '') {
        $line .= ($line !== '' ? ', ' : '') . $note;
    }

    return $line === '' ? [] : [$line];
}

/**
 * A whole list → the text stored in post meta (one entry per line).
 */
function recipe_import_lines($value, bool $structured = false): string
{
    // A single string may already be newline separated.
    $entries = is_string($value) ? (preg_split('/\R/u', $value) ?: []) : (array) $value;

    $lines = [];
    foreach ($entries as $entry) {
        array_push($lines, ...recipe_import_entry($entry, $structured));
    }

    return implode("\n", $lines);
}

/**
 * "Pasta", ["Pasta", "Beef"] or "Pasta, Beef" → unique clean names.
 *
 * @return string[]
 */
function recipe_import_names($value): array
{
    if (is_string($value)) {
        $value = explode(',', $value);
    }

    $names = [];
    foreach ((array) $value as $name) {
        $name = recipe_clean_line(is_array($name) ? ($name['name'] ?? '') : $name);
        if ($name !== '') {
            $names[strtolower($name)] ??= $name;
        }
    }

    return array_values($names);
}

/**
 * Validate one raw recipe. Only keys present in the file are returned, so an
 * update never blanks a field the file does not mention.
 *
 * @return array|\WP_Error
 */
function recipe_import_normalize($raw)
{
    if (! is_array($raw)) {
        return new \WP_Error('recipe_import_entry', 'Entry is not an object.');
    }

    $title = recipe_clean_line($raw['title'] ?? $raw['name'] ?? '');
    if ($title === '') {
        return new \WP_Error('recipe_import_title', 'Entry has no "title".');
    }

    $recipe = ['title' => $title];

    $slug = sanitize_title(recipe_clean_line($raw['slug'] ?? ''));
    $recipe['slug'] = $slug !== '' ? $slug : sanitize_title($title);

    foreach (['intro', 'description', 'excerpt'] as $key) {
        if (array_key_exists($key, $raw)) {
            $recipe['intro'] = recipe_clean_line(is_array($raw[$key]) ? implode(' ', $raw[$key]) : $raw[$key]);
            break;
        }
    }

    if (array_key_exists('category', $raw) || array_key_exists('categories', $raw)) {
        $recipe['categories'] = recipe_import_names($raw['categories'] ?? $raw['category']);
    }

    if (array_key_exists('tags', $raw)) {
        $recipe['tags'] = recipe_import_names($raw['tags']);
    }

    if (array_key_exists('pinned', $raw)) {
        $recipe['pinned'] = filter_var($raw['pinned'], FILTER_VALIDATE_BOOLEAN);
    }

    // Times, level and "serves" are one line each.
    $short = fn (string $text) => function_exists('mb_substr') ? mb_substr($text, 0, 160) : substr($text, 0, 160);

    if (array_key_exists('servings', $raw) || array_key_exists('serves', $raw)) {
        // A number, or the line as you would write it: "4 to 6", "2 as a main, 4 as a side".
        $servings = $raw['servings'] ?? $raw['serves'];
        $recipe['servings'] = is_scalar($servings) && $servings !== false ? $short(recipe_clean_line((string) $servings)) : '';
        if ($recipe['servings'] === '0') {
            $recipe['servings'] = '';
        }
    }

    foreach (['prep_time', 'cook_time', 'total_time', 'level'] as $key) {
        if (array_key_exists($key, $raw)) {
            $recipe[$key] = $short(recipe_clean_line($raw[$key]));
        }
    }

    if (array_key_exists('ingredients', $raw)) {
        $recipe['ingredients'] = recipe_import_lines($raw['ingredients'], true);
    }

    foreach (['steps', 'method', 'instructions', 'preparation'] as $key) {
        if (array_key_exists($key, $raw)) {
            $recipe['steps'] = recipe_import_lines($raw[$key]);
            break;
        }
    }

    if (array_key_exists('notes', $raw)) {
        $recipe['notes'] = ltrim(preg_replace('/^#+\s*/mu', '', recipe_import_lines($raw['notes'])) ?? '');
    }

    if (array_key_exists('icon', $raw)) {
        $recipe['icon'] = is_string($raw['icon']) ? trim($raw['icon']) : '';
    }

    $image = is_string($raw['image'] ?? null) ? trim($raw['image']) : '';
    if ($image !== '') {
        $recipe['image'] = esc_url_raw($image, ['http', 'https']);
    }

    if (isset($raw['order']) && is_numeric($raw['order'])) {
        $recipe['order'] = (int) $raw['order'];
    }

    return $recipe;
}

/* -------------------------------------------------------------------------
 | Writing recipes
 | ---------------------------------------------------------------------- */

/**
 * Find a recipe post by slug, then by exact title (any status except trash).
 */
function recipe_import_find(array $recipe): ?\WP_Post
{
    $post = get_page_by_path($recipe['slug'], OBJECT, RECIPE_POST_TYPE);
    if ($post instanceof \WP_Post && $post->post_status !== 'trash') {
        return $post;
    }

    $found = get_posts([
        'post_type' => RECIPE_POST_TYPE,
        'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
        'title' => $recipe['title'],
        'numberposts' => 1,
        'orderby' => 'ID',
        'order' => 'ASC',
    ]);

    return $found[0] ?? null;
}

/**
 * Names → term ids, creating terms that do not exist yet.
 *
 * @return int[]
 */
function recipe_import_term_ids(array $names, string $taxonomy): array
{
    $ids = [];
    foreach ($names as $name) {
        $term = get_term_by('name', $name, $taxonomy) ?: get_term_by('slug', sanitize_title($name), $taxonomy);
        if (! $term) {
            $created = wp_insert_term(wp_slash($name), $taxonomy);
            if (is_wp_error($created)) {
                continue;
            }
            $ids[] = (int) $created['term_id'];

            continue;
        }
        $ids[] = (int) $term->term_id;
    }

    return array_values(array_unique($ids));
}

/**
 * Download a photo and make it the featured image. Returns an error message or ''.
 */
function recipe_import_image(int $post_id, string $url, string $title): string
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $attachment = media_sideload_image($url, $post_id, $title, 'id');
    if (is_wp_error($attachment)) {
        return 'photo not imported (' . $attachment->get_error_message() . ')';
    }

    set_post_thumbnail($post_id, (int) $attachment);

    return '';
}

/**
 * Create or update one normalised recipe.
 *
 * @param  array{existing?: string, status?: string, dry_run?: bool}  $opts
 * @return array{status: string, title: string, id: int, message: string}
 */
function recipe_import_one(array $recipe, array $opts = []): array
{
    $mode = ($opts['existing'] ?? 'skip') === 'update' ? 'update' : 'skip';
    $post_status = ($opts['status'] ?? 'publish') === 'draft' ? 'draft' : 'publish';
    $dry_run = ! empty($opts['dry_run']);

    $result = ['status' => 'created', 'title' => $recipe['title'], 'id' => 0, 'message' => ''];
    $existing = recipe_import_find($recipe);

    if ($existing && $mode === 'skip') {
        return ['status' => 'skipped', 'id' => $existing->ID, 'message' => 'already exists'] + $result;
    }

    $counts = [];
    foreach (['ingredients' => 'ingredient', 'steps' => 'step', 'notes' => 'note'] as $key => $label) {
        $n = count(array_filter(recipe_lines($recipe[$key] ?? ''), fn ($l) => ! str_starts_with($l, '#')));
        if ($n) {
            $counts[] = $n . ' ' . $label . ($n === 1 ? '' : 's');
        }
    }
    $result['message'] = implode(', ', $counts);

    // Icons arrive as SVG code. Code that is not complete SVG is reported and
    // the recipe's current icon is left alone.
    if (($recipe['icon'] ?? '') !== '') {
        $recipe['icon'] = recipe_icon_svg($recipe['icon']);
        if ($recipe['icon'] === '') {
            $result['message'] .= ($result['message'] !== '' ? '; ' : '') . 'icon not set (not complete SVG code)';
            unset($recipe['icon']);
        }
    }
    $result['status'] = $existing ? 'updated' : 'created';

    if ($dry_run) {
        $result['id'] = $existing->ID ?? 0;
        $result['status'] = $existing ? 'would update' : 'would create';

        return $result;
    }

    $postarr = [
        'post_type' => RECIPE_POST_TYPE,
        'post_title' => wp_slash($recipe['title']),
    ];
    if (array_key_exists('intro', $recipe)) {
        $postarr['post_excerpt'] = wp_slash($recipe['intro']);
    }
    if (array_key_exists('order', $recipe)) {
        $postarr['menu_order'] = $recipe['order'];
    }

    if ($existing) {
        $postarr['ID'] = $existing->ID;
        $post_id = wp_update_post($postarr, true);
    } else {
        $postarr['post_name'] = $recipe['slug'];
        $postarr['post_status'] = $post_status;
        $post_id = wp_insert_post($postarr, true);
    }

    if (is_wp_error($post_id) || ! $post_id) {
        return ['status' => 'error', 'message' => is_wp_error($post_id) ? $post_id->get_error_message() : 'could not save the post'] + $result;
    }

    $post_id = (int) $post_id;
    $result['id'] = $post_id;

    foreach (RECIPE_META as $key => $meta_key) {
        if (! array_key_exists($key, $recipe)) {
            continue;
        }
        if ($recipe[$key] === '') {
            delete_post_meta($post_id, $meta_key);
            delete_post_meta($post_id, '_' . $meta_key);

            continue;
        }
        update_post_meta($post_id, $meta_key, wp_slash((string) $recipe[$key]));
        // ACF field reference, so the value is tied to its field in the editor.
        update_post_meta($post_id, '_' . $meta_key, 'field_' . $meta_key);
    }

    if (array_key_exists('tags', $recipe)) {
        wp_set_object_terms($post_id, recipe_import_term_ids($recipe['tags'], RECIPE_TAG_TAX), RECIPE_TAG_TAX, false);
    }

    // Categories and the Pinned flag live in the same taxonomy.
    if (array_key_exists('categories', $recipe) || array_key_exists('pinned', $recipe)) {
        $pinned_term = get_term_by('slug', RECIPE_PINNED_SLUG, RECIPE_CATEGORY_TAX);
        $pinned_id = $pinned_term ? (int) $pinned_term->term_id : 0;
        $current = wp_get_object_terms($post_id, RECIPE_CATEGORY_TAX, ['fields' => 'ids']);
        $current = is_wp_error($current) ? [] : array_map('intval', $current);

        $ids = array_key_exists('categories', $recipe)
            ? recipe_import_term_ids($recipe['categories'], RECIPE_CATEGORY_TAX)
            : array_values(array_diff($current, [$pinned_id]));

        // Was it pinned by the file's categories, or already pinned in WordPress?
        $pinned = array_key_exists('pinned', $recipe)
            ? $recipe['pinned']
            : ($pinned_id && (in_array($pinned_id, $ids, true) || in_array($pinned_id, $current, true)));

        $ids = array_values(array_diff($ids, [$pinned_id]));
        if ($pinned) {
            $ids = array_merge($ids, recipe_import_term_ids(['Pinned'], RECIPE_CATEGORY_TAX));
        }

        wp_set_object_terms($post_id, array_values(array_unique($ids)), RECIPE_CATEGORY_TAX, false);
    }

    if (! empty($recipe['image']) && ($mode === 'update' || ! has_post_thumbnail($post_id))) {
        $warning = recipe_import_image($post_id, $recipe['image'], $recipe['title']);
        if ($warning !== '') {
            $result['message'] .= ($result['message'] !== '' ? '; ' : '') . $warning;
        }
    }

    return $result;
}

/**
 * Import a whole JSON document.
 *
 * @return array|\WP_Error  One result row per entry in the file.
 */
function recipe_import_json(string $json, array $opts = [])
{
    $entries = recipe_import_decode($json);
    if (is_wp_error($entries)) {
        return $entries;
    }

    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    wp_defer_term_counting(true);

    $results = [];
    foreach ($entries as $i => $raw) {
        $recipe = recipe_import_normalize($raw);
        if (is_wp_error($recipe)) {
            $results[] = [
                'status' => 'error',
                'title' => is_array($raw) && is_scalar($raw['title'] ?? null) ? (string) $raw['title'] : 'Entry ' . ($i + 1),
                'id' => 0,
                'message' => $recipe->get_error_message(),
            ];

            continue;
        }

        $results[] = recipe_import_one($recipe, $opts);
    }

    wp_defer_term_counting(false);

    return $results;
}

/* -------------------------------------------------------------------------
 | Admin page
 | ---------------------------------------------------------------------- */

function recipe_import_url(): string
{
    return admin_url('edit.php?post_type=' . RECIPE_POST_TYPE . '&page=recipe-import');
}

function recipe_import_sample(): array
{
    return [
        'recipes' => [[
            'title' => 'Rigatoni alla Vodka',
            'intro' => 'Creamy, a little spicy, and done in the time it takes the pasta water to boil.',
            'category' => 'Pasta',
            'tags' => ['Pasta', 'Italian'],
            'pinned' => false,
            'icon' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8" shape-rendering="crispEdges"><rect x="1" y="2" width="6" height="1" fill="#c2412a"/><rect x="0" y="3" width="8" height="1" fill="#0a2f1e"/><rect x="1" y="4" width="6" height="2" fill="#ffffff"/><rect x="2" y="6" width="4" height="1" fill="#0a2f1e"/></svg>',
            'servings' => 4,
            'prep_time' => '10 min',
            'cook_time' => '25 min',
            'total_time' => '35 min',
            'level' => 'Easy',
            'ingredients' => [
                '{1} lb rigatoni',
                ['qty' => 2, 'unit' => 'tbsp', 'item' => 'olive oil'],
                ['group' => 'Sauce', 'items' => ['{1/3} cup tomato paste', '{1/4} cup vodka', '{3/4} cup heavy cream']],
                'Basil and flaky salt, to serve',
            ],
            'steps' => [
                'Bring a large pot of well-salted water to a boil. Cook the rigatoni 2 minutes short of the package time.',
                ['group' => 'Sauce', 'items' => ['Cook the tomato paste until brick red.', 'Pour in the vodka, then the cream.']],
                'Toss the pasta in the sauce until glossy.',
            ],
            'notes' => ['Leftovers reheat best in a pan with a few tablespoons of water.'],
            'image' => '',
        ]],
    ];
}

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=' . RECIPE_POST_TYPE,
        'Import Recipes',
        'Import',
        'manage_options',
        'recipe-import',
        __NAMESPACE__ . '\\recipe_render_import_page'
    );
});

function recipe_render_import_page(): void
{
    $key = 'lm_recipe_import_' . get_current_user_id();
    $report = get_transient($key);
    delete_transient($key);

    $labels = [
        'created' => ['Created', '#007017'],
        'updated' => ['Updated', '#007017'],
        'would create' => ['Would create', '#2271b1'],
        'would update' => ['Would update', '#2271b1'],
        'skipped' => ['Skipped', '#996800'],
        'error' => ['Error', '#b32d2e'],
    ];
    ?>
    <div class="wrap">
        <h1>Import Recipes</h1>

        <?php if (is_array($report) && ! empty($report['error'])): ?>
            <div class="notice notice-error"><p><?php echo esc_html($report['error']); ?></p></div>
        <?php elseif (is_array($report) && isset($report['results'])): ?>
            <?php
            $tally = array_count_values(array_column($report['results'], 'status'));
            $summary = implode(', ', array_map(fn ($s, $n) => $n . ' ' . strtolower($labels[$s][0] ?? $s), array_keys($tally), $tally));
            ?>
            <div class="notice notice-<?php echo empty($tally['error']) ? 'success' : 'warning'; ?>">
                <p>
                    <strong><?php echo ! empty($report['dry_run']) ? 'Check finished, nothing was saved.' : 'Import finished.'; ?></strong>
                    <?php echo esc_html($summary); ?>.
                    <?php if (empty($report['dry_run'])): ?>
                        <a href="<?php echo esc_url(recipe_archive_url()); ?>" target="_blank" rel="noopener">View the Recipes page</a>
                    <?php endif; ?>
                </p>
            </div>
            <table class="widefat striped" style="max-width:900px;margin-bottom:2em">
                <thead><tr><th style="width:130px">Result</th><th>Recipe</th><th>Details</th></tr></thead>
                <tbody>
                <?php foreach ($report['results'] as $row): [$label, $color] = $labels[$row['status']] ?? [$row['status'], 'inherit']; ?>
                    <tr>
                        <td><span style="color:<?php echo esc_attr($color); ?>"><?php echo esc_html($label); ?></span></td>
                        <td>
                            <?php if (! empty($row['id']) && get_post($row['id'])): ?>
                                <a href="<?php echo esc_url(get_edit_post_link($row['id'])); ?>"><?php echo esc_html($row['title']); ?></a>
                            <?php else: ?>
                                <?php echo esc_html($row['title']); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($row['message']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <p style="max-width:900px">Upload a <code>.json</code> file (or paste JSON) to create one recipe per entry. Categories and tags that do not exist yet are created. Recipes are matched to existing ones by slug, then by title.</p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" style="max-width:900px">
            <input type="hidden" name="action" value="recipe_import">
            <?php wp_nonce_field('recipe_import'); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="recipe_file">JSON file</label></th>
                    <td>
                        <input type="file" id="recipe_file" name="recipe_file" accept=".json,application/json">
                        <p class="description">Up to <?php echo esc_html(size_format(min(RECIPE_IMPORT_MAX_BYTES, wp_max_upload_size()))); ?>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recipe_json">Or paste JSON</label></th>
                    <td><textarea id="recipe_json" name="recipe_json" rows="6" class="large-text code" spellcheck="false"></textarea></td>
                </tr>
                <tr>
                    <th scope="row">If a recipe already exists</th>
                    <td>
                        <fieldset>
                            <label><input type="radio" name="existing" value="skip" checked> Skip it</label><br>
                            <label><input type="radio" name="existing" value="update"> Update it with the fields in the file</label>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="recipe_status">New recipes are</label></th>
                    <td>
                        <select id="recipe_status" name="status">
                            <option value="publish">Published</option>
                            <option value="draft">Drafts</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Check only</th>
                    <td><label><input type="checkbox" name="dry_run" value="1"> Read the file and report what would happen, without saving anything</label></td>
                </tr>
            </table>

            <?php submit_button('Import recipes'); ?>
        </form>

        <h2>File format</h2>
        <p style="max-width:900px">A list of recipes, or an object with a <code>recipes</code> list. Only <code>title</code> is required. <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=recipe_import_sample'), 'recipe_import_sample')); ?>">Download a sample file</a>.</p>
        <table class="widefat striped" style="max-width:900px">
            <thead><tr><th style="width:230px">Field</th><th>What it does</th></tr></thead>
            <tbody>
            <tr><td><code>title</code></td><td>Recipe name. <code>slug</code> is optional and defaults to the title.</td></tr>
            <tr><td><code>intro</code></td><td>Short description under the title.</td></tr>
            <tr><td><code>category</code> / <code>categories</code></td><td>The section the recipe belongs to, e.g. <code>"Pasta"</code>. Used for "More Pasta" on the recipe page.</td></tr>
            <tr><td><code>tags</code></td><td>Any number of tags, e.g. <code>["Pasta", "Beef"]</code>. Tags are the filter buttons on the Recipes page.</td></tr>
            <tr><td><code>pinned</code></td><td><code>true</code> puts the recipe in the <strong>Pinned</strong> category, which keeps it at the top of the Recipes page.</td></tr>
            <tr><td><code>servings</code></td><td>Optional. A number, or the line as you would write it: <code>"4 to 6"</code>, <code>"2 as a main, 4 as a side"</code>. The first number is who the ingredient amounts are written for and drives the "Serves" control; without one the page offers a ½× – 4× scale instead.</td></tr>
            <tr><td><code>prep_time</code>, <code>cook_time</code>, <code>total_time</code>, <code>level</code></td><td>Optional text, e.g. <code>"35 min"</code>, <code>"50 minutes, plus 30 minutes to marinate"</code>, <code>"Easy"</code>. On the page, the part before the first comma or bracket is shown large and the rest in small print under it.</td></tr>
            <tr><td><code>ingredients</code></td><td>A list. Each entry is a line of text, <code>{"qty": 2, "unit": "tbsp", "item": "olive oil"}</code>, or a sub-section <code>{"group": "Marinade", "items": [...]}</code>. In text, wrap amounts that should scale in braces: <code>"{2 1/2} lb short ribs"</code>, <code>"{1}–{2} tsp salt"</code>. Numbers outside braces never change.</td></tr>
            <tr><td><code>steps</code></td><td>A list of steps in order. Sub-sections work the same way: <code>{"group": "Sauce", "items": [...]}</code>.</td></tr>
            <tr><td><code>notes</code></td><td>A list of tips, variations and make-ahead notes.</td></tr>
            <tr><td><code>icon</code></td><td>Optional icon, shown on the card and the recipe page when there is no photo: the SVG code itself, as one string, e.g. <code>"&lt;svg viewBox=\"0 0 20 20\"&gt;…&lt;/svg&gt;"</code>. It is stored and printed as written, so only import files you trust.</td></tr>
            <tr><td><code>image</code></td><td>Optional photo URL. It is downloaded into the media library and set as the recipe photo.</td></tr>
            <tr><td><code>order</code></td><td>Optional number. Lower numbers come first on the Recipes page; recipes with the same number sort by title.</td></tr>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * Read the submitted JSON: the uploaded file wins over the textarea.
 *
 * @return string|\WP_Error
 */
function recipe_import_submitted_json()
{
    $file = $_FILES['recipe_file'] ?? null;

    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file($file['tmp_name'])) {
            return new \WP_Error('recipe_import_upload', 'The file could not be uploaded (error ' . (int) $file['error'] . ').');
        }
        if ($file['size'] > RECIPE_IMPORT_MAX_BYTES) {
            return new \WP_Error('recipe_import_size', 'The file is larger than ' . size_format(RECIPE_IMPORT_MAX_BYTES) . '.');
        }
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'json') {
            return new \WP_Error('recipe_import_type', 'Please upload a .json file.');
        }

        $json = file_get_contents($file['tmp_name']);

        return $json === false ? new \WP_Error('recipe_import_read', 'The uploaded file could not be read.') : $json;
    }

    $json = isset($_POST['recipe_json']) ? (string) wp_unslash($_POST['recipe_json']) : '';
    if (strlen($json) > RECIPE_IMPORT_MAX_BYTES) {
        return new \WP_Error('recipe_import_size', 'The pasted JSON is larger than ' . size_format(RECIPE_IMPORT_MAX_BYTES) . '.');
    }

    return trim($json) === '' ? new \WP_Error('recipe_import_empty', 'Choose a JSON file or paste JSON first.') : $json;
}

add_action('admin_post_recipe_import', function () {
    check_admin_referer('recipe_import');
    if (! current_user_can('manage_options')) {
        wp_die('Not allowed.');
    }

    $dry_run = ! empty($_POST['dry_run']);
    $json = recipe_import_submitted_json();
    $results = is_wp_error($json) ? $json : recipe_import_json($json, [
        'existing' => sanitize_key($_POST['existing'] ?? 'skip'),
        'status' => sanitize_key($_POST['status'] ?? 'publish'),
        'dry_run' => $dry_run,
    ]);

    $report = is_wp_error($results)
        ? ['error' => $results->get_error_message()]
        : ['results' => $results, 'dry_run' => $dry_run];

    set_transient('lm_recipe_import_' . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS);

    wp_safe_redirect(recipe_import_url());
    exit;
});

add_action('admin_post_recipe_import_sample', function () {
    check_admin_referer('recipe_import_sample');
    if (! current_user_can('manage_options')) {
        wp_die('Not allowed.');
    }

    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="recipes-sample.json"');
    echo wp_json_encode(recipe_import_sample(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});
