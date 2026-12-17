<?php

/**
 * Resolves pickup point IDs saved by shipping plugins.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Pickup_External_Id_Resolver
{
    private $packetery_order_table_exists = null;

    private $packetery_order_source_keys = [
            'packetery_order',
            'packetery_order.point_id',
            'packeta_order',
            'zasilkovna_order',
            'zasielkovna_order',
    ];

    private $default_pickup_meta_keys_by_method = [
            'packeta'              => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'packeta_method_zpoint' => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'packetery'            => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'packetery_shipping_method' => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'zasilkovna'           => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'zasielkovna'          => [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ],
            'gls'                  => [
                    'tgls_pickup_id',
            ],
            'toret_gls'            => [
                    'tgls_pickup_id',
            ],
            'toret_gls_parcelshop' => [
                    'tgls_pickup_id',
            ],
            'dpd'                  => [
                    '_dpd_parcel_shop_id',
            ],
            'dpd_parcelshop'       => [
                    '_dpd_parcel_shop_id',
            ],
            'parcel_shop'          => [
                    '_dpd_parcel_shop_id',
            ],
            'ppl_parcelshop'       => [
                    '_ppl_data.code',
                    'ppl_data.code',
                    '_ppl_id',
                    'ppl_id',
                    '_ppl_data',
                    'ppl_data',
                    'ppl_parcelshop_id',
                    '_ppl_parcelshop_id',
                    'ppl_parcel_shop_id',
                    '_ppl_parcel_shop_id',
                    'ppl_pickup_id',
                    '_ppl_pickup_id',
                    'parcelshop_id',
                    '_parcelshop_id',
                    'parcel_shop_id',
                    '_parcel_shop_id',
                    'pickup_id',
                    '_pickup_id',
                    'pickup_point_id',
                    '_pickup_point_id',
            ],
            'pplcz_parcelshop'     => [
                    '_ppl_data.code',
                    'ppl_data.code',
                    '_ppl_id',
                    'ppl_id',
                    '_ppl_data',
                    'ppl_data',
                    'ppl_parcelshop_id',
                    '_ppl_parcelshop_id',
                    'pplcz_parcelshop_id',
                    '_pplcz_parcelshop_id',
                    'ppl_pickup_id',
                    '_ppl_pickup_id',
                    'parcelshop_id',
                    '_parcelshop_id',
                    'pickup_id',
                    '_pickup_id',
            ],
            'ppl'                  => [
                    '_ppl_data.code',
                    'ppl_data.code',
                    '_ppl_id',
                    'ppl_id',
                    '_ppl_data',
                    'ppl_data',
                    'ppl_parcelshop_id',
                    '_ppl_parcelshop_id',
                    'ppl_parcel_shop_id',
                    '_ppl_parcel_shop_id',
                    'ppl_pickup_id',
                    '_ppl_pickup_id',
                    'parcelshop_id',
                    '_parcelshop_id',
                    'pickup_id',
                    '_pickup_id',
                    'pickup_point_id',
                    '_pickup_point_id',
            ],
    ];

    public function resolve ( $order, array $method ): ?string
    {
        if ( !$this->is_external_id_enabled_for_method($method) ) {
            return null;
        }

        $shipping_item = $method['shipping_item'] ?? null;
        $meta_keys     = $this->get_external_id_meta_keys($method);
        $external_id   = $this->get_external_id_from_meta_keys($order, $shipping_item, $meta_keys);
        $method_id     = $method['shipping_method'] ?? '';

        if (
            null === $external_id
            && $this->method_looks_like_packetery($method_id)
            && is_object($order)
            && method_exists($order, 'get_id')
        ) {
            $external_id = $this->get_point_id_from_packetery_order($order->get_id());
        }

        $external_id = apply_filters(
                'flash_services_pickup_external_id',
                $external_id,
                $order,
                $method,
                $shipping_item,
                $meta_keys
        );

        return $this->normalize_external_id_value($external_id);
    }

    public function is_external_id_enabled_for_method ( array $method ): bool
    {
        $enabled_method_ids = get_option('flash_shipping_external_id_shipping_methods', []);

        if ( !is_array($enabled_method_ids) ) {
            $enabled_method_ids = preg_split('/[\s,;]+/', (string)$enabled_method_ids, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $enabled_method_ids = array_values(array_unique(array_filter(array_map('strval', $enabled_method_ids))));
        $shipping_method_id = isset($method['shipping_method_id']) ? (string)$method['shipping_method_id'] : '';

        if ( '' === $shipping_method_id ) {
            return false;
        }

        $is_enabled = in_array($shipping_method_id, $enabled_method_ids, true);

        return (bool) apply_filters(
                'flash_services_pickup_external_id_enabled',
                $is_enabled,
                $method,
                $enabled_method_ids
        );
    }

    public function get_default_meta_keys_for_method ( $method_id ): array
    {
        $meta_keys = [];
        $method_id = (string)$method_id;

        foreach ( $this->default_pickup_meta_keys_by_method as $method_prefix => $default_keys ) {
            if ( $this->starts_with($method_id, $method_prefix) ) {
                $meta_keys = array_merge($meta_keys, $default_keys);
            }
        }

        if ( $this->method_looks_like_packetery($method_id) ) {
            $meta_keys = array_merge($meta_keys, [
                    'packetery_order',
                    'point_id',
                    'pickup_point_id',
            ]);
        }

        return $this->clean_meta_keys($meta_keys);
    }

    public function get_debug_data ( $order, array $method ): array
    {
        $shipping_item      = $method['shipping_item'] ?? null;
        $shipping_method_id = isset($method['shipping_method_id']) ? (string)$method['shipping_method_id'] : '';
        $method_id          = isset($method['shipping_method']) ? (string)$method['shipping_method'] : '';
        $configured_keys    = $this->parse_meta_keys(get_option('flash_shipping_external_id_meta_keys_' . $shipping_method_id, ''));
        $default_keys       = $this->get_default_meta_keys_for_method($method_id);
        $meta_keys          = $this->get_external_id_meta_keys($method);
        $attempts           = [];

        foreach ( $meta_keys as $meta_key ) {
            $meta_source = $this->parse_meta_source_key($meta_key);

            if ( $this->is_packetery_order_source_key($meta_key) && is_object($order) && method_exists($order, 'get_id') ) {
                $raw_value    = $this->get_point_id_from_packetery_order($order->get_id());
                $normalized   = $this->normalize_external_id_value($raw_value);
                $attempts[] = [
                        'source'     => 'packetery_order_table',
                        'meta_key'   => $meta_key,
                        'stored_key' => 'packetery_order.point_id',
                        'path'       => [],
                        'raw_value'  => $this->format_debug_value($raw_value),
                        'normalized' => $normalized,
                        'found'      => null !== $normalized,
                ];
            }

            if ( is_object($shipping_item) && method_exists($shipping_item, 'get_meta') ) {
                $raw_value  = $shipping_item->get_meta($meta_source['key'], true);
                $normalized = $this->normalize_external_id_value($this->get_meta_source_value($raw_value, $meta_source['path']));
                $attempts[] = [
                        'source'     => 'shipping_item_meta',
                        'meta_key'   => $meta_key,
                        'stored_key' => $meta_source['key'],
                        'path'       => $meta_source['path'],
                        'raw_value'  => $this->format_debug_value($raw_value),
                        'normalized' => $normalized,
                        'found'      => null !== $normalized,
                ];
            }

            if ( is_object($order) && method_exists($order, 'get_meta') ) {
                $raw_value  = $order->get_meta($meta_source['key'], true);
                $normalized = $this->normalize_external_id_value($this->get_meta_source_value($raw_value, $meta_source['path']));
                $attempts[] = [
                        'source'     => 'order_meta',
                        'meta_key'   => $meta_key,
                        'stored_key' => $meta_source['key'],
                        'path'       => $meta_source['path'],
                        'raw_value'  => $this->format_debug_value($raw_value),
                        'normalized' => $normalized,
                        'found'      => null !== $normalized,
                ];
            }
        }

        return [
                'enabled_for_external_id' => $this->is_external_id_enabled_for_method($method),
                'shipping_method_id'      => $shipping_method_id,
                'shipping_method'         => $method_id,
                'flash_shipping_type_id'  => $method['id'] ?? null,
                'flash_shipping_type'     => $method['name'] ?? '',
                'configured_meta_keys'    => $configured_keys,
                'default_meta_keys'       => $default_keys,
                'used_meta_keys'          => $meta_keys,
                'resolved_external_id'    => $this->resolve($order, $method),
                'attempts'                => $attempts,
        ];
    }

    private function get_external_id_meta_keys ( array $method ): array
    {
        $configured_keys = get_option('flash_shipping_external_id_meta_keys_' . ($method['shipping_method_id'] ?? ''), '');
        $meta_keys       = $this->parse_meta_keys($configured_keys);
        $method_id       = $method['shipping_method'] ?? '';
        $meta_keys       = array_merge($meta_keys, $this->get_default_meta_keys_for_method($method_id));

        $meta_keys     = $this->clean_meta_keys($meta_keys);
        $filtered_keys = apply_filters(
                'flash_services_pickup_external_id_meta_keys',
                $meta_keys,
                $method
        );

        if ( is_array($filtered_keys) ) {
            return $this->clean_meta_keys($filtered_keys);
        }

        return $this->parse_meta_keys($filtered_keys);
    }

    private function parse_meta_keys ( $keys ): array
    {
        if ( is_array($keys) ) {
            return $this->clean_meta_keys($keys);
        }

        if ( !is_string($keys) || '' === trim($keys) ) {
            return [];
        }

        return $this->clean_meta_keys(preg_split('/[\s,;]+/', $keys, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private function clean_meta_keys ( array $keys ): array
    {
        $clean_keys = [];

        foreach ( $keys as $key ) {
            if ( !is_scalar($key) ) {
                continue;
            }

            $key = trim((string)$key);

            if ( '' !== $key ) {
                $clean_keys[] = $key;
            }
        }

        return array_values(array_unique($clean_keys));
    }

    private function get_external_id_from_meta_keys ( $order, $shipping_item, array $meta_keys ): ?string
    {
        foreach ( $meta_keys as $meta_key ) {
            $external_id = null;
            $meta_source = $this->parse_meta_source_key($meta_key);

            if ( $this->is_packetery_order_source_key($meta_key) && is_object($order) && method_exists($order, 'get_id') ) {
                $external_id = $this->get_point_id_from_packetery_order($order->get_id());
            }

            if ( null === $external_id && is_object($shipping_item) && method_exists($shipping_item, 'get_meta') ) {
                $external_id = $this->normalize_external_id_value(
                        $this->get_meta_source_value($shipping_item->get_meta($meta_source['key'], true), $meta_source['path'])
                );
            }

            if ( null === $external_id && is_object($order) && method_exists($order, 'get_meta') ) {
                $external_id = $this->normalize_external_id_value(
                        $this->get_meta_source_value($order->get_meta($meta_source['key'], true), $meta_source['path'])
                );
            }

            if ( null === $external_id && is_object($order) && method_exists($order, 'get_id') ) {
                $external_id = $this->normalize_external_id_value(
                        $this->get_meta_source_value(get_post_meta($order->get_id(), $meta_source['key'], true), $meta_source['path'])
                );
            }

            if ( null !== $external_id ) {
                return $external_id;
            }
        }

        return null;
    }

    private function parse_meta_source_key ( string $meta_key ): array
    {
        $meta_key = trim($meta_key);

        if ( preg_match('/^(.+?)[.:]([A-Za-z0-9_.-]+)$/', $meta_key, $matches) ) {
            return [
                    'key'  => trim($matches[1]),
                    'path' => array_values(array_filter(explode('.', trim($matches[2])))),
            ];
        }

        return [
                'key'  => $meta_key,
                'path' => [],
        ];
    }

    private function get_meta_source_value ( $value, array $path )
    {
        if ( empty($path) ) {
            return $value;
        }

        $value = $this->maybe_unserialize_or_json_decode($value);

        foreach ( $path as $segment ) {
            if ( is_array($value) && array_key_exists($segment, $value) ) {
                $value = $value[$segment];
                continue;
            }

            if ( is_object($value) && isset($value->{$segment}) ) {
                $value = $value->{$segment};
                continue;
            }

            return null;
        }

        return $value;
    }

    private function maybe_unserialize_or_json_decode ( $value )
    {
        if ( !is_string($value) || '' === trim($value) ) {
            return $value;
        }

        $value = trim($value);

        if ( function_exists('is_serialized') && is_serialized($value) ) {
            $unserialized_value = maybe_unserialize($value);

            if ( false !== $unserialized_value || 'b:0;' === $value ) {
                return $unserialized_value;
            }
        }

        $first_character = $value[0];

        if ( in_array($first_character, [ '{', '[' ], true) ) {
            $decoded_value = json_decode($value, true);

            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $decoded_value;
            }
        }

        return $value;
    }

    private function format_debug_value ( $value )
    {
        if ( is_string($value) ) {
            return $value;
        }

        if ( is_scalar($value) || null === $value ) {
            return $value;
        }

        $encoded_value = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return false === $encoded_value ? gettype($value) : $encoded_value;
    }

    private function normalize_external_id_value ( $value ): ?string
    {
        if ( is_array($value) ) {
            foreach (
                    [
                            'id',
                            'external_id',
                            'externalId',
                            'point_id',
                            'point',
                            'pickup_id',
                            'pickup_point_id',
                            'pickup_point',
                            'pickupPoint',
                            'parcelshop_id',
                            'parcelshop',
                            'parcel_shop_id',
                            'parcel_shop',
                            'pclshopid',
                            'code',
                    ] as $key
            ) {
                if ( isset($value[$key]) ) {
                    return $this->normalize_external_id_value($value[$key]);
                }
            }

            $first_value = reset($value);

            return false === $first_value ? null : $this->normalize_external_id_value($first_value);
        }

        if ( is_object($value) ) {
            return $this->normalize_external_id_value(get_object_vars($value));
        }

        if ( !is_scalar($value) ) {
            return null;
        }

        $value = trim((string)$value);

        if ( '' === $value ) {
            return null;
        }

        if ( in_array($value[0], [ '{', '[' ], true) ) {
            $decoded_value = json_decode($value, true);

            if ( JSON_ERROR_NONE === json_last_error() ) {
                $decoded_external_id = $this->normalize_external_id_value($decoded_value);

                if ( null !== $decoded_external_id ) {
                    return $decoded_external_id;
                }
            }
        }

        return sanitize_text_field($value);
    }

    private function get_point_id_from_packetery_order ( $order_id ): ?string
    {
        global $wpdb;

        if ( !$this->packetery_order_table_exists() ) {
            return null;
        }

        $table_name = $wpdb->prefix . 'packetery_order';
        $query      = $wpdb->prepare("SELECT point_id FROM `{$table_name}` WHERE id = %d LIMIT 1", absint($order_id));

        return $this->normalize_external_id_value($wpdb->get_var($query));
    }

    private function packetery_order_table_exists (): bool
    {
        global $wpdb;

        if ( null !== $this->packetery_order_table_exists ) {
            return (bool)$this->packetery_order_table_exists;
        }

        $table_name                         = $wpdb->prefix . 'packetery_order';
        $found_table                        = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name)));
        $this->packetery_order_table_exists = $found_table === $table_name;

        return (bool)$this->packetery_order_table_exists;
    }

    private function is_packetery_order_source_key ( string $key ): bool
    {
        return in_array(strtolower(trim($key)), $this->packetery_order_source_keys, true);
    }

    private function method_looks_like_packetery ( $method_id ): bool
    {
        $method_id = strtolower((string)$method_id);

        return false !== strpos($method_id, 'packeta')
                || false !== strpos($method_id, 'packetery')
                || false !== strpos($method_id, 'zasilkovna')
                || false !== strpos($method_id, 'zasielkovna');
    }

    private function starts_with ( $value, string $prefix ): bool
    {
        $value = (string) $value;

        return '' === $prefix || 0 === strncmp($value, $prefix, strlen($prefix));
    }
}
