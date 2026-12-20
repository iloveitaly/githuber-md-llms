<?php
/**
 * Plugin Name:       Githuber MD for LLMs
 * Plugin URI:        https://github.com/iloveitaly/githuber-md-llms
 * Description:       Serves raw Markdown variants at /<slug>.md plus /llms.txt and /llms-full.txt using WP Githuber MD content.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  wp-githuber-md
 * Author:            Michael Bianco
 * Author URI:        https://mikebian.co
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       githuber-md-llms
 * Update URI:        false
 */

declare(strict_types=1);

namespace GithuberMdLlms;

use WP_Post;

defined('ABSPATH') || exit;

const PLUGIN_VERSION = '1.0.0';

const DEFAULT_POST_TYPES = ['post', 'page'];

const DEFAULT_MAX_POSTS = 1_000;

const OPTION_SETTINGS = 'githuber_md_llms_settings';

const OPTION_GENERATED_AT = 'githuber_md_llms_generated_at';

const OPTION_DB_VERSION = 'githuber_md_llms_version';

// bumped on manual regeneration so per-post transients invalidate without direct SQL
const OPTION_CACHE_VERSION = 'githuber_md_llms_cache_version';

const POST_TRANSIENT_PREFIX = 'githuber_md_llms_post_';

const CACHE_SUBDIR = 'githuber-md-llms';

const DEFAULT_SETTINGS = [
    'enable_llms_txt' => true,
    'enable_llms_full_txt' => true,
    'enable_accept_header' => false,
    'intro_note' => '',
];

require_once __DIR__ . '/includes/markdown.php';
require_once __DIR__ . '/includes/admin.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/cli.php';
}

add_action('init', __NAMESPACE__ . '\register_rewrite_rules');
add_action('init', __NAMESPACE__ . '\maybe_flush_rewrite_rules', 20);
add_filter('query_vars', __NAMESPACE__ . '\register_query_vars');
add_filter('redirect_canonical', __NAMESPACE__ . '\disable_canonical_redirect');

// run before WordPress's redirect_canonical (priority 10) appends a trailing slash
add_action('template_redirect', __NAMESPACE__ . '\dispatch_markdown_request', 5);
add_action('wp_head', __NAMESPACE__ . '\render_alternate_link');

// invalidate cached llms files when content or site metadata changes
add_action('save_post', __NAMESPACE__ . '\clear_llms_cache');
add_action('deleted_post', __NAMESPACE__ . '\clear_llms_cache');
add_action('transition_post_status', __NAMESPACE__ . '\clear_llms_cache');
add_action('update_option_blogname', __NAMESPACE__ . '\clear_llms_cache');
add_action('update_option_blogdescription', __NAMESPACE__ . '\clear_llms_cache');

register_activation_hook(__FILE__, __NAMESPACE__ . '\activate_plugin');
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\deactivate_plugin');

// register top-priority routes before WordPress permalink rules match
function register_rewrite_rules(): void {
    add_rewrite_rule('^llms\.txt$', 'index.php?llms_txt=index', 'top');
    add_rewrite_rule('^llms-full\.txt$', 'index.php?llms_txt=full', 'top');
    add_rewrite_rule('^(.+?)\.md$', 'index.php?md_slug=$matches[1]', 'top');
}

function register_query_vars(array $vars): array {
    $vars[] = 'llms_txt';
    $vars[] = 'md_slug';

    return $vars;
}

// prevent WordPress from appending a trailing slash to .md and llms*.txt URLs
function disable_canonical_redirect(string|false $redirect_url): string|false {
    if ((string) get_query_var('llms_txt') !== '' || (string) get_query_var('md_slug') !== '') {
        return false;
    }

    return $redirect_url;
}

function activate_plugin(): void {
    register_rewrite_rules();
    flush_rewrite_rules();
    update_option(OPTION_DB_VERSION, PLUGIN_VERSION, false);
}

// flush rewrite rules automatically after plugin upgrades without needing reactivation
function maybe_flush_rewrite_rules(): void {
    if ((string) get_option(OPTION_DB_VERSION, '') === PLUGIN_VERSION) {
        return;
    }

    flush_rewrite_rules();
    update_option(OPTION_DB_VERSION, PLUGIN_VERSION, false);
}

function deactivate_plugin(): void {
    clear_llms_cache();
    flush_rewrite_rules();
}

/**
 * @return array{enable_llms_txt: bool, enable_llms_full_txt: bool, enable_accept_header: bool, intro_note: string}
 */
function get_plugin_settings(): array {
    $saved = get_option(OPTION_SETTINGS, []);

    if (! is_array($saved)) {
        return DEFAULT_SETTINGS;
    }

    return [
        'enable_llms_txt' => array_key_exists('enable_llms_txt', $saved) ? (bool) $saved['enable_llms_txt'] : true,
        'enable_llms_full_txt' => array_key_exists('enable_llms_full_txt', $saved) ? (bool) $saved['enable_llms_full_txt'] : true,
        'enable_accept_header' => array_key_exists('enable_accept_header', $saved) ? (bool) $saved['enable_accept_header'] : false,
        'intro_note' => array_key_exists('intro_note', $saved) ? (string) $saved['intro_note'] : '',
    ];
}

