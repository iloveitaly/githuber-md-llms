<?php

declare(strict_types=1);

namespace GithuberMdLlms;

use WP_CLI;

defined('ABSPATH') || exit;

WP_CLI::add_command('githuber-md-llms', CliCommand::class);

final class CliCommand {
    /**
     * Rebuild enabled llms.txt and llms-full.txt cache files immediately.
     */
    public function regenerate(): void {
        $result = regenerate_llms_files();
        $index_tokens = format_token_count(estimate_token_count($result['index_bytes']));
        $full_tokens = format_token_count(estimate_token_count($result['full_bytes']));

        WP_CLI::success(
            sprintf(
                'Regenerated cache (llms.txt: %s bytes / ~%s tokens, llms-full.txt: %s bytes / ~%s tokens).',
                number_format($result['index_bytes']),
                $index_tokens,
                number_format($result['full_bytes']),
                $full_tokens
            )
        );
    }

    /**
     * Show endpoint status, cache sizes, token estimates, and indexable content counts.
     */
    public function status(): void {
        $settings = get_plugin_settings();
        $index_path = get_cache_file_path('index');
        $full_path = get_cache_file_path('full');
        $generated_at = (int) get_option(OPTION_GENERATED_AT, 0);

        WP_CLI::line('llms.txt:       ' . format_endpoint_status($settings['enable_llms_txt'], $index_path));
        WP_CLI::line('llms-full.txt:  ' . format_endpoint_status($settings['enable_llms_full_txt'], $full_path));
        WP_CLI::line('Accept header:  ' . ($settings['enable_accept_header'] ? 'enabled' : 'disabled'));
        WP_CLI::line('Content:        ' . count_indexable_content());
        WP_CLI::line('Last generated: ' . ($generated_at > 0 ? wp_date('Y-m-d H:i:s T', $generated_at) : 'not yet cached'));
    }

    /**
     * Clear cached llms files and bump the per-post conversion transient version.
     */
    public function clear(): void {
        clear_all_caches();
        WP_CLI::success('Cleared llms cache files and bumped transient cache version.');
    }
}
