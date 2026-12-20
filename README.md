# Githuber MD for LLMs

WordPress companion plugin for [WP Githuber MD](https://wordpress.org/plugins/wp-githuber-md/) that serves raw Markdown variants at `/<slug>.md` alongside `/llms.txt` and `/llms-full.txt`.

## Features

- **Raw Markdown endpoints (`/<slug>.md`):** Serves stored Markdown from `post_content_filtered` when Markdown is active on the post, with YAML frontmatter (`title`, `date`, `url`, `categories`, `tags`), `Content-Type: text/markdown; charset=utf-8`, `Link: <permalink>; rel="canonical"`, and `X-Robots-Tag: noindex`.
- **Legacy HTML fallback:** Converts HTML-only posts and posts switched back to the rich editor using an available `HtmlConverter` (`githuber_md_llms_convert_html` filter, `Githuber\Vendor\League\HTMLToMarkdown\HtmlConverter`, `League\HTMLToMarkdown\HtmlConverter`, or a lightweight regex fallback), cached per post + modified time.
- **`/llms.txt` and `/llms-full.txt`:** Generated following the `llmstxt.org` v2.1 format (`# Site`, `> Description`, `Base URL:`, optional preamble with H1/H2 demoted to H3, cross-link to `/llms-full.txt` when enabled, bracket-escaped link titles, and concise single-sentence descriptions up to 160 chars). Files are written atomically to `wp-content/uploads/githuber-md-llms/` and streamed via `readfile()`. `llms-full.txt` streams directly to disk to keep memory usage bounded on larger sites.
- **Discovery:** Outputs `<link rel="alternate" type="text/markdown" href="...md" />` in `wp_head` on public singular posts and pages.
- **Optional content negotiation:** Disabled by default for page-cache safety. When enabled in settings, requests sending `Accept: text/markdown` receive Markdown on canonical URLs with `Vary: Accept` and `DONOTCACHEPAGE`.
- **SEO `noindex` filtering:** Excludes posts flagged `noindex` by Yoast SEO, Rank Math, or SEOPress.
- **Admin UI (**Settings > Githuber MD LLMs**):** Enable/disable `/llms.txt`, `/llms-full.txt`, and `Accept: text/markdown`; add an optional intro note inserted below the site description; inspect cache sizes, estimated token counts, indexable counts, and a sample `.md` link; warn on static root `llms.txt` / `llms-full.txt` collisions; manually regenerate files and bump the transient cache version.
- **HTTP conditional caching & `HEAD`:** Emits `ETag`, `Last-Modified`, and `Content-Length` headers, responds with `304 Not Modified` on matching `If-None-Match` / `If-Modified-Since`, and handles `HEAD` requests without streaming the body.
- **WP-CLI:** Includes `wp githuber-md-llms status`, `wp githuber-md-llms regenerate`, and `wp githuber-md-llms clear`.
- **Auto-flush rewrites:** Tracks plugin version in `githuber_md_llms_version` and flushes rewrite rules automatically after upgrades.

## Filters

- `githuber_md_llms_post_types` (`string[]`) — supported post types (default: `['post', 'page']`).
- `githuber_md_llms_max_posts` (`int`) — max published entries queried per post type for `llms*.txt` (default: `1000`).
- `githuber_md_llms_frontmatter` (`array`, `WP_Post`) — customize YAML frontmatter fields.
- `githuber_md_llms_is_post_noindex` (`bool`, `int $post_id`) — override `noindex` exclusion.
- `githuber_md_llms_post_description` (`string`, `WP_Post`) — customize entry descriptions in `llms.txt`.
- `githuber_md_llms_convert_html` (`?string`, `string $html`, `WP_Post`) — provide a custom HTML-to-Markdown converter.

## Caching & Uninstall

- Index files are cached in `wp-content/uploads/githuber-md-llms/` and invalidated on `save_post`, `deleted_post`, `transition_post_status`, `update_option_blogname`, and `update_option_blogdescription`.
- Per-post HTML-to-Markdown conversions use WordPress transients keyed by `githuber_md_llms_cache_version`, `post_id`, and `post_modified_gmt` (no direct SQL queries).
- `uninstall.php` removes plugin options and the uploads cache directory.

## Publishing Notes

- **GitHub releases:** Ready as-is with `Update URI: false`. Package the `githuber-md-llms/` folder into a zip for release assets.
- **WordPress.org directory:** Remove `Update URI: false` from `githuber-md-llms.php` before submitting. Review the slug (`githuber-md-llms`) against WordPress.org trademark guidelines (using a plugin-name suffix or standalone slug avoids review delays), and run `wp plugin check githuber-md-llms`.
