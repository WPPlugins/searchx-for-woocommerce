<?php
/*
Plugin Name: SearchX for WooCommerce
Plugin URI: https://searchxengine.ai/docs/integration-woocommerce
Description: AI-powered live search for WooCommerce — instant results, typo tolerance, Greeklish, smart filters and search analytics, powered by the SearchX service.
Version: 2.8.1
Author: SearchX
Author URI: https://searchxengine.ai
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires Plugins: woocommerce
Requires at least: 6.5
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Text Domain: searchx-for-woocommerce
*/

if (!defined('ABSPATH')) {
    exit;
}

define('SEARCHX_PLUGIN_VERSION', '2.8.1');
define('SEARCHX_DEFAULT_API_PAGE_URL', 'https://admin.searchxengine.ai/api/v1');
define('SEARCHX_DEFAULT_SDK_URL', 'https://sdk.searchxengine.ai/searchx-sdk.umd.js');
define('SEARCHX_SDK_ARTIFACTS_URL', 'https://sdk.searchxengine.ai/sdk-artifacts.json');
define('SEARCHX_BROWSER_PROXY_API_KEY', 'searchx-wordpress-proxy');
define('SEARCHX_SETTINGS_FRESH_SECONDS', 300);

/**
 * Runtime cache helpers. Authentication and search responses are deliberately
 * excluded: only the relatively static search-settings payload and SDK asset
 * are cached here.
 */
function searchx_settings_cache_ttl() {
    if (!searchx_resolve_bool('searchx_settings_cache_enabled', true)) {
        return 0;
    }

    $duration = get_option('searchx_settings_cache_duration', '86400');

    return in_array((string) $duration, array('3600', '86400', '604800'), true)
        ? absint($duration)
        : 86400;
}

function searchx_settings_cache_key($url) {
    return 'searchx_settings_' . md5((string) $url);
}

function searchx_store_settings_cache($cache_key, $data, $status, $max_age) {
    set_transient(
        $cache_key,
        array(
            'data'       => $data,
            'status'     => (int) $status,
            'fetched_at' => time(),
        ),
        $max_age
    );

    $cache_keys = get_option('searchx_settings_cache_keys', array());
    $cache_keys = is_array($cache_keys) ? $cache_keys : array();

    if (!in_array($cache_key, $cache_keys, true)) {
        $cache_keys[] = $cache_key;
        update_option('searchx_settings_cache_keys', $cache_keys, false);
    }

    update_option('searchx_settings_cache_last_updated', time(), false);
}

function searchx_schedule_settings_refresh($upstream_url) {
    if (!wp_next_scheduled('searchx_refresh_settings_cache_event', array($upstream_url))) {
        wp_schedule_single_event(time(), 'searchx_refresh_settings_cache_event', array($upstream_url));
    }
}

function searchx_clear_runtime_cache() {
    $cache_keys = get_option('searchx_settings_cache_keys', array());

    if (is_array($cache_keys)) {
        foreach ($cache_keys as $cache_key) {
            delete_transient($cache_key);
        }
    }

    delete_option('searchx_settings_cache_keys');
    delete_option('searchx_settings_cache_last_updated');
    wp_clear_scheduled_hook('searchx_refresh_settings_cache_event');
    delete_option('searchx_sdk_cache_checked_at');
    delete_option('searchx_sdk_cache_meta');

    list($sdk_path) = searchx_sdk_cache_paths();

    if ('' !== $sdk_path && is_file($sdk_path)) {
        wp_delete_file($sdk_path);
    }
}

function searchx_refresh_settings_cache_event($upstream_url) {
    $max_age = searchx_settings_cache_ttl();

    if (0 === $max_age) {
        return;
    }

    $config = searchx_config();
    $api_key = trim((string) $config['api_key']);

    if ('' === $api_key || !wp_http_validate_url($upstream_url)) {
        return;
    }

    $response = wp_remote_get(
        esc_url_raw($upstream_url),
        array(
            'timeout' => 15,
            'headers' => array(
                'Accept'            => 'application/json',
                'Authorization'     => 'Bearer ' . $api_key,
                'X-SearchX-Extension' => 'woocommerce/' . SEARCHX_PLUGIN_VERSION,
                'X-SearchX-API-Key' => $api_key,
            ),
        )
    );

    if (is_wp_error($response)) {
        return;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body   = wp_remote_retrieve_body($response);
    $data   = '' !== $body ? json_decode($body, true) : null;

    if ($status < 200 || $status >= 300 || ('' !== $body && JSON_ERROR_NONE !== json_last_error())) {
        return;
    }

    searchx_store_settings_cache(searchx_settings_cache_key($upstream_url), $data, $status, $max_age);
}
add_action('searchx_refresh_settings_cache_event', 'searchx_refresh_settings_cache_event');

function searchx_sdk_cache_enabled() {
    return searchx_resolve_bool('searchx_sdk_cache_enabled', true);
}

function searchx_sdk_cache_paths() {
    $directory = trailingslashit(plugin_dir_path(__FILE__)) . 'cache';
    $url_base  = trailingslashit(plugin_dir_url(__FILE__)) . 'cache';
    $filename   = 'searchx-sdk-' . md5(SEARCHX_DEFAULT_SDK_URL) . '.js';

    $site_host  = wp_parse_url(home_url(), PHP_URL_HOST);
    $cache_host = wp_parse_url($url_base, PHP_URL_HOST);

    if (empty($site_host) || empty($cache_host) || 0 !== strcasecmp($site_host, $cache_host)) {
        return array('', '');
    }

    return array(
        trailingslashit($directory) . $filename,
        trailingslashit($url_base) . $filename,
    );
}

function searchx_refresh_sdk_cache() {
    if (!searchx_sdk_cache_enabled()) {
        return false;
    }

    list($path) = searchx_sdk_cache_paths();

    if ('' === $path) {
        return false;
    }

    update_option('searchx_sdk_cache_checked_at', time(), false);

    $manifest_response = wp_remote_get(SEARCHX_SDK_ARTIFACTS_URL, array('timeout' => 20));

    if (is_wp_error($manifest_response) || 200 !== (int) wp_remote_retrieve_response_code($manifest_response)) {
        return false;
    }

    $manifest = json_decode(wp_remote_retrieve_body($manifest_response), true);
    $expected_sha256 = is_array($manifest) && isset($manifest['sha256'])
        ? strtolower((string) $manifest['sha256'])
        : '';
    $stable_filename = wp_basename((string) wp_parse_url(SEARCHX_DEFAULT_SDK_URL, PHP_URL_PATH));

    if (
        !is_array($manifest)
        || JSON_ERROR_NONE !== json_last_error()
        || empty($manifest['stable'])
        || $stable_filename !== (string) $manifest['stable']
        || !preg_match('/^[a-f0-9]{64}$/', $expected_sha256)
    ) {
        return false;
    }

    $response = wp_remote_get(SEARCHX_DEFAULT_SDK_URL, array('timeout' => 20));

    if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
        return false;
    }

    $body = wp_remote_retrieve_body($response);

    if (
        '' === $body
        || false === strpos($body, 'SearchXSDK')
        || !hash_equals($expected_sha256, hash('sha256', $body))
    ) {
        return false;
    }

    $directory = dirname($path);

    if (!wp_mkdir_p($directory)) {
        return false;
    }

    // Write beside the live file and rename it into place so the web server
    // can never serve a partially written JavaScript bundle during refresh.
    $temporary_path = $path . '.tmp-' . wp_generate_uuid4();

    if (false === file_put_contents($temporary_path, $body, LOCK_EX)) {
        wp_delete_file($temporary_path);

        return false;
    }

    global $wp_filesystem;

    if (!function_exists('WP_Filesystem')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }

    if (!WP_Filesystem() || !$wp_filesystem) {
        wp_delete_file($temporary_path);

        return false;
    }

    // Move the complete temporary file into place so the web server can
    // never serve a partially written JavaScript bundle during refresh.
    $renamed = $wp_filesystem->move($temporary_path, $path, true);

    if (!$renamed) {
        wp_delete_file($temporary_path);

        return false;
    }

    update_option(
        'searchx_sdk_cache_meta',
        array(
            'updated_at' => time(),
            'size'       => strlen($body),
            'sha256'     => hash('sha256', $body),
        ),
        false
    );

    return true;
}

function searchx_sdk_url() {
    if (!searchx_sdk_cache_enabled()) {
        return SEARCHX_DEFAULT_SDK_URL;
    }

    list($path, $url) = searchx_sdk_cache_paths();
    $sdk_meta = get_option('searchx_sdk_cache_meta', array());
    $sha256   = is_array($sdk_meta) ? strtolower((string) ($sdk_meta['sha256'] ?? '')) : '';

    if (
        '' === $path
        || '' === $url
        || !is_readable($path)
        || !preg_match('/^[a-f0-9]{64}$/', $sha256)
    ) {
        return SEARCHX_DEFAULT_SDK_URL;
    }

    return add_query_arg('searchx_ver', $sha256, $url);
}

function searchx_maybe_schedule_sdk_refresh() {
    if (!searchx_sdk_cache_enabled()) {
        return;
    }

    list($path, $url) = searchx_sdk_cache_paths();
    $checked_at      = absint(get_option('searchx_sdk_cache_checked_at', 0));
    $interval        = absint(get_option('searchx_sdk_cache_check_interval', 86400));

    if ($interval <= 0) {
        $interval = 86400;
    }

    // An unavailable local cache is still checked only once per interval.
    // searchx_refresh_sdk_cache() records checked_at before making network
    // requests, so failed downloads or writes are throttled as well.
    if ('' === $path || '' === $url) {
        return;
    }

    if ($checked_at > 0 && time() - $checked_at < $interval) {
        return;
    }

    if (!wp_next_scheduled('searchx_refresh_sdk_cache_event')) {
        wp_schedule_single_event(time() + 1, 'searchx_refresh_sdk_cache_event');
    }
}

add_action('searchx_refresh_sdk_cache_event', 'searchx_refresh_sdk_cache');

// SearchX renders shortcodes, proxies API calls, and uses standard
// WooCommerce/YITH APIs for shopper actions. Orders are touched only when
// "Send orders to SearchX" is on, and then only through the WC_Order CRUD
// API (order meta, read-only order data), so it is safe with HPOS and the
// Cart/Checkout block experiences.
add_action('before_woocommerce_init', 'searchx_declare_wc_compatibility');
function searchx_declare_wc_compatibility() {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
}

/**
 * Number of SearchX roots pre-registered for each shortcode type.
 *
 * @return int
 */
function searchx_root_count() {
    $saved   = absint(get_option('searchx_root_count', 0));
    $default = $saved > 0 ? $saved : 3;

    return max(1, absint(apply_filters('searchx_root_count', $default)));
}

/**
 * Normalize filtered root IDs before shortcode rendering and SDK config.
 *
 * @param mixed $roots Filtered root list.
 * @return array
 */
function searchx_normalize_roots($roots) {
    if (!is_array($roots)) {
        return array();
    }

    $normalized = array();

    foreach ($roots as $root) {
        if (!is_scalar($root)) {
            continue;
        }

        $root = trim((string) $root);

        if ('' === $root) {
            continue;
        }

        $normalized[] = $root;
    }

    return array_values(array_unique($normalized));
}

/**
 * Fixed SearchBar root IDs the SDK will mount into.
 *
 * @return array
 */
function searchx_bar_roots() {
    $roots = array('search-bar');

    for ($i = 2; $i <= searchx_root_count(); $i++) {
        $roots[] = 'search-bar-' . $i;
    }

    return searchx_normalize_roots(apply_filters('searchx_bar_roots', $roots));
}

/**
 * Fixed SearchPage root IDs the SDK will mount into.
 *
 * @return array
 */
function searchx_page_roots() {
    $roots = array('search-page');

    for ($i = 2; $i <= searchx_root_count(); $i++) {
        $roots[] = 'search-page-' . $i;
    }

    return searchx_normalize_roots(apply_filters('searchx_page_roots', $roots));
}

/**
 * Resolve text with the precedence: saved setting > wp-config constant > default.
 *
 * @param string $option_name Option key saved by the settings tab.
 * @param string $constant_name SEARCHX_* constant name, or '' if none applies.
 * @param string $default Value used when neither a setting nor a constant exists.
 * @return string
 */
function searchx_constant_names($constant_name) {
    // SEARCHX_API_KEY is the name existing wp-config.php files already use.
    if ('SEARCHX_SECRET_API_KEY' === $constant_name) {
        return array('SEARCHX_SECRET_API_KEY', 'SEARCHX_API_KEY');
    }

    return array($constant_name);
}

function searchx_resolve_text($option_name, $constant_name, $default) {
    $value = get_option($option_name, '');

    // Intentional: an admin-saved empty string falls through to constant/default.
    // To intentionally blank a constant from the UI, use the searchx_config filter.
    if (is_string($value) && '' !== trim($value)) {
        return $value;
    }

    foreach (searchx_constant_names($constant_name) as $name) {
        if ('' !== $name && defined($name)) {
            $constant_value = constant($name);

            if (is_scalar($constant_value) && '' !== trim((string) $constant_value)) {
                return (string) $constant_value;
            }
        }
    }

    return (string) $default;
}

/**
 * Resolve a boolean toggle saved by the settings tab.
 *
 * @param string $option_name Option key saved by the settings tab.
 * @param bool   $default Value used before the tab has ever been saved.
 * @return bool
 */
function searchx_resolve_bool($option_name, $default) {
    $value = get_option($option_name, null);

    if (null === $value) {
        return $default;
    }

    if (function_exists('wc_string_to_bool')) {
        return wc_string_to_bool($value);
    }

    return in_array($value, array('yes', 'true', '1', 1, true), true);
}

/**
 * Resolve an on/off setting that can also be fixed in wp-config.php.
 *
 * A defined SEARCHX_* constant wins over the saved setting, so a value set in
 * wp-config.php cannot be switched off from the admin by accident. The
 * settings tab shows the field as locked when that happens.
 *
 * @param string $option_name   Option key saved by the settings tab.
 * @param string $constant_name SEARCHX_* constant name.
 * @param bool   $default       Value used when neither exists.
 * @return bool
 */
function searchx_resolve_flag($option_name, $constant_name, $default) {
    if (defined($constant_name)) {
        $constant_value = constant($constant_name);

        if (is_string($constant_value)) {
            return in_array(strtolower(trim($constant_value)), array('yes', 'true', '1', 'on'), true);
        }

        return (bool) $constant_value;
    }

    return searchx_resolve_bool($option_name, $default);
}

/**
 * Whether paid orders are sent to SearchX for the Sales from search card.
 *
 * @return bool
 */
function searchx_send_orders_enabled() {
    return searchx_resolve_flag('searchx_send_orders', 'SEARCHX_SEND_ORDERS', false);
}

/**
 * Whether the widget must wait for the shopper's consent before it sets the
 * SearchX session cookies.
 *
 * @return bool
 */
