<?php

/**
 * Processing order data
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Order extends Flash_Services_Connector
{
    private $bundle_items;
    private $pickup_external_id_resolver;

    public function __construct ( bool $register_hooks = true )
    {
        parent::__construct();

        $this->bundle_items                = new Flash_Services_Bundle_Order_Items();
        $this->pickup_external_id_resolver = new Flash_Services_Pickup_External_Id_Resolver();

        if ( !$register_hooks ) {
            return;
        }

        add_action('woocommerce_order_status_processing', [
                $this,
                'send_data_api_on_order_status_change'
        ], 10, 1);

        add_action(
                'woocommerce_order_list_table_restrict_manage_orders',
                [
                        $this,
                        'admin_order_list_top_bar_button'
                ],
                20,
                1,
        );
    }

    /**
     * This function calls another function to send data via an API when an order's status changes.
     *
     * @param order_id The order ID is a unique identifier assigned to an order in an e-commerce system.
     * It is used to track and manage orders, and is typically generated automatically by the system
     * when an order is placed. In this code snippet, the order ID is passed as a parameter to the
     * `send_data_api_on
     */
    public function send_data_api_on_order_status_change ( $order_id ): void
    {
        $this->send_data_api($order_id);
    }

    /**
     * The function sends order data to an API and updates the order's metadata if the API response is
     * successful.
     *
     * @param order_id The order ID is a unique identifier for a specific order in an e-commerce
     * system. It is used to retrieve and manipulate information related to that order, such as
     * customer details, product information, and shipping information. In this code snippet, the order
     * ID is used to check if the order has already been
     */
    public function send_data_api ( $order_id )
    {
        $order = wc_get_order($order_id);

        if ( !$order ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka nebyla nalezena.', 'flash-services'),
            ];
        }

        $is_order_sent = $order->get_meta('order_wms_success', true);

        if ( '' !== $is_order_sent ) {
            return [
                    'result'  => 'Success',
                    'message' => __('Objednávka už bola odoslaná do WMS.', 'flash-services'),
            ];
        }

        $lock_key = 'flash_services_order_export_' . absint($order_id);

        if ( get_transient($lock_key) ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Odoslanie tejto objednávky už prebieha.', 'flash-services'),
            ];
        }

        set_transient($lock_key, 1, 5 * MINUTE_IN_SECONDS);

        try {
            $parms = $this->get_order_data($order_id);

            if ( is_array($parms) && isset($parms['result']) && $parms['result'] === 'Error' ) {
                return $parms;
            }

            $response = $this->get_response('sales_order/', $parms);

            if ( is_array($response) && ( $response['result'] ?? '' ) === 'Success' ) {
                $order->update_meta_data('order_wms_success', true);
                $order->save_meta_data();
            }

            return is_array($response)
                    ? $response
                    : [
                            'result'  => 'Error',
                            'message' => $this->get_error_status(),
                    ];
        } finally {
            delete_transient($lock_key);
        }
    }

    /**
     * This function creates an array of order data including shipping and delivery information, as
     * well as item details.
     *
     * @return array function `create_order_data()` is returning an array of data related to a
     * WooCommerce order, including order number, partner ID, delivery information, shipping address,
     * and items ordered.
     */
    public function get_order_data ( $order_id ): array
    {
        $order = wc_get_order($order_id);

        if ( !$order ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka nebyla nalezena.', 'flash-services'),
            ];
        }

        $data = [
                'number' => $this->prefix . $order->get_order_number(),
        ];

        $data['invoice'] = [
                'invoice_name'    => $this->get_name_customer($order),
                'invoice_email'   => $order->get_billing_email(),
                'invoice_phone'   => $order->get_billing_phone(),
                'invoice_street'  => $order->get_billing_address_1(),
                'invoice_psc'     => $order->get_billing_postcode(),
                'invoice_city'    => $order->get_billing_city(),
                'invoice_country' => $order->get_billing_country(),
        ];

        $method = $this->get_shipping_method($order);

        if ( !empty($method) && $method['id'] ) {

            $data['delivery'] = [
                    'cash_on_delivery' => (float)$this->get_price_cod($order),
                    'shipping_type'    => $method['name'],
            ];

            $shipping_extern_id = $this->pickup_external_id_resolver->resolve($order, $method);

            if ( null !== $shipping_extern_id && '' !== $shipping_extern_id ) {
                $data['shipping_extern_id'] = $shipping_extern_id;
            }

            $data['delivery']['delivery_name']    = $this->get_name_customer($order, true);
            $data['delivery']['delivery_street']  = $order->get_shipping_address_1();
            $data['delivery']['delivery_psc']     = $order->get_shipping_postcode();
            $data['delivery']['delivery_city']    = $order->get_shipping_city();
            $data['delivery']['delivery_country'] = $order->get_shipping_country();
            $data['delivery']['delivery_phone']   = $order->get_billing_phone();
            $data['delivery']['delivery_email']   = $order->get_billing_email();
            $data['delivery']['delivery_note']    = $order->get_customer_note();
        } else {
            return [
                    'result'  => 'Error',
                    'message' => __(
                            'Pro tuto objednávku nebyl nalezen žádný způsob dopravy.',
                            'flash-services',
                    ),
            ];
        }

        $items                     = $order->get_items();
        $bundle_parent_product_ids = $this->bundle_items->get_bundle_parent_product_ids();
        $selected_bundle_contexts  = $this->bundle_items->get_selected_bundle_contexts($items, $bundle_parent_product_ids);

        if ( $items ) {
            foreach ( $items as $item_id => $item ) {
                $product_id     = $item->get_product_id();
                $variation_id   = $item->get_variation_id();
                $sku_product_id = $variation_id ?: $product_id;
                $product        = $item->get_product();

                if ( !$product ) {
                    continue;
                }

                if ( !$this->bundle_items->should_export_item($item, $product, $bundle_parent_product_ids, $selected_bundle_contexts) ) {
                    continue;
                }

                $data['items'][] = [
                        'code'   => Flash_Services_Product_Helper::get_sku($sku_product_id),
                        'amount' => $item->get_quantity(),
                ];
            }
        } else {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka neobsahuje žádné položky.', 'flash-services'),
            ];
        }

        if ( empty($data['items']) ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka neobsahuje žádné položky k odeslání.', 'flash-services'),
            ];
        }

        return $data;
	    }

    public function get_order_preview_data ( $order_id ): array
    {
        $order   = wc_get_order($order_id);
        $payload = $this->get_order_data($order_id);

        if ( !$order ) {
            return [
                    'payload' => $payload,
                    'pickup_external_id_debug' => [
                            'error' => __('Objednávka nebyla nalezena.', 'flash-services'),
                    ],
            ];
        }

        $method = $this->get_shipping_method($order);

        return [
                'payload'                  => $payload,
                'pickup_external_id_debug' => !empty($method)
                        ? $this->pickup_external_id_resolver->get_debug_data($order, $method)
                        : [
                                'error' => __('Pro tuto objednávku nebyl nalezen žádný způsob dopravy.', 'flash-services'),
                        ],
        ];
    }

    /**
     * This function retrieves the name of a customer from an order, either for shipping or billing
     * purposes.
     *
     * @param order The order parameter is an instance of the WC_Order class, which represents a
     * customer's order in WooCommerce. It contains information about the order, such as the customer's
     * billing and shipping details.
     * @param is_shipping A boolean parameter that indicates whether to retrieve the shipping name or
     * the billing name of the customer. If true, it retrieves the shipping name; if false, it retrieves
     * the billing name.
     *
     * @return string The function `get_name_customer` returns the name of the customer based on whether it is
     * for shipping or billing purposes.
     */
    private function get_name_customer ( $order, $is_shipping = false ): string
    {
        if ( $is_shipping ) {
            return $this->get_shipping_name($order);
        } else {
            return $this->get_billing_name($order);
        }
    }

    /**
     * This function retrieves the shipping name of a customer from an order, falling back to the billing
     * name if the shipping name is not available.
     *
     * @param order The order parameter is an instance of the WC_Order class, which represents a
     * customer's order in WooCommerce. It contains information about the customer, such as their
     * shipping and billing details.
     *
     * @return string function `get_shipping_name` returns the full name of the customer based on their
     * shipping information. If the shipping first and last names are not available, it falls back to
     * using the billing first and last names.
     */

    private function get_shipping_name ( $order ): string
    {
        $first_name = $order->get_shipping_first_name();
        $last_name  = $order->get_shipping_last_name();

        if ( !empty($first_name) && !empty($last_name) ) {
            return $first_name . ' ' . $last_name;
        } else {
            return $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
        }
    }

    /**
     * This function retrieves the billing name of a customer from an order, falling back to the shipping
     * name if the billing name is not available.
     *
     * @param order The order parameter is an instance of the WC_Order class, which represents a
     * customer's order in WooCommerce. It contains information about the customer, such as their
     * billing and shipping details.
     *
     * @return string function `get_billing_name` returns the full name of the customer based on their
     * billing information. If the billing first and last names are not available, it falls back to using
     * the shipping first and last names.
     */

    private function get_billing_name ( $order ): string
    {
        $first_name = $order->get_billing_first_name();
        $last_name  = $order->get_billing_last_name();

        if ( !empty($first_name) && !empty($last_name) ) {
            return $first_name . ' ' . $last_name;
        } else {
            return $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name();
        }
    }

    /**
     * This function retrieves the shipping method from an order based on its ID and the available
     * shipping methods stored in the options.
     *
     * @param order The order parameter is an instance of the WC_Order class, which represents a
     * customer's order in WooCommerce. It contains information about the customer, the items ordered,
     * the shipping and billing addresses, and other details related to the order.
     *
     * @return array function `get_shipping_method` returns the shipping method associated with the given
     * order, based on the shipping method ID retrieved from the order and the available shipping methods
     * stored in the options.
     */
    private function get_shipping_method ( $order ): array
    {
        $woo_method = $this->get_shipping_method_id($order);
        if ( empty($woo_method) ) {
            return [];
        }

        $flash_id         = get_option('flash_shipping_id_' . $woo_method['id'], null);
        $shipping_methods = get_option('flash_shipping_types', []);

        foreach ( $shipping_methods as $shipping_method ) {
            if ( $shipping_method['id'] == $flash_id ) {
                return [
                        'id'                 => $shipping_method['id'],
                        'name'               => $shipping_method['name'],
                        'shipping_method_id' => $woo_method['id'],
                        'shipping_method'    => $woo_method['method'],
                        'shipping_item'      => $woo_method['item'],
                ];
            }
        }

        return [
                'id'                 => null,
                'name'               => '',
                'shipping_method_id' => $woo_method['id'],
                'shipping_method'    => $woo_method['method'],
                'shipping_item'      => $woo_method['item'],
        ];
    }

    /**
     * This PHP function retrieves the shipping method ID from an order object.
     *
     * @param order The  parameter is an instance of the WC_Order class, which represents an order
     * in WooCommerce. It contains information about the customer, the items ordered, the shipping and
     * billing addresses, and other details related to the order.
     *
     * @return array string that contains the ID of the first shipping method in the order.
     */

    private function get_shipping_method_id ( $order ): array
    {
        $shipping_methods = $order->get_shipping_methods();

        foreach ( $shipping_methods as $shipping_method ) {
            return [
                    'id'     => $shipping_method->get_instance_id(),
                    'method' => $shipping_method->get_method_id(),
                    'item'   => $shipping_method,
            ];
        }

        return [];
    }

    /**
     * The function returns the total price of an order if the payment method is cash on delivery (COD),
     * otherwise it returns 0.00.
     *
     * @param order The order object contains information about a customer's purchase, such as the items
     * they bought, the total price, and the payment method they used. This function checks if the
     * payment method used for the order is "cod" (cash on delivery) and returns the total price of the
     * order if it is
     *
     * @return float price of the order if the payment method is 'cod' (cash on delivery), otherwise it
     * returns 0.00.
     */
    private function get_price_cod ( $order ): float
    {

        if ( $order->get_payment_method() == 'cod' ) {
            $price = $order->get_total();
        } else {
            $price = 0.00;
        }

        return $price;
    }

    /**
     * This is a PHP function that adds a "Send WMS" button to the top bar of the admin order list page
     * in WooCommerce.
     *
     * @param which The  parameter is a string that indicates the location of the top bar button.
     * It can have two possible values: "top" or "bottom". This parameter is not used in the given
     * function.
     */
    public function admin_order_list_top_bar_button ( $which ): void
    {

        ?>
        <div class="alignleft actions custom">
            <button type="submit" name="send_data_wms" style="height:32px;" class="button" value="yes">
                <?php
                echo esc_html__( 'Send WMS', 'woocommerce' ); ?></button>
            <?php wp_nonce_field( 'flash_services_send_orders', 'flash_services_orders_nonce' ); ?>
            <input type="hidden" name="flash_services_orders_action_id" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
        </div>
        <?php

        $send_data_wms = isset( $_GET['send_data_wms'] ) ? sanitize_text_field( wp_unslash( $_GET['send_data_wms'] ) ) : '';
        $request_nonce = isset( $_GET['flash_services_orders_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['flash_services_orders_nonce'] ) ) : '';
        $action_id     = isset( $_GET['flash_services_orders_action_id'] ) ? sanitize_key( wp_unslash( $_GET['flash_services_orders_action_id'] ) ) : '';

        if (
            'yes' === $send_data_wms
            && '' !== $action_id
            && current_user_can( 'manage_woocommerce' )
            && wp_verify_nonce( $request_nonce, 'flash_services_send_orders' )
        ) {
            $replay_key = 'flash_services_order_send_' . md5(get_current_user_id() . ':' . $action_id);

            if ( get_transient($replay_key) ) {
                return;
            }

            set_transient($replay_key, 1, HOUR_IN_SECONDS);

            $ids = isset( $_GET['id'] ) ? wp_unslash( $_GET['id'] ) : [];
            $this->admin_orders_send_data_to_wms( $ids );
        }
    }

    /**
     * This function sends data to an API for selected shop orders in the WordPress admin panel.
     */
    public function admin_orders_send_data_to_wms ( $ids ): void
    {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        if ( ! is_array( $ids ) ) {
            $ids = [ $ids ];
        }

        $ids = array_filter( array_map( 'absint', $ids ) );

        if ( ! empty( $ids ) ) {
            $messages = [];

            foreach ( $ids as $post_id ) {
                $order = wc_get_order($post_id);

                if ( !$order ) {
                    continue;
                }

                $order->delete_meta_data('order_wms_success');
                $order->save_meta_data();

                $response = $this->send_data_api($post_id);

                if ( isset($response['result']) && $response['result'] === 'Success' ) {
                    $messages[] = esc_html( 'Akce byla úspěšně provedena pro objednávku s ID: ' . $post_id );
                } else {
                    $error_response = wp_json_encode(
                        $response,
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                    );

                    $messages[] = esc_html( 'Nastala chyba při provádění akce pro objednávku s ID: ' . $post_id )
                            . '<br><pre>' . esc_html( false === $error_response ? '' : $error_response ) . '</pre>';
                }
            }

            if ( $messages ) {
                $allowed_tags = [
                    'br'  => [],
                    'pre' => [],
                ];

                echo '<div class="notice notice-success is-dismissible"><p>'
                        . wp_kses( implode('<br>', $messages), $allowed_tags )
                        . '</p></div>';
            }
        }
    }

}
