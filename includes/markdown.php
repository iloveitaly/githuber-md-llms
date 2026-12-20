<?php

declare(strict_types=1);

namespace GithuberMdLlms;

use Githuber\Post\Post_Meta;
use WP_Post;

defined('ABSPATH') || exit;

const MAX_DESCRIPTION_CHARS = 160;

const MIN_SENTENCE_CHARS = 40;

function render_post_document(WP_Post $post): string {
    $title = decode_plain_text(get_the_title($post));
    $permalink = (string) get_permalink($post);
    $date = (string) get_the_date('Y-m-d', $post);

    $frontmatter = [
        'title' => $title,
        'date' => $date,
        'url' => $permalink,
    ];

    $categories = get_term_names($post->ID, 'category');

    if ($categories !== []) {
        $frontmatter['categories'] = $categories;
    }

    $tags = get_term_names($post->ID, 'post_tag');

    if ($tags !== []) {
        $frontmatter['tags'] = $tags;
    }

    /**
     * Filter the YAML frontmatter fields emitted at the top of a .md post response.
     *
     * @param array<string, mixed> $frontmatter
     * @param WP_Post              $post
     */
    $frontmatter = (array) apply_filters('githuber_md_llms_frontmatter', $frontmatter, $post);

    $yaml = render_yaml_frontmatter($frontmatter);
    $body = extract_post_markdown($post);

    return $yaml . "\n\n# " . $title . "\n\n" . $body . "\n";
}

/**
 * @param array<string, mixed> $fields
 */
function render_yaml_frontmatter(array $fields): string {
    $lines = ['---'];

    foreach ($fields as $key => $value) {
        if (is_array($value)) {
            $encoded = array_map(static fn($item): string => format_yaml_string((string) $item), $value);
            $lines[] = $key . ': [' . implode(', ', $encoded) . ']';
            continue;
        }

        if ($key === 'date' || $key === 'url') {
            $lines[] = $key . ': ' . str_replace(["\r", "\n"], '', (string) $value);
            continue;
        }

        $lines[] = $key . ': ' . format_yaml_string((string) $value);
    }

    $lines[] = '---';

    return implode("\n", $lines);
}

function extract_post_markdown(WP_Post $post): string {
    $raw = trim((string) $post->post_content_filtered);

    if ($raw !== '' && has_active_markdown($post)) {
        return normalize_line_endings($raw);
    }

    $cache_key = POST_TRANSIENT_PREFIX . get_cache_version() . '_' . $post->ID . '_' . md5((string) $post->post_modified_gmt);
    $cached = get_transient($cache_key);

    if (is_string($cached)) {
        return $cached;
    }

    // skip the_content filters so plugin markup (lazy-load SVGs, TOC, anchor icons) does not pollute Markdown
    $html = wpautop(do_blocks((string) $post->post_content));
    $markdown = trim(normalize_line_endings(convert_html_to_markdown($html, $post)));

    set_transient($cache_key, $markdown, DAY_IN_SECONDS);

    return $markdown;
}

// avoid serving stale post_content_filtered on posts switched back to the rich editor
function has_active_markdown(WP_Post $post): bool {
    if (class_exists(Post_Meta::class)) {
        return Post_Meta::is_markdown_active($post->ID, $post->post_type);
    }

    return (string) get_post_meta($post->ID, '_is_githuber_markdown_enabled', true) !== 'no';
}

// convert legacy HTML-only posts using a filter override, available HtmlConverter, or lightweight fallback
function convert_html_to_markdown(string $html, WP_Post $post): string {
    $custom = apply_filters('githuber_md_llms_convert_html', null, $html, $post);

    if (is_string($custom)) {
        return $custom;
    }

    $converter_classes = [
        '\Githuber\Vendor\League\HTMLToMarkdown\HtmlConverter',
        '\League\HTMLToMarkdown\HtmlConverter',
    ];

    foreach ($converter_classes as $class) {
        if (! class_exists($class)) {
            continue;
        }

        $converter = new $class([
            'strip_tags' => true,
            'header_style' => 'atx',
        ]);

        return (string) $converter->convert($html);
    }

    return convert_html_fallback($html);
}

