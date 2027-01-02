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
    public const SEND_HOOK        = 'flash_services_send_order';
    public const GROUP            = 'flash-services';
    public const META_SENT        = 'order_wms_success';
    public const META_SEND_ERROR  = '_flash_wms_send_error';
    public const BULK_ACTION      = 'flash_services_send_wms';
    private const NOTICE_TRANSIENT = 'flash_services_order_results_';

    /**
     * Minutes to wait before attempt 2, 3, … when the WMS is offline (restart, outage).
     * 6 attempts in total over roughly 4.5 hours.
     */
    private const RETRY_DELAYS = [ 2, 10, 30, 60, 180 ];

    /** Max. age of WMS stock data used when deciding whether to split a bundle (seconds). */
    private const STOCK_MAX_AGE = 120;

    private $bundle_items;
    private $pickup_external_id_resolver;

    /** Orders to send right after the response of this request. */
    private $direct_order_ids = [];

    /** Notes about bundles sent as single items, added to the order after a successful send. */
    private $last_bundle_notes = [];

    /** True while an administrator is sending orders by hand; the order note then shows who did it. */
    private $manual_send = false;

    public function __construct ( bool $register_hooks = true )
    {
        parent::__construct();

        $this->bundle_items                = new Flash_Services_Bundle_Order_Items();
        $this->pickup_external_id_resolver = new Flash_Services_Pickup_External_Id_Resolver();

        if ( !$register_hooks ) {
            return;
        }

        add_action('woocommerce_order_status_processing', [ $this, 'queue_order' ], 10, 1);
        add_action(self::SEND_HOOK, [ $this, 'process_queued_order' ], 10, 2);

        // Orders list (HPOS and legacy): Bulk actions > "Odeslat do WMS".
        add_filter('bulk_actions-woocommerce_page_wc-orders', [ $this, 'register_bulk_action' ]);
        add_filter('bulk_actions-edit-shop_order', [ $this, 'register_bulk_action' ]);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', [ $this, 'handle_bulk_action' ], 10, 3);
        add_filter('handle_bulk_actions-edit-shop_order', [ $this, 'handle_bulk_action' ], 10, 3);
        add_action('admin_notices', [ $this, 'render_bulk_results_notice' ]);
        add_action('admin_post_flash_services_send_order', [ $this, 'handle_single_send' ]);
        add_action('admin_post_flash_services_resend_order', [ $this, 'handle_resend' ]);
    }

    /**
     * True when the order was already sent to the WMS once. Automatic sending happens only once:
     * an order later deleted in the WMS by hand must not come back by itself.
     *
     * The order note is a fallback for orders that lost the marker (a failed manual re-send before 1.9.0).
     */
    public static function was_sent ( WC_Order $order ): bool
    {
        return '' !== (string)$order->get_meta(self::META_SENT, true)
               || '' !== Flash_Services_Order_Sync::get_sent_number_from_notes($order);
    }

    /** Highest re-shipment suffix tried (…-2 to …-9), same range as the status sync. */
    public const MAX_RESEND_SUFFIX = 9;

    /**
     * Suggested number for a new send: base-2, or the next one after the currently tracked -N.
     * Only a label – resend_with_new_number() checks the WMS for a free number.
     */
    public static function suggest_resend_number ( WC_Order $order, string $prefix ): string
    {
        $base    = Flash_Services_Order_Sync::get_wms_base_number($order, $prefix);
        $tracked = Flash_Services_Order_Sync::get_tracked_number($order, $prefix);
        $suffix  = 2;

        if ( preg_match('/^' . preg_quote($base, '/') . '-(\d+)$/', $tracked, $m) ) {
            $suffix = (int)$m[1] + 1;
        }

        return $base . '-' . $suffix;
    }

    /**
     * "Odeslat znovu jako …-2" in the Flash WMS box: the original sales order cannot be used
     * (deleted in the WMS but still returned by the API, or it has to be replaced).
     */
    public function handle_resend (): void
    {
        $order_id = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;

        if ( !current_user_can('manage_woocommerce') ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer('flash_services_resend_order_' . $order_id);

        $order = wc_get_order($order_id);

        if ( !$order ) {
            wp_die(esc_html__('Objednávka nebyla nalezena.', 'flash-services'), 404);
        }

        $this->manual_send = true;
        $response          = $this->resend_with_new_number($order_id);
        $this->manual_send = false;

        set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), [ [
            'number'  => $order->get_order_number(),
            'ok'      => 'Success' === ( $response['result'] ?? '' ),
            'message' => (string)( $response['message'] ?? '' ),
        ] ], 10 * MINUTE_IN_SECONDS);

        wp_safe_redirect(add_query_arg('flash_wms_orders', 1, $order->get_edit_order_url()));
        exit;
    }

    /**
     * Sends the order again under the first free number base-2 … base-9 (current order data,
     * bundle split included) and makes the status sync follow that number.
     *
     * @return array{result:string, message:string}
     */
    public function resend_with_new_number ( $order_id ): array
    {
        $order = wc_get_order($order_id);

        if ( !$order ) {
            return [ 'result' => 'Error', 'message' => __('Objednávka nebyla nalezena.', 'flash-services') ];
        }

        $base    = Flash_Services_Order_Sync::get_wms_base_number($order, $this->prefix);
        $tracked = Flash_Services_Order_Sync::get_tracked_number($order, $this->prefix);
        $start   = 2;

        if ( preg_match('/^' . preg_quote($base, '/') . '-(\d+)$/', $tracked, $m) ) {
            $start = (int)$m[1] + 1;
        }

        $number = '';

        for ( $suffix = $start; $suffix <= self::MAX_RESEND_SUFFIX; $suffix++ ) {
            $candidate = $base . '-' . $suffix;

            if ( $this->remote_order_exists($candidate) ) {
                continue; // Used already (also deleted ones the API still returns).
            }

            if ( 404 !== $this->get_last_status_code() ) {
                return [ 'result' => 'Error', 'message' => $this->get_error_status() ];
            }

            $number = $candidate;
            break;
        }

        if ( '' === $number ) {
            return [
                'result'  => 'Error',
                'message' => sprintf(__('Všechna čísla %1$s-%2$d až -%3$d už ve WMS existují.', 'flash-services'), $base, $start, self::MAX_RESEND_SUFFIX),
            ];
        }

        $previous = $tracked;
        $result   = $this->send_data_api($order_id, $number, true);

        if ( 'Success' !== ( $result['result'] ?? '' ) ) {
            return $result;
        }

        $order = wc_get_order($order_id);
        $order->update_meta_data(Flash_Services_Order_Sync::META_WMS_NUMBER, $number);
        $order->delete_meta_data(Flash_Services_Order_Sync::META_WMS_STATUS);
        $order->delete_meta_data(Flash_Services_Order_Sync::META_WMS_SHIPPING_STATUS);
        $order->delete_meta_data(Flash_Services_Order_Sync::META_SYNC_ERROR);
        $order->delete_meta_data(Flash_Services_Order_Sync::META_FINAL_NUMBER);
        $order->save_meta_data();
        $order->add_order_note(sprintf(
            'WMS: objednávka odeslána znovu jako %1$s (dříve %2$s). Stavy se teď načítají z %1$s. Původní výdejku %2$s ve WMS stornujte, pokud tam ještě je.',
            $number,
            $previous
        ));

        return [
            'result'  => 'Success',
            'message' => sprintf(__('Odesláno znovu jako %s.', 'flash-services'), $number),
        ];
    }

    /**
     * "Odeslat do WMS" button in the Flash WMS box of one order.
     */
    public function handle_single_send (): void
    {
        $order_id = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;

        if ( !current_user_can('manage_woocommerce') ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer('flash_services_send_order_' . $order_id);

        $order = wc_get_order($order_id);

        if ( !$order ) {
            wp_die(esc_html__('Objednávka nebyla nalezena.', 'flash-services'), 404);
        }

        $this->save_chosen_carrier($order, isset($_GET['wms_carrier']) ? sanitize_text_field(wp_unslash($_GET['wms_carrier'])) : '');

        wp_safe_redirect($this->handle_bulk_action($order->get_edit_order_url(), self::BULK_ACTION, [ $order_id ]));
        exit;
    }

    /**
     * Wholesale shop: stores the WMS carrier chosen in the Flash WMS box. Unknown IDs are ignored.
     */
    private function save_chosen_carrier ( WC_Order $order, string $carrier_id ): void
    {
        $type = '' !== $carrier_id && Flash_Services_B2B::is_wholesale_shop() ? self::find_shipping_type($carrier_id) : [];

        if ( empty($type) || $carrier_id === (string)$order->get_meta(Flash_Services_B2B::META_CARRIER, true) ) {
            return;
        }

        $order->update_meta_data(Flash_Services_B2B::META_CARRIER, $carrier_id);
        $order->save_meta_data();
        $order->add_order_note(sprintf('WMS: vybraný dopravce %s.', $type['name']), 0, true);
    }

    /**
     * The order reached "Zpracovává se": send it in the background so the customer is not kept
     * waiting (e.g. on return from the payment gateway) and a WMS outage can be retried.
     */
    public function queue_order ( $order_id ): void
    {
        $order = wc_get_order($order_id);

        if ( !$order || self::was_sent($order) || '' !== Flash_Services_B2B::get_hold_reason($order) ) {
            return;
        }

        if ( !function_exists('as_enqueue_async_action') ) {
            $this->process_queued_order($order_id, 1);

            return;
        }

        // Do not queue the same order twice (e.g. status set to processing repeatedly).
        if ( function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::SEND_HOOK, [ (int)$order_id, 1 ], self::GROUP) ) {
            return;
        }

        if ( !Flash_Services_Guard::can_finish_request() || !function_exists('as_schedule_single_action') ) {
            as_enqueue_async_action(self::SEND_HOOK, [ (int)$order_id, 1 ], self::GROUP);

            return;
        }

        // Sent right after this request, without the queue. The queued job is only the second
        // attempt: it does nothing when the order is already in the WMS.
        as_schedule_single_action(time() + 2 * MINUTE_IN_SECONDS, self::SEND_HOOK, [ (int)$order_id, 1 ], self::GROUP);

        if ( empty($this->direct_order_ids) ) {
            add_action('shutdown', [ $this, 'send_direct_orders' ], PHP_INT_MAX - 1);
        }

        $this->direct_order_ids[(int)$order_id] = (int)$order_id;
    }

    /**
     * Sends orders that reached "Zpracovává se" in this request, after the customer got the response.
     * Failures are left to the queued job, which also writes the notes, and to the guard.
     */
    public function send_direct_orders (): void
    {
        $order_ids              = $this->direct_order_ids;
        $this->direct_order_ids = [];

        Flash_Services_Guard::finish_request();

        foreach ( $order_ids as $order_id ) {
            try {
                $order = wc_get_order($order_id);

                // The status may have changed again later in the same request.
                if ( $order && $order->has_status('processing') ) {
                    $this->send_data_api($order_id);
                }
            } catch ( Throwable $e ) {
                $this->log('error', 'Direct order send failed.', [ 'order_id' => $order_id, 'error_message' => $e->getMessage() ]);
            }
        }
    }

    /**
     * Background job: sends the order, retries when the WMS is unreachable, notifies on final failure.
     */
    public function process_queued_order ( $order_id, $attempt = 1 ): void
    {
        $attempt = max(1, (int)$attempt);
        $order   = wc_get_order($order_id);

        if ( !$order || self::was_sent($order) || '' !== Flash_Services_B2B::get_hold_reason($order) ) {
            return;
        }

        // Cancelled / refunded in the meantime: do not send.
        if ( in_array($order->get_status(), [ 'cancelled', 'refunded', 'failed', 'pending', 'checkout-draft' ], true) ) {
            return;
        }

        $result = $this->send_data_api($order_id);

        if ( 'Success' === ( $result['result'] ?? '' ) ) {
            return;
        }

        $message      = (string)( $result['message'] ?? '' );
        $max_attempts = count(self::RETRY_DELAYS) + 1;

        if ( !empty($result['temporary']) && $attempt < $max_attempts && function_exists('as_schedule_single_action') ) {
            $delay   = self::RETRY_DELAYS[$attempt - 1] * MINUTE_IN_SECONDS;
            $next_at = time() + $delay;

            as_schedule_single_action($next_at, self::SEND_HOOK, [ (int)$order_id, $attempt + 1 ], self::GROUP);

            $order->update_meta_data(self::META_SEND_ERROR, $message);
            $order->save_meta_data();
            $order->add_order_note(sprintf(
                'WMS: odeslání se nezdařilo (pokus %1$d/%2$d): %3$s. Další pokus v %4$s.',
                $attempt,
                $max_attempts,
                rtrim($message, '. '),
                wp_date('H:i', $next_at)
            ));

            return;
        }

        $this->notify_send_failure($order, $message, $attempt);
    }

    /**
     * Sends the order to the WMS now (used by the background job and by the bulk action).
     *
     * @return array{result:string, message:string, temporary?:bool}
     */
    public function send_data_api ( $order_id, string $number_override = '', bool $force = false )
    {
        $order = wc_get_order($order_id);

        if ( !$order ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka nebyla nalezena.', 'flash-services'),
            ];
        }

        if ( !$force && '' !== (string)$order->get_meta(self::META_SENT, true) ) {
            return [
                    'result'  => 'Success',
                    'message' => __('Objednávka už byla odeslána do WMS.', 'flash-services'),
            ];
        }

        // Also for sending by hand: spirits must never get to the VonTom warehouse.
        $hold = Flash_Services_B2B::get_hold_reason($order);

        if ( '' !== $hold ) {
            return [
                    'result'  => 'Error',
                    'message' => Flash_Services_B2B::get_hold_message($hold),
            ];
        }

        $lock_key = 'flash_services_order_export_' . absint($order_id);

        if ( get_transient($lock_key) ) {
            return [
                    'result'    => 'Error',
                    'message'   => __('Odesílání této objednávky už probíhá.', 'flash-services'),
                    'temporary' => true,
            ];
        }

        set_transient($lock_key, 1, 5 * MINUTE_IN_SECONDS);

        try {
            $parms = $this->get_order_data($order_id);

            if ( is_array($parms) && isset($parms['result']) && $parms['result'] === 'Error' ) {
                return $parms;
            }

            if ( '' !== $number_override ) {
                $parms['number'] = $number_override;
            }

            $number   = (string)$parms['number'];
            $response = $this->get_response('sales_order/', $parms);

            $status_code = $this->get_last_status_code();
            $is_2xx      = $status_code >= 200 && $status_code < 300;

            if ( $is_2xx && 'Error' !== ( is_array($response) ? ( $response['result'] ?? '' ) : '' ) ) {
                $this->mark_sent($order, $number, sprintf('WMS: objednávka odeslána (výdejka %s).', $number));

                foreach ( $this->last_bundle_notes as $bundle_note ) {
                    $order->add_order_note($bundle_note);
                }

                return [
                        'result'  => 'Success',
                        'message' => sprintf(__('Odesláno do WMS (výdejka %s).', 'flash-services'), $number),
                ];
            }

            // Keep the POST result: the existence checks below make their own requests.
            $post_message   = $this->get_error_status();
            $post_temporary = !is_array($response) && $this->is_last_error_temporary();

            // Duplicate: the sales order is already in the WMS (e.g. sent before a timeout).
            if ( 409 === $status_code && $this->remote_order_exists($number) ) {
                $this->mark_sent($order, $number, sprintf('WMS: výdejka %s už ve WMS existuje, objednávka označena jako odeslaná.', $number));

                return [
                        'result'  => 'Success',
                        'message' => sprintf(__('Výdejka %s už ve WMS existuje.', 'flash-services'), $number),
                ];
            }

            // A timeout may still have created the order in the WMS – check before retrying.
            if ( 0 === $status_code && $this->remote_order_exists($number) ) {
                $this->mark_sent($order, $number, sprintf('WMS: výdejka %s ve WMS je (odpověď nedorazila včas).', $number));

                return [
                        'result'  => 'Success',
                        'message' => sprintf(__('Výdejka %s ve WMS je.', 'flash-services'), $number),
                ];
            }

            $message = $post_message;

            if ( is_array($response) && !empty($response['msg']) ) {
                $message = sanitize_text_field((string)$response['msg']);
            }

            return [
                    'result'    => 'Error',
                    'message'   => '' !== $message ? $message : __('Neznámá chyba WMS.', 'flash-services'),
                    'temporary' => $post_temporary,
            ];
        } finally {
            delete_transient($lock_key);
        }
    }

    private function mark_sent ( WC_Order $order, string $number, string $note ): void
    {
        $order->update_meta_data(self::META_SENT, true);
        // The number is kept with the order: the prefix in the settings may change later.
        $order->update_meta_data(Flash_Services_Order_Sync::META_WMS_NUMBER, $number);
        $order->delete_meta_data(self::META_SEND_ERROR);
        $order->delete_meta_data(Flash_Services_Order_Sync::META_WMS_MISSING);
        $order->save_meta_data();
        $order->add_order_note($note, 0, $this->manual_send);
    }

    private function remote_order_exists ( string $number ): bool
    {
        $response = $this->get_response_get('sales_order/' . rawurlencode($number) . '/');

        return is_array($response) && !empty($response) && 'Error' !== ( $response['result'] ?? '' );
    }

    /**
     * Final failure: order note + e-mail so nobody has to watch the logs.
     */
    private function notify_send_failure ( WC_Order $order, string $message, int $attempt ): void
    {
        $order->update_meta_data(self::META_SEND_ERROR, $message);
        $order->save_meta_data();
        $order->add_order_note(sprintf(
            'WMS: objednávka NEBYLA odeslána do WMS (%1$s). Po opravě ji odešlete ručně: Objednávky → Hromadné akce → Odeslat do WMS.',
            $message
        ));

        $to = trim((string)get_option('flash_shipping_alert_email', ''));
        $to = is_email($to) ? $to : get_option('admin_email');

        if ( !$to ) {
            return;
        }

        $subject = sprintf('[%1$s] Objednávka %2$s nebyla odeslána do WMS', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $order->get_order_number());
        $body    = sprintf(
            "Objednávku %1\$s se nepodařilo odeslat do Flash WMS.\n\nDůvod: %2\$s\nPočet pokusů: %3\$d\n\nDetail objednávky: %4\$s\n\nPo opravě ji odešlete ručně: Objednávky → označit → Hromadné akce → Odeslat do WMS.",
            $order->get_order_number(),
            $message,
            $attempt,
            $order->get_edit_order_url()
        );

        wp_mail($to, $subject, $body);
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
                'number' => Flash_Services_Order_Sync::get_wms_base_number($order, $this->prefix),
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
            // The customer note is for the e-shop, not for the warehouse.
            $data['delivery']['delivery_note']    = '';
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
        $this->last_bundle_notes   = [];

        if ( !$items ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka neobsahuje žádné položky.', 'flash-services'),
            ];
        }

        // Optional: bundles that are not in stock in the WMS are sent as single items.
        $bundle_plan = [];

        if ( self::is_bundle_split_enabled() && !empty($selected_bundle_contexts['item_ids']) ) {
            $bundle_plan = $this->plan_bundle_split($items, $bundle_parent_product_ids, $selected_bundle_contexts);

            if ( isset($bundle_plan['error']) ) {
                return [
                        'result'    => 'Error',
                        'message'   => $bundle_plan['error'],
                        'temporary' => true,
                ];
            }
        }

        $planned_child_ids = [];

        foreach ( $bundle_plan as $plan ) {
            $planned_child_ids = array_merge($planned_child_ids, $plan['child_item_ids']);
        }

        foreach ( $items as $item_id => $item ) {
            $product = $item->get_product();

            if ( !$product ) {
                continue;
            }

            if ( isset($bundle_plan[(int)$item->get_id()]) ) {
                $plan = $bundle_plan[(int)$item->get_id()];

                if ( $plan['bundles'] > 0 ) {
                    $data['items'][] = [ 'code' => $plan['code'], 'amount' => $plan['bundles'] ];
                }

                foreach ( $plan['children'] as $child ) {
                    $data['items'][] = [ 'code' => $child['code'], 'amount' => $child['amount'] ];
                }

                continue;
            }

            if ( in_array((int)$item->get_id(), $planned_child_ids, true) ) {
                continue;
            }

            if ( !$this->bundle_items->should_export_item($item, $product, $bundle_parent_product_ids, $selected_bundle_contexts) ) {
                continue;
            }

            $data['items'][] = [
                    'code'   => $this->get_item_sku($item),
                    'amount' => $item->get_quantity(),
            ];
        }

        $data['items'] = $this->merge_item_lines($data['items'] ?? []);

        if ( empty($data['items']) ) {
            return [
                    'result'  => 'Error',
                    'message' => __('Objednávka neobsahuje žádné položky k odeslání.', 'flash-services'),
            ];
        }

        return $data;
	    }

    public static function is_bundle_split_enabled (): bool
    {
        return 'yes' === get_option('flash_shipping_bundle_split_on_shortage', 'no');
    }

    private function get_item_sku ( $item ): string
    {
        $variation_id = $item->get_variation_id();

        return Flash_Services_Product_Helper::get_sku($variation_id ?: $item->get_product_id());
    }

    /**
     * One line per WMS code (the same SKU from a bundle and as a single item is summed).
     */
    private function merge_item_lines ( array $lines ): array
    {
        $merged = [];

        foreach ( $lines as $line ) {
            $code = (string)$line['code'];

            if ( isset($merged[$code]) ) {
                $merged[$code]['amount'] += $line['amount'];
            } else {
                $merged[$code] = [ 'code' => $code, 'amount' => $line['amount'] ];
            }
        }

        return array_values($merged);
    }

    /**
     * Decides for each listed bundle in the order how many whole packs and how many single items to send.
     *
     *  - enough packs available in the WMS             → all as packs (as without this option),
     *  - some packs available, single items cover rest → available packs + the rest as single items,
     *  - neither packs nor single items cover the rest → all as packs (as without this option).
     *
     * Availability = "available_amount" in the WMS minus what earlier lines of this order already need.
     *
     * @return array<int, array{code:string, bundles:int, children:array, child_item_ids:int[]}>|array{error:string}
     */
    private function plan_bundle_split ( array $items, array $bundle_parent_product_ids, array $selected_bundle_contexts ): array
    {
        $stock_data = Flash_Services_Wms_Stock::get_stock(self::STOCK_MAX_AGE);

        if ( isset($stock_data['error']) ) {
            return [ 'error' => $stock_data['error'] ];
        }

        $stock = $stock_data['stock'];
        $used  = [];
        $plan  = [];

        $available = static function ( string $code ) use ( $stock, &$used ): float {
            $have = isset($stock[$code]) ? (float)$stock[$code]['available_amount'] : 0.0;

            return max(0.0, $have - ( $used[$code] ?? 0 ));
        };

        // Single items ordered on their own also take stock.
        foreach ( $items as $item ) {
            $product = $item->get_product();

            if ( $product && $product->get_type() !== 'woosb'
                 && $this->bundle_items->should_export_item($item, $product, $bundle_parent_product_ids, $selected_bundle_contexts) ) {
                $code        = $this->get_item_sku($item);
                $used[$code] = ( $used[$code] ?? 0 ) + (float)$item->get_quantity();
            }
        }

        foreach ( $items as $item ) {
            $product = $item->get_product();

            if ( !$product || !$this->bundle_items->is_selected_parent($item, $product, $bundle_parent_product_ids) ) {
                continue;
            }

            $quantity = (int)$item->get_quantity();
            $code     = Flash_Services_Product_Helper::get_sku($item->get_product_id());
            $name     = $item->get_name();
            $children = $this->bundle_items->get_children_for_parent($items, $item);
            $per_pack = [];
            $valid    = $quantity > 0 && '' !== $code && !empty($children);

            foreach ( $children as $child ) {
                $child_qty  = (int)$child->get_quantity();
                $child_code = $this->get_item_sku($child);

                if ( '' === $child_code || $child_qty <= 0 || 0 !== $child_qty % max(1, $quantity) ) {
                    $valid = false;
                    break;
                }

                $per_pack[] = [ 'code' => $child_code, 'per_pack' => intdiv($child_qty, $quantity) ];
            }

            $entry = [
                'code'           => $code,
                'bundles'        => $quantity,
                'children'       => [],
                'child_item_ids' => array_map(static function ( $child ) { return (int)$child->get_id(); }, $children),
            ];

            if ( !$valid ) {
                $used[$code]                 = ( $used[$code] ?? 0 ) + $quantity;
                $plan[(int)$item->get_id()] = $entry;
                continue;
            }

            $packs_in_stock = (int)floor($available($code));

            if ( $packs_in_stock >= $quantity ) {
                $used[$code]                 = ( $used[$code] ?? 0 ) + $quantity;
                $plan[(int)$item->get_id()] = $entry;
                continue;
            }

            $rest         = $quantity - $packs_in_stock;
            $singles_ok   = true;
            $single_lines = [];

            foreach ( $per_pack as $line ) {
                $need = $line['per_pack'] * $rest;

                if ( $available($line['code']) < $need ) {
                    $singles_ok = false;
                    break;
                }

                $single_lines[] = [ 'code' => $line['code'], 'amount' => $need ];
            }

            if ( !$singles_ok ) {
                // Neither packs nor single items are in stock: send packs as without this option.
                $used[$code]                 = ( $used[$code] ?? 0 ) + $quantity;
                $plan[(int)$item->get_id()] = $entry;
                $this->last_bundle_notes[]  = sprintf(
                    'WMS: balení %1$s (%2$s) – skladem %3$d z %4$d balení a jednotlivé kusy nestačí, odesláno jako %4$d× balení.',
                    $name,
                    $code,
                    $packs_in_stock,
                    $quantity
                );
                continue;
            }

            $used[$code] = ( $used[$code] ?? 0 ) + $packs_in_stock;

            foreach ( $single_lines as $line ) {
                $used[$line['code']] = ( $used[$line['code']] ?? 0 ) + $line['amount'];
            }

            $entry['bundles']           = $packs_in_stock;
            $entry['children']          = $single_lines;
            $plan[(int)$item->get_id()] = $entry;

            $singles_text = implode(', ', array_map(static function ( $line ) { return $line['amount'] . '× ' . $line['code']; }, $single_lines));

            $this->last_bundle_notes[] = $packs_in_stock > 0
                ? sprintf(
                    'WMS: balení %1$s (%2$s) – skladem %3$d z %4$d balení, odesláno %3$d× balení a %5$d balení po kusech (%6$s).',
                    $name,
                    $code,
                    $packs_in_stock,
                    $quantity,
                    $rest,
                    $singles_text
                )
                : sprintf(
                    'WMS: balení %1$s (%2$s) – žádné celé balení skladem, všech %3$d balení odesláno po kusech (%4$s).',
                    $name,
                    $code,
                    $quantity,
                    $singles_text
                );
        }

        return $plan;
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
        $woo_method = self::get_shipping_method_id($order);
        $type       = self::resolve_shipping_type($order, $woo_method);

        // A carrier chosen by hand is enough even when the order has no shipping line.
        if ( empty($woo_method) && empty($type) ) {
            return [];
        }

        return [
                'id'                 => $type['id'] ?? null,
                'name'               => $type['name'] ?? '',
                'shipping_method_id' => $woo_method['id'] ?? '',
                'shipping_method'    => $woo_method['method'] ?? '',
                'shipping_item'      => $woo_method['item'] ?? null,
        ];
    }

    /**
     * True when the WMS carrier of the order is known (chosen by hand or set for the shipping method).
     */
    public static function has_carrier ( WC_Order $order ): bool
    {
        return '' !== self::get_carrier_id($order);
    }

    /** ID of the WMS shipping type used for the order, an empty string when there is none. */
    public static function get_carrier_id ( WC_Order $order ): string
    {
        return (string)( self::resolve_shipping_type($order, self::get_shipping_method_id($order))['id'] ?? '' );
    }

    /**
     * WMS shipping type: on the wholesale shop first the one chosen for the order, then the one from the settings.
     *
     * @return array{id?:string, name?:string}
     */
    private static function resolve_shipping_type ( $order, array $woo_method ): array
    {
        if ( Flash_Services_B2B::is_wholesale_shop() ) {
            $chosen = self::find_shipping_type((string)$order->get_meta(Flash_Services_B2B::META_CARRIER, true));

            if ( !empty($chosen) ) {
                return $chosen;
            }
        }

        return empty($woo_method) ? [] : self::find_shipping_type((string)get_option('flash_shipping_id_' . $woo_method['id'], ''));
    }

    private static function find_shipping_type ( string $type_id ): array
    {
        $types = get_option('flash_shipping_types', []);

        foreach ( '' !== $type_id && is_array($types) ? $types : [] as $type ) {
            if ( is_array($type) && isset($type['id'], $type['name']) && (string)$type['id'] === $type_id ) {
                return $type;
            }
        }

        return [];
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

    private static function get_shipping_method_id ( $order ): array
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

    public function register_bulk_action ( $actions ): array
    {
        $actions = is_array($actions) ? $actions : [];
        $actions[self::BULK_ACTION] = __('Odeslat do WMS', 'flash-services');

        return $actions;
    }

    /**
     * Bulk action "Odeslat do WMS": sends orders that are not in the WMS yet.
     * Orders already marked as sent are checked in the WMS first and sent again only if missing there.
     */
    public function handle_bulk_action ( $redirect_to, $action, $ids )
    {
        if ( self::BULK_ACTION !== $action || !current_user_can('manage_woocommerce') ) {
            return $redirect_to;
        }

        $results           = [];
        $this->manual_send = true;

        foreach ( array_filter(array_map('absint', (array)$ids)) as $order_id ) {
            $order = wc_get_order($order_id);

            if ( !$order ) {
                continue;
            }

            $number   = Flash_Services_Order_Sync::get_tracked_number($order, $this->prefix);
            $override = $number !== Flash_Services_Order_Sync::get_wms_base_number($order, $this->prefix) ? $number : '';
            $was_sent = '' !== (string)$order->get_meta(self::META_SENT, true);

            if ( $was_sent ) {

                if ( $this->remote_order_exists($number) ) {
                    $results[] = [ 'number' => $order->get_order_number(), 'ok' => true, 'level' => 'warn', 'message' => sprintf(__('výdejka %s už ve WMS je, nic se neodeslalo. Pokud ve WMS chybí, použijte v objednávce „Odeslat znovu jako …“.', 'flash-services'), $number) ];
                    continue;
                }

                if ( 404 !== $this->get_last_status_code() ) {
                    $results[] = [ 'number' => $order->get_order_number(), 'ok' => false, 'message' => $this->get_error_status() ];
                    continue;
                }

                // Missing in the WMS: send again. The marker stays, so if this attempt fails,
                // the background check does not send the order later on its own.
            }

            $response  = $this->send_data_api($order_id, $override, $was_sent);
            $results[] = [
                'number'  => $order->get_order_number(),
                'ok'      => 'Success' === ( $response['result'] ?? '' ),
                'message' => (string)( $response['message'] ?? '' ),
            ];

            if ( !$was_sent && 'Success' !== ( $response['result'] ?? '' ) ) {
                $order->update_meta_data(self::META_SEND_ERROR, (string)( $response['message'] ?? '' ));
                $order->save_meta_data();
            }
        }

        $this->manual_send = false;

        set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), $results, 10 * MINUTE_IN_SECONDS);

        return add_query_arg('flash_wms_orders', count($results), $redirect_to);
    }

    public function render_bulk_results_notice (): void
    {
        if ( !isset($_GET['flash_wms_orders']) ) {
            return;
        }

        $results = get_transient(self::NOTICE_TRANSIENT . get_current_user_id());
        delete_transient(self::NOTICE_TRANSIENT . get_current_user_id());

        if ( !is_array($results) || empty($results) ) {
            return;
        }

        $levels = [];

        foreach ( $results as $i => $result ) {
            $levels[$i] = isset($result['level']) ? (string)$result['level'] : ( !empty($result['ok']) ? 'ok' : 'error' );
        }

        Flash_Services_Notice::open(__('Odeslání objednávek do WMS', 'flash-services'), $levels);

        foreach ( $results as $i => $result ) {
            Flash_Services_Notice::line($levels[$i], '#' . $result['number'], (string)$result['message']);
        }

        Flash_Services_Notice::close();
    }

}
