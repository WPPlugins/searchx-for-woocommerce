<?php
/**
 * SearchX for WooCommerce — uninstall cleanup.
 * Removes every option the plugin stores. No custom tables are created.
 * The SearchX session id saved on orders (_searchx_session_id) is part of
 * each order's record and is kept.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$searchx_options = array(
    // Credentials & URLs
    'searchx_app_id',
    'searchx_api_key',
    'searchx_public_key',
    'searchx_search_request_mode',
    'searchx_api_page_url',
    'searchx_sdk_url',
    'searchx_default_language',
    'searchx_custom_css_url',
    'searchx_custom_locale_url',
    // Layout & behaviour
    'searchx_root_count',
    'searchx_search_page_url',
    'searchx_mobile_viewport',
    'searchx_default_products_per_page',
    'searchx_compact_pagination',
    'searchx_ai_search_enabled',
    'searchx_load_on_all_pages',
    // Sales from search & cookies
    'searchx_send_orders',
    'searchx_wait_for_cookie_consent',
    // Runtime cache configuration and metadata.
    'searchx_settings_cache_enabled',
    'searchx_settings_cache_duration',
    'searchx_settings_cache_keys',
    'searchx_settings_cache_last_updated',
    'searchx_sdk_cache_enabled',
    'searchx_sdk_cache_check_interval',
    'searchx_sdk_cache_checked_at',
    'searchx_sdk_cache_meta',
    // Search bar popup
    'searchx_show_popup_add_to_cart',
    'searchx_show_popup_search_icon',
    // Product cards
    'searchx_show_brand',
    'searchx_show_sizes',
    'searchx_show_color',
    'searchx_show_description',
    'searchx_show_sale_price',
    'searchx_show_add_to_cart_button',
    'searchx_wishlist_enabled',
    'searchx_cart_button_text',
    'searchx_wishlist_button_text',
    // Filter sidebar
    'searchx_show_brand_facet',
    'searchx_show_category_facet',
    'searchx_show_price_range_filter',
    'searchx_show_on_sale_facet',
    'searchx_show_size_filter',
    'searchx_show_color_filter',

    // Legacy keys retained so uninstalling after an upgrade still cleans up
    // any rows older installations may have written to wp_options.
    'searchx_show_icon',
    'searchx_show_both_facets',
    'searchx_show_category',
    'searchx_primary_facet_attribute',
);

$searchx_cache_keys = get_option('searchx_settings_cache_keys', array());

foreach ($searchx_options as $searchx_option) {
    delete_option($searchx_option);
}

// Delete known settings transients through the WordPress API first so
// persistent object caches are invalidated as well as the database.
if (is_array($searchx_cache_keys)) {
    foreach ($searchx_cache_keys as $searchx_cache_key) {
        if (is_string($searchx_cache_key) && '' !== $searchx_cache_key) {
            delete_transient($searchx_cache_key);
        }
    }
}

delete_option('searchx_settings_cache_keys');

wp_clear_scheduled_hook('searchx_refresh_sdk_cache_event');
wp_clear_scheduled_hook('searchx_refresh_settings_cache_event');
wp_clear_scheduled_hook('searchx_rebuild_language_feeds');
wp_unschedule_hook('searchx_build_language_feed');

// Order posts still waiting in Action Scheduler.
if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('searchx_send_order');
}

// Remove both the current plugin-owned cache and the uploads cache used by
// older plugin versions. Temporary files are included so interrupted writes
// cannot survive uninstall.
$searchx_sdk_cache_directories = array(__DIR__ . '/cache');
$searchx_uploads = wp_upload_dir();

if (empty($searchx_uploads['error']) && !empty($searchx_uploads['basedir'])) {
    $searchx_sdk_cache_directories[] = trailingslashit($searchx_uploads['basedir']) . 'searchx';
}

foreach (array_unique($searchx_sdk_cache_directories) as $searchx_sdk_cache_directory) {
    foreach ((array) glob(trailingslashit($searchx_sdk_cache_directory) . 'searchx-sdk-*.js*') as $searchx_sdk_cache_file) {
        if (is_file($searchx_sdk_cache_file)) {
            wp_delete_file($searchx_sdk_cache_file);
        }
    }

    // Language feeds and the temporary files of a build in progress.
    foreach ((array) glob(trailingslashit($searchx_sdk_cache_directory) . 'feed-*.xml*') as $searchx_feed_file) {
        if (is_file($searchx_feed_file)) {
            wp_delete_file($searchx_feed_file);
        }
    }
}

// Rate-limit counters use bucketed/hash-based transient names, so uninstall
// uses a wildcard delete to avoid leaving orphaned plugin-owned transients.
global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options}
     WHERE option_name LIKE '\_transient\_searchx\_%'
        OR option_name LIKE '\_transient\_timeout\_searchx\_%'
        OR option_name = 'searchx_feed_meta'
        OR option_name LIKE 'searchx\_feed\_build\_%'"
);