function is_endpoint_enabled(string $key): bool {
    $settings = get_plugin_settings();

    return $settings[$key] ?? false;
}

/**
 * @return string[]
 */
function get_supported_post_types(): array {
    $types = apply_filters('githuber_md_llms_post_types', DEFAULT_POST_TYPES);

    if (! is_array($types) || $types === []) {
        return DEFAULT_POST_TYPES;
    }

    return array_values(array_map('strval', $types));
}

function get_max_posts(): int {
    $max = (int) apply_filters('githuber_md_llms_max_posts', DEFAULT_MAX_POSTS);

    return $max > 0 ? $max : DEFAULT_MAX_POSTS;
}

function get_cache_version(): int {
    $version = (int) get_option(OPTION_CACHE_VERSION, 1);

    return $version > 0 ? $version : 1;
}

function get_cache_dir(): string {
    $uploads = wp_upload_dir();

    return trailingslashit((string) $uploads['basedir']) . CACHE_SUBDIR;
}

function get_cache_file_path(string $variant): string {
    $filename = $variant === 'full' ? 'llms-full.txt' : 'llms.txt';

    return trailingslashit(get_cache_dir()) . $filename;
}

function clear_llms_cache(): void {
    delete_cached_file('index');
    delete_cached_file('full');
    delete_option(OPTION_GENERATED_AT);
}

function delete_cached_file(string $variant): void {
    $path = get_cache_file_path($variant);

    if (file_exists($path)) {
        wp_delete_file($path);
    }
}

// bump cache version so per-post conversion transients expire cleanly across any object cache backend
function clear_all_caches(): void {
    clear_llms_cache();
    update_option(OPTION_CACHE_VERSION, get_cache_version() + 1, false);
}

/**
 * Rebuild and persist enabled llms files to uploads cache immediately.
 *
 * @return array{index_bytes: int, full_bytes: int, generated_at: int}
 */
function regenerate_llms_files(): array {
    clear_all_caches();

    $index_bytes = 0;
    $full_bytes = 0;
    $now = time();

    if (is_endpoint_enabled('enable_llms_txt')) {
        $index_bytes = write_llms_index_file(get_cache_file_path('index'));
    }

    if (is_endpoint_enabled('enable_llms_full_txt')) {
        $full_bytes = write_llms_full_file(get_cache_file_path('full'));
    }

    if ($index_bytes > 0 || $full_bytes > 0) {
        update_option(OPTION_GENERATED_AT, $now, false);
    }

    return [
        'index_bytes' => $index_bytes,
        'full_bytes' => $full_bytes,
        'generated_at' => $now,
    ];
}

function dispatch_markdown_request(): void {
    $llms_variant = (string) get_query_var('llms_txt');

    if ($llms_variant === 'index') {
        serve_llms_variant('index', 'enable_llms_txt');
        return;
    }

    if ($llms_variant === 'full') {
        serve_llms_variant('full', 'enable_llms_full_txt');
        return;
    }

    $slug = (string) get_query_var('md_slug');

    if ($slug !== '') {
        serve_markdown_post($slug);
        return;
    }

    if (should_serve_via_accept_header()) {
        serve_current_singular_as_markdown();
    }
}

function serve_llms_variant(string $variant, string $setting_key): void {
    if (! is_endpoint_enabled($setting_key)) {
        send_not_found();
        return;
    }

    $path = get_cache_file_path($variant);

    if (! file_exists($path) || filesize($path) === 0) {
        if ($variant === 'full') {
            write_llms_full_file($path);
        } else {
            write_llms_index_file($path);
        }

        update_option(OPTION_GENERATED_AT, time(), false);
    }

    stream_markdown_file($path);
}

function should_serve_via_accept_header(): bool {
    if (! is_endpoint_enabled('enable_accept_header')) {
        return false;
    }

    if (! is_singular(get_supported_post_types())) {
        return false;
    }

    $accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_ACCEPT'])) : '';

    return str_contains(strtolower($accept), 'text/markdown');
}

function serve_current_singular_as_markdown(): void {
    $post = get_queried_object();

    if (! $post instanceof WP_Post || ! is_post_publicly_viewable($post) || post_password_required($post)) {
        return;
    }

    // prevent page cache plugins from serving negotiated Markdown to HTML browsers
    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }

    header('Vary: Accept');

    $document = render_post_document($post);
    $canonical = get_permalink($post);
    $last_modified = get_post_modified_timestamp($post);

    send_markdown_response($document, is_string($canonical) ? $canonical : null, $last_modified);
}