function searchx_wait_for_cookie_consent() {
    return searchx_resolve_flag('searchx_wait_for_cookie_consent', 'SEARCHX_WAIT_FOR_COOKIE_CONSENT', false);
}

/**
 * Resolved SearchX configuration (credentials, URLs, SDK settings).
 *
 * @return array
 */
function searchx_config() {
    $request_mode = searchx_resolve_text('searchx_search_request_mode', '', 'proxy');
    if (!in_array($request_mode, array('proxy', 'direct'), true)) {
        $request_mode = 'proxy';
    }

    $private_api_key = searchx_resolve_text('searchx_api_key', 'SEARCHX_SECRET_API_KEY', '');
    $public_api_key  = searchx_resolve_text('searchx_public_key', 'SEARCHX_PUBLIC_KEY', '');

    return apply_filters(
        'searchx_config',
        array(
            'app_id'            => searchx_resolve_text('searchx_app_id', 'SEARCHX_APP_ID', ''),
            'api_key'           => $private_api_key,
            'public_api_key'    => $public_api_key,
            'request_mode'      => $request_mode,
            'api_page_url'      => searchx_resolve_text('searchx_api_page_url', 'SEARCHX_API_PAGE_URL', SEARCHX_DEFAULT_API_PAGE_URL),
            // The SDK always loads from the official SearchX CDN. Custom widget
            // CSS and translations are configured in the SearchX admin and
            // delivered to the SDK via the search-settings API at runtime.
            'sdk_url'           => searchx_sdk_url(),
            'default_language'  => searchx_resolve_text('searchx_default_language', 'SEARCHX_DEFAULT_LANGUAGE', 'en'),
            'settings'          => array(
                // Layout & behaviour
                'platform'               => 'custom',
                'compactPagination'      => searchx_resolve_bool('searchx_compact_pagination', true),
                'defaultProductsPerPage' => absint(searchx_resolve_text('searchx_default_products_per_page', '', '24')),
                'searchPageURL'          => searchx_resolve_text('searchx_search_page_url', '', '/searchx'),
                'mobileViewPort'         => searchx_resolve_text('searchx_mobile_viewport', '', '900px'),
                'defaultPlaceholder'     => searchx_resolve_text('searchx_default_placeholder', '', ''),

                // Search bar popup
                'showPopupAddToCart'     => searchx_resolve_bool('searchx_show_popup_add_to_cart', false),
                'showPopupSearchIcon'    => searchx_resolve_bool('searchx_show_popup_search_icon', true),

                // Product cards
                'showBrand'              => searchx_resolve_bool('searchx_show_brand', true),
                'showSizes'              => searchx_resolve_bool('searchx_show_sizes', true),
                'showColor'              => searchx_resolve_bool('searchx_show_color', true),
                'showDescription'        => searchx_resolve_bool('searchx_show_description', false),
                'showSalePrice'          => searchx_resolve_bool('searchx_show_sale_price', false),
                'showAddToCartButton'    => searchx_resolve_bool('searchx_show_add_to_cart_button', true),
                'wishlistEnabled'        => searchx_resolve_bool('searchx_wishlist_enabled', true),
                'cartButtonText'         => searchx_resolve_text('searchx_cart_button_text', '', ''),
                'wishlistButtonText'     => searchx_resolve_text('searchx_wishlist_button_text', '', ''),

                // Filter sidebar
                'showBrandFacet'         => searchx_resolve_bool('searchx_show_brand_facet', true),
                'showCategoryFacet'      => searchx_resolve_bool('searchx_show_category_facet', true),
                'showPriceRangeFilter'   => searchx_resolve_bool('searchx_show_price_range_filter', true),
                'showOnSaleFacet'        => searchx_resolve_bool('searchx_show_on_sale_facet', false),
                'showSizeFilter'         => searchx_resolve_bool('searchx_show_size_filter', true),
                'showColorFilter'        => searchx_resolve_bool('searchx_show_color_filter', true),

                // AI search
                'aiSearchEnabled'        => searchx_resolve_bool('searchx_ai_search_enabled', false),
            ),
        )
    );
}

/**
 * Public config passed to SearchXSDK.init().
 *
 * @return array
 */
// Expose checkout eligibility only for an unambiguous minimum-spend rule.
add_action('woocommerce_blocks_loaded', function () {
    if (!function_exists('woocommerce_store_api_register_endpoint_data')) {
        return;
    }
    woocommerce_store_api_register_endpoint_data(array(
        'endpoint' => 'cart',
        'namespace' => 'searchx',
        'data_callback' => 'searchx_free_shipping_amounts',
        'schema_callback' => function () {
            return array(
                'eligible_subtotal' => array('type' => 'integer', 'readonly' => true),
                'threshold' => array('type' => 'integer', 'readonly' => true),
                'addition_discount_bps' => array('type' => 'integer', 'readonly' => true),
            );
        },
        'schema_type' => ARRAY_A,
    ));
});

function searchx_free_shipping_amounts() {
    $cart = WC()->cart;
    if (!$cart || !$cart->needs_shipping()) {
        return array();
    }
    $packages = $cart->get_shipping_packages();
    if (count($packages) !== 1) {
        return array();
    }
    $zone = WC_Shipping_Zones::get_zone_matching_package(reset($packages));
    $rules = array_filter($zone->get_shipping_methods(true), function ($method) {
        return 'free_shipping' === $method->id;
    });
    if (count($rules) !== 1) {
        return array();
    }
    $rule = reset($rules);
    if ('min_amount' !== $rule->get_option('requires')) {
        return array();
    }
    $subtotal = $cart->get_displayed_subtotal();
    if ('yes' !== $rule->get_option('ignore_discounts')) {
        $subtotal -= $cart->get_discount_total();
        if ($cart->display_prices_including_tax()) {
            $subtotal -= $cart->get_discount_tax();
        }
    }
    $scale = 10 ** wc_get_price_decimals();
    $amounts = array(
        'eligible_subtotal' => (int) round(max(0, $subtotal) * $scale),
        'threshold' => (int) round((float) $rule->get_option('min_amount') * $scale),
    );
    $coupons = $cart->get_coupons();
    if (!$coupons || 'yes' === $rule->get_option('ignore_discounts')) {
        $amounts['addition_discount_bps'] = 0;
    } elseif (count($coupons) === 1) {
        $coupon = reset($coupons);
        if ($coupon->is_type('percent')) {
            // Use the full rate even when the coupon applies to only some products.
            $amounts['addition_discount_bps'] = (int) ceil((float) $coupon->get_amount() * 100);
        }
    }
    return $amounts;
}

function searchx_current_page_language() {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
    $language = apply_filters('wpml_current_language', null);
    if (!$language && function_exists('pll_current_language')) {
        $language = pll_current_language('locale');
    }
    if (!$language) {
        $language = get_locale();
    }
    return strtolower(str_replace('_', '-', (string) $language));
}

function searchx_browser_config() {
    $config   = searchx_config();
    $settings = $config['settings'];
    $direct   = 'direct' === $config['request_mode'];
    $browser_api_key = $direct ? trim((string) $config['public_api_key']) : SEARCHX_BROWSER_PROXY_API_KEY;
    $browser_api_url = $direct
        ? (searchx_resolve_api_page_url($config['api_page_url']) ?: searchx_resolve_api_page_url(SEARCHX_DEFAULT_API_PAGE_URL))
        : searchx_proxy_url();

    // Strip empty optional text settings so the SDK can apply its own defaults.
    foreach (array('defaultPlaceholder', 'cartButtonText', 'wishlistButtonText') as $optional_key) {
        if (isset($settings[$optional_key]) && '' === trim((string) $settings[$optional_key])) {
            unset($settings[$optional_key]);
        }
    }

    $sdk_config = array(
        'cart' => array('url' => rest_url('wc/store/v1/cart'), 'format' => 'woocommerce', 'nonce' => wp_create_nonce('wc_store_api')),
        'pageLanguage' => searchx_current_page_language(),
        'app_id'     => $config['app_id'],
        'api_key'    => $browser_api_key,
        'apiPageURL' => $browser_api_url,
        'settings'   => $settings,
        'components' => array(
            'SearchBar'  => array('roots' => searchx_bar_roots()),
            'SearchPage' => array('roots' => searchx_page_roots()),
        ),
        'woocommerce' => array(
            'wishlistAddUrl' => esc_url_raw(rest_url('searchx/v1/wishlist/add')),
            'restNonce'      => wp_create_nonce('wp_rest'),
            // Send to cart from the AI assistant's selections: WooCommerce's
            // own AJAX add to cart, once per product, then the cart page.
            'addToCartUrl'   => class_exists('WC_AJAX') ? esc_url_raw(WC_AJAX::get_endpoint('add_to_cart')) : '',
            'cartUrl'        => function_exists('wc_get_cart_url') ? esc_url_raw(wc_get_cart_url()) : '',
        ),
    );

    if (!empty($config['default_language'])) {
        $sdk_config['defaultLanguage'] = $config['default_language'];
    }

    // Start without the session cookies. The bootstrap switches them on once
    // the shopper allows statistics cookies (WP Consent API, or the store's
    // banner calling window.searchxSetCookieConsent(true)).
    if (searchx_wait_for_cookie_consent()) {
        $sdk_config['cookieConsent'] = false;
    }

    return apply_filters('searchx_browser_config', $sdk_config, $config);
}

/**
 * REST API URL exposed to the browser for SearchX requests.
 *
 * @return string
 */
function searchx_proxy_url() {
    return esc_url_raw(wp_make_link_relative(rest_url('searchx/v1/proxy')));
}

/**
 * Allow SDK analytics/session headers if the REST API is called cross-origin.
 *
 * @param array $headers Allowed CORS request headers.
 * @return array
 */
function searchx_allowed_cors_headers($headers) {
    $headers[] = 'X-Session-ID';

    return array_values(array_unique($headers));
}
add_filter('rest_allowed_cors_headers', 'searchx_allowed_cors_headers');

/**
 * Whether enough configuration exists to load the CDN SDK.
 *
 * @return bool
 */
function searchx_is_configured() {
    $config = searchx_config();
    $browser_api_key = 'direct' === $config['request_mode']
        ? $config['public_api_key']
        : $config['api_key'];

    return '' !== trim((string) $config['app_id'])
        && '' !== trim((string) $browser_api_key)
        && '' !== trim((string) $config['sdk_url']);
}

/**
 * Register the public proxy endpoint used by the browser SDK.
 */
function searchx_register_rest_routes() {
    $route_args = array(
        'methods'             => array('GET', 'POST'),
        'callback'            => 'searchx_proxy_request',
        'permission_callback' => '__return_true',
    );

    register_rest_route('searchx/v1', '/proxy', $route_args);
    register_rest_route('searchx/v1', '/proxy/(?P<searchx_path>.*)', $route_args);

    register_rest_route(
        'searchx/v1',
        '/wishlist/add',
        array(
            'methods'             => 'POST',
            'callback'            => 'searchx_add_to_wishlist_request',
            'permission_callback' => 'searchx_wishlist_permission_check',
        )
    );
}
add_action('rest_api_init', 'searchx_register_rest_routes');

/**
 * Validate same-site REST nonce and rate-limit wishlist writes.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function searchx_wishlist_permission_check($request) {
    $nonce = (string) $request->get_header('x_wp_nonce');

    if ('' === $nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
        return new WP_Error(
            'searchx_wishlist_invalid_nonce',
            __('SearchX wishlist request is not authorized.', 'searchx-for-woocommerce'),
            array('status' => 403)
        );
    }

    $retry_after = searchx_wishlist_rate_limit();

    if ($retry_after > 0) {
        return new WP_Error(
            'searchx_wishlist_rate_limited',
            __('SearchX wishlist rate limit exceeded.', 'searchx-for-woocommerce'),
            array(
                'status'      => 429,
                'retry_after' => $retry_after,
            )
        );
    }

    return true;
}

/**
 * Extract the SearchX unique_id from an SDK event product payload.
 *
 * @param mixed $product Product payload from the SDK.
 * @return string
 */
function searchx_product_unique_id($product) {
    if (!is_array($product)) {
        return '';
    }

    return isset($product['unique_id']) && is_scalar($product['unique_id'])
        ? trim((string) $product['unique_id'])
        : '';
}

/**
 * Resolve a WooCommerce product from SearchX unique_id as product ID.
 *
 * @param mixed $product Product payload from the SDK.
 * @return WC_Product|false
 */
function searchx_resolve_woocommerce_product($product) {
    if (!function_exists('wc_get_product')) {
        return false;
    }

    $unique_id = searchx_product_unique_id($product);

    if ('' === $unique_id || !ctype_digit($unique_id)) {
        return false;
    }

    return wc_get_product(absint($unique_id));
}

/**
 * Add a SearchX product to YITH WooCommerce Wishlist when available.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function searchx_add_to_wishlist_request($request) {
    if (!function_exists('YITH_WCWL') || !method_exists(YITH_WCWL(), 'add')) {
        return new WP_Error(
            'searchx_yith_wishlist_unavailable',
            __('YITH WooCommerce Wishlist is not active.', 'searchx-for-woocommerce'),
            array('status' => 501)
        );
    }

    $params      = $request->get_json_params();
    $product     = isset($params['product']) ? $params['product'] : array();
    $woo_product = searchx_resolve_woocommerce_product($product);

    if (!$woo_product) {
        return new WP_Error(
            'searchx_woocommerce_product_not_found',
            __('The SearchX product unique_id could not be matched to a WooCommerce product ID.', 'searchx-for-woocommerce'),
            array('status' => 404)
        );
    }

    $product_id = $woo_product->get_id();
    $result     = YITH_WCWL()->add(array('product_id' => $product_id));

    if (is_wp_error($result)) {
        return new WP_Error(
            'searchx_yith_add_to_wishlist_failed',
            $result->get_error_message(),
            array('status' => 409)
        );
    }

    if (false === $result) {
        return new WP_Error(
            'searchx_yith_add_to_wishlist_failed',
            __('YITH WooCommerce Wishlist could not add this product.', 'searchx-for-woocommerce'),
            array('status' => 409)
        );
    }

    return new WP_REST_Response(
        array(
            'success'    => true,
            'product_id' => $product_id,
        ),
        200
    );
}

/**
 * Upstream paths the proxy is allowed to forward to.
 *
 * Returned as PCRE patterns matched against the URL-decoded path. Keeps the
 * proxy from being used as a general-purpose relay against the SearchX API
 * with the merchant's private key — only the endpoints the SDK actually calls
 * are reachable. In particular `/analytics/{app_id}` (analytics READ) is not
 * in the default allowlist.
 *
 * @return array
 */
