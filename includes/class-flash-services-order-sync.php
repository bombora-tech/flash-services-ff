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

class Flash_Services_Order_Sync extends Flash_Services_Connector
{
    private const SNAPSHOT_TRANSIENT_PREFIX = 'flash_services_sync_';
    private const SNAPSHOT_LIFETIME = 3600;
    private const SYNC_MAX_AGE_DAYS = 90;

    public const META_WMS_STATUS          = '_flash_wms_status';
    public const META_WMS_SHIPPING_STATUS = '_flash_wms_shipping_status';
    public const META_SYNCED_AT           = '_flash_wms_synced_at';
    public const META_SYNC_ERROR          = '_flash_wms_sync_error';

    /**
     * Alternative spellings of the WMS operation status "ok" (Done).
     */
    private $done_status_aliases = [ 'ok', 'done', 'hotovo' ];

    /**
     * @var string
     */
    public $first_status = 'wc-zabaleno';
    private $order_tracking;
    private $status_delivery_sync = [
        'dep'                    => 'wc-arrival-shipment',
        'pb'                     => 'wc-arrival-shipment',
        'can'                    => 'wc-arrival-shipment',
        'rpa'                    => 'wc-arrival-shipment',
        'att'                    => 'wc-arrival-shipment',
        'arr'                    => 'wc-arrival-shipment',
        'rpd'                    => 'wc-arrival-shipment',
        'prepared_for_departure' => 'wc-arrival-shipment',
        'pfd'                    => 'wc-arrival-shipment',
        'in_transit'             => 'wc-arrival-shipment',
        'on_the_way'             => 'wc-arrival-shipment',
        'shipped'                => 'wc-arrival-shipment',
        'rfp'                    => 'wc-to_pick',
        'ready_for_pickup'       => 'wc-to_pick',
        'to_pick'                => 'wc-to_pick',
        'del'                    => 'wc-completed',
        'delivered'              => 'wc-completed',
        'completed'              => 'wc-completed',
        'ret'                    => 'wc-refunded',
        'returned'               => 'wc-refunded',
        'refunded'               => 'wc-refunded',
    ];

    /**
     * Constructor
     */

    public function __construct ()
    {
        parent::__construct();

        $this->order_tracking = new Flash_Services_Order_Tracking();
    }

    /**
     * Synchronizes one stable batch of WooCommerce orders.
     */
    public function sync_batch ( $limit = 10, $page = 1, $run_id = '' ): array
    {
        $limit    = max(1, absint($limit));
        $page     = max(1, absint($page));
        $snapshot = $this->get_order_id_snapshot((string)$run_id, $page);

        if ( isset($snapshot['error']) ) {
            return [
                'processed' => [],
                'failed'    => [],
                'message'   => $snapshot['error'],
                'error'     => true,
                'has_more'  => false,
                'run_id'    => '',
            ];
        }

        $run_id    = $snapshot['run_id'];
        $order_ids = array_slice($snapshot['order_ids'], ($page - 1) * $limit, $limit);
        $orders    = array_values(array_filter(array_map('wc_get_order', $order_ids)));
        $total     = count($snapshot['order_ids']);

        if ( empty($orders) ) {
            $this->delete_order_id_snapshot($run_id);

            return [
                'processed' => [],
                'failed'    => [],
                'message'   => 'No WooCommerce orders found',
                'has_more'  => false,
                'run_id'    => '',
            ];
        }

        $processed = [];
        $failed    = [];

        foreach ( $orders as $order ) {
            $result = $this->sync_order($order);

            if ( 'failed' === $result['result'] ) {
                $failed[] = [
                    'order_number' => $result['order_number'],
                    'message'      => $result['message'],
                ];

                continue;
            }

            if ( 'skipped' === $result['result'] ) {
                continue;
            }

            $processed[] = [
                'order_number' => $result['order_number'],
                'old_status'   => $result['old_status'],
                'new_status'   => $result['new_status'],
            ];
        }

        $has_more = ( $limit * $page ) < $total;

        if ( !$has_more ) {
            $this->delete_order_id_snapshot($run_id);
        }

        return [
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => empty($failed) ? 'Orders synced' : 'Order sync completed with errors',
            'has_more'  => $has_more,
            'run_id'    => $has_more ? $run_id : '',
        ];
    }

