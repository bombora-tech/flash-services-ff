<?php

/**
 * Shared product helpers.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Product_Helper
{
    /**
     * Returns the matching product or variation ID in the default WPML language.
     */
    public static function get_default_product_id ( $product_id ): int
    {
        $product_id = absint($product_id);

        if ( !function_exists('icl_object_id') ) {
            return $product_id;
        }

        $default_lang = apply_filters('wpml_default_language', null);
        $object_type  = 'product_variation' === get_post_type($product_id) ? 'product_variation' : 'product';
        $default_id   = icl_object_id($product_id, $object_type, false, $default_lang);

        return absint($default_id ?: $product_id);
    }

    /**
     * Returns the SKU from the default-language product or variation.
     */
    public static function get_sku ( $product_id ): string
    {
        $default_product_id = self::get_default_product_id($product_id);
        $product            = function_exists('wc_get_product') ? wc_get_product($default_product_id) : null;

        if ( $product && method_exists($product, 'get_sku') ) {
            return (string)$product->get_sku();
        }

        return (string)get_post_meta($default_product_id, '_sku', true);
    }

    /**
     * Checks whether a product belongs to the default WPML language.
     */
    public static function is_default_language ( $post_id ): bool
    {
        $default_lang = apply_filters('wpml_default_language', null);
        $details      = apply_filters('wpml_post_language_details', null, $post_id);

        if ( !is_array($details) || empty($details['language_code']) || !$default_lang ) {
            return true;
        }

        return $details['language_code'] === $default_lang;
    }
}
