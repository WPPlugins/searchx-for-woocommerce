<?php
/**
 * SearchX for WooCommerce — uninstall cleanup.
 * Removes every option the plugin stores. No custom tables are created.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$searchx_options = array(
    // Credentials & URLs
    'searchx_app_id',
    'searchx_api_key',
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

foreach ($searchx_options as $searchx_option) {
    delete_option($searchx_option);
}

// Rate-limit counters use bucketed/hash-based transient names, so uninstall
// uses a wildcard delete to avoid leaving orphaned plugin-owned transients.
global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options}
     WHERE option_name LIKE '\_transient\_searchx\_%'
        OR option_name LIKE '\_transient\_timeout\_searchx\_%'"
);