    /**
     * Synchronizes one WooCommerce order with its WMS sales order.
     *
     * @return array{result:string, order_number:string, message:string, old_status:string, new_status:string, wms_status:string, wms_shipping_status:string}
     */
    public function sync_order ( WC_Order $order ): array
    {
        $order_number = $this->prefix . $order->get_order_number();
        $result       = [
            'result'              => 'processed',
            'order_number'        => $order_number,
            'message'             => '',
            'old_status'          => $order->get_status(),
            'new_status'          => '',
            'wms_status'          => '',
            'wms_shipping_status' => '',
        ];

        $remote_data = $this->fetch_remote_order_by_number($order_number);

        if ( !$remote_data ) {
            $result['result']  = 'failed';
            $result['message'] = $this->get_error_status() ?: 'Remote order was not found.';

            $order->update_meta_data(self::META_SYNC_ERROR, $result['message']);
            $order->update_meta_data(self::META_SYNCED_AT, time());
            $order->save_meta_data();

            return $result;
        }

        $result['wms_status']          = $this->normalize_remote_status_key($remote_data['status'] ?? '');
        $result['wms_shipping_status'] = $this->normalize_remote_status_key($remote_data['shipping_status'] ?? '');

        $order->update_meta_data(self::META_WMS_STATUS, $result['wms_status']);
        $order->update_meta_data(self::META_WMS_SHIPPING_STATUS, $result['wms_shipping_status']);
        $order->update_meta_data(self::META_SYNCED_AT, time());
        $order->delete_meta_data(self::META_SYNC_ERROR);
        $order->save_meta_data();

        if ( $this->should_skip_order($remote_data) ) {
            $result['result'] = 'skipped';

            return $result;
        }

        $this->update_shipment_meta($order, $remote_data);
        $status_change = $this->update_wc_order_status($order, $remote_data);

        $result['new_status'] = $status_change['new_status'] ?? '';

        return $result;
    }

    /**
     * Returns a stable order ID snapshot for a paginated sync run.
     */
    private function get_order_id_snapshot ( string $run_id, int $page ): array
    {
        $run_id = sanitize_key($run_id);

        if ( '' === $run_id && $page > 1 ) {
            return [ 'error' => 'A run_id is required after the first synchronization page.' ];
        }

        if ( '' !== $run_id ) {
            $order_ids = get_transient(self::SNAPSHOT_TRANSIENT_PREFIX . $run_id);

            if ( is_array($order_ids) ) {
                return [
                    'run_id'   => $run_id,
                    'order_ids' => array_values(array_filter(array_map('absint', $order_ids))),
                ];
            }

            if ( $page > 1 ) {
                return [ 'error' => 'The synchronization snapshot expired. Start again from page 1.' ];
            }
        }

        $args = [
            'limit'    => -1,
            'status'   => [
                'wc-processing',
                'wc-zabaleno',
                'wc-arrival-shipment',
                'wc-to_pick',
            ],
            'date_created' => '>' . ( time() - self::SYNC_MAX_AGE_DAYS * DAY_IN_SECONDS ),
            'orderby'      => 'ID',
            'order'        => 'DESC',
            'return'       => 'ids',
        ];

        $order_ids = array_values(array_filter(array_map('absint', wc_get_orders($args))));
        $run_id    = strtolower(wp_generate_password(20, false, false));

        set_transient(self::SNAPSHOT_TRANSIENT_PREFIX . $run_id, $order_ids, self::SNAPSHOT_LIFETIME);

        return [ 'run_id' => $run_id, 'order_ids' => $order_ids ];
    }

    /**
     * Deletes a completed or empty synchronization snapshot.
     */
    private function delete_order_id_snapshot ( string $run_id ): void
    {
        if ( '' !== $run_id ) {
            delete_transient(self::SNAPSHOT_TRANSIENT_PREFIX . sanitize_key($run_id));
        }
    }

