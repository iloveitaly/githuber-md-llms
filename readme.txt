=== Githuber MD for LLMs ===
Contributors: iloveitaly
Tags: markdown, llms-txt, ai, githuber-md, llm
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Serves raw Markdown variants at /<slug>.md plus /llms.txt and /llms-full.txt using WP Githuber MD content.

== Description ==

Githuber MD for LLMs exposes clean Markdown versions of your published WordPress posts and pages for AI agents, LLM crawlers, and developer tooling.

* Serves raw stored Markdown (`post_content_filtered`) from WP Githuber MD at `/<slug>.md` with YAML frontmatter and canonical `Link` headers.
* Falls back cleanly to HTML-to-Markdown conversion for legacy posts without active Markdown, ignoring stale `post_content_filtered` on posts switched back to the rich editor.
* Generates `/llms.txt` and `/llms-full.txt` following `llmstxt.org` v2.1 (`Base URL:`, `/llms-full.txt` cross-link, H1/H2 preamble demotion, bracket-escaped link titles, and single-sentence descriptions up to 160 chars), cached in `wp-content/uploads/githuber-md-llms/` with an `index.php` directory guard and estimated token counts in Settings.
* Supports `ETag`, `Last-Modified`, `Content-Length`, `304 Not Modified`, and `HEAD` requests across `.md`, `/llms.txt`, and `/llms-full.txt`.
* Optional intro note inserted near the top of `llms.txt` and `llms-full.txt`.
* Includes WP-CLI commands (`wp githuber-md-llms status|regenerate|clear`) and automatic rewrite rule flushing on plugin version updates.
* Respects `noindex` directives from Yoast SEO, Rank Math, and SEOPress.
* Optional `Accept: text/markdown` content negotiation on canonical URLs (disabled by default for page-cache safety).
* Emits `<link rel="alternate" type="text/markdown" ... />` in `<head>` for automatic discovery.
* Warns in Settings if static `llms.txt` or `llms-full.txt` files at the site root would shadow the plugin endpoints.

== Installation ==

1. Ensure WP Githuber MD is installed and active.
2. Upload the `githuber-md-llms` directory to `/wp-content/plugins/` or install the release zip via **Plugins > Add New > Upload Plugin**.
3. Activate **Githuber MD for LLMs**. Rewrite rules flush automatically on activation.
4. Visit **Settings > Githuber MD LLMs** to toggle `/llms.txt`, `/llms-full.txt`, optional `Accept: text/markdown` negotiation, or trigger manual regeneration.

== Frequently Asked Questions ==

= Does this work with date-based or custom permalink structures? =

Yes. `/<slug>.md` requests are resolved with `url_to_postid()` first (falling back to `get_page_by_path()`), so posts under `/%year%/%monthnum%/%postname%/`, custom prefixes, and nested pages resolve properly.

= Where are `llms.txt` and `llms-full.txt` cached? =

They are written atomically to `wp-content/uploads/githuber-md-llms/` and streamed directly with `readfile()`. `llms-full.txt` is streamed incrementally while building to keep memory usage low.

= Does it conflict with Yoast SEO's `llms.txt`? =

If a static `llms.txt` or `llms-full.txt` file exists in your WordPress root directory, your web server will serve that file directly before WordPress runs. The settings page displays a warning if either static file is detected.

== Changelog ==

= 1.0.0 =
* Initial release with `/<slug>.md`, `/llms.txt`, `/llms-full.txt`, uploads file caching with `index.php` guard, `ETag`/`Last-Modified`/`304`/`HEAD` support, SEO `noindex` filtering, optional `Accept: text/markdown` negotiation, optional intro note, token estimates, WP-CLI commands, auto-flush rewrite rules, admin settings UI, and clean uninstall support.