function searchx_proxy_allowed_paths() {
    return apply_filters(
        'searchx_proxy_allowed_paths',
        array(
            '#^instant-search$#',
            '#^instant-search/multi$#',
            '#^analytics$#',
            '#^applications/authenticate$#',
            '#^applications/[A-Za-z0-9_-]+/analytics$#',
            '#^applications/[A-Za-z0-9_-]+/search-settings$#',
        )
    );
}

/**
 * Hostnames the proxy is allowed to forward to.
 *
 * The proxy attaches the merchant's private API key to every upstream call, so
 * the destination host is constrained to known SearchX endpoints. Without this
 * a compromised admin could repoint `api_page_url` at an internal service
 * (e.g. a cloud metadata endpoint) or an attacker-controlled host and harvest
 * the key from the forwarded Authorization header. `wp_http_validate_url()`
 * already blocks RFC1918 and loopback, but not link-local metadata IPs, IPv6
 * private ranges, or external domains — this closes that gap.
 *
 * Self-hosted / white-label deployments can extend the list via the filter.
 *
 * @return array
 */
function searchx_proxy_allowed_hosts() {
    return apply_filters(
        'searchx_proxy_allowed_hosts',
        array(
            'admin.searchxengine.ai',
            'staging.searchxengine.ai',
        )
    );
}

/**
 * Resolve an allowlisted SearchX API base URL for browser or proxy use.
 *
 * @param string $url Candidate API base URL.
 * @return string
 */
function searchx_resolve_api_page_url($url) {
    $url = untrailingslashit(esc_url_raw(trim((string) $url)));

    if ('' === $url || !wp_http_validate_url($url)) {
        return '';
    }

    $host          = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    $allowed_hosts = array_map('strtolower', searchx_proxy_allowed_hosts());

    return '' !== $host && in_array($host, $allowed_hosts, true) ? $url : '';
}

/**
 * Best-effort client IP for proxy rate-limiting buckets.
 *
 * REMOTE_ADDR by default. Sites behind a trusted reverse proxy can opt in to
 * a different header (e.g. HTTP_X_FORWARDED_FOR) via the
 * `searchx_proxy_client_ip_header` filter.
 *
 * @return string
 */
