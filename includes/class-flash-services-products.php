<?php

/**
 * Sends WooCommerce products to the Flash WMS (Stockisimo) as items.
 *
 * - POST item/ with the documented fields code + title,
 * - EAN through the documented endpoint POST item/add-ean/ (also for items that already exist),
 * - variable products are sent as their variations (orders use the variation SKU),
 * - translations (WPML) are mapped to the product in the main language.
 *
 * Products > select > Bulk actions > "Odeslat do WMS".
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Products extends Flash_Services_Connector
{
    public const BULK_ACTION      = 'flash_services_send_wms';
    private const NOTICE_TRANSIENT = 'flash_services_product_results_';

    public function __construct ()
    {
        parent::__construct();

        add_filter('bulk_actions-edit-product', [ $this, 'register_bulk_action' ]);
        add_filter('handle_bulk_actions-edit-product', [ $this, 'handle_bulk_action' ], 10, 3);
        add_action('admin_notices', [ $this, 'render_results_notice' ]);
    }

    public function register_bulk_action ( $actions ): array
    {
        $actions = is_array($actions) ? $actions : [];
        $actions[self::BULK_ACTION] = __('Odeslat do WMS', 'flash-services');

        return $actions;
    }

    /**
     * Sends the selected products and stores the results for the notice after the redirect.
     */
    public function handle_bulk_action ( $redirect_to, $action, $post_ids )
    {
        if ( self::BULK_ACTION !== $action ) {
            return $redirect_to;
        }

        if ( !current_user_can('edit_products') ) {
            return $redirect_to;
        }

        $results = [];
        $sent    = [];

        foreach ( array_filter(array_map('absint', (array)$post_ids)) as $post_id ) {
            if ( !current_user_can('edit_post', $post_id) ) {
                continue;
            }

            foreach ( $this->send_product($post_id) as $result ) {
                // A translation and its original map to the same item – report it once.
                if ( isset($sent[$result['code'] . '|' . $result['product_id']]) ) {
                    continue;
                }

                $sent[$result['code'] . '|' . $result['product_id']] = true;
                $results[] = $result;
            }
        }

        set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), $results, 10 * MINUTE_IN_SECONDS);

        return add_query_arg('flash_wms_products', count($results), $redirect_to);
    }

    public function render_results_notice (): void
    {
        if ( !isset($_GET['flash_wms_products']) ) {
            return;
        }

        $results = get_transient(self::NOTICE_TRANSIENT . get_current_user_id());
        delete_transient(self::NOTICE_TRANSIENT . get_current_user_id());

        if ( !is_array($results) || empty($results) ) {
            return;
        }

        $levels = [];

        foreach ( $results as $i => $result ) {
            $level = 'ok';

            if ( 'error' === $result['status'] ) {
                $level = 'error';
            } elseif ( in_array($result['status'], [ 'exists', 'warning' ], true )
                       || false !== strpos((string)$result['ean_message'], 'nepodařilo')
                       || false !== strpos((string)$result['ean_message'], 'není platný') ) {
                $level = 'warn';
            }

            $levels[$i] = $level;
        }

        Flash_Services_Notice::open(__('Odeslání produktů do WMS', 'flash-services'), $levels);

        foreach ( $results as $i => $result ) {
            Flash_Services_Notice::line(
                $levels[$i],
                $result['name'] . ( '' !== $result['code'] ? ' (' . $result['code'] . ')' : '' ),
                trim($result['message'] . ( '' !== $result['ean_message'] ? ' ' . $result['ean_message'] : '' ))
            );
        }

        Flash_Services_Notice::close();
    }

    /**
     * Sends one product (or all variations of a variable product).
     *
     * @return array<int, array{product_id:int, name:string, code:string, status:string, message:string, ean_message:string}>
     */
    public function send_product ( $product_id ): array
    {
        $product_id = Flash_Services_Product_Helper::get_default_product_id($product_id);
        $product    = wc_get_product($product_id);

        if ( !$product ) {
            return [ $this->result($product_id, '', '', 'error', __('Produkt nebyl nalezen.', 'flash-services')) ];
        }

        if ( $product->is_type('variable') ) {
            $results = [];

            foreach ( $product->get_children() as $variation_id ) {
                $variation = wc_get_product($variation_id);

                if ( $variation ) {
                    $results[] = $this->send_item($variation);
                }
            }

            if ( empty($results) ) {
                $results[] = $this->result($product_id, $product->get_name(), '', 'error', __('Variabilní produkt nemá žádné varianty.', 'flash-services'));
            }

            return $results;
        }

        if ( in_array($product->get_type(), [ 'grouped', 'external' ], true) ) {
            return [ $this->result($product_id, $product->get_name(), (string)$product->get_sku(), 'error', __('Seskupené a externí produkty se do WMS neposílají.', 'flash-services')) ];
        }

        return [ $this->send_item($product) ];
    }

    /**
     * Backwards compatible wrapper (returns the first result in the old format).
     */
    public function send_data_api ( $product_id )
    {
        $results = $this->send_product($product_id);
        $first   = $results[0];

        return [
            'result'  => 'error' === $first['status'] ? 'Error' : 'Success',
            'message' => trim($first['message'] . ' ' . $first['ean_message']),
        ];
    }

    /**
     * Item data sent to POST item/ (documented required fields only).
     */
    public function get_item_payload ( WC_Product $product ): array
    {
        $payload = [
            'code'  => trim((string)$product->get_sku()),
            'title' => wp_strip_all_tags($product->get_name()),
        ];

        $rule = self::get_item_rule();

        if ( '' !== $rule ) {
            $payload['rule'] = $rule;
        }

        return $payload;
    }

    /** Picking rule for new WMS items from the settings ('' = do not send). */
    public static function get_item_rule (): string
    {
        $rule = strtoupper(trim((string)get_option('flash_shipping_item_rule', '')));

        return in_array($rule, [ 'FIFO', 'FEFO', 'LIFO', 'DEFAULT' ], true) ? $rule : '';
    }

    /**
     * EAN of the product: WooCommerce field "GTIN, UPC, EAN nebo ISBN", then older meta fields.
     * Returns '' when the value is not a valid 8–14 digit code.
     */
    public static function get_ean ( WC_Product $product ): string
    {
        $candidates = [];

        if ( method_exists($product, 'get_global_unique_id') ) {
            $candidates[] = $product->get_global_unique_id();
        }

        foreach ( [ '_global_unique_id', '_gtin_schema_code', '_ean', 'ean' ] as $meta_key ) {
            $candidates[] = $product->get_meta($meta_key, true);
        }

        foreach ( $candidates as $candidate ) {
            $candidate = preg_replace('/\s+/', '', (string)$candidate);

            if ( preg_match('/^\d{8,14}$/', $candidate) ) {
                return $candidate;
            }
        }

        return '';
    }

    private function send_item ( WC_Product $product ): array
    {
        $payload = $this->get_item_payload($product);
        $name    = $payload['title'];
        $code    = $payload['code'];
        $id      = (int)$product->get_id();

        if ( '' === $code ) {
            return $this->result($id, $name, '', 'error', __('Produkt nemá vyplněné SKU (kód položky ve WMS).', 'flash-services'));
        }

        if ( '' === $name ) {
            return $this->result($id, $name, $code, 'error', __('Produkt nemá název.', 'flash-services'));
        }

        $response  = $this->get_response('item/', $payload);
        $rule_note = '';

        // The WMS refused the item with the picking rule: create it without the rule.
        if ( !is_array($response) && isset($payload['rule']) && 400 === $this->get_last_status_code() ) {
            $rule_error = $this->get_error_status();
            unset($payload['rule']);
            $response = $this->get_response('item/', $payload);

            if ( is_array($response) ) {
                $rule_note = sprintf(__('Typ vyskladnění %1$s WMS nepřijal (%2$s) – nastavte ho ve Stocki ručně.', 'flash-services'), self::get_item_rule(), $rule_error);
            }
        }

        // Read the item back: the WMS may accept the request but ignore "rule".
        if ( is_array($response) && isset($payload['rule']) ) {
            $saved_rule = $this->read_item_rule($code, $response);

            if ( null !== $saved_rule && strtoupper($saved_rule) !== $payload['rule'] ) {
                $rule_note = sprintf(__('WMS uložil typ vyskladnění %1$s místo %2$s – nastavte ho ve Stocki ručně.', 'flash-services'), '' !== $saved_rule ? $saved_rule : '—', $payload['rule']);
                unset($payload['rule']);
            }
        }

        if ( is_array($response) ) {
            $message = isset($payload['rule'])
                ? sprintf(__('založeno ve WMS (vyskladnění %s).', 'flash-services'), $payload['rule'])
                : __('založeno ve WMS.', 'flash-services');
            $result  = $this->result($id, $name, $code, '' !== $rule_note ? 'warning' : 'created', trim($message . ' ' . $rule_note));
        } elseif ( 409 === $this->get_last_status_code() ) {
            $result = $this->result($id, $name, $code, 'exists', __('ve WMS už existuje (beze změny).', 'flash-services'));
        } else {
            return $this->result($id, $name, $code, 'error', $this->get_error_status() ?: __('neznámá chyba WMS.', 'flash-services'));
        }

        $result['ean_message'] = $this->send_ean($product, $code);

        return $result;
    }

    /**
     * Picking rule the WMS stored for the item, or null when it cannot be read.
     */
    private function read_item_rule ( string $code, array $create_response ): ?string
    {
        if ( array_key_exists('rule', $create_response) ) {
            return (string)$create_response['rule'];
        }

        $item = $this->get_response_get('item/' . rawurlencode($code) . '/');

        return is_array($item) && array_key_exists('rule', $item) ? (string)$item['rule'] : null;
    }

    /**
     * Adds the EAN to the item via POST item/add-ean/.
     */
    private function send_ean ( WC_Product $product, string $code ): string
    {
        $ean = self::get_ean($product);

        if ( '' === $ean ) {
            $raw = method_exists($product, 'get_global_unique_id') ? trim((string)$product->get_global_unique_id()) : '';

            return '' === $raw
                ? __('EAN není vyplněný.', 'flash-services')
                : sprintf(__('EAN „%s“ není platný (8–14 číslic), neodeslán.', 'flash-services'), $raw);
        }

        $response = $this->get_response('item/add-ean/', [ 'code' => $code, 'ean' => $ean ]);

        if ( is_array($response) ) {
            return sprintf(__('EAN %s přidán.', 'flash-services'), $ean);
        }

        if ( 409 === $this->get_last_status_code() ) {
            return sprintf(__('EAN %s už ve WMS je.', 'flash-services'), $ean);
        }

        return sprintf(__('EAN %1$s se nepodařilo přidat: %2$s', 'flash-services'), $ean, $this->get_error_status());
    }

    private function result ( int $product_id, string $name, string $code, string $status, string $message ): array
    {
        return [
            'product_id'  => $product_id,
            'name'        => '' !== $name ? $name : '#' . $product_id,
            'code'        => $code,
            'status'      => $status,
            'message'     => $message,
            'ean_message' => '',
        ];
    }
}