function convert_html_fallback(string $html): string {
    $text = preg_replace('/<h([1-6])[^>]*>(.*?)<\/h\1>/is', "\n\n" . '### $2' . "\n\n", $html);
    $text = preg_replace('/<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '[$2]($1)', (string) $text);
    $text = preg_replace('/<\/p>|<br\s*\/?>/i', "\n\n", (string) $text);
    $text = wp_strip_all_tags((string) $text);
    $text = decode_plain_text($text);

    return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
}

function write_llms_index_file(string $path): int {
    $lines = build_llms_header_lines(true);

    foreach (get_supported_post_types() as $post_type) {
        $orderby = $post_type === 'page' ? 'menu_order title' : 'date';
        $order = $post_type === 'page' ? 'ASC' : 'DESC';
        $entries = fetch_indexable_entries($post_type, $orderby, $order);

        if ($entries === []) {
            continue;
        }

        $post_type_obj = get_post_type_object($post_type);
        $heading = $post_type_obj && isset($post_type_obj->labels->name)
            ? (string) $post_type_obj->labels->name
            : ucfirst($post_type);

        $lines[] = '';
        $lines[] = '## ' . $heading;
        $lines[] = '';

        foreach ($entries as $entry) {
            $lines[] = format_llms_entry($entry);
        }
    }

    return write_cache_file_atomically($path, implode("\n", $lines) . "\n");
}

// stream each rendered section directly to disk so large sites avoid holding the full file in RAM
function write_llms_full_file(string $path): int {
    ensure_cache_dir();

    $tmp = $path . '.tmp.' . wp_generate_password(8, false);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming large file to uploads cache
    $handle = fopen($tmp, 'wb');
    assert($handle !== false, 'Failed to open temporary llms-full.txt file for writing');

    $bytes = (int) fwrite($handle, implode("\n", build_llms_header_lines(false)));

    foreach (get_supported_post_types() as $post_type) {
        $orderby = $post_type === 'page' ? 'menu_order title' : 'date';
        $order = $post_type === 'page' ? 'ASC' : 'DESC';
        $entries = fetch_indexable_entries($post_type, $orderby, $order);

        foreach ($entries as $entry) {
            $chunk = "\n\n---\n\n" . format_llms_full_section($entry);
            $bytes += (int) fwrite($handle, $chunk);
        }
    }

    $bytes += (int) fwrite($handle, "\n");
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing streamed cache file
    fclose($handle);

    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace of cache file
    rename($tmp, $path);

    return $bytes;
}

function write_cache_file_atomically(string $path, string $content): int {
    ensure_cache_dir();

    $tmp = $path . '.tmp.' . wp_generate_password(8, false);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- atomic write to uploads cache
    $bytes = file_put_contents($tmp, $content, LOCK_EX);
    assert(is_int($bytes), 'Failed to write cache file');

    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace of cache file
    rename($tmp, $path);

    return $bytes;
}

function ensure_cache_dir(): void {
    $dir = get_cache_dir();

    if (! is_dir($dir)) {
        wp_mkdir_p($dir);
    }

    $guard = trailingslashit($dir) . 'index.php';

    if (! file_exists($guard)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- prevent directory listing
        file_put_contents($guard, "<?php // Silence is golden.\n", LOCK_EX);
    }
}

// rough heuristic of ~4 bytes per token for English Markdown
function estimate_token_count(int $bytes): int {
    return (int) ceil($bytes / 4);
}

/**
 * @return string[]
 */
function build_llms_header_lines(bool $include_full_link = false): array {
    $site_name = decode_plain_text((string) get_bloginfo('name'));
    $description = decode_plain_text((string) get_bloginfo('description'));
    $intro_note = trim(normalize_line_endings(get_plugin_settings()['intro_note']));

    $lines = ['# ' . $site_name];

    if ($description !== '') {
        $lines[] = '';
        $lines[] = '> ' . $description;
    }

    $lines[] = '';
    $lines[] = 'Base URL: ' . trailingslashit(home_url('/'));

    if ($intro_note !== '') {
        $lines[] = '';
        $lines[] = demote_preamble_headings($intro_note);
    }

    if ($include_full_link && is_endpoint_enabled('enable_llms_full_txt')) {
        $lines[] = '';
        $lines[] = 'Full Markdown archive: [llms-full.txt](' . home_url('/llms-full.txt') . ')';
    }

    return $lines;
}

// llmstxt.org v2 reserves h1 and h2 for top-level document structure
function demote_preamble_headings(string $text): string {
    return (string) preg_replace('/^#{1,2}(\s+)/m', '###$1', $text);
}

function format_llms_full_section(WP_Post $post): string {
    $title = decode_plain_text(get_the_title($post));
    $url = build_markdown_url($post);
    $date = (string) get_the_date('Y-m-d', $post);
    $body = extract_post_markdown($post);

    return implode("\n", [
        '## ' . $title,
        '',
        'URL: ' . $url,
        'Date: ' . $date,
        '',
        $body,
    ]);
}

/**
 * Fetch published, non-password-protected, indexable entries capped by get_max_posts().
 *
 * @return WP_Post[]
 */
function fetch_indexable_entries(string $post_type, string $orderby, string $order): array {
    $posts = get_posts([
        'post_type' => $post_type,
        'post_status' => 'publish',
        'posts_per_page' => get_max_posts(),
        'has_password' => false,
        'orderby' => $orderby,
        'order' => $order,
        'no_found_rows' => true,
        'update_post_term_cache' => false,
    ]);

    $visible = [];

    foreach ($posts as $post) {
        if (! $post instanceof WP_Post) {
            continue;
        }

        if (is_post_noindex($post->ID)) {
            continue;
        }

        $visible[] = $post;
    }

    return $visible;
}

// respect noindex flags from Yoast SEO, Rank Math, and SEOPress
function is_post_noindex(int $post_id): bool {
    $noindex = (string) get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true) === '1'
        || in_array('noindex', (array) get_post_meta($post_id, 'rank_math_robots', true), true)
        || (string) get_post_meta($post_id, '_seopress_robots_index', true) === 'yes';

    return (bool) apply_filters('githuber_md_llms_is_post_noindex', $noindex, $post_id);
}