function searchx_get_client_ip() {
    $remote = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

    $trusted_header = preg_replace('/[^A-Za-z0-9_]/', '', (string) apply_filters('searchx_proxy_client_ip_header', ''));

    if ('' !== $trusted_header && !empty($_SERVER[$trusted_header])) {
        $trusted_value = sanitize_text_field(wp_unslash($_SERVER[$trusted_header]));
        $candidate     = trim(explode(',', $trusted_value)[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }

    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
}

/**
 * Increment a fixed-window rate-limit counter and return its post-increment
 * value.
 *
 * Uses `wp_cache_incr()` when a persistent object cache is available so the
 * read-modify-write is atomic. Without one it falls back to transients, where
 * a burst from a single IP can briefly exceed the cap at the window boundary —
 * acceptable degradation for installs with no object cache.
 *
 * @param string $key    Counter cache key.
 * @param int    $window Bucket lifetime in seconds.
 * @return int Count including the current request.
 */
function searchx_proxy_rate_limit_hit($key, $window) {
    if (wp_using_ext_object_cache()) {
        // The add-first path makes the first request one atomic cache
        // operation. A concurrent request that loses the add races only on
        // the increment, which persistent object caches implement atomically.
        if (wp_cache_add($key, 1, 'searchx', $window * 2)) {
            return 1;
        }

        $count = wp_cache_incr($key, 1, 'searchx');

        if (false === $count) {
            wp_cache_add($key, 1, 'searchx', $window * 2);
            $count = wp_cache_incr($key, 1, 'searchx');
        }

        return max(1, (int) $count);
    }

    $count = (int) get_transient($key) + 1;
    set_transient($key, $count, $window * 2);

    return $count;
}

/**
 * Fixed-window rate limit for local wishlist writes.
 *
 * @return int Seconds to wait before retrying, or 0 when within the limit.
 */
function searchx_wishlist_rate_limit() {
    $window = (int) apply_filters('searchx_wishlist_rate_limit_window', 60);

    if ($window <= 0) {
        return 0;
    }

    $ip = searchx_get_client_ip();

    if ('' === $ip) {
        $identity = 'unknown';
        $max      = (int) apply_filters('searchx_wishlist_rate_limit_unknown_max', 5);
    } else {
        $identity = $ip;
        $max      = (int) apply_filters('searchx_wishlist_rate_limit_max', 30);
    }

    if ($max <= 0) {
        return 0;
    }

    $bucket   = (int) floor(time() / $window);
    $reset_in = max(1, ($bucket + 1) * $window - time());
    $key      = 'searchx_wl_' . md5($identity . '|' . $bucket);

    return searchx_proxy_rate_limit_hit($key, $window) > $max ? (int) $reset_in : 0;
}

/**
 * Fixed-window rate limit on the proxy route.
 *
 * Enforces three buckets in one fixed window:
 *  - per client IP (default 120 req/min, matching SearchX's own per-IP limit
 *    so the proxy never rejects traffic upstream would have accepted);
 *  - a single shared bucket for requests with no usable client IP, so a
 *    suppressed `REMOTE_ADDR` fails closed into a low cap instead of bypassing
 *    the limiter entirely;
 *  - a global per-install ceiling, so a distributed attack across many IPs
 *    can't burn the merchant's whole upstream quota (every proxied request
 *    reaches SearchX from the one WordPress server IP).
 *
 * Caps and window are filterable via `searchx_proxy_rate_limit_max`,
 * `searchx_proxy_rate_limit_unknown_max`, `searchx_proxy_rate_limit_global_max`
 * and `searchx_proxy_rate_limit_window`.
 *
 * @return int Seconds to wait before retrying, or 0 when within all limits.
 */
function searchx_proxy_rate_limit() {
    $window = (int) apply_filters('searchx_proxy_rate_limit_window', 60);

    if ($window <= 0) {
        return 0;
    }

    $ip = searchx_get_client_ip();

    if ('' === $ip) {
        $ip_identity = 'unknown';
        $ip_max      = (int) apply_filters('searchx_proxy_rate_limit_unknown_max', 10);
    } else {
        $ip_identity = $ip;
        $ip_max      = (int) apply_filters('searchx_proxy_rate_limit_max', 120);
    }

    $global_max = (int) apply_filters('searchx_proxy_rate_limit_global_max', 1200);

    $bucket   = (int) floor(time() / $window);
    $reset_in = max(1, ($bucket + 1) * $window - time());

    $checks = array(
        array('searchx_pr_' . md5($ip_identity . '|' . $bucket), $ip_max),
        array('searchx_pr_global_' . $bucket, $global_max),
    );

    foreach ($checks as $check) {
        list($key, $max) = $check;

        if ($max <= 0) {
            continue;
        }

        if (searchx_proxy_rate_limit_hit($key, $window) > $max) {
            return (int) $reset_in;
        }
    }

    return 0;
}

/**
 * Validate a JSON response without requiring PHP 8.3.
 *
 * @param string $body Upstream response body.
 * @return bool
 */
function searchx_proxy_is_valid_json($body) {
    if (function_exists('json_validate')) {
        return json_validate($body);
    }

    json_decode($body);

    return JSON_ERROR_NONE === json_last_error();
}

/**
 * Serve a validated upstream JSON body without decoding and re-encoding it.
 *
 * @param string $body Upstream response body.
 * @param int    $status Upstream response status.
 * @return WP_REST_Response
 */
function searchx_proxy_raw_json_response($body, $status) {
    add_filter(
        'rest_pre_serve_request',
        function ($served) use ($body, $status) {
            status_header($status);
            header('Content-Type: application/json; charset=utf-8');
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated JSON is intentionally passed through byte-for-byte.

            return true;
        },
        10,
        1
    );

    return new WP_REST_Response(null, $status);
}

/**
 * Forward SDK API requests to SearchX without exposing the private key.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function searchx_proxy_request($request) {
    $retry_after = searchx_proxy_rate_limit();

    if ($retry_after > 0) {
        $rate_limited = new WP_REST_Response(
            array(
                'code'    => 'searchx_proxy_rate_limited',
                'message' => __('SearchX proxy rate limit exceeded.', 'searchx-for-woocommerce'),
                'data'    => array('status' => 429),
            ),
            429
        );
        $rate_limited->header('Retry-After', (string) $retry_after);

        return $rate_limited;
    }

    $config       = searchx_config();
    $api_key      = trim((string) $config['api_key']);
    $api_page_url = trim((string) $config['api_page_url']);

    if ('' === $api_key || '' === $api_page_url) {
        return new WP_Error(
            'searchx_not_configured',
            __('SearchX API credentials are not configured.', 'searchx-for-woocommerce'),
            array('status' => 500)
        );
    }

    if (!wp_http_validate_url($api_page_url)) {
        return new WP_Error(
            'searchx_invalid_api_url',
            __('SearchX API URL is invalid.', 'searchx-for-woocommerce'),
            array('status' => 500)
        );
    }

    $api_host      = strtolower((string) wp_parse_url($api_page_url, PHP_URL_HOST));
    $allowed_hosts = array_map('strtolower', searchx_proxy_allowed_hosts());

    if ('' === $api_host || !in_array($api_host, $allowed_hosts, true)) {
        return new WP_Error(
            'searchx_api_host_not_allowed',
            __('SearchX API host is not allowed.', 'searchx-for-woocommerce'),
            array('status' => 403)
        );
    }

    $path = (string) $request->get_param('searchx_path');
    $path = ltrim($path, '/');

    // Defense-in-depth: also check the (possibly multiply) URL-decoded form so
    // payloads like ..%2F or ..%252F can't slip past the literal regex.
    $decoded_path = $path;
    for ($decode_pass = 0; $decode_pass < 3; $decode_pass++) {
        $next = rawurldecode($decoded_path);
        if ($next === $decoded_path) {
            break;
        }
        $decoded_path = $next;
    }

    $traversal_pattern = '#(^|/)\.\.(/|$)|^[a-z][a-z0-9+.-]*:|[\r\n]#i';

    if (preg_match($traversal_pattern, $path) || preg_match($traversal_pattern, $decoded_path)) {
        return new WP_Error(
            'searchx_invalid_proxy_path',
            __('SearchX proxy path is invalid.', 'searchx-for-woocommerce'),
            array('status' => 400)
        );
    }

    $allowed = false;
    foreach (searchx_proxy_allowed_paths() as $pattern) {
        if (preg_match($pattern, $decoded_path)) {
            $allowed = true;
            break;
        }
    }

    if (!$allowed) {
        return new WP_Error(
            'searchx_proxy_path_not_allowed',
            __('SearchX proxy path is not in the allowlist.', 'searchx-for-woocommerce'),
            array('status' => 403)
        );
    }

    $upstream_url = trailingslashit($api_page_url) . $path;
    $query_params = $request->get_query_params();
    $query_params = array_filter(
        $query_params,
        function ($key) {
            $key = (string) $key;
            return 'searchx_path' !== $key && 'rest_route' !== $key && (isset($key[0]) ? '_' !== $key[0] : true);
        },
        ARRAY_FILTER_USE_KEY
    );

    $is_search_settings_request = 'GET' === $request->get_method()
        && preg_match('#^applications/[A-Za-z0-9_-]+/search-settings$#', $decoded_path);

    // Search-settings accepts no query parameters: its app_id comes from the
    // route. Ignore arbitrary query strings so they cannot bypass the cache
    // or grow the persistent cache-key index without bound.
    if (!$is_search_settings_request && !empty($query_params)) {
        $upstream_url = add_query_arg($query_params, $upstream_url);
    }

    $settings_cache_ttl = searchx_settings_cache_ttl();
    $settings_cache_key = searchx_settings_cache_key($upstream_url);

    if ($is_search_settings_request && 0 !== $settings_cache_ttl) {
        $cached_settings = get_transient($settings_cache_key);

        if (
            is_array($cached_settings)
            && array_key_exists('data', $cached_settings)
            && isset($cached_settings['fetched_at'])
        ) {
            $cache_age = max(0, time() - absint($cached_settings['fetched_at']));

            if ($cache_age <= $settings_cache_ttl) {
                if ($cache_age > SEARCHX_SETTINGS_FRESH_SECONDS) {
                    searchx_schedule_settings_refresh($upstream_url);
                }

                $data = $cached_settings['data'];
                if (is_array($data) && !empty($data['agentic_search_enabled'])) {
                    $data['agentic_search_enabled'] = false;
                }
                return new WP_REST_Response(
                    $data,
                    isset($cached_settings['status']) ? (int) $cached_settings['status'] : 200
                );
            }
        }
    }

    $headers = array(
        'Accept'            => 'application/json',
        'Authorization'     => 'Bearer ' . $api_key,
        'X-SearchX-Extension' => 'woocommerce/' . SEARCHX_PLUGIN_VERSION,
        'X-SearchX-API-Key' => $api_key,
    );

    $content_type = $request->get_header('content-type');

    if (!empty($content_type)) {
        // Only forward content types the SearchX SDK is expected to send. This
        // keeps the bearer-token-attached upstream call from being used to send
        // arbitrary content types on behalf of an anonymous caller.
        $content_type_base    = strtolower(trim((string) strtok($content_type, ';')));
        $allowed_content_types = apply_filters(
            'searchx_proxy_allowed_content_types',
            array('application/json', 'application/x-www-form-urlencoded'),
            $request
        );

        if (in_array($content_type_base, $allowed_content_types, true)) {
            $headers['Content-Type'] = $content_type;
        }
    }

    // Forward the SDK session id so analytics events keep session attribution,
    // and the visitor's user agent so device/browser segmentation reflects the
    // shopper rather than the WordPress HTTP client. CRLF is stripped from both
    // so a crafted value can't inject extra upstream request headers.
    $session_id = trim(preg_replace('/[\r\n]+/', '', (string) $request->get_header('x_session_id')));

    if ('' !== $session_id) {
        $headers['X-Session-ID'] = $session_id;
    }

    // Forward the shopper's IP so SearchX rate-limits each shopper on their
    // own. Without it every proxied call arrives from this server's IP and
    // the whole store shares one budget. searchx_get_client_ip() returns a
    // validated address (or ''), honouring the
    // `searchx_proxy_client_ip_header` filter for sites behind a proxy.
    $client_ip = searchx_get_client_ip();

    if ('' !== $client_ip) {
        $headers['X-SearchX-Client-IP'] = $client_ip;
    }

    $forwarded_user_agent = trim(preg_replace('/[\r\n]+/', '', (string) $request->get_header('user_agent')));

    $headers = apply_filters('searchx_proxy_headers', $headers, $request, $config);

    $request_args = array(
        'method'      => $request->get_method(),
        // WordPress defaults to HTTP/1.0. HTTP/1.1 permits keep-alive at the
        // transport level when the configured HTTP transport can reuse it;
        // PHP-FPM still remains request-scoped, so this is an optimization and
        // not an application-level connection pool.
        'httpversion' => '1.1',
        'timeout'     => 15,
        'redirection' => 0,
        'headers'     => $headers,
    );

    if ('' !== $forwarded_user_agent) {
        $request_args['user-agent'] = $forwarded_user_agent;
    }

    if ('GET' !== $request->get_method()) {
        $request_args['body'] = $request->get_body();
    }

    $request_args = apply_filters('searchx_proxy_request_args', $request_args, $request, $config, $upstream_url);
    $response     = wp_remote_request(esc_url_raw($upstream_url), $request_args);

    if (is_wp_error($response)) {
        return new WP_Error(
            'searchx_proxy_request_failed',
            __('SearchX API request failed.', 'searchx-for-woocommerce'),
            array('status' => 502)
        );
    }

    $body         = wp_remote_retrieve_body($response);
    $status       = (int) wp_remote_retrieve_response_code($response);
    $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
    $data         = null;

    // The JSON proxy cannot stream an agent turn. Keep instant search available.
    if ($is_search_settings_request && $status >= 200 && $status < 300) {
        $settings = json_decode($body);
        if (is_object($settings) && !empty($settings->agentic_search_enabled)) {
            $settings->agentic_search_enabled = false;
            $body = wp_json_encode($settings);
        }
    }

    if ('' !== $body) {
        $is_json_content_type = false !== stripos($content_type, 'application/json');

        if ($is_json_content_type && searchx_proxy_is_valid_json($body)) {
            // Settings caching needs the structured payload, but the current
            // browser request can still receive the original upstream bytes.
            if ($is_search_settings_request && 0 !== $settings_cache_ttl && $status >= 200 && $status < 300) {
                $data = json_decode($body, true);
                searchx_store_settings_cache($settings_cache_key, $data, $status, $settings_cache_ttl);
            }

            return searchx_proxy_raw_json_response($body, $status);
        }

        // Preserve the existing fallback for valid JSON responses that do not
        // declare an application/json content type.
        $data = json_decode($body, true);

        if (JSON_ERROR_NONE !== json_last_error()) {
            return new WP_Error(
                'searchx_proxy_invalid_response',
                __('SearchX API returned an invalid JSON response.', 'searchx-for-woocommerce'),
                array('status' => 502)
            );
        }
    }

    if ($is_search_settings_request && 0 !== $settings_cache_ttl && $status >= 200 && $status < 300 && null !== $data) {
        searchx_store_settings_cache($settings_cache_key, $data, $status, $settings_cache_ttl);
    }

    return new WP_REST_Response($data, $status);
}

/**
 * Load SearchX assets on the frontend.
 */
function searchx_enqueue_assets() {
    static $enqueued = false;

    if (is_admin() || $enqueued) {
        return;
    }

    $config = searchx_config();

    if (
        '' === trim((string) $config['app_id'])
        || '' === trim((string) ('direct' === $config['request_mode'] ? $config['public_api_key'] : $config['api_key']))
        || '' === trim((string) $config['sdk_url'])
    ) {
        return;
    }

    searchx_maybe_schedule_sdk_refresh();
    $sdk_url = esc_url_raw($config['sdk_url']);

    if ('' === $sdk_url || !wp_http_validate_url($sdk_url)) {
        return;
    }

    // On HTTPS sites, refuse to load the SDK over plain HTTP to avoid mixed-content failures.
    if (is_ssl() && 0 !== strpos($sdk_url, 'https://')) {
        return;
    }

    $enqueued    = true;
    $dependencies = array();

    if (wp_script_is('react', 'registered')) {
        wp_script_add_data('react', 'strategy', 'defer');
        wp_enqueue_script('react');
        $dependencies[] = 'react';
    }

    if (wp_script_is('react-dom', 'registered')) {
        wp_script_add_data('react-dom', 'strategy', 'defer');
        wp_enqueue_script('react-dom');
        $dependencies[] = 'react-dom';
    }

    wp_enqueue_script(
        'searchx-sdk',
        $sdk_url,
        $dependencies,
        SEARCHX_PLUGIN_VERSION,
        array(
            'in_footer' => false,
            'strategy'  => 'defer',
        )
    );

    wp_register_style(
        'searchx-integration',
        false,
        array(),
        SEARCHX_PLUGIN_VERSION
    );
    wp_enqueue_style('searchx-integration');
    wp_add_inline_style('searchx-integration', searchx_inline_css());

    // Register the bootstrap before the deferred SDK. WordPress cannot keep a
    // script deferred when it has an inline script attached after the handle.
    // The bootstrap only listens for DOMContentLoaded, so it is safe to run
    // before the SDK itself has been evaluated.
    wp_add_inline_script('searchx-sdk', searchx_inline_js(), 'before');
}

/**
 * Warm only the API origin that this page's direct-mode SDK will use.
 */
function searchx_resource_hints($urls, $relation_type) {
    if ('preconnect' !== $relation_type || is_admin() || !wp_script_is('searchx-sdk', 'enqueued')) {
        return $urls;
    }
    $config = searchx_config();
    if ('direct' !== $config['request_mode']) {
        return $urls;
    }
    $browser = searchx_browser_config();
    $parts = wp_parse_url($browser['apiPageURL']);
    if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', array('http', 'https'), true)) {
        return $urls;
    }
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (rtrim(home_url(), '/') === $origin) {
        return $urls;
    }
    foreach ($urls as $hint) {
        $href = is_array($hint) ? ($hint['href'] ?? '') : $hint;
        if (rtrim($href, '/') === $origin && is_array($hint) && isset($hint['crossorigin']) && in_array($hint['crossorigin'], array('', 'anonymous'), true)) {
            return $urls;
        }
    }
    $urls[] = array('href' => $origin, 'crossorigin' => 'anonymous');
    return $urls;
}
add_filter('wp_resource_hints', 'searchx_resource_hints', 10, 2);

/**
 * Preload assets for normal post/page shortcode usage.
 */
function searchx_enqueue_assets_when_needed() {
    // Enqueue during the frontend asset phase rather than waiting for a
    // shortcode callback. Shortcodes can be rendered from archives, widgets,
    // template parts, or blocks after wp_head has already printed its scripts;
    // enqueueing there would force this handle below the footer.
    if (searchx_resolve_bool('searchx_load_on_all_pages', true)) {
        searchx_enqueue_assets();
    }
}
add_action('wp_enqueue_scripts', 'searchx_enqueue_assets_when_needed');

/**
 * Layout CSS for shortcode mount containers.
 *
 * @return string
 */
function searchx_inline_css() {
    return ".searchx-sdk-root {\n"
        . "    width: 100% !important;\n"
        . "    max-width: 100% !important;\n"
        . "    clear: both;\n"
        . "    display: block;\n"
        . "}";
}

/**
 * SDK bootstrap and host-page event handling.
 *
 * @return string
 */
function searchx_inline_js() {
    $sdk_config = wp_json_encode(searchx_browser_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return implode(
        "\n",
        array(
            '(function () {',
            '    var searchxConfig = ' . $sdk_config . ';',
            '    var searchxOrigin = window.location.origin || (window.location.protocol + "//" + window.location.host);',
            '',
            '    if (searchxConfig.apiPageURL) {',
            '        searchxConfig.apiPageURL = new URL(searchxConfig.apiPageURL, searchxOrigin).toString().replace(/\/+$/, "");',
            '    }',
            '',
            '    window.SearchXWordPressConfig = searchxConfig;',
            '',
            '    // Cookie consent. The store\'s banner can call this at any time, even',
            '    // before the SDK has loaded; the choice is applied when it does.',
            '    var searchxWaitForConsent = searchxConfig.cookieConsent === false;',
            '',
            '    window.searchxSetCookieConsent = function (allowed) {',
            '        window.searchxCookieConsent = !!allowed;',
            '        if (window.SearchXSDK && typeof window.SearchXSDK.setCookieConsent === "function") {',
            '            window.SearchXSDK.setCookieConsent(!!allowed);',
            '        }',
            '    };',
            '',
            '    function searchxWpStatisticsConsent() {',
            '        return typeof window.wp_has_consent === "function"',
            '            ? !!window.wp_has_consent("statistics")',
            '            : null;',
            '    }',
            '',
            '    if (searchxWaitForConsent) {',
            '        // WP Consent API: follow the statistics category.',
            '        document.addEventListener("wp_listen_for_consent_change", function (event) {',
            '            var changed = event && event.detail;',
            '            if (changed && Object.prototype.hasOwnProperty.call(changed, "statistics")) {',
            '                window.searchxSetCookieConsent(changed.statistics === "allow");',
            '            }',
            '        });',
            '        document.addEventListener("wp_consent_type_defined", function () {',
            '            var allowed = searchxWpStatisticsConsent();',
            '            if (allowed !== null) {',
            '                window.searchxSetCookieConsent(allowed);',
            '            }',
            '        });',
            '    }',
            '',
            '    var searchxInitAttempts = 0;',
            '    var searchxMaxAttempts = 50; // ~5s at 100ms — covers slow-CDN load',
            '',
            '    function initSearchX() {',
            '        if (!window.SearchXSDK || typeof window.SearchXSDK.init !== "function") {',
            '            if (searchxInitAttempts++ < searchxMaxAttempts) {',
            '                window.setTimeout(initSearchX, 100);',
            '            } else {',
            '                window.dispatchEvent(',
            '                    new CustomEvent("SearchX:initError", {',
            '                        detail: { error: new Error("SearchX SDK failed to load") }',
            '                    })',
            '                );',
            '            }',
            '            return;',
            '        }',
            '',
            '        if (searchxWaitForConsent) {',
            '            if (typeof window.searchxCookieConsent === "boolean") {',
            '                searchxConfig.cookieConsent = window.searchxCookieConsent;',
            '            } else if (searchxWpStatisticsConsent() !== null) {',
            '                searchxConfig.cookieConsent = searchxWpStatisticsConsent();',
            '            }',
            '        }',
            '',
            '        var initResult = window.SearchXSDK.init(searchxConfig);',
            '',
            '        if (initResult && typeof initResult.catch === "function") {',
            '            initResult.catch(function (error) {',
            '                window.dispatchEvent(',
            '                    new CustomEvent("SearchX:initError", {',
            '                        detail: { error: error }',
            '                    })',
            '                );',
            '            });',
            '        }',
            '    }',
            '',
            '    if (document.readyState === "loading") {',
            '        document.addEventListener("DOMContentLoaded", initSearchX);',
            '    } else {',
            '        initSearchX();',
            '    }',
            '',
            '    function searchxDispatchFallback(eventName, product, error, response) {',
            '        window.dispatchEvent(',
            '            new CustomEvent(eventName, {',
            '                detail: {',
            '                    product: product,',
            '                    error: error || null,',
            '                    response: response || null',
            '                }',
            '            })',
            '        );',
            '    }',
            '',
            '    function searchxPostWooCommerceAction(url, product, quantity) {',
            '        return window.fetch(url, {',
            '            method: "POST",',
            '            credentials: "same-origin",',
            '            headers: {',
            '                "Content-Type": "application/json",',
            '                "X-WP-Nonce": searchxConfig.woocommerce && searchxConfig.woocommerce.restNonce',
            '                    ? searchxConfig.woocommerce.restNonce',
            '                    : ""',
            '            },',
            '            body: JSON.stringify({',
            '                product: product,',
            '                quantity: quantity || 1',
            '            })',
            '        }).then(function (response) {',
            '            return response.json().catch(function () {',
            '                return {};',
            '            }).then(function (data) {',
            '                if (!response.ok || !data.success) {',
            '                    var message = data && typeof data.message === "string"',
            '                        ? data.message',
            '                        : "SearchX WooCommerce action failed";',
            '                    var error = new Error(message);',
            '                    error.response = data;',
            '                    throw error;',
            '                }',
            '',
            '                return data;',
            '            });',
            '        });',
            '    }',
            '',
            '    window.addEventListener("SearchX:addToCart", function (event) {',
            '        var product = event.detail && event.detail.product;',
            '        var productId = product && product.unique_id ? String(product.unique_id).trim() : "";',
            '',
            '        if (!product) {',
            '            return;',
            '        }',
            '',
            '        if (!/^[0-9]+$/.test(productId)) {',
            '            searchxDispatchFallback("SearchX:woocommerceAddToCart", product, new Error("SearchX product.unique_id is not a WooCommerce product ID"));',
            '            return;',
            '        }',
            '',
            '        var addToCartUrl = new URL(window.location.href);',
            '        addToCartUrl.searchParams.set("add-to-cart", productId);',
            '        addToCartUrl.searchParams.set("quantity", "1");',
            '',
            '        window.location.href = addToCartUrl.toString();',
            '    });',
            '',
            '    // Send to cart: every selection from the AI assistant at once. Each is',
            '    // added with WooCommerce\'s own AJAX add to cart (a variation id is',
            '    // accepted as is), one after the other, then the cart opens. Claimed',
            '    // with preventDefault, so the SDK does not also send one',
            '    // SearchX:addToCart per product (each of those would leave the page).',
            '    window.addEventListener("SearchX:addToCartMany", function (event) {',
            '        var products = event.detail && Array.isArray(event.detail.products) ? event.detail.products : [];',
            '        var woo = searchxConfig.woocommerce || {};',
            '',
            '        if (!products.length || !window.fetch || !woo.addToCartUrl || !woo.cartUrl) {',
            '            return;',
            '        }',
            '',
            '        event.preventDefault();',
            '',
            '        var ids = products.map(function (product) {',
            '            var variant = product && product.variant_id ? String(product.variant_id).trim() : "";',
            '            var id = product && product.unique_id ? String(product.unique_id).trim() : "";',
            '            return /^[0-9]+$/.test(variant) ? variant : id;',
            '        }).filter(function (id) {',
            '            return /^[0-9]+$/.test(id);',
            '        });',
            '',
            '        ids.reduce(function (previous, id) {',
            '            return previous.then(function () {',
            '                var body = new URLSearchParams();',
            '                body.append("product_id", id);',
            '                body.append("quantity", "1");',
            '                return fetch(woo.addToCartUrl, {',
            '                    method: "POST",',
            '                    credentials: "same-origin",',
            '                    headers: { "Content-Type": "application/x-www-form-urlencoded" },',
            '                    body: body.toString()',
            '                }).catch(function () {',
            '                    return null;',
            '                });',
            '            });',
            '        }, Promise.resolve()).then(function () {',
            '            window.location.href = woo.cartUrl;',
            '        });',
            '    });',
            '',
            '    window.addEventListener("SearchX:addToWishlist", function (event) {',
            '        var product = event.detail && event.detail.product;',
            '        var wishlistAddUrl = searchxConfig.woocommerce && searchxConfig.woocommerce.wishlistAddUrl;',
            '',
            '        if (!product) {',
            '            return;',
            '        }',
            '',
            '        if (!window.fetch || !wishlistAddUrl) {',
            '            searchxDispatchFallback("SearchX:woocommerceAddToWishlist", product, new Error("SearchX WooCommerce wishlist route is unavailable"));',
            '            return;',
            '        }',
            '',
            '        searchxPostWooCommerceAction(wishlistAddUrl, product, 1)',
            '            .then(function () {',
            '                if (window.jQuery && window.jQuery(document.body).trigger) {',
            '                    window.jQuery(document.body).trigger("added_to_wishlist", [product]);',
            '                }',
            '            })',
            '            .catch(function (error) {',
            '                searchxDispatchFallback("SearchX:woocommerceAddToWishlist", product, error, error.response);',
            '            });',
            '    });',
            '})();',
        )
    );
}

/**
 * Emit the next available SearchBar root.
 *
 * Usage: [searchx_bar]
 *
 * @return string
 */
function searchx_bar_shortcode() {
    static $index = 0;

    searchx_enqueue_assets();

    $roots = searchx_bar_roots();

    if (!isset($roots[$index])) {
        return '<!-- SearchX: no SearchBar root is configured for this shortcode instance. -->';
    }

    $id = $roots[$index];
    $index++;

    return '<div id="' . esc_attr($id) . '" class="searchx-sdk-root searchx-sdk-root--bar"></div>';
}
add_shortcode('searchx_bar', 'searchx_bar_shortcode');

/**
 * Emit the next available SearchPage root.
 *
 * Usage: [searchx_page]
 *
 * @return string
 */
function searchx_page_shortcode() {
    static $index = 0;

    searchx_enqueue_assets();

    $roots = searchx_page_roots();

    if (!isset($roots[$index])) {
        return '<!-- SearchX: no SearchPage root is configured for this shortcode instance. -->';
    }

    $id = $roots[$index];
    $index++;

    return '<div id="' . esc_attr($id) . '" class="searchx-sdk-root searchx-sdk-root--page"></div>';
}
add_shortcode('searchx_page', 'searchx_page_shortcode');

/**
 * Field definitions for WooCommerce > Settings > SearchX.
 *
 * @return array
 */
function searchx_settings_fields() {
    return array(
        array(
            'title' => __('SearchX for WooCommerce', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Configure your SearchX credentials. Custom widget CSS and translations are managed in the SearchX admin and applied automatically.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_credentials',
        ),
        array(
            'title'    => __('App ID', 'searchx-for-woocommerce'),
            'id'       => 'searchx_app_id',
            'type'     => 'text',
            'desc_tip' => __('Your SearchX application identifier.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'    => __('Secret API key', 'searchx-for-woocommerce'),
            'id'       => 'searchx_api_key',
            'type'     => 'password',
            'desc_tip' => __('Copy the Secret API key from your store\'s API Keys page in SearchX. It stays on this server: Through WordPress mode uses it for searches, and Send orders to SearchX uses it to send orders. It is never sent to the browser.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'    => __('Search requests', 'searchx-for-woocommerce'),
            'id'       => 'searchx_search_request_mode',
            'type'     => 'select',
            'default'  => 'proxy',
            'options'  => array(
                'direct' => __('Direct to SearchX (recommended)', 'searchx-for-woocommerce'),
                'proxy'  => __('Through WordPress', 'searchx-for-woocommerce'),
            ),
            'desc'     => __('Direct to SearchX sends searches straight from the shopper\'s browser to SearchX with the Public browser key, so they put no load on WordPress. Agentic AI Search requires Direct to SearchX and the Public browser key below. Through WordPress sends each search through this site, which adds your Secret API key on the server.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'    => __('Public browser key', 'searchx-for-woocommerce'),
            'id'       => 'searchx_public_key',
            'type'     => 'password',
            'desc'     => __('Needed for Direct to SearchX. Copy the Public browser key from your store\'s API Keys page in SearchX. It can only search, and only from the website address set on your store in SearchX. Never paste the Secret API key here.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'       => __('API URL', 'searchx-for-woocommerce'),
            'id'          => 'searchx_api_page_url',
            'type'        => 'text',
            'default'     => SEARCHX_DEFAULT_API_PAGE_URL,
            'placeholder' => SEARCHX_DEFAULT_API_PAGE_URL,
            'desc_tip'    => __('SearchX API base URL used by the server-side proxy. This must match the environment of your keys.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'       => __('Default language', 'searchx-for-woocommerce'),
            'id'          => 'searchx_default_language',
            'type'        => 'text',
            'placeholder' => 'en',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_credentials',
        ),
        array(
            'title' => __('Sales from search & cookies', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Sales from search shows, on the store\'s Analytics tab in SearchX, how many orders and how much revenue came from shoppers who used search.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_orders',
        ),
        searchx_locked_flag_field(
            array(
                'title'   => __('Send orders to SearchX', 'searchx-for-woocommerce'),
                'desc'    => __('Send paid orders to SearchX for Sales from search. Off by default.', 'searchx-for-woocommerce'),
                'desc_tip' => __('Sent from this server with your Secret API key when an order is paid (Processing or Completed; cash on delivery only once Completed), and again if it is cancelled or refunded: order number, status, currency, total, order date and each product\'s ID, SKU, name, quantity and price. No customer details. Needs the Secret API key above.', 'searchx-for-woocommerce'),
                'id'      => 'searchx_send_orders',
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'SEARCHX_SEND_ORDERS'
        ),
        searchx_locked_flag_field(
            array(
                'title'   => __('Cookie consent', 'searchx-for-woocommerce'),
                'desc'    => __('Wait for the shopper\'s consent before setting SearchX cookies', 'searchx-for-woocommerce'),
                'desc_tip' => __('Search works either way. Without consent, searches are not linked to the order, so the order counts in the total only.', 'searchx-for-woocommerce'),
                'id'      => 'searchx_wait_for_cookie_consent',
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'SEARCHX_WAIT_FOR_COOKIE_CONSENT'
        ),
        array(
            'type'      => 'searchx_consent_help',
            'id'        => 'searchx_consent_help',
            'is_option' => false,
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_orders',
        ),
        array(
            'title' => __('Layout & behaviour', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'id'    => 'searchx_settings_behaviour',
        ),
        array(
            'title'   => __('Load SearchX assets on all pages', 'searchx-for-woocommerce'),
            'desc'    => __('Load the SearchX SDK and initialize it on every frontend page. Keep enabled when the search bar is placed in a site-wide header, menu, widget or theme template; disable to load SearchX only when a shortcode renders.', 'searchx-for-woocommerce'),
            'id'      => 'searchx_load_on_all_pages',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'             => __('Roots per shortcode', 'searchx-for-woocommerce'),
            'id'                => 'searchx_root_count',
            'type'              => 'number',
            'default'           => 3,
            'desc_tip'          => __('How many search bars / search pages may appear on a single page.', 'searchx-for-woocommerce'),
            'custom_attributes' => array('min' => 1, 'step' => 1),
        ),
        array(
            'title'    => __('Search page path', 'searchx-for-woocommerce'),
            'id'       => 'searchx_search_page_url',
            'type'     => 'text',
            'default'  => '/searchx',
            'desc_tip' => __('Path the search bar sends results to.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'   => __('Mobile viewport', 'searchx-for-woocommerce'),
            'id'      => 'searchx_mobile_viewport',
            'type'    => 'text',
            'default' => '900px',
        ),
        array(
            'title'    => __('Default products per page', 'searchx-for-woocommerce'),
            'id'       => 'searchx_default_products_per_page',
            'type'     => 'select',
            'default'  => '24',
            'desc_tip' => __('Initial number of products shown per page in the search results grid. Shoppers can still change this from the toolbar.', 'searchx-for-woocommerce'),
            'options'  => array(
                '12' => '12',
                '24' => '24',
                '36' => '36',
                '48' => '48',
            ),
        ),
        array(
            'title'   => __('Compact pagination', 'searchx-for-woocommerce'),
            'desc'    => __('Use compact pagination', 'searchx-for-woocommerce'),
            'id'      => 'searchx_compact_pagination',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('AI Search', 'searchx-for-woocommerce'),
            'desc'    => __('Enable AI Search controls (Agentic AI Search requires Direct to SearchX)', 'searchx-for-woocommerce'),
            'id'      => 'searchx_ai_search_enabled',
            'type'    => 'checkbox',
            'default' => 'no',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_behaviour',
        ),
        array(
            'title' => __('Search bar popup', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Controls the popup that opens beneath the search bar while the shopper is typing.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_popup',
        ),
        array(
            'title'   => __('Quick Add to Cart', 'searchx-for-woocommerce'),
            'desc'    => __('Show a quick Add to Cart action next to each product result inside the popup', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_popup_add_to_cart',
            'type'    => 'checkbox',
            'default' => 'no',
        ),
        array(
            'title'   => __('Search icon', 'searchx-for-woocommerce'),
            'desc'    => __('Show the magnifier glyph next to each recent search / top search suggestion', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_popup_search_icon',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_popup',
        ),
        array(
            'title' => __('Product cards', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'id'    => 'searchx_settings_cards',
        ),
        array(
            'title'   => __('Brand', 'searchx-for-woocommerce'),
            'desc'    => __('Show brand on product cards', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_brand',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Sizes', 'searchx-for-woocommerce'),
            'desc'    => __('Show sizes on product cards', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_sizes',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Colours', 'searchx-for-woocommerce'),
            'desc'    => __('Show colour swatches on product cards', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_color',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Description', 'searchx-for-woocommerce'),
            'desc'    => __('Show the product description on cards', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_description',
            'type'    => 'checkbox',
            'default' => 'no',
        ),
        array(
            'title'   => __('Sale price', 'searchx-for-woocommerce'),
            'desc'    => __('Show sale_price with the original price struck through (opt-in)', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_sale_price',
            'type'    => 'checkbox',
            'default' => 'no',
        ),
        array(
            'title'   => __('Add to Cart button', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Add to Cart button on each product card', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_add_to_cart_button',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Wishlist', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Add to Wishlist heart on each product card', 'searchx-for-woocommerce'),
            'id'      => 'searchx_wishlist_enabled',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_cards',
        ),
        array(
            'title' => __('Filter sidebar', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Which facet panels appear in the filter sidebar on the search results page.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_filters',
        ),
        array(
            'title'   => __('Brand facet', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Brand facet in the filter sidebar', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_brand_facet',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Category facet', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Categories facet in the filter sidebar', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_category_facet',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Price range filter', 'searchx-for-woocommerce'),
            'desc'    => __('Show the price range filter (slider + min/max inputs)', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_price_range_filter',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('On Sale filter', 'searchx-for-woocommerce'),
            'desc'    => __('Show the On Sale toggle (requires sale_price on indexed products)', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_on_sale_facet',
            'type'    => 'checkbox',
            'default' => 'no',
        ),
        array(
            'title'   => __('Size filter', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Size facet in the filter sidebar', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_size_filter',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Colour filter', 'searchx-for-woocommerce'),
            'desc'    => __('Show the Colour facet in the filter sidebar', 'searchx-for-woocommerce'),
            'id'      => 'searchx_show_color_filter',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_filters',
        ),
        array(
            'title' => __('Labels & suggestions', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Leave any field blank to use the SDK default.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_labels',
        ),
        array(
            'title'       => __('Search placeholder text', 'searchx-for-woocommerce'),
            'id'          => 'searchx_default_placeholder',
            'type'        => 'text',
            'placeholder' => 'Search for products...',
            'desc_tip'    => __('Text shown inside the empty search input.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'       => __('Cart button text', 'searchx-for-woocommerce'),
            'id'          => 'searchx_cart_button_text',
            'type'        => 'text',
            'placeholder' => 'Buy Now',
            'desc_tip'    => __('Label for the add-to-cart button on each product card.', 'searchx-for-woocommerce'),
        ),
        array(
            'title'       => __('Wishlist button text', 'searchx-for-woocommerce'),
            'id'          => 'searchx_wishlist_button_text',
            'type'        => 'text',
            'placeholder' => 'Save for later',
            'desc_tip'    => __('Label for the wishlist button on each product card.', 'searchx-for-woocommerce'),
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_labels',
        ),
        array(
            'title' => __('Caching', 'searchx-for-woocommerce'),
            'type'  => 'title',
            'desc'  => __('Cache static SearchX configuration and the SDK on this WordPress host. Search settings refresh in the background after 5 minutes and are never served beyond the selected maximum age. Authentication and search responses are never cached.', 'searchx-for-woocommerce'),
            'id'    => 'searchx_settings_cache',
        ),
        array(
            'title'   => __('Cache search settings', 'searchx-for-woocommerce'),
            'desc'    => __('Use the WordPress-side cache for application search-settings.', 'searchx-for-woocommerce'),
            'id'      => 'searchx_settings_cache_enabled',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('Settings cache maximum age', 'searchx-for-woocommerce'),
            'id'      => 'searchx_settings_cache_duration',
            'type'    => 'select',
            'default' => '86400',
            'options' => array(
                '3600'   => __('1 hour', 'searchx-for-woocommerce'),
                '86400'  => __('1 day', 'searchx-for-woocommerce'),
                '604800' => __('1 week', 'searchx-for-woocommerce'),
            ),
        ),
        array(
            'title'   => __('Cache SDK script locally', 'searchx-for-woocommerce'),
            'desc'    => __('Load the SearchX SDK from WordPress after the first successful download, avoiding late CDN script loading on the frontend.', 'searchx-for-woocommerce'),
            'id'      => 'searchx_sdk_cache_enabled',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'   => __('SDK update check', 'searchx-for-woocommerce'),
            'id'      => 'searchx_sdk_cache_check_interval',
            'type'    => 'select',
            'default' => '86400',
            'options' => array(
                '3600'  => __('Hourly', 'searchx-for-woocommerce'),
                '86400' => __('Daily', 'searchx-for-woocommerce'),
                '604800' => __('Weekly', 'searchx-for-woocommerce'),
            ),
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'searchx_settings_cache',
        ),
    );
}

/**
 * Show an on/off field as locked when wp-config.php already decides it.
 *
 * @param array  $field         WooCommerce settings field.
 * @param string $constant_name SEARCHX_* constant that overrides the field.
 * @return array
 */
function searchx_locked_flag_field($field, $constant_name) {
    if (!defined($constant_name)) {
        return $field;
    }

    $field['value'] = searchx_resolve_flag($field['id'], $constant_name, false) ? 'yes' : 'no';
    $field['disabled'] = true;
    $field['custom_attributes'] = array('disabled' => 'disabled');
    $field['desc'] .= ' ' . sprintf(
        /* translators: %s: name of a wp-config.php constant. */
        __('(Set by %s in wp-config.php.)', 'searchx-for-woocommerce'),
        $constant_name
    );

    return $field;
}

/**
 * Help row under the cookie consent setting: what the store's banner calls.
 *
 * @param array $field WooCommerce settings field.
 */
function searchx_render_consent_help($field) {
    echo '<tr valign="top"><th scope="row" class="titledesc"></th><td class="forminp">';
    echo '<p class="description">';
    echo esc_html__('With the WP Consent API plugin and a cookie banner that supports it, SearchX follows the shopper\'s choice for statistics cookies on its own. With any other banner, call this from the banner when the shopper allows statistics cookies, and with false when they withdraw consent:', 'searchx-for-woocommerce');
    echo '</p>';
    echo '<p><code>window.searchxSetCookieConsent(true);</code></p>';
    echo '</td></tr>';
}
add_action('woocommerce_admin_field_searchx_consent_help', 'searchx_render_consent_help');

/**
 * Register the SearchX settings tab.
 *
 * @param array $tabs WooCommerce settings tabs.
 * @return array
 */
function searchx_add_settings_tab($tabs) {
    $tabs['searchx'] = __('SearchX', 'searchx-for-woocommerce');

    return $tabs;
}
add_filter('woocommerce_settings_tabs_array', 'searchx_add_settings_tab', 51);

/**
 * Render the SearchX tab content.
 */
function searchx_settings_tab_content() {
    woocommerce_admin_fields(searchx_settings_fields());

    $settings_updated = absint(get_option('searchx_settings_cache_last_updated', 0));
    $sdk_meta         = get_option('searchx_sdk_cache_meta', array());
    $sdk_checked      = absint(get_option('searchx_sdk_cache_checked_at', 0));
    $sdk_updated      = is_array($sdk_meta) ? absint($sdk_meta['updated_at'] ?? 0) : 0;
    $sdk_exists       = false;
    list($sdk_path)   = searchx_sdk_cache_paths();

    if ('' !== $sdk_path) {
        $sdk_exists = is_readable($sdk_path);
    }

    $format_cache_time = function ($timestamp) {
        return $timestamp
            ? wp_date(
                get_option('date_format') . ' ' . get_option('time_format'),
                $timestamp
            )
            : __('Not populated yet', 'searchx-for-woocommerce');
    };

    echo '<div class="searchx-cache-status" style="margin: 1em 0; padding: 12px 16px; border: 1px solid #c3c4c7; background: #fff;">';
    echo '<p style="margin: 0 0 8px;"><strong>' . esc_html__('Cache status', 'searchx-for-woocommerce') . '</strong></p>';
    echo '<p style="margin: 4px 0;">' . esc_html__('Search settings last populated:', 'searchx-for-woocommerce') . ' ' . esc_html($format_cache_time($settings_updated)) . '</p>';
    echo '<p style="margin: 4px 0;">' . esc_html__('SDK last downloaded:', 'searchx-for-woocommerce') . ' ' . esc_html($format_cache_time($sdk_updated)) . '</p>';
    echo '<p style="margin: 4px 0 0;">' . esc_html__('SDK last update check:', 'searchx-for-woocommerce') . ' ' . esc_html($format_cache_time($sdk_checked)) . ($sdk_exists ? '' : ' — ' . esc_html__('No local SDK copy yet', 'searchx-for-woocommerce')) . '</p>';
    echo '</div>';

    echo '<p class="submit">';
    echo '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=searchx_clear_cache'), 'searchx_clear_cache')) . '">';
    echo esc_html__('Clear SearchX settings and SDK cache', 'searchx-for-woocommerce');
    echo '</a></p>';
}
add_action('woocommerce_settings_tabs_searchx', 'searchx_settings_tab_content');

function searchx_clear_cache_action() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('You are not allowed to clear the SearchX cache.', 'searchx-for-woocommerce'));
    }

    check_admin_referer('searchx_clear_cache');
    searchx_clear_runtime_cache();

    wp_safe_redirect(add_query_arg(
        array(
            'searchx_cache_cleared'      => '1',
            'searchx_cache_notice_nonce' => wp_create_nonce('searchx_cache_cleared_notice'),
        ),
        wp_get_referer() ?: admin_url('admin.php?page=wc-settings&tab=searchx')
    ));
    exit;
}
add_action('admin_post_searchx_clear_cache', 'searchx_clear_cache_action');

function searchx_cache_cleared_notice() {
    if (!isset($_GET['searchx_cache_cleared'], $_GET['searchx_cache_notice_nonce'])) {
        return;
    }

    $notice_nonce = sanitize_text_field(wp_unslash($_GET['searchx_cache_notice_nonce']));

    if (!wp_verify_nonce($notice_nonce, 'searchx_cache_cleared_notice')) {
        return;
    }

    $cache_cleared = sanitize_key(wp_unslash($_GET['searchx_cache_cleared']));

    if ('1' !== $cache_cleared) {
        return;
    }

    echo '<div class="notice notice-success is-dismissible"><p>';
    echo esc_html__('SearchX settings and SDK cache cleared.', 'searchx-for-woocommerce');
    echo '</p></div>';
}
add_action('admin_notices', 'searchx_cache_cleared_notice');

/**
 * Whether SearchX lets this key in with no Origin, as a server sends it.
 * A Public browser key always stops at 4033 before anything else is
 * checked, so 200, 4031 (another application's key) and 4034 (a suspended
 * application's) can only answer a Secret API key. Null when SearchX
 * cannot say (unreachable, an unknown key, any other answer).
 *
 * @return bool|null
 */
function searchx_key_is_secret($api_url, $app_id, $key) {
    if ('' === (string) $api_url) {
        return null;
    }

    $response = wp_remote_get(
        $api_url . '/applications/' . rawurlencode((string) $app_id) . '/search-settings',
        array(
            'timeout'     => 3,
            'redirection' => 0,
            'headers'     => array(
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $key,
                'X-SearchX-Extension' => 'woocommerce/' . SEARCHX_PLUGIN_VERSION,
            ),
        )
    );

    if (is_wp_error($response)) {
        return null;
    }

    if (200 === (int) wp_remote_retrieve_response_code($response)) {
        return true;
    }

    $body = json_decode((string) wp_remote_retrieve_body($response), true);
    $code = is_array($body) && isset($body['errorCode']) && is_numeric($body['errorCode']) ? (int) $body['errorCode'] : null;

    if (in_array($code, array(4031, 4034), true)) {
        return true;
    }

    return 4033 === $code ? false : null;
}

/**
 * Persist the SearchX tab fields.
 */
function searchx_update_settings() {
    // Direct is checked on what was posted, before anything is stored, and
    // written only if its key passes. Saving first and switching back after
    // would print a refused key into every page while SearchX is asked, and
    // a page cache could keep it.
    $refusal = searchx_direct_mode_refusal();

    if ('' !== $refusal) {
        $_POST['searchx_search_request_mode'] = 'proxy'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce before this action.
    }

    woocommerce_update_options(searchx_settings_fields());

    if ('' !== $refusal && class_exists('WC_Admin_Settings')) {
        WC_Admin_Settings::add_error($refusal);
    }

    $config = searchx_config();

    // Orders are sent with the Secret API key, so the setting means nothing
    // without one.
    if (!defined('SEARCHX_SEND_ORDERS') && searchx_send_orders_enabled() && '' === trim((string) $config['api_key'])) {
        update_option('searchx_send_orders', 'no');

        if (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error(__('Send orders to SearchX needs your Secret API key. Add it under Secret API key and turn the setting on again.', 'searchx-for-woocommerce'));
        }
    }
}

/**
 * A posted text setting as it will resolve once saved: the posted value,
 * else its wp-config constant, else the default (as searchx_resolve_text).
 *
 * @return string
 */
function searchx_posted_text($option_name, $constant_name, $default) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce before this action.
    $value = isset($_POST[$option_name]) ? trim(sanitize_text_field(wp_unslash((string) $_POST[$option_name]))) : '';

    if ('' !== $value) {
        return $value;
    }

    foreach (searchx_constant_names($constant_name) as $name) {
        if ('' !== $name && defined($name)) {
            $constant_value = constant($name);

            if (is_scalar($constant_value) && '' !== trim((string) $constant_value)) {
                return trim((string) $constant_value);
            }
        }
    }

    return (string) $default;
}

/**
 * Why the posted Direct to SearchX settings must not be saved, or '' when
 * they can. Direct prints the Public browser key into every page, so it
 * needs one, and never a Secret API key: the same key as the Secret API key
 * field is refused at once, any other is checked with SearchX.
 *
 * @return string
 */
function searchx_direct_mode_refusal() {
    if ('direct' !== searchx_posted_text('searchx_search_request_mode', '', 'proxy')) {
        return '';
    }

    $public_key = searchx_posted_text('searchx_public_key', 'SEARCHX_PUBLIC_KEY', '');

    if ('' === $public_key) {
        return __('Direct to SearchX needs the Public browser key. Add it under Public browser key and save again. Until then, searches keep going Through WordPress.', 'searchx-for-woocommerce');
    }

    $app_id = searchx_posted_text('searchx_app_id', 'SEARCHX_APP_ID', '');
    $secret = $public_key === searchx_posted_text('searchx_api_key', 'SEARCHX_SECRET_API_KEY', '')
        || ('' !== $app_id && true === searchx_key_is_secret(
            searchx_resolve_api_page_url(searchx_posted_text('searchx_api_page_url', 'SEARCHX_API_PAGE_URL', SEARCHX_DEFAULT_API_PAGE_URL))
                ?: searchx_resolve_api_page_url(SEARCHX_DEFAULT_API_PAGE_URL),
            $app_id,
            $public_key
        ));

    return $secret
        ? __('The Public browser key field holds a Secret API key, which Direct to SearchX would show to every visitor. Paste the Public browser key there and save again. Until then, searches keep going Through WordPress.', 'searchx-for-woocommerce')
        : '';
}
add_action('woocommerce_update_options_searchx', 'searchx_update_settings');

/**
 * Normalize URL settings at save time so typos surface in the admin and
 * dangerous protocols are stripped before they reach runtime.
 *
 * @param string $value Sanitized value WooCommerce is about to store.
 * @return string
 */
function searchx_sanitize_url_setting($value) {
    if (!is_string($value)) {
        return '';
    }

    $value = trim($value);

    if ('' === $value) {
        return '';
    }

    return esc_url_raw($value);
}
add_filter('woocommerce_admin_settings_sanitize_option_searchx_api_page_url', 'searchx_sanitize_url_setting');

/**
 * Add a Settings link to the plugin row.
 *
 * @param array $links Plugin action links.
 * @return array
 */
function searchx_plugin_action_links($links) {
    $url  = admin_url('admin.php?page=wc-settings&tab=searchx');
    $link = '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'searchx-for-woocommerce') . '</a>';
    array_unshift($links, $link);

    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'searchx_plugin_action_links');

/*
 * Sales from search: paid orders, sent from this server.
 *
 * Off by default ("Send orders to SearchX"). Works in two steps, like the
 * hook in the SearchX Sales from search guide, and shares its order meta key:
 *
 * 1. At checkout, on the shopper's own request, the session id from the
 *    widget's cookie is saved on the order. Payment gateways often confirm
 *    payment from their own server, where the shopper's cookies never arrive.
 * 2. When the order is paid, cancelled or refunded, the order is posted to
 *    SearchX with that saved id, from Action Scheduler so the request that
 *    changed the status never waits for SearchX.
 */

define('SEARCHX_ORDER_SESSION_META', '_searchx_session_id');
define('SEARCHX_ORDER_ACTION', 'searchx_send_order');
define('SEARCHX_ORDER_MAX_ATTEMPTS', 3);

/**
 * Whether the hand-pasted hook from the Sales from search guide is loaded.
 * It defines searchx_cookie_session_id(). While it is there the plugin sends
 * nothing itself, so no order is posted twice.
 *
 * @return bool
 */
function searchx_orders_snippet_loaded() {
    return function_exists('searchx_cookie_session_id');
}

/**
 * Whether this plugin should send orders right now.
 *
 * @return bool
 */
function searchx_orders_active() {
    if (!searchx_send_orders_enabled() || searchx_orders_snippet_loaded()) {
        return false;
    }

    $config = searchx_config();

    return '' !== trim((string) $config['app_id']) && '' !== trim((string) $config['api_key']);
}

/**
 * The shopper's SearchX session id, from the widget's cookies: the last
 * session with search activity (7 days) first, then the live session.
 *
 * @return string
 */
function searchx_orders_cookie_session_id() {
    $config = searchx_config();
    // The SDK writes the app id into the cookie name with anything outside
    // A-Z, a-z, 0-9, _ and - replaced by _.
    $app_id = preg_replace('/[^A-Za-z0-9_-]/', '_', trim((string) $config['app_id']));

    if ('' === $app_id) {
        return '';
    }

    foreach (array('_sx_last_sid_', '_sx_sid_') as $prefix) {
        $name = $prefix . $app_id;

        if (!empty($_COOKIE[$name])) {
            return substr(sanitize_text_field(wp_unslash($_COOKIE[$name])), 0, 255);
        }
    }

    return '';
}

/**
 * Step 1: save the session id on the order at checkout.
 *
 * @param WC_Order $order Order being created.
 * @return bool Whether a session id was added.
 */
function searchx_orders_remember_session($order) {
    if (!($order instanceof WC_Order) || !searchx_orders_active()) {
        return false;
    }

    if ('' !== (string) $order->get_meta(SEARCHX_ORDER_SESSION_META)) {
        return false;
    }

    $session_id = searchx_orders_cookie_session_id();

    if ('' === $session_id) {
        return false;
    }

    $order->update_meta_data(SEARCHX_ORDER_SESSION_META, $session_id);

    return true;
}
// Classic checkout. WooCommerce saves the order right after this hook.
add_action('woocommerce_checkout_create_order', 'searchx_orders_remember_session');

/**
 * Step 1 for the block checkout, which has already saved the order.
 *
 * @param WC_Order $order Order being placed.
 */
function searchx_orders_remember_session_block_checkout($order) {
    if (searchx_orders_remember_session($order)) {
        $order->save_meta_data();
    }
}
add_action('woocommerce_store_api_checkout_update_order_meta', 'searchx_orders_remember_session_block_checkout');

/**
 * Whether an order is still in the state a queued post reports. A post that
 * runs late must not report an order as paid after it was cancelled.
 *
 * @param WC_Order $order  Order.
 * @param string   $status paid, cancelled or refunded.
 * @return bool
 */
function searchx_orders_status_is_current($order, $status) {
    if ('cancelled' === $status) {
        return $order->has_status('cancelled');
    }

    if ('refunded' === $status) {
        return $order->has_status('refunded');
    }

    if (!$order->is_paid()) {
        return false;
    }

    // Cash on delivery reaches Processing at checkout, before the money is
    // collected, so it counts as paid only once it is Completed.
    return 'cod' !== $order->get_payment_method() || $order->has_status('completed');
}

/**
 * Step 2: queue a post for an order whose status just changed.
 *
 * @param int    $order_id Order id.
 * @param string $status   paid, cancelled or refunded.
 * @param int    $attempt  Attempt number, from 1.
 * @param int    $delay    Seconds to wait before sending.
 */
function searchx_orders_queue($order_id, $status, $attempt = 1, $delay = 0) {
    if (!searchx_orders_active()) {
        return;
    }

    $args = array((int) $order_id, (string) $status, (int) $attempt);

    if (function_exists('as_enqueue_async_action') && function_exists('as_schedule_single_action')) {
        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(SEARCHX_ORDER_ACTION, $args, 'searchx')) {
            return;
        }

        if ($delay > 0) {
            as_schedule_single_action(time() + $delay, SEARCHX_ORDER_ACTION, $args, 'searchx');
        } else {
            as_enqueue_async_action(SEARCHX_ORDER_ACTION, $args, 'searchx');
        }

        return;
    }

    // No Action Scheduler (it ships with WooCommerce, so this is a fallback):
    // fire and forget, so the status change never waits for SearchX.
    searchx_orders_send($order_id, $status, $attempt, false);
}

/**
 * @param int           $order_id Order id.
 * @param WC_Order|null $order    Order, when WooCommerce passes it.
 */
function searchx_orders_on_processing($order_id, $order = null) {
    $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);

    if ($order && 'cod' !== $order->get_payment_method()) {
        searchx_orders_queue($order_id, 'paid');
    }
}
add_action('woocommerce_order_status_processing', 'searchx_orders_on_processing', 10, 2);

/**
 * @param int $order_id Order id.
 */
function searchx_orders_on_completed($order_id) {
    searchx_orders_queue($order_id, 'paid');
}
add_action('woocommerce_order_status_completed', 'searchx_orders_on_completed');

/**
 * @param int $order_id Order id.
 */
function searchx_orders_on_cancelled($order_id) {
    searchx_orders_queue($order_id, 'cancelled');
}
add_action('woocommerce_order_status_cancelled', 'searchx_orders_on_cancelled');

/**
 * @param int $order_id Order id.
 */
function searchx_orders_on_refunded($order_id) {
    searchx_orders_queue($order_id, 'refunded');
}
add_action('woocommerce_order_status_refunded', 'searchx_orders_on_refunded');

/**
 * The body posted to SearchX. Order lines and totals only: no customer
 * details.
 *
 * @param WC_Order $order  Order.
 * @param string   $status paid, cancelled or refunded.
 * @return array
 */
function searchx_orders_payload($order, $status) {
    $items = array();

    foreach ($order->get_items() as $item) {
        if (!($item instanceof WC_Order_Item_Product)) {
            continue;
        }

        $product = $item->get_product();
        $qty     = (float) $item->get_quantity();

        $items[] = array(
            'product_id' => (string) $item->get_product_id(),
            'sku'        => $product ? substr((string) $product->get_sku(), 0, 255) : '',
            'name'       => substr((string) $item->get_name(), 0, 500),
            'qty'        => $qty,
            'price'      => $qty > 0 ? round((float) $item->get_total() / $qty, 2) : 0.0,
        );

        // The API accepts up to 500 lines.
        if (count($items) >= 500) {
            break;
        }
    }

    $session_id = (string) $order->get_meta(SEARCHX_ORDER_SESSION_META);
    $created    = $order->get_date_created();

    return array(
        'session_id' => '' !== $session_id ? $session_id : null,
        'order_id'   => (string) $order->get_id(),
        'status'     => $status,
        'currency'   => (string) $order->get_currency(),
        'total'      => (float) $order->get_total(),
        'items'      => $items,
        'created_at' => $created ? $created->date('c') : gmdate('c'),
    );
}

/**
 * Post one order to SearchX. Runs from Action Scheduler. A timeout, a 429 or
 * a 5xx is tried again later, up to SEARCHX_ORDER_MAX_ATTEMPTS; anything else
 * is logged to WooCommerce > Status > Logs (source "searchx").
 *
 * @param int    $order_id Order id.
 * @param string $status   paid, cancelled or refunded.
 * @param int    $attempt  Attempt number, from 1.
 * @param bool   $blocking Wait for SearchX's answer.
 * @return bool Whether SearchX accepted the order (always true when not blocking).
 */
function searchx_orders_send($order_id, $status = 'paid', $attempt = 1, $blocking = true) {
    if (!searchx_orders_active() || !in_array($status, array('paid', 'cancelled', 'refunded'), true)) {
        return false;
    }

    $order = wc_get_order($order_id);

    if (!$order || !searchx_orders_status_is_current($order, $status)) {
        return false;
    }

    $config  = searchx_config();
    $api_url = searchx_resolve_api_page_url($config['api_page_url']) ?: searchx_resolve_api_page_url(SEARCHX_DEFAULT_API_PAGE_URL);

    if ('' === $api_url) {
        return false;
    }

    $response = wp_remote_post(
        $api_url . '/applications/' . rawurlencode(trim((string) $config['app_id'])) . '/orders',
        array(
            'timeout'     => 3,
            'blocking'    => (bool) $blocking,
            'redirection' => 0,
            'headers'     => array(
                'Authorization' => 'Bearer ' . trim((string) $config['api_key']),
                'X-SearchX-Extension' => 'woocommerce/' . SEARCHX_PLUGIN_VERSION,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ),
            'body'        => wp_json_encode(searchx_orders_payload($order, $status)),
        )
    );

    if (!$blocking) {
        return true;
    }

    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

    if ($code >= 200 && $code < 300) {
        return true;
    }

    $retry = (0 === $code || 408 === $code || 429 === $code || $code >= 500) && $attempt < SEARCHX_ORDER_MAX_ATTEMPTS;

    if (function_exists('wc_get_logger')) {
        wc_get_logger()->warning(
            sprintf(
                'SearchX did not accept order %1$s (%2$s): %3$s%4$s',
                $order->get_id(),
                $status,
                $code ? 'HTTP ' . $code : 'no response',
                $retry ? ', trying again later' : ''
            ),
            array('source' => 'searchx')
        );
    }

    if ($retry) {
        searchx_orders_queue($order_id, $status, $attempt + 1, 300 * $attempt);
    }

    return false;
}
add_action(SEARCHX_ORDER_ACTION, 'searchx_orders_send', 10, 3);

/**
 * Tell the merchant to remove the hand-pasted hook once the plugin can send
 * orders itself.
 */
function searchx_orders_snippet_notice() {
    if (!searchx_send_orders_enabled() || !searchx_orders_snippet_loaded() || !current_user_can('manage_woocommerce')) {
        return;
    }

    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    if (!$screen || !in_array($screen->id, array('dashboard', 'plugins', 'woocommerce_page_wc-settings'), true)) {
        return;
    }

    echo '<div class="notice notice-warning"><p>';
    echo esc_html__('SearchX: the Sales from search code is still pasted in your theme or a custom plugin, so SearchX for WooCommerce is not sending orders itself. Remove that code to let the plugin send them. Until then, the pasted code keeps sending them.', 'searchx-for-woocommerce');
    echo '</p></div>';
}
add_action('admin_notices', 'searchx_orders_snippet_notice');

/**
 * WP Consent API: declare that SearchX follows the shopper's choice, which it
 * does while "Wait for the shopper's consent" is on.
 *
 * @return bool
 */
function searchx_consent_api_registered() {
    return searchx_wait_for_cookie_consent();
}
add_filter('wp_consent_api_registered_' . plugin_basename(__FILE__), 'searchx_consent_api_registered');

/**
 * Describe the SearchX cookies to the WP Consent API, for cookie banners and
 * cookie policies that list them.
 */
function searchx_register_consent_cookies() {
    if (!function_exists('wp_add_cookie_info')) {
        return;
    }

    $config = searchx_config();
    $app_id = preg_replace('/[^A-Za-z0-9_-]/', '_', trim((string) $config['app_id']));

    if ('' === $app_id) {
        return;
    }

    wp_add_cookie_info('_sx_sid_' . $app_id, 'SearchX', 'statistics', __('30 minutes', 'searchx-for-woocommerce'), __('The shopper\'s current search session, so searches, clicks and orders in one visit are counted together.', 'searchx-for-woocommerce'));
    wp_add_cookie_info('_sx_last_sid_' . $app_id, 'SearchX', 'statistics', __('7 days', 'searchx-for-woocommerce'), __('The last session in which the shopper used search, so an order placed later can be counted as a sale from search.', 'searchx-for-woocommerce'));
}
add_action('init', 'searchx_register_consent_cookies');

/*
 * -------------------------------------------------------------------------
 * Language feeds (SX-723)
 * -------------------------------------------------------------------------
 *
 * One product feed per translated language, for SearchX's Settings →
 * Languages. The main language keeps the store's own feed; a language's
 * feed only carries text in that language. Every item keeps the main
 * language product ID, so it matches the main feed and the cart: SearchX
 * only takes a language's products whose ids the main feed has.
 *
 * TranslatePress translates strings, so each text goes through
 * trp_translate(). WPML keeps a product per language, so each text is read
 * from the translated product. Products with no translated title are left
 * out of that language.
 *
 * Built by WP-Cron in batches into uploads/searchx/, swapped in when the
 * last batch is written; the feed URL serves the last complete file.
 *
 * ponytail: one item per product (variations are not listed) and the id is
 * the WooCommerce product ID, as add to cart and the wishlist already assume.
 * A main feed that lists variations or SKUs as ids needs an id option here.
 */

define('SEARCHX_FEED_BATCH_SIZE', 100);
define('SEARCHX_FEED_BUILD_EVENT', 'searchx_build_language_feed');
define('SEARCHX_FEED_DAILY_EVENT', 'searchx_rebuild_language_feeds');
define('SEARCHX_FEED_STALE_SECONDS', 3600);

/**
 * The multilingual plugin the feeds are read through: 'translatepress',
 * 'wpml' or ''.
 *
 * @return string
 */
function searchx_feed_adapter() {
    if (function_exists('trp_translate') && class_exists('TRP_Translate_Press')) {
        return 'translatepress';
    }

    if (defined('ICL_SITEPRESS_VERSION') && has_filter('wpml_object_id')) {
        return 'wpml';
    }

    return '';
}

/**
 * TranslatePress settings, or an empty array.
 *
 * @return array
 */
function searchx_trp_settings() {
    $trp      = TRP_Translate_Press::get_trp_instance();
    $settings = $trp ? $trp->get_component('settings') : null;
    $values   = $settings ? $settings->get_settings() : array();

    return is_array($values) ? $values : array();
}

/**
 * The store's default language code in the multilingual plugin's own form
 * (TranslatePress: el, en_US; WPML: el, en).
 *
 * @return string
 */
function searchx_feed_default_language() {
    $adapter = searchx_feed_adapter();

    if ('translatepress' === $adapter) {
        $settings = searchx_trp_settings();

        return isset($settings['default-language']) ? (string) $settings['default-language'] : '';
    }

    if ('wpml' === $adapter) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
        return (string) apply_filters('wpml_default_language', null);
    }

    return '';
}

/**
 * Translated languages that get a feed, code => name. The default language
 * is left out: it is the store's own feed.
 *
 * @return array<string, string>
 */
function searchx_feed_languages() {
    $adapter   = searchx_feed_adapter();
    $default   = searchx_feed_default_language();
    $languages = array();

    if ('translatepress' === $adapter) {
        $settings = searchx_trp_settings();
        $codes    = isset($settings['translation-languages']) && is_array($settings['translation-languages'])
            ? $settings['translation-languages']
            : array();

        foreach ($codes as $code) {
            $languages[(string) $code] = (string) $code;
        }
    } elseif ('wpml' === $adapter) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
        $active = apply_filters('wpml_active_languages', null, array('skip_missing' => 0));

        foreach (is_array($active) ? $active : array() as $code => $language) {
            $name = is_array($language) && !empty($language['native_name']) ? $language['native_name'] : $code;
            $languages[(string) $code] = (string) $name;
        }
    }

    unset($languages[$default]);

    // Codes go into a query string and a file name.
    foreach (array_keys($languages) as $code) {
        if (!preg_match('/^[A-Za-z0-9_-]{2,20}$/', $code)) {
            unset($languages[$code]);
        }
    }

    return $languages;
}

/**
 * The public feed URL of one language.
 *
 * @param string $language Language code.
 * @return string
 */
function searchx_feed_url($language) {
    return add_query_arg('searchx_feed', rawurlencode($language), home_url('/'));
}

/**
 * Where a language's feed is written.
 *
 * @param string $language Language code.
 * @return string
 */
function searchx_feed_path($language) {
    $uploads = wp_upload_dir(null, false);

    return trailingslashit($uploads['basedir']) . 'searchx/feed-' . strtolower($language) . '.xml';
}

/**
 * Text TranslatePress would show for a product text on a page in $language,
 * from its stored translations only: machine translation is switched off
 * for the call, so building a feed never spends the store's translation
 * quota.
 *
 * Strings are matched as a page renders them: texturized, and long texts
 * through wpautop, because TranslatePress stores the text nodes of rendered
 * pages.
 *
 * @param string $text     Text in the default language.
 * @param string $language TranslatePress language code.
 * @param bool   $html     Whether the text is post content.
 * @return array{0: string, 1: bool} The text and whether it was translated.
 */
function searchx_trp_text($text, $language, $html = false) {
    $source = wptexturize((string) $text);

    if ($html) {
        $source = wpautop($source);
    }

    $original = searchx_feed_plain($source);

    if ('' === $original) {
        return array('', false);
    }

    add_filter('trp_allow_machine_translation_for_string', '__return_false', PHP_INT_MAX);
    $translated = searchx_feed_plain(trp_translate($source, $language, false));
    remove_filter('trp_allow_machine_translation_for_string', '__return_false', PHP_INT_MAX);

    if ('' === $translated) {
        return array($original, false);
    }

    return array($translated, $translated !== $original);
}

/**
 * Plain text for the feed: tags removed, entities decoded, spaces collapsed.
 *
 * @param string $text Text or HTML.
 * @return string
 */
function searchx_feed_plain($text) {
    $text = html_entity_decode(wp_strip_all_tags((string) $text, true), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return trim(preg_replace('/\s+/u', ' ', $text));
}

/**
 * A product's category path, "Parent > Child", from its first category.
 *
 * @param int $product_id Product ID.
 * @return string[] Names from the top down.
 */
function searchx_feed_category_path($product_id) {
    $terms = get_the_terms($product_id, 'product_cat');

    if (!is_array($terms) || empty($terms)) {
        return array();
    }

    $term  = $terms[0];
    $names = array($term->name);

    foreach (get_ancestors($term->term_id, 'product_cat', 'taxonomy') as $ancestor_id) {
        $ancestor = get_term($ancestor_id, 'product_cat');

        if ($ancestor && !is_wp_error($ancestor)) {
            array_unshift($names, $ancestor->name);
        }
    }

    return $names;
}

/**
 * One feed item for a product in a language, or null when the product has
 * no translation there.
 *
 * @param WC_Product $product  Product in the default language.
 * @param string     $language Language code.
 * @param string     $adapter  'translatepress' or 'wpml'.
 * @return array|null
 */
function searchx_feed_item($product, $language, $adapter) {
    $id = $product->get_id();

    if ('translatepress' === $adapter) {
        list($title, $translated) = searchx_trp_text($product->get_name(), $language);

        if (!$translated) {
            return null;
        }

        $description = $product->get_short_description();
        $description = '' !== trim(wp_strip_all_tags($description)) ? $description : $product->get_description();
        list($description) = searchx_trp_text($description, $language, true);

        $path = array();
        foreach (searchx_feed_category_path($id) as $name) {
            list($path[]) = searchx_trp_text($name, $language);
        }

        $trp  = TRP_Translate_Press::get_trp_instance();
        $link = $trp->get_component('url_converter')->get_url_for_language($language, get_permalink($id), '');
    } else {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
        $translated_id = (int) apply_filters('wpml_object_id', $id, 'product', false, $language);
        $translation   = $translated_id && $translated_id !== $id ? wc_get_product($translated_id) : null;

        if (!$translation || 'publish' !== $translation->get_status()) {
            return null;
        }

        $title       = searchx_feed_plain($translation->get_name());
        $description = $translation->get_short_description();
        $description = searchx_feed_plain('' !== trim(wp_strip_all_tags($description)) ? $description : $translation->get_description());
        $path        = searchx_feed_category_path($translated_id);
        $link        = get_permalink($translated_id);
    }

    if ('' === $title) {
        return null;
    }

    $image = $product->get_image_id() ? wp_get_attachment_url($product->get_image_id()) : '';

    // A variable product is priced at its cheapest variation, as its page
    // shows: that one variation's regular and sale price, never the lowest of
    // each from two different variations (a sale above the regular price).
    if ($product->is_type('variable')) {
        $prices     = $product->get_variation_prices();
        $cheapest   = key($prices['price']);
        $price      = null !== $cheapest ? $prices['regular_price'][$cheapest] : '';
        $sale_price = null !== $cheapest && $prices['price'][$cheapest] < $price ? $prices['price'][$cheapest] : '';
    } else {
        $price      = '' !== (string) $product->get_regular_price() ? $product->get_regular_price() : $product->get_price();
        $sale_price = $product->is_on_sale() ? $product->get_sale_price() : '';
    }

    return array(
        'id'           => (string) $id,
        'title'        => $title,
        'description'  => $description,
        'link'         => (string) $link,
        'image_link'   => (string) $image,
        'price'        => $price,
        'sale_price'   => $sale_price !== $price ? $sale_price : '',
        'availability' => $product->is_in_stock() ? 'in_stock' : 'out_of_stock',
        'product_type' => implode(' > ', array_filter($path, 'strlen')),
    );
}

/**
 * An item as Google Shopping RSS, which SearchX reads as a Google feed.
 *
 * @param array  $item     From searchx_feed_item().
 * @param string $currency ISO currency.
 * @return string
 */
function searchx_feed_item_xml($item, $currency) {
    $xml = "<item>\n";

    $fields = array(
        'g:id'           => $item['id'],
        'title'          => $item['title'],
        'description'    => $item['description'],
        'link'           => $item['link'],
        'g:image_link'   => $item['image_link'],
        'g:price'        => '' !== (string) $item['price'] ? wc_format_decimal($item['price'], 2) . ' ' . $currency : '',
        'g:sale_price'   => '' !== (string) $item['sale_price'] ? wc_format_decimal($item['sale_price'], 2) . ' ' . $currency : '',
        'g:availability' => $item['availability'],
        'g:product_type' => $item['product_type'],
    );

    foreach ($fields as $tag => $value) {
        if ('' === (string) $value) {
            continue;
        }

        // Characters XML 1.0 does not allow are dropped rather than breaking the file.
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
        $xml  .= '<' . $tag . '>' . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</' . $tag . ">\n";
    }

    return $xml . "</item>\n";
}

/**
 * Start building a language's feed unless a build is already running.
 *
 * @param string $language Language code.
 * @return bool Whether a build was started.
 */
function searchx_feed_start($language) {
    $state = get_option('searchx_feed_build_' . strtolower($language));

    if (is_array($state) && isset($state['started']) && time() - (int) $state['started'] < SEARCHX_FEED_STALE_SECONDS) {
        return false;
    }

    update_option('searchx_feed_build_' . strtolower($language), array('offset' => 0, 'count' => 0, 'started' => time()), false);
    wp_schedule_single_event(time(), SEARCHX_FEED_BUILD_EVENT, array($language));

    return true;
}

/**
 * Write one batch of a language's feed; the last batch swaps the new file
 * in. A failed build leaves the last complete feed in place.
 *
 * @param string $language Language code.
 * @return bool Whether the feed is complete.
 */
function searchx_feed_build_batch($language) {
    $adapter   = searchx_feed_adapter();
    $languages = searchx_feed_languages();
    $key       = 'searchx_feed_build_' . strtolower($language);
    $state     = get_option($key);

    if ('' === $adapter || !isset($languages[$language]) || !is_array($state) || !function_exists('wc_get_products')) {
        delete_option($key);
        return false;
    }

    $path = searchx_feed_path($language);
    $tmp  = $path . '.tmp';

    if (!wp_mkdir_p(dirname($path))) {
        delete_option($key);
        return false;
    }

    $offset = (int) $state['offset'];

    if (0 === $offset) {
        $header = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n<channel>\n"
            . '<title>' . htmlspecialchars(get_bloginfo('name'), ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</title>\n"
            . '<link>' . htmlspecialchars(home_url('/'), ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</link>\n";

        if (false === file_put_contents($tmp, $header)) {
            delete_option($key);
            return false;
        }
    }

    // WPML filters queries by language: the products are the default
    // language's, read while it is current, and so is the currency their
    // prices are in. The items are then read in the feed's language (links,
    // categories), and the request's own language is put back after.
    if ('wpml' === $adapter) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
        $previous_language = apply_filters('wpml_current_language', null);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public action.
        do_action('wpml_switch_language', searchx_feed_default_language());
    }

    $products = wc_get_products(
        array(
            'status'     => 'publish',
            'visibility' => 'search',
            'type'       => array('simple', 'variable', 'grouped', 'external'),
            'limit'      => SEARCHX_FEED_BATCH_SIZE,
            'offset'     => $offset,
            'orderby'    => 'ID',
            'order'      => 'ASC',
        )
    );

    $currency = get_woocommerce_currency();
    $xml      = '';
    $count    = (int) $state['count'];

    if ('wpml' === $adapter) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public action.
        do_action('wpml_switch_language', $language);
    }

    foreach ($products as $product) {
        $item = searchx_feed_item($product, $language, $adapter);

        if (null !== $item) {
            $xml .= searchx_feed_item_xml($item, $currency);
            $count++;
        }
    }

    if ('wpml' === $adapter) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public action.
        do_action('wpml_switch_language', $previous_language);
    }

    $done = count($products) < SEARCHX_FEED_BATCH_SIZE;

    if ($done) {
        $xml .= "</channel>\n</rss>\n";
    }

    if (false === file_put_contents($tmp, $xml, FILE_APPEND)) {
        delete_option($key);
        return false;
    }

    if (!$done) {
        update_option($key, array('offset' => $offset + SEARCHX_FEED_BATCH_SIZE, 'count' => $count, 'started' => (int) $state['started']), false);
        wp_schedule_single_event(time(), SEARCHX_FEED_BUILD_EVENT, array($language));

        return false;
    }

    // An atomic swap on the same disk. On Windows a rename onto a file being
    // served can fail: copy over it instead, and never leave the .tmp behind.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
    if (!@rename($tmp, $path) && !copy($tmp, $path)) {
        wp_delete_file($tmp);
        delete_option($key);
        return false;
    }
    if (file_exists($tmp)) {
        wp_delete_file($tmp);
    }

    $meta              = get_option('searchx_feed_meta', array());
    $meta              = is_array($meta) ? $meta : array();
    $meta[$language]   = array('built_at' => time(), 'count' => $count);
    update_option('searchx_feed_meta', $meta, false);
    delete_option($key);

    return true;
}

/**
 * The build event: batches until the feed is done or about 20 seconds have
 * passed, so a quiet store needs one cron run, not one per batch. Past that
 * the next batch is already scheduled.
 *
 * ponytail: a fixed time budget, well under the usual 30 second limit; a
 * very slow store finishes over more runs.
 *
 * @param string $language Language code.
 */
function searchx_feed_build_run($language) {
    $until = microtime(true) + 20;

    while (!searchx_feed_build_batch($language) && microtime(true) < $until) {
        // An unfinished batch schedules the next; a failed one does not.
        $next = wp_next_scheduled(SEARCHX_FEED_BUILD_EVENT, array($language));

        if (false === $next) {
            return;
        }

        wp_unschedule_event($next, SEARCHX_FEED_BUILD_EVENT, array($language));
    }
}
add_action(SEARCHX_FEED_BUILD_EVENT, 'searchx_feed_build_run');

/**
 * Run due cron events in the background. The feed is served on init
 * priority 1 and exits, before WordPress runs cron on init, so a store whose
 * only visitor is SearchX would otherwise never build or rebuild its feeds.
 */
function searchx_feed_spawn_cron() {
    if ((!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) && function_exists('spawn_cron')) {
        spawn_cron();
    }
}

/**
 * Rebuild every language's feed (daily).
 */
function searchx_feed_rebuild_all() {
    foreach (array_keys(searchx_feed_languages()) as $language) {
        searchx_feed_start($language);
    }
}
add_action(SEARCHX_FEED_DAILY_EVENT, 'searchx_feed_rebuild_all');

/**
 * Keep the daily rebuild scheduled while a multilingual plugin is active.
 */
function searchx_feed_schedule() {
    $active    = '' !== searchx_feed_adapter();
    $scheduled = wp_next_scheduled(SEARCHX_FEED_DAILY_EVENT);

    if ($active && !$scheduled) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', SEARCHX_FEED_DAILY_EVENT);
    } elseif (!$active && $scheduled) {
        wp_clear_scheduled_hook(SEARCHX_FEED_DAILY_EVENT);
    }
}
add_action('init', 'searchx_feed_schedule', 20);

/**
 * Serve ?searchx_feed={language}: the last complete file. Before the first
 * one exists the build is started and the answer is 503 with Retry-After,
 * so SearchX tries again.
 *
 * Served on init, before the page is rendered: TranslatePress buffers the
 * page from init and would otherwise treat the feed as a page.
 */
function searchx_feed_serve() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only feed.
    if (!isset($_GET['searchx_feed']) || is_admin()) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only feed.
    $language  = sanitize_text_field(wp_unslash($_GET['searchx_feed']));
    $languages = searchx_feed_languages();

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!isset($languages[$language])) {
        status_header(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo esc_html__('No SearchX feed for this language.', 'searchx-for-woocommerce');
        exit;
    }

    $path = searchx_feed_path($language);

    if (!is_readable($path)) {
        searchx_feed_start($language);
        searchx_feed_spawn_cron();
        status_header(503);
        header('Retry-After: 600');
        header('Content-Type: text/plain; charset=UTF-8');
        echo esc_html__('The SearchX feed for this language is being built. Try again in a few minutes.', 'searchx-for-woocommerce');
        exit;
    }

    status_header(200);
    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Length: ' . filesize($path));
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($path)) . ' GMT');
    header('X-Robots-Tag: noindex');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a large file.
    readfile($path);
    // The daily rebuild is a cron event too.
    searchx_feed_spawn_cron();
    exit;
}
add_action('init', 'searchx_feed_serve', 1);

/**
 * WPML: a product added to the cart from search is the main language's;
 * put the current language's translation in the cart instead.
 *
 * @param int $product_id Product ID being added.
 * @return int
 */
function searchx_wpml_cart_product($product_id) {
    if ('wpml' !== searchx_feed_adapter()) {
        return $product_id;
    }

    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this public filter.
    $translated = (int) apply_filters('wpml_object_id', $product_id, get_post_type($product_id), true);

    return $translated > 0 ? $translated : $product_id;
}
add_filter('woocommerce_add_to_cart_product_id', 'searchx_wpml_cart_product');

/**
 * The language feeds on the SearchX settings tab: one URL per translated
 * language, to add in SearchX under Settings → Languages.
 */
function searchx_feed_settings_section() {
    $adapter = searchx_feed_adapter();

    if ('' === $adapter) {
        return;
    }

    $meta = get_option('searchx_feed_meta', array());
    $meta = is_array($meta) ? $meta : array();

    echo '<div class="searchx-language-feeds" style="margin: 1em 0; padding: 12px 16px; border: 1px solid #c3c4c7; background: #fff;">';
    echo '<p style="margin: 0 0 8px;"><strong>' . esc_html__('Language feeds', 'searchx-for-woocommerce') . '</strong> (' . esc_html('translatepress' === $adapter ? 'TranslatePress' : 'WPML') . ')</p>';
    echo '<p style="margin: 4px 0 8px;">' . esc_html__('Your main language keeps your own product feed. In SearchX, open your store\'s Settings → Languages and add each language below with its feed URL. Only products with a translated title are listed, with the same product IDs as your main language. The feeds are rebuilt daily.', 'searchx-for-woocommerce') . '</p>';

    $languages = searchx_feed_languages();

    if (empty($languages)) {
        echo '<p style="margin: 4px 0 0;">' . esc_html__('No translated languages yet.', 'searchx-for-woocommerce') . '</p></div>';
        return;
    }

    echo '<table class="widefat striped" style="max-width: 960px;"><thead><tr>';
    echo '<th>' . esc_html__('Language', 'searchx-for-woocommerce') . '</th>';
    echo '<th>' . esc_html__('Feed URL', 'searchx-for-woocommerce') . '</th>';
    echo '<th>' . esc_html__('Last built', 'searchx-for-woocommerce') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($languages as $code => $name) {
        $built = isset($meta[$code]['built_at']) ? (int) $meta[$code]['built_at'] : 0;
        $count = isset($meta[$code]['count']) ? (int) $meta[$code]['count'] : 0;

        echo '<tr><td>' . esc_html($name) . ($name !== $code ? ' <code>' . esc_html($code) . '</code>' : '') . '</td>';
        echo '<td><input type="text" readonly class="large-text code" onclick="this.select();" value="' . esc_attr(searchx_feed_url($code)) . '" /></td>';
        echo '<td>' . ($built
            /* translators: 1: date and time, 2: number of products */
            ? esc_html(sprintf(_n('%1$s, %2$d product', '%1$s, %2$d products', $count, 'searchx-for-woocommerce'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), $built), $count))
            : esc_html__('Not built yet: it starts the first time the URL is opened.', 'searchx-for-woocommerce')) . '</td></tr>';
    }

    echo '</tbody></table></div>';
}
add_action('woocommerce_settings_tabs_searchx', 'searchx_feed_settings_section', 20);
