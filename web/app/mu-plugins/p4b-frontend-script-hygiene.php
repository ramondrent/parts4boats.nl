<?php
/**
 * Plugin Name: P4B Frontend Script Hygiene
 * Description: Removes jQuery Migrate on the frontend and dequeues WooCommerce Table Rate Shipping checkout JS outside cart and checkout pages to reduce Total Blocking Time.
 */

if (! defined('ABSPATH')) {
    exit;
}

add_action('wp_default_scripts', static function ($scripts): void {
    if (is_admin() || ! isset($scripts->registered['jquery'])) {
        return;
    }

    $script = $scripts->registered['jquery'];
    if (! empty($script->deps)) {
        $script->deps = array_values(array_diff($script->deps, ['jquery-migrate']));
    }
});

add_action('wp_enqueue_scripts', static function (): void {
    if (is_admin()) {
        return;
    }

    $is_cart_or_checkout = (function_exists('is_cart') && is_cart())
        || (function_exists('is_checkout') && is_checkout());

    if (! $is_cart_or_checkout) {
        wp_dequeue_script('woocommerce_shipping_table_rate_checkout');
    }
}, 100);