function format_llms_entry(WP_Post $post): string {
    $title = escape_markdown_link_text(decode_plain_text(get_the_title($post)));
    $url = build_markdown_url($post);
    $description = extract_post_description($post);

    if ($description === '') {
        return '- [' . $title . '](' . $url . ')';
    }

    return '- [' . $title . '](' . $url . '): ' . $description;
}

function escape_markdown_link_text(string $title): string {
    return str_replace(['[', ']'], ['\[', '\]'], $title);
}

function extract_post_description(WP_Post $post): string {
    $description = resolve_raw_description($post);

    return (string) apply_filters('githuber_md_llms_post_description', $description, $post);
}

function resolve_raw_description(WP_Post $post): string {
    $yoast_desc = trim((string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true));

    // ignore unrendered Yoast template variables such as %%excerpt%%
    if ($yoast_desc !== '' && ! str_contains($yoast_desc, '%%')) {
        return collapse_whitespace(decode_plain_text($yoast_desc));
    }

    $excerpt = trim((string) $post->post_excerpt);

    if ($excerpt !== '') {
        return collapse_whitespace(decode_plain_text(wp_strip_all_tags(strip_shortcodes($excerpt))));
    }

    $plain = decode_plain_text(wp_strip_all_tags(strip_shortcodes((string) $post->post_content)));

    return trim_to_sentence($plain);
}

function trim_to_sentence(string $text, int $max_chars = MAX_DESCRIPTION_CHARS): string {
    $clean = collapse_whitespace($text);

    if (mb_strlen($clean) <= $max_chars) {
        return $clean;
    }

    $slice = mb_substr($clean, 0, $max_chars);

    if (preg_match('/[.!?](?=\s|$)/u', $slice, $match, PREG_OFFSET_CAPTURE, MIN_SENTENCE_CHARS) === 1) {
        // preg_match offsets are byte-based; slice by bytes then confirm clean punctuation end
        $end_byte_offset = $match[0][1] + strlen($match[0][0]);

        return substr($slice, 0, $end_byte_offset);
    }

    $last_space = mb_strrpos($slice, ' ');

    if ($last_space !== false && $last_space >= MIN_SENTENCE_CHARS) {
        return rtrim(mb_substr($slice, 0, $last_space), " ,;:-") . '...';
    }

    return rtrim($slice, " ,;:-") . '...';
}

function build_markdown_url(WP_Post $post): string {
    return rtrim((string) get_permalink($post), '/') . '.md';
}

/**
 * @return string[]
 */
function get_term_names(int $post_id, string $taxonomy): array {
    $terms = get_the_terms($post_id, $taxonomy);

    if (! is_array($terms)) {
        return [];
    }

    return array_values(array_map(static fn($term): string => decode_plain_text($term->name), $terms));
}

function format_yaml_string(string $value): string {
    $escaped = str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\"', ' ', ''], $value);

    return '"' . $escaped . '"';
}

function decode_plain_text(string $value): string {
    return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function collapse_whitespace(string $value): string {
    return trim((string) preg_replace('/\s+/', ' ', $value));
}

function normalize_line_endings(string $value): string {
    return str_replace(["\r\n", "\r"], "\n", $value);
}
