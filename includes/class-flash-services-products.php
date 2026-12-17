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

class Flash_Services_Products extends Flash_Services_Connector
{

    public function __construct ()
    {
        parent::__construct();

        add_action('manage_posts_extra_tablenav', [ $this, 'admin_products_list_top_bar_button' ], 20, 1);
        add_action('restrict_manage_posts', [ $this, 'admin_products_send_data_to_wms' ]);
    }

    public function send_product_to_api ( $product_id )
    {
        $this->send_data_api($product_id);
    }

    public function send_data_api ( $product_id )
    {
        $parms = $this->get_product_data($product_id);

        if ( empty($parms) ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Prazdne parametry pro produkt', 'flash-services'),
            ];
        }

        $response = $this->get_response('item/', $parms);

        return is_array($response)
                ? $response
                : [
                        'result'  => 'Error',
                        'message' => $this->get_error_status(),
                ];
    }

    private function get_product_data ( $product_id )
    {
        $data = [];

        if ( Flash_Services_Product_Helper::is_default_language($product_id) ) {

            $product      = wc_get_product($product_id);
            if ( ! $product ) {
                return $data;
            }

            $product_type = $product->get_type();

            $ean = ( $product_type === 'woosb' )
                ? 'virtuální balíček'
                : get_post_meta(
                    $product_id,
                    '_gtin_schema_code',
                    true,
                );

            $data = [
                'title'  => get_the_title($product_id),
                'code'   => get_post_meta($product_id, '_sku', true),
                'ean'    => $ean,
                'brand'  => $product_id,
                'weight' => $product->is_virtual() ? 0.2 : $product->get_weight(),
            ];
        }

        return $data;
    }

    /**
     * This function adds a custom button to the top bar of the product list page in the WordPress
     * admin panel, specifically for the 'product' post type, which allows the user to send data to a
     * WMS system.
     *
     * @param  which The  parameter is a string that indicates which part of the top bar is being
     * rendered. It can have two possible values: "top" or "bottom".
     */
    public function admin_products_list_top_bar_button ( $which )
    {
        global $typenow;

        if ( 'product' === $typenow ) { ?>
            <div class="alignleft actions custom">
                <button type="submit" name="send_product_wms" style="height:32px;" class="button" value="yes">
                    <?php
                    echo esc_html__( 'Send WMS', 'woocommerce' ); ?></button>
                <?php wp_nonce_field( 'flash_services_send_products', 'flash_services_products_nonce' ); ?>
                <input type="hidden" name="flash_services_products_action_id" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
            </div>
            <?php
        }
    }

    /**
     * This function sends product data to an API if a specific URL parameter is present.
     */
    public function admin_products_send_data_to_wms ()
    {
        global $pagenow, $typenow;

        $send_product_wms = isset( $_GET['send_product_wms'] ) ? sanitize_text_field( wp_unslash( $_GET['send_product_wms'] ) ) : '';
        $request_nonce    = isset( $_GET['flash_services_products_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['flash_services_products_nonce'] ) ) : '';
        $action_id       = isset( $_GET['flash_services_products_action_id'] ) ? sanitize_key( wp_unslash( $_GET['flash_services_products_action_id'] ) ) : '';

        if (
            'product' === $typenow
            && 'edit.php' === $pagenow
            && 'yes' === $send_product_wms
            && '' !== $action_id
            && current_user_can( 'edit_products' )
            && wp_verify_nonce( $request_nonce, 'flash_services_send_products' )
        ) {
            $replay_key = 'flash_services_product_send_' . md5(get_current_user_id() . ':' . $action_id);

            if ( get_transient($replay_key) ) {
                return;
            }

            set_transient($replay_key, 1, HOUR_IN_SECONDS);

            if ( isset($_GET['post']) ) {
                $messages = [];
                $post_ids = wp_unslash( $_GET['post'] );

                if ( ! is_array( $post_ids ) ) {
                    $post_ids = [ $post_ids ];
                }

                foreach ( array_filter( array_map( 'absint', $post_ids ) ) as $post_id ) {
                    if ( !current_user_can('edit_post', $post_id) ) {
                        continue;
                    }

                    $response = $this->send_data_api($post_id);

                    if ( isset( $response['result'] ) && $response['result'] === 'Success' ) {
                        $messages[] = esc_html( 'Akce byla úspěšně provedena pro produkt s ID: ' . $post_id );
                    } else {
                        $error_response = wp_json_encode(
                            $response,
                            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                        );

                        $messages[] = esc_html( 'Nastala chyba při provádění akce pro produkt s ID: ' . $post_id )
                                      . '<br><pre>' . esc_html( false === $error_response ? '' : $error_response ) . '</pre>';
                    }
                }

                if ( ! empty($messages) ) {
                    $allowed_tags = [
                        'br'  => [],
                        'pre' => [],
                    ];

                    echo '<div class="notice notice-success is-dismissible"><p>' . implode(
                            '<br>',
                            array_map(
                                static function ( $message ) use ( $allowed_tags ) {
                                    return wp_kses( $message, $allowed_tags );
                                },
                                $messages
                            ),
                        ) . '</p></div>';
                }
            }
        }
    }

}