    /**
     * Loads one WMS order by its external order number.
     */
    private function fetch_remote_order_by_number ( $order_number ): ?array
    {
        $response = $this->get_response_get('sales_order/' . rawurlencode((string)$order_number) . '/');

        return is_array($response) ? $response : null;
    }

    /**
     * Checks whether a remote order should be skipped.
     */
    private function should_skip_order ( array $data ): bool
    {
        $status            = $this->normalize_remote_status_key($data['status'] ?? '');
        $excluded_statuses = [ 'concept' ];

        return in_array($status, $excluded_statuses, true);
    }

    /**
     * Updates a WooCommerce order without allowing status regressions.
     */
    private function update_wc_order_status ( WC_Order $order, array $data ): array
    {
        $old_status     = $order->get_status();
        $status         = $this->normalize_remote_status_key($data['status'] ?? '');
        $shippingStatus = $this->normalize_remote_status_key($data['shipping_status'] ?? '');

        if ( '' === $shippingStatus && isset($this->status_delivery_sync[$status]) ) {
            $shippingStatus = $status;
        }

        if ( '' !== $shippingStatus && !isset($this->status_delivery_sync[$shippingStatus]) ) {
            $this->log(
                'info',
                'Unmapped WMS delivery status.',
                [
                    'order_number'    => $this->prefix . $order->get_order_number(),
                    'status'          => $status,
                    'shipping_status' => $shippingStatus,
                ]
            );
        }

        $is_done = in_array($status, $this->done_status_aliases, true);

        // "Done" in the WMS moves the order to "Zabaleno" unless a known delivery status says more.
        if ( $is_done && !isset($this->status_delivery_sync[$shippingStatus]) ) {
            if ( 'processing' !== $old_status ) {
                return [
                    'new_status' => '',
                    'old_status' => $old_status,
                ];
            }

            $order->update_status($this->first_status, 'Order status updated from API');

            return [
                'new_status' => $this->first_status,
                'old_status' => $old_status,
            ];
        }

        if ( isset($this->status_delivery_sync[$shippingStatus]) ) {
            $wc_status = $this->status_delivery_sync[$shippingStatus];

            if ( !$this->can_transition_to_status($old_status, $wc_status) ) {
                return [
                    'new_status' => '',
                    'old_status' => $old_status,
                ];
            }

            $order->update_status($wc_status, sprintf('WMS: %s', $shippingStatus));

            return [
                'new_status' => $wc_status,
                'old_status' => $old_status,
            ];
        }

        return [
            'new_status' => '',
            'old_status' => $old_status,
        ];
    }

    /**
     * Checks whether a target status advances the fulfillment workflow.
     */
    private function can_transition_to_status ( string $old_status, string $new_status ): bool
    {
        $new_status = preg_replace('/^wc-/', '', $new_status);

        if ( $old_status === $new_status ) {
            return false;
        }

        if ( in_array($new_status, [ 'completed', 'refunded' ], true) ) {
            return true;
        }

        $status_ranks = [
            'processing'       => 0,
            'zabaleno'         => 1,
            'arrival-shipment' => 2,
            'to_pick'          => 3,
        ];

        if ( !isset($status_ranks[$old_status], $status_ranks[$new_status]) ) {
            return true;
        }

        return $status_ranks[$new_status] > $status_ranks[$old_status];
    }

    /**
     * Normalizes a remote status label to a stable lookup key.
     */
    private function normalize_remote_status_key ( $status ): string
    {
        $status = trim((string)$status);

        if ( '' === $status ) {
            return '';
        }

        if ( function_exists('remove_accents') ) {
            $status = remove_accents($status);
        }

        $status = strtolower($status);
        $status = preg_replace('/[^a-z0-9]+/', '_', $status);
        $status = trim((string)$status, '_');

        return $status;
    }

    /**
     * Stores all shipment numbers from the WMS response as order meta.
     */
    private function update_shipment_meta ( WC_Order $order, array $data ): void
    {
        $this->order_tracking->save_tracking_numbers_from_remote_data($order, $data);
    }

}
