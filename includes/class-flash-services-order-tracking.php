<?php

/**
 * Handles WMS tracking numbers for WooCommerce orders.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Order_Tracking
{
    private const META_KEY = 'wms_packages';

    private $carrier_tracking_urls = [
        'ppl'        => 'https://www.ppl.cz/vyhledat-zasilku?shipmentId=%s',
	'dhl'        => 'https://www.ppl.cz/vyhledat-zasilku?shipmentId=%s',
        'packeta'    => 'https://tracking.packeta.com/cs/%s',
        'dpd'        => 'https://www.dpdgroup.com/cz/mydpd/my-parcels/track?parcelNumber=%s',
        'messenger'  => 'https://tracking.messenger.cz/%s',
        'gls'        => 'https://gls-group.com/CZ/cs/sledovani-zasilek/?match=%s',
    ];

    /**
     * Registers the generic WordPress tracking shortcode.
     */
    public function register_shortcode (): void
    {
        add_shortcode('flash_services_tracking', [ $this, 'render_tracking_shortcode' ]);
    }

    /**
     * Renders tracking links when an order is available in the current context.
     */
    public function render_tracking_shortcode ( $attributes = [] ): string
    {
        $attributes = shortcode_atts(
            [ 'order_id' => 0 ],
            is_array($attributes) ? $attributes : [],
            'flash_services_tracking'
        );
        $order_id = absint($attributes['order_id']);
        $order    = null;

        if ( $order_id > 0 && current_user_can('manage_woocommerce') ) {
            $order = wc_get_order($order_id);
        }

        if ( !$order instanceof WC_Order ) {
            return '';
        }

        return $this->get_tracking_links_html($order);
    }

    /**
     * Adds dynamic tracking replacements to VillaTheme e-mail templates.
     */
    public function add_viwec_tracking_replacements ( $shortcodes, $object, $args = [] ): array
    {
        $shortcodes = is_array($shortcodes) ? $shortcodes : [];
        $html       = $object instanceof WC_Order ? $this->get_tracking_links_html($object) : '';

        $shortcodes['flash_services_tracking'] = [
            '[flash_services_tracking]' => $html,
            '{flash_services_tracking}' => $html,
        ];

        return $shortcodes;
    }

    /**
     * Adds tracking replacements to the VillaTheme preview renderer.
     */
    public function add_viwec_tracking_preview_replacements ( $shortcodes, $object ): array
    {
        return $this->add_viwec_tracking_replacements($shortcodes, $object);
    }

    /**
     * Saves all tracking numbers found in the WMS order response.
     */
    public function save_tracking_numbers_from_remote_data ( WC_Order $order, array $data ): void
    {
        $tracking_numbers = $this->extract_tracking_numbers_from_remote_data($data);

        if ( empty($tracking_numbers) ) {
            if ( $this->has_tracking_number_source($data) ) {
                $order->delete_meta_data(self::META_KEY);
                $order->save_meta_data();
            }

            return;
        }

        $order->update_meta_data(self::META_KEY, $tracking_numbers);
        $order->save_meta_data();
    }

    /**
     * Returns normalized tracking numbers stored on the order.
     */
    public function get_tracking_numbers_for_order ( WC_Order $order ): array
    {
        return $this->normalize_tracking_numbers($order->get_meta(self::META_KEY, true));
    }

    /**
     * Returns tracking link data for display in admin or e-mails.
     */
    public function get_tracking_links_for_order ( WC_Order $order ): array
    {
        $carrier          = $this->detect_carrier_for_order($order);
        $tracking_numbers = $this->get_tracking_numbers_for_order($order);
        $links            = [];

        foreach ( $tracking_numbers as $tracking_number ) {
            $links[] = [
                'number'  => $tracking_number,
                'carrier' => $carrier,
                'url'     => $this->get_tracking_url($tracking_number, $carrier),
            ];
        }

        return $links;
    }

    /**
     * Outputs tracking links in customer e-mails for the "on the way" order status.
     */
    public function add_tracking_links_to_email ( $order, $sent_to_admin, $plain_text, $email ): void
    {
        if ( !$order instanceof WC_Order || !$this->should_render_tracking_in_email($order, $sent_to_admin, $email) ) {
            return;
        }

        $tracking_links = $this->get_tracking_links_for_order($order);

        if ( empty($tracking_links) ) {
            return;
        }

        if ( $plain_text ) {
            $this->render_plain_email_tracking_links($tracking_links);

            return;
        }

        $this->render_html_email_tracking_links($tracking_links);
    }

    /**
     * Extracts all tracking numbers from WMS response data.
     */
    public function extract_tracking_numbers_from_remote_data ( array $data ): array
    {
        $tracking_values = [];
        $source_rows     = [];

        if ( isset($data['sell_carts']) && is_array($data['sell_carts']) ) {
            $source_rows = array_merge($source_rows, $data['sell_carts']);
        }

        $source_rows[] = $data;

        foreach ( $source_rows as $source_row ) {
            if ( !is_array($source_row) ) {
                continue;
            }

            foreach ( $this->get_tracking_number_source_keys() as $source_key ) {
                if ( array_key_exists($source_key, $source_row) ) {
                    $tracking_values[] = $source_row[$source_key];
                }
            }
        }

        return $this->normalize_tracking_numbers($tracking_values);
    }

    /**
     * Normalizes tracking number values from arrays, strings, or scalars.
     */
    public function normalize_tracking_numbers ( $tracking_numbers ): array
    {
        $normalized_numbers = [];

        foreach ( $this->flatten_tracking_number_values($tracking_numbers) as $tracking_number ) {
            if ( !is_scalar($tracking_number) ) {
                continue;
            }

            $tracking_number = trim((string)$tracking_number);

            if ( '' === $tracking_number ) {
                continue;
            }

            foreach ( preg_split('/[\s,;|]+/', $tracking_number, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tracking_number_part ) {
                $tracking_number_part = trim($tracking_number_part);
                $tracking_number_part = sanitize_text_field($tracking_number_part);

                if ( '' !== $tracking_number_part ) {
                    $normalized_numbers[] = $tracking_number_part;
                }
            }
        }

        return array_values(array_unique($normalized_numbers));
    }

    /**
     * Detects the likely carrier from the WooCommerce shipping method title.
     */
    private function detect_carrier_for_order ( WC_Order $order ): string
    {
        $shipping_values = [ (string)$order->get_shipping_method() ];

        foreach ( $order->get_shipping_methods() as $shipping_item ) {
            if ( method_exists($shipping_item, 'get_method_id') ) {
                $shipping_values[] = (string)$shipping_item->get_method_id();
            }

            if ( method_exists($shipping_item, 'get_name') ) {
                $shipping_values[] = (string)$shipping_item->get_name();
            }
        }

        $shipping_method = strtolower(remove_accents(implode(' ', $shipping_values)));
        $carrier         = '';


	if ( false !== strpos($shipping_method, 'ppl') ) {
        	$carrier = 'ppl';
    	} elseif ( false !== strpos($shipping_method, 'dhl') ) {
        	$carrier = 'dhl'; // <-- Added DHL detection here
    	} elseif ( false !== strpos($shipping_method, 'zasilkovna') || false !== strpos($shipping_method, 'zasielkovna') || false !== strpos($shipping_method, 'packeta') ) {
        	$carrier = 'packeta';
   	} elseif ( false !== strpos($shipping_method, 'dpd') ) {
        	$carrier = 'dpd';
    	} elseif ( false !== strpos($shipping_method, 'messenger') ) {
        	$carrier = 'messenger';
    	} elseif ( false !== strpos($shipping_method, 'gls') ) {
        	$carrier = 'gls';
    	}

        return (string)apply_filters('flash_services_tracking_carrier', $carrier, $order, $shipping_method);
    }

    /**
     * Builds the carrier tracking URL for a tracking number.
     */
    private function get_tracking_url ( string $tracking_number, string $carrier ): string
    {
        if ( '' === $carrier || !isset($this->carrier_tracking_urls[$carrier]) ) {
            return '';
        }

        return sprintf($this->carrier_tracking_urls[$carrier], rawurlencode($tracking_number));
    }

    /**
     * Builds escaped tracking links for shortcodes and template placeholders.
     */
    private function get_tracking_links_html ( WC_Order $order ): string
    {
        $tracking_links = $this->get_tracking_links_for_order($order);
        $html_links     = [];

        foreach ( $tracking_links as $tracking_link ) {
            if ( '' === $tracking_link['url'] ) {
                $html_links[] = esc_html($tracking_link['number']);
                continue;
            }

            $html_links[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url($tracking_link['url']),
                esc_html($tracking_link['number'])
            );
        }

        return implode('<br>', $html_links);
    }

    /**
     * Returns all WMS response keys that can contain tracking numbers.
     */
    private function get_tracking_number_source_keys (): array
    {
        return [
            'shipment_number',
            'shipment_numbers',
            'tracking_number',
            'tracking_numbers',
            'package_number',
            'package_numbers',
        ];
    }

    /**
     * Checks whether a WMS response explicitly contains tracking fields.
     */
    private function has_tracking_number_source ( array $data ): bool
    {
        foreach ( $this->get_tracking_number_source_keys() as $source_key ) {
            if ( array_key_exists($source_key, $data) ) {
                return true;
            }
        }

        if ( !isset($data['sell_carts']) || !is_array($data['sell_carts']) ) {
            return false;
        }

        foreach ( $data['sell_carts'] as $source_row ) {
            if ( is_array($source_row) && $this->has_tracking_number_source($source_row) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Flattens nested tracking number values into a single list.
     */
    private function flatten_tracking_number_values ( $tracking_numbers ): array
    {
        if ( !is_array($tracking_numbers) ) {
            return [ $tracking_numbers ];
        }

        $flattened_values = [];

        foreach ( $tracking_numbers as $tracking_number ) {
            $flattened_values = array_merge($flattened_values, $this->flatten_tracking_number_values($tracking_number));
        }

        return $flattened_values;
    }

    /**
     * Checks whether tracking links should be rendered in a WooCommerce e-mail.
     */
    private function should_render_tracking_in_email ( WC_Order $order, bool $sent_to_admin, $email ): bool
    {
        if ( $sent_to_admin || empty($this->get_tracking_numbers_for_order($order)) ) {
            return false;
        }

        $email_id = is_object($email) && isset($email->id) ? (string)$email->id : '';
        $matches_tracking_email = '' !== $email_id
            && preg_match('/arrival|shipment|on_the_way|na_ceste|na-ceste|ready_to_pick/', $email_id) === 1;

        $excluded_customer_email_ids = [
            'customer_note',
            'customer_invoice',
            'customer_refunded_order',
            'customer_failed_order',
            'customer_on_hold_order',
            'customer_processing_order',
            'customer_completed_order',
            'customer_new_account',
            'customer_reset_password',
        ];

        $should_render = $matches_tracking_email
            || (
                in_array($order->get_status(), [ 'arrival-shipment', 'to_pick' ], true)
                && !in_array($email_id, $excluded_customer_email_ids, true)
            );

        return (bool)apply_filters(
            'flash_services_should_render_tracking_in_email',
            $should_render,
            $order,
            $email_id,
            $email
        );
    }

    /**
     * Renders HTML tracking links for WooCommerce e-mails.
     */
    private function render_html_email_tracking_links ( array $tracking_links ): void
    {
        echo '<h2>' . esc_html__('Sledování zásilky', 'flash-services') . '</h2>';
        echo '<ul>';

        foreach ( $tracking_links as $tracking_link ) {
            echo '<li>';

            if ( '' !== $tracking_link['url'] ) {
                echo '<a href="' . esc_url($tracking_link['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($tracking_link['number']) . '</a>';
            } else {
                echo esc_html($tracking_link['number']);
            }

            echo '</li>';
        }

        echo '</ul>';
    }

    /**
     * Renders plain text tracking links for WooCommerce e-mails.
     */
    private function render_plain_email_tracking_links ( array $tracking_links ): void
    {
        echo "\n" . esc_html__('Sledování zásilky', 'flash-services') . "\n";

        foreach ( $tracking_links as $tracking_link ) {
            $line = $tracking_link['number'];

            if ( '' !== $tracking_link['url'] ) {
                $line .= ' - ' . $tracking_link['url'];
            }

            echo esc_html($line) . "\n";
        }

        echo "\n";
    }
}
