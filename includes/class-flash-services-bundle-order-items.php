<?php

/**
 * Decides whether bundle parent/child items should be exported to WMS.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Bundle_Order_Items
{
    public function get_bundle_parent_product_ids (): array
    {
        $product_ids = get_option('flash_shipping_bundle_parent_product_ids', []);

        if ( !is_array($product_ids) ) {
            $product_ids = preg_split('/[\s,;]+/', (string)$product_ids, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $product_ids = array_filter(array_map('absint', $product_ids));

        foreach ( $product_ids as $index => $product_id ) {
            $product_ids[$index] = Flash_Services_Product_Helper::get_default_product_id($product_id);
        }

        $product_ids          = array_values(array_unique(array_filter($product_ids)));
        $filtered_product_ids = apply_filters('flash_services_bundle_parent_product_ids', $product_ids);

        if ( !is_array($filtered_product_ids) ) {
            return $product_ids;
        }

        return array_values(array_unique(array_filter(array_map('absint', $filtered_product_ids))));
    }

    public function get_selected_bundle_contexts ( array $items, array $bundle_parent_product_ids ): array
    {
        $contexts = [
                'product_ids' => [],
                'item_ids'    => [],
                'keys'        => [],
        ];

        if ( empty($bundle_parent_product_ids) ) {
            return $contexts;
        }

        foreach ( $items as $item ) {
            $product = $item->get_product();

            if ( !$product || !$this->is_selected_bundle_parent_item($item, $product, $bundle_parent_product_ids) ) {
                continue;
            }

            $product_id_cz             = Flash_Services_Product_Helper::get_default_product_id($item->get_product_id());
            $contexts['product_ids'][] = absint($item->get_product_id());
            $contexts['product_ids'][] = $product_id_cz;
            $contexts['item_ids'][]    = absint($item->get_id());
            $contexts['keys']          = array_merge($contexts['keys'], $this->get_bundle_item_keys($item));
        }

        $contexts['product_ids'] = array_values(array_unique(array_filter(array_map('absint', $contexts['product_ids']))));
        $contexts['item_ids']    = array_values(array_unique(array_filter(array_map('absint', $contexts['item_ids']))));
        $contexts['keys']        = array_values(array_unique(array_filter(array_map('strval', $contexts['keys']))));

        return $contexts;
    }

    public function should_export_item ( $item, $product, array $bundle_parent_product_ids, array $selected_bundle_contexts ): bool
    {
        if ( $this->is_selected_bundle_child_item($item, $selected_bundle_contexts) ) {
            return false;
        }

        if (
            $product->get_type() === 'woosb'
            && !$this->is_selected_bundle_parent_item($item, $product, $bundle_parent_product_ids)
        ) {
            return false;
        }

        return true;
    }

    /**
     * True when the order item is a bundle from the "send as one product" list.
     */
    public function is_selected_parent ( $item, $product, array $bundle_parent_product_ids ): bool
    {
        return $this->is_selected_bundle_parent_item($item, $product, $bundle_parent_product_ids);
    }

    /**
     * Returns the order items that belong to the given bundle (parent) order item.
     *
     * @return array<int, WC_Order_Item_Product>
     */
    public function get_children_for_parent ( array $items, $parent_item ): array
    {
        $context = [
            'product_ids' => array_values(array_unique(array_filter([
                absint($parent_item->get_product_id()),
                Flash_Services_Product_Helper::get_default_product_id($parent_item->get_product_id()),
            ]))),
            'item_ids'    => [ absint($parent_item->get_id()) ],
            'keys'        => array_values(array_unique(array_filter(array_map('strval', $this->get_bundle_item_keys($parent_item))))),
        ];

        $children = [];

        foreach ( $items as $item ) {
            if ( (int)$item->get_id() === (int)$parent_item->get_id() ) {
                continue;
            }

            if ( $this->is_selected_bundle_child_item($item, $context) ) {
                $children[] = $item;
            }
        }

        return $children;
    }

    private function is_selected_bundle_parent_item ( $item, $product, array $bundle_parent_product_ids ): bool
    {
        if ( empty($bundle_parent_product_ids) || $product->get_type() !== 'woosb' ) {
            return false;
        }

        $product_id_cz = Flash_Services_Product_Helper::get_default_product_id($item->get_product_id());

        return in_array($product_id_cz, $bundle_parent_product_ids, true);
    }

    private function is_selected_bundle_child_item ( $item, array $selected_bundle_contexts ): bool
    {
        $is_child = false;

        if ( !empty($selected_bundle_contexts['product_ids']) ) {
            $is_child = $this->item_meta_contains_default_product_id(
                    $item,
                    [
                            '_woosb_parent_id',
                            'woosb_parent_id',
                            '_woosb_parent',
                            'woosb_parent',
                            '_woosb_parent_product_id',
                            'woosb_parent_product_id',
                            '_bundle_parent_id',
                            'bundle_parent_id',
                            '_bundle_parent_product_id',
                            'bundle_parent_product_id',
                            '_parent_product_id',
                            'parent_product_id',
                    ],
                    $selected_bundle_contexts['product_ids']
            );
        }

        if ( !$is_child && !empty($selected_bundle_contexts['item_ids']) ) {
            $is_child = $this->item_meta_contains_id(
                    $item,
                    [
                            '_woosb_parent_item_id',
                            'woosb_parent_item_id',
                            '_bundle_parent_item_id',
                            'bundle_parent_item_id',
                            '_bundled_by',
                            'bundled_by',
                            '_composite_parent',
                            'composite_parent',
                    ],
                    $selected_bundle_contexts['item_ids']
            );
        }

        if ( !$is_child && !empty($selected_bundle_contexts['keys']) ) {
            $is_child = $this->item_meta_contains_key(
                    $item,
                    [
                            '_woosb_parent_key',
                            'woosb_parent_key',
                            '_woosb_parent_cart_key',
                            'woosb_parent_cart_key',
                            '_bundle_parent_key',
                            'bundle_parent_key',
                            '_bundled_by',
                            'bundled_by',
                            '_composite_parent',
                            'composite_parent',
                    ],
                    $selected_bundle_contexts['keys']
            );
        }

        return (bool) apply_filters(
                'flash_services_order_item_is_selected_bundle_child',
                $is_child,
                $item,
                $selected_bundle_contexts
        );
    }

    private function get_bundle_item_keys ( $item ): array
    {
        $keys = [];

        foreach (
                [
                        '_woosb_key',
                        'woosb_key',
                        '_woosb_cart_key',
                        'woosb_cart_key',
                        '_cart_item_key',
                        'cart_item_key',
                        '_bundle_cart_key',
                        'bundle_cart_key',
                ] as $meta_key
        ) {
            $value = $item->get_meta($meta_key, true);

            if ( is_scalar($value) && '' !== trim((string)$value) ) {
                $keys[] = trim((string)$value);
            }
        }

        return $keys;
    }

    private function item_meta_contains_default_product_id ( $item, array $meta_keys, array $expected_ids ): bool
    {
        foreach ( $this->get_item_meta_values($item, $meta_keys) as $value ) {
            foreach ( $this->extract_ids_from_value($value) as $product_id ) {
                $product_id_cz = Flash_Services_Product_Helper::get_default_product_id($product_id);

                if ( in_array($product_id_cz, $expected_ids, true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function item_meta_contains_id ( $item, array $meta_keys, array $expected_ids ): bool
    {
        foreach ( $this->get_item_meta_values($item, $meta_keys) as $value ) {
            foreach ( $this->extract_strict_ids_from_value($value) as $id ) {
                if ( in_array(absint($id), $expected_ids, true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function item_meta_contains_key ( $item, array $meta_keys, array $expected_keys ): bool
    {
        foreach ( $this->get_item_meta_values($item, $meta_keys) as $value ) {
            if ( is_array($value) || is_object($value) ) {
                continue;
            }

            $value = trim((string)$value);

            if ( '' !== $value && in_array($value, $expected_keys, true) ) {
                return true;
            }
        }

        return false;
    }

    private function get_item_meta_values ( $item, array $meta_keys ): array
    {
        $values = [];

        foreach ( $meta_keys as $meta_key ) {
            $value = $item->get_meta($meta_key, true);

            if ( '' !== $value && [] !== $value && null !== $value ) {
                $values[] = $value;
            }
        }

        return $values;
    }

    private function extract_strict_ids_from_value ( $value ): array
    {
        if ( is_array($value) ) {
            $ids = [];

            foreach ( $value as $item ) {
                $ids = array_merge($ids, $this->extract_strict_ids_from_value($item));
            }

            return $ids;
        }

        if ( is_object($value) ) {
            return $this->extract_strict_ids_from_value(get_object_vars($value));
        }

        if ( !is_scalar($value) ) {
            return [];
        }

        $value = trim((string)$value);

        if ( '' === $value ) {
            return [];
        }

        if ( in_array($value[0], [ '{', '[' ], true) ) {
            $decoded_value = json_decode($value, true);

            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $this->extract_strict_ids_from_value($decoded_value);
            }
        }

        if ( !ctype_digit($value) ) {
            return [];
        }

        return [ absint($value) ];
    }

    private function extract_ids_from_value ( $value ): array
    {
        if ( is_array($value) ) {
            $ids = [];

            foreach ( $value as $item ) {
                $ids = array_merge($ids, $this->extract_ids_from_value($item));
            }

            return $ids;
        }

        if ( is_object($value) ) {
            return $this->extract_ids_from_value(get_object_vars($value));
        }

        if ( !is_scalar($value) ) {
            return [];
        }

        $value = trim((string)$value);

        if ( '' === $value ) {
            return [];
        }

        if ( in_array($value[0], [ '{', '[' ], true) ) {
            $decoded_value = json_decode($value, true);

            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $this->extract_ids_from_value($decoded_value);
            }
        }

        preg_match_all('/\d+/', $value, $matches);

        return array_values(array_unique(array_filter(array_map('absint', $matches[0] ?? []))));
    }
}