function serve_markdown_post(string $slug): void {
    $post = resolve_public_post($slug);

    if (! $post) {
        send_not_found();
        return;
    }

    $document = render_post_document($post);
    $canonical = get_permalink($post);
    $last_modified = get_post_modified_timestamp($post);

    send_markdown_response($document, is_string($canonical) ? $canonical : null, $last_modified);
}

function get_post_modified_timestamp(WP_Post $post): ?int {
    $timestamp = strtotime((string) $post->post_modified_gmt . ' UTC');

    return $timestamp !== false ? $timestamp : null;
}

// resolve across any WordPress permalink structure (date-based, prefixed, nested pages, CPTs)
function resolve_public_post(string $slug): ?WP_Post {
    $path = trim($slug, '/');

    if ($path === '') {
        return null;
    }

    $post_types = get_supported_post_types();
    $post_id = url_to_postid(home_url('/' . $path . '/'));
    $post = $post_id > 0 ? get_post($post_id) : get_page_by_path($path, OBJECT, $post_types);

    if (! $post instanceof WP_Post) {
        return null;
    }

    if (! in_array($post->post_type, $post_types, true)) {
        return null;
    }

    if (! is_post_publicly_viewable($post) || post_password_required($post)) {
        return null;
    }

    return $post;
}

function send_not_found(): void {
    global $wp_query;

    $wp_query->set_404();
    status_header(404);
}

function render_alternate_link(): void {
    if (! is_singular(get_supported_post_types())) {
        return;
    }

    $post = get_queried_object();

    if (! $post instanceof WP_Post || ! is_post_publicly_viewable($post) || post_password_required($post)) {
        return;
    }

    echo '<link rel="alternate" type="text/markdown" href="' . esc_url(build_markdown_url($post)) . '" />' . "\n";
}

// discard active page-cache and ssl output buffers so callbacks cannot mutate raw markdown after content-length is set
function discard_output_buffers(): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}

function send_markdown_response(string $body, ?string $canonical_url = null, ?int $last_modified = null): void {
    $etag = '"' . md5($body) . '"';
    $length = strlen($body);

    if (is_not_modified_request($etag, $last_modified)) {
        send_not_modified($etag, $last_modified);
    }

    discard_output_buffers();
    send_markdown_headers($canonical_url, $etag, $last_modified, $length);

    if (is_head_request()) {
        exit;
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw text/markdown response body
    echo $body;
    exit;
}

function stream_markdown_file(string $path): void {
    $mtime = (int) filemtime($path);
    $size = (int) filesize($path);
    $etag = sprintf('"%x-%x"', $mtime, $size);

    if (is_not_modified_request($etag, $mtime)) {
        send_not_modified($etag, $mtime);
    }

    discard_output_buffers();
    send_markdown_headers(null, $etag, $mtime, $size);

    if (is_head_request()) {
        exit;
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming large text/markdown file directly
    readfile($path);
    exit;
}

function send_markdown_headers(?string $canonical_url, string $etag, ?int $last_modified, int $content_length): void {
    status_header(200);
    header('Content-Type: text/markdown; charset=utf-8');
    header('X-Robots-Tag: noindex');
    header('ETag: ' . $etag);
    header('Content-Length: ' . $content_length);

    if ($last_modified !== null) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $last_modified) . ' GMT');
    }

    if ($canonical_url !== null && $canonical_url !== '') {
        header('Link: <' . esc_url_raw($canonical_url) . '>; rel="canonical"');
    }
}

function send_not_modified(string $etag, ?int $last_modified): void {
    discard_output_buffers();
    status_header(304);
    header('ETag: ' . $etag);

    if ($last_modified !== null) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $last_modified) . ' GMT');
    }

    exit;
}

function is_not_modified_request(string $etag, ?int $last_modified): bool {
    $if_none_match = isset($_SERVER['HTTP_IF_NONE_MATCH'])
        ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_IF_NONE_MATCH']))
        : '';

    if ($if_none_match !== '') {
        foreach (explode(',', $if_none_match) as $candidate) {
            $normalized = trim($candidate);

            if ($normalized === '*') {
                return true;
            }

            // ignore weak ETag prefix per RFC 9110 weak comparison
            if (str_starts_with($normalized, 'W/')) {
                $normalized = substr($normalized, 2);
            }

            if ($normalized === $etag) {
                return true;
            }
        }

        return false;
    }

    if ($last_modified === null) {
        return false;
    }

    $if_modified_since = isset($_SERVER['HTTP_IF_MODIFIED_SINCE'])
        ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_IF_MODIFIED_SINCE']))
        : '';

    if ($if_modified_since === '') {
        return false;
    }

    $since_ts = strtotime($if_modified_since);

    return $since_ts !== false && $since_ts >= $last_modified;
}

function is_head_request(): bool {
    $method = isset($_SERVER['REQUEST_METHOD'])
        ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD']))
        : 'GET';

    return strtoupper($method) === 'HEAD';
}
