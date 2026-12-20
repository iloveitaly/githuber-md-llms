<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('githuber_md_llms_settings');
delete_option('githuber_md_llms_generated_at');
delete_option('githuber_md_llms_cache_version');
delete_option('githuber_md_llms_version');

// clean up legacy options from earlier installs
delete_option('githuber_md_llms_txt');
delete_option('githuber_md_llms_full_txt');

$uploads = wp_upload_dir();
$cache_dir = trailingslashit((string) $uploads['basedir']) . 'githuber-md-llms';

if (is_dir($cache_dir)) {
    foreach (['llms.txt', 'llms-full.txt', 'index.php'] as $file) {
        $path = trailingslashit($cache_dir) . $file;

        if (file_exists($path)) {
            wp_delete_file($path);
        }
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- remove empty plugin cache dir on uninstall
    @rmdir($cache_dir);
}
