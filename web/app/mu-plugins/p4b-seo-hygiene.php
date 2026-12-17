<?php

/**
 * Plugin Name: P4B SEO Schema Hygiene
 * Description: Decodes HTML entities in Product.category JSON-LD and ensures Organization.logo is always populated across all Polylang domains.
 * Version:     1.0.0
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_filter('rank_math/json_ld', static function (array $data): array {
    $logoUrl = '';
    $siteIconId = (int) get_option('site_icon', 0);
    if ($siteIconId > 0) {
        $logoUrl = (string) wp_get_attachment_image_url($siteIconId, 'full');
    }

    foreach ($data as $key => $entity) {
        if (! is_array($entity)) {
            continue;
        }

        $type = $entity['@type'] ?? null;

        // Decode double-encoded entities such as "&gt;" in Product.category.
        if ($type === 'Product' && isset($entity['category']) && is_string($entity['category'])) {
            $data[$key]['category'] = html_entity_decode($entity['category'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Ensure Organization schema includes a valid logo ImageObject.
        if ($type === 'Organization' && empty($entity['logo']) && $logoUrl !== '') {
            $data[$key]['logo'] = [
                '@type' => 'ImageObject',
                '@id' => trailingslashit((string) ($entity['url'] ?? home_url('/'))) . '#logo',
                'url' => $logoUrl,
                'contentUrl' => $logoUrl,
                'width' => 512,
                'height' => 512,
                'caption' => (string) ($entity['name'] ?? 'Parts4Boats'),
            ];
        }
    }

    return $data;
}, 999);
