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

    public const META_WMS_STATUS          = '_flash_wms_status';
    public const META_WMS_SHIPPING_STATUS = '_flash_wms_shipping_status';
    public const META_SYNCED_AT           = '_flash_wms_synced_at';
    public const META_SYNC_ERROR          = '_flash_wms_sync_error';

    /**
     * Alternative spellings of the WMS operation status "ok" (Done).
     */
    private $done_status_aliases = [ 'ok', 'done', 'hotovo' ];

    private $order_tracking;
    /**
     * WMS delivery statuses meaning the carrier has taken over the parcel → "Na cestě".
     *
     * "rpd" (Received packet data) is deliberately missing: the carrier only has the
     * data, not the parcel. "can" (Cancelled) is missing as well.
     */
    private $carrier_statuses = [
        'arr', 'pfd', 'dep', 'rfp', 'del', 'att', 'cus', 'pb', 'ret', 'rpa', 'rej',
        'arrived', 'prepared_for_departure', 'departed', 'in_transit', 'on_the_way', 'shipped',
        'ready_for_pickup', 'to_pick', 'delivered', 'returned',
    ];

    private const STATUS_PACKED     = 'zabaleno';
    private const STATUS_IN_TRANSIT = 'arrival-shipment';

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
            // Only orders that can still move forward: Zpracovává se → Zabaleno → Na cestě.
            // Orders already "Na cestě" leave the queue, so every open order is checked in each run.
            'status'   => [
                'wc-processing',
                'wc-' . self::STATUS_PACKED,
            ],
            'orderby'  => 'ID',
            'order'    => 'ASC',
            'return'   => 'ids',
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
     * Moves the order forward only:
     * WMS "Hotovo" → Zabaleno, carrier took over → Na cestě. Never backwards, nothing else.
     */
    private function update_wc_order_status ( WC_Order $order, array $data ): array
    {
        $old_status      = $order->get_status();
        $status          = $this->normalize_remote_status_key($data['status'] ?? '');
        $shipping_status = $this->normalize_remote_status_key($data['shipping_status'] ?? '');
        $result          = [
            'new_status' => '',
            'old_status' => $old_status,
        ];

        if ( !in_array($old_status, [ 'processing', self::STATUS_PACKED ], true) ) {
            return $result;
        }

        $carrier_has_it = in_array($shipping_status, $this->carrier_statuses, true)
                          || in_array($status, $this->carrier_statuses, true);

        if ( $carrier_has_it ) {
            $order->update_status(
                self::STATUS_IN_TRANSIT,
                sprintf('WMS: %s', '' !== $shipping_status ? $shipping_status : $status)
            );
            $result['new_status'] = self::STATUS_IN_TRANSIT;

            return $result;
        }

        if ( '' !== $shipping_status && 'rpd' !== $shipping_status ) {
            $this->log(
                'info',
                'Unmapped WMS delivery status.',
                [
                    'order_number'    => $this->prefix . $order->get_order_number(),
                    'status'          => $status,
                    'shipping_status' => $shipping_status,
                ]
            );
        }

        if ( 'processing' === $old_status && in_array($status, $this->done_status_aliases, true) ) {
            $order->update_status(self::STATUS_PACKED, sprintf('WMS: %s', $status));
            $result['new_status'] = self::STATUS_PACKED;
        }

        return $result;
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
