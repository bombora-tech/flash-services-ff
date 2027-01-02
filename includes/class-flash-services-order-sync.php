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
    /** Time of the last check written by versions before 1.8.1; now see SYNCED_AT_OPTION. */
    public const META_SYNCED_AT           = '_flash_wms_synced_at';
    public const META_SYNC_ERROR          = '_flash_wms_sync_error';
    /** Set when the order was sent but the last check did not find it in the WMS (deleted there). */
    public const META_WMS_MISSING         = '_flash_wms_missing';
    /** WMS sales order number this order follows (re-shipments use e.g. "80747-2"). */
    public const META_WMS_NUMBER          = '_flash_wms_number';
    /** Unclear return of a DPD parcel, "<WMS number>|<code>|<time first seen>". */
    public const META_PROBLEM             = '_flash_wms_delivery_problem';
    /** WMS number whose final outcome (delivered / returned) was already applied to the order. */
    public const META_FINAL_NUMBER        = '_flash_wms_final_number';

    private const MAX_RESHIPMENT_SUFFIX = 9;

    /**
     * Times of the last check: order ID => timestamp. Kept outside the order on purpose: any order save sends
     * the "order updated" webhook, so a check that found nothing new must not touch the order.
     */
    private const SYNCED_AT_OPTION = 'flash_shipping_synced_at';
    private const SYNCED_AT_KEEP   = 30 * DAY_IN_SECONDS;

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
        'arr', 'pfd', 'dep', 'att', 'cus',
        'arrived', 'prepared_for_departure', 'departed', 'in_transit', 'on_the_way', 'shipped',
    ];

    /**
     * The parcel waits at a pickup point → "K vyzvednutí" (the customer gets an e-mail).
     * On shops without this status it falls back to "Na cestě".
     */
    private $pickup_statuses = [ 'rfp', 'ready_for_pickup', 'to_pick' ];

    /**
     * Delivered to the customer → "Doručeno" (status chosen in the settings).
     */
    private $delivered_statuses = [ 'del', 'delivered' ];

    /**
     * The parcel is on its way back or already back → "Vráceno na sklad" (status chosen in the settings).
     * rej = Rejected, pb = Posted back, ret = Returned, rpa = Reverse packet arrived.
     * Exception: "pb" of DPD, see is_unclear_return().
     */
    private $returned_statuses = [ 'rej', 'pb', 'ret', 'rpa', 'returned', 'rejected' ];

    /**
     * For DPD the WMS reports "pb" also when the parcel only waits at a pickup point (checked against DPD tracking
     * on 30 Dec 2026: 3 of 4 orders). "pb" of PPL and DHL is a real return. A DPD parcel counts as returned
     * when "pb" lasts longer than DPD keeps parcels at a pickup point.
     */
    private const UNCLEAR_RETURN_CODE = 'pb';
    private const UNCLEAR_RETURN_WAIT = 10 * DAY_IN_SECONDS;

    private const STATUS_PACKED     = 'zabaleno';
    private const STATUS_IN_TRANSIT = 'arrival-shipment';
    private const STATUS_TO_PICK    = 'to_pick';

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
                    'order_id'     => $order->get_id(),
                    'order_number' => $result['order_number'],
                    'message'      => $result['message'],
                    'missing'      => 404 === $this->get_last_status_code(),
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
        $base_number  = $this->get_base_number($order);
        $order_number = self::get_tracked_number($order, $this->prefix);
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

        // Orders sent before the prefix changed in the settings (e.g. "CZ80912" vs. "80912").
        if ( !$remote_data && 404 === $this->get_last_status_code() ) {
            $not_found_message = $this->get_error_status();
            $sent_number       = self::get_sent_number_from_notes($order);

            if ( '' !== $sent_number && $sent_number !== $order_number ) {
                $remote_data = $this->fetch_remote_order_by_number($sent_number);
            }

            if ( $remote_data ) {
                $order->add_order_note(sprintf('WMS: stavy se načítají z výdejky %1$s (pod číslem %2$s ve WMS není).', $sent_number, $order_number));
                $order->update_meta_data(self::META_WMS_NUMBER, $sent_number);
                $order_number           = $sent_number;
                $result['order_number'] = $sent_number;
            }
        }

        if ( !$remote_data ) {
            $result['result']  = 'failed';
            $result['message'] = $this->get_error_status() ?: ( $not_found_message ?? 'Remote order was not found.' );

            $order->update_meta_data(self::META_SYNC_ERROR, $result['message']);

            // Only a clear "not found" counts; an outage says nothing about the order.
            if ( 404 === $this->get_last_status_code() && Flash_Services_Order::was_sent($order) ) {
                $order->update_meta_data(self::META_WMS_MISSING, 'yes');
            }

            $order->save_meta_data();
            self::mark_synced($order->get_id());

            return $result;
        }

        // The final outcome of this WMS order was already applied and the order was re-opened by hand
        // (e.g. back to "Zpracovává se" for a re-shipment) – look for the newer WMS order "číslo-2", "-3", …
        $reshipment_message = '';

        // Moved back from "Vráceno na sklad" to e.g. "Na cestě" (not "Zpracovává se"): the same parcel is still on its way.
        if ( !$order->has_status('processing') && $this->is_unclear_return($order, $remote_data)
             && $order_number === (string)$order->get_meta(self::META_FINAL_NUMBER, true) ) {
            $order->delete_meta_data(self::META_FINAL_NUMBER);
        }

        if ( $this->is_final_remote($remote_data)
             && $order_number === (string)$order->get_meta(self::META_FINAL_NUMBER, true) ) {
            $newer = $this->find_newer_reshipment($base_number, $order_number);

            if ( $newer ) {
                $order->add_order_note(sprintf('WMS: sleduje se nová výdejka %1$s (místo %2$s).', $newer['number'], $order_number));
                $order_number = $newer['number'];
                $remote_data  = $newer['data'];
                $order->update_meta_data(self::META_WMS_NUMBER, $order_number);
                $result['order_number'] = $order_number;
            } else {
                $reshipment_message = sprintf(
                    'Výdejka %1$s je už uzavřená (doručeno / vráceno). Nová výdejka %2$s ve WMS zatím není – stav objednávky se nemění.',
                    $order_number,
                    $base_number . '-' . $this->get_next_reshipment_suffix($base_number, $order_number)
                );
            }
        }

        $result['wms_status']          = $this->normalize_remote_status_key($remote_data['status'] ?? '');
        $result['wms_shipping_status'] = $this->normalize_remote_status_key($remote_data['shipping_status'] ?? '');

        $order->delete_meta_data(self::META_WMS_MISSING);
        $order->update_meta_data(self::META_WMS_STATUS, $result['wms_status']);
        $order->update_meta_data(self::META_WMS_SHIPPING_STATUS, $result['wms_shipping_status']);
        self::mark_synced($order->get_id());

        if ( '' !== $reshipment_message ) {
            $order->update_meta_data(self::META_SYNC_ERROR, $reshipment_message);
            $order->save_meta_data();

            $result['result']  = 'skipped';
            $result['message'] = $reshipment_message;

            return $result;
        }

        $order->delete_meta_data(self::META_SYNC_ERROR);
        $order->save_meta_data();

        if ( $this->should_skip_order($remote_data) ) {
            $result['result'] = 'skipped';

            return $result;
        }

        $this->update_shipment_meta($order, $remote_data);
        $this->track_unclear_return($order, $order_number, $remote_data);
        $status_change = $this->update_wc_order_status($order, $remote_data);

        $result['new_status'] = $status_change['new_status'] ?? '';

        if ( '' !== $result['new_status'] && $this->is_final_remote($remote_data) ) {
            $order->update_meta_data(self::META_FINAL_NUMBER, $order_number);
            $order->save_meta_data();

            if ( self::get_returned_status() === $result['new_status'] ) {
                $this->notify_return($order, $order_number);
            }
        }

        return $result;
    }

    /**
     * Remembers when the order was last checked, without saving the order.
     */
    private static function mark_synced ( int $order_id ): void
    {
        $times = get_option(self::SYNCED_AT_OPTION, []);
        $times = is_array($times) ? $times : [];
        $limit = time() - self::SYNCED_AT_KEEP;

        $times[$order_id] = time();

        update_option(
            self::SYNCED_AT_OPTION,
            array_filter($times, static fn( $time ) => (int)$time >= $limit),
            false
        );
    }

    /**
     * Time of the last check of the order, 0 when it was not checked yet.
     */
    public static function get_synced_at ( WC_Order $order ): int
    {
        $times = get_option(self::SYNCED_AT_OPTION, []);

        return max(
            is_array($times) ? (int)( $times[$order->get_id()] ?? 0 ) : 0,
            (int)$order->get_meta(self::META_SYNCED_AT, true)
        );
    }

    /**
     * When an order leaves a final status (delivered / returned) for a status the sync follows,
     * its current WMS number is recorded as closed, so the sync looks for a re-shipment instead
     * of moving the order back.
     */
    public static function mark_reopened_order ( $order_id, string $from, string $to, $order = null ): void
    {
        $final_statuses = [ self::get_delivered_status(), self::get_returned_status() ];
        $open_statuses  = [ 'processing', self::STATUS_PACKED, self::STATUS_IN_TRANSIT, self::STATUS_TO_PICK ];

        if ( !in_array($from, $final_statuses, true) || !in_array($to, $open_statuses, true) ) {
            return;
        }

        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);

        if ( !$order ) {
            return;
        }

        $number = self::get_tracked_number($order, (string)get_option('flash_shipping_order_prefix', ''));

        // For an unclear DPD return moved back to e.g. "Na cestě" the next check removes this again.
        $order->update_meta_data(self::META_FINAL_NUMBER, $number);
        $order->save_meta_data();
    }

    /**
     * Number the order was last sent under, read from the note written after sending.
     */
    public static function get_sent_number_from_notes ( WC_Order $order ): string
    {
        if ( !function_exists('wc_get_order_notes') ) {
            return '';
        }

        // Newest first.
        foreach ( wc_get_order_notes([ 'order_id' => $order->get_id(), 'type' => 'internal' ]) as $note ) {
            if ( preg_match('/WMS: objednávka odeslána (?:znovu jako |\(výdejka )([A-Za-z0-9_-]+)/u', (string)$note->content, $matches) ) {
                return $matches[1];
            }
        }

        return '';
    }

    /**
     * WMS number of the original order, e.g. prefix + "80747".
     */
    private function get_base_number ( WC_Order $order ): string
    {
        return self::get_wms_base_number($order, $this->prefix);
    }

    /**
     * WMS number of the original order. Orders numbered by Bombora Manager (unique across shops)
     * go to the WMS under exactly that number; the prefix is only for older orders, which use their ID.
     */
    public static function get_wms_base_number ( WC_Order $order, string $prefix ): string
    {
        $number = (string)$order->get_order_number();

        if ( '' === $prefix ) {
            return $number;
        }

        $own = is_callable([ '\\Bombora\\Manager\\Order_Numbers', 'own_number' ])
            ? \Bombora\Manager\Order_Numbers::own_number($order)
            : (string)$order->get_meta('_bombora_order_number', true);

        if ( '' === $own || $own !== $number ) {
            return $prefix . $number;
        }

        // Already sent as prefix + new number (before 1.8.0): keep that series, incl. "-2".
        $saved = trim((string)$order->get_meta(self::META_WMS_NUMBER, true));

        return preg_match('/^' . preg_quote($prefix . $number, '/') . '(-\d+)?$/', $saved) ? $prefix . $number : $number;
    }

    /**
     * WMS number the order currently follows: the saved one, or the original number.
     */
    public static function get_tracked_number ( WC_Order $order, string $prefix = '' ): string
    {
        $saved = trim((string)$order->get_meta(self::META_WMS_NUMBER, true));

        return '' !== $saved ? $saved : self::get_wms_base_number($order, $prefix);
    }

    /**
     * True for a DPD parcel with "pb".
     */
    private function has_unclear_code ( WC_Order $order, array $data ): bool
    {
        $codes = [
            $this->normalize_remote_status_key($data['shipping_status'] ?? ''),
            $this->normalize_remote_status_key($data['status'] ?? ''),
        ];

        return in_array(self::UNCLEAR_RETURN_CODE, $codes, true) && 'dpd' === $this->order_tracking->detect_carrier_for_order($order);
    }

    /**
     * True while such a parcel may only wait at a pickup point; false once the waiting time is over.
     */
    private function is_unclear_return ( WC_Order $order, array $data ): bool
    {
        if ( !$this->has_unclear_code($order, $data) ) {
            return false;
        }

        $since = self::get_unclear_since($order);

        return 0 === $since || time() - $since < self::UNCLEAR_RETURN_WAIT;
    }

    /**
     * Time when the unclear "pb" was first seen, 0 when there is none.
     */
    public static function get_unclear_since ( WC_Order $order ): int
    {
        $parts = explode('|', (string)$order->get_meta(self::META_PROBLEM, true));

        // Values saved by 1.9.2 and 1.9.3 have no time.
        return self::UNCLEAR_RETURN_CODE === ( $parts[1] ?? '' ) ? (int)( $parts[2] ?? 0 ) : 0;
    }

    /**
     * Starts or ends the waiting for an unclear DPD return. One order note, no e-mail, nothing to do by hand.
     */
    private function track_unclear_return ( WC_Order $order, string $order_number, array $data ): void
    {
        $saved = (string)$order->get_meta(self::META_PROBLEM, true);

        // The marker stays after the waiting time is over: it holds the time the decision is based on.
        if ( !$this->has_unclear_code($order, $data) ) {
            if ( '' !== $saved ) {
                $order->delete_meta_data(self::META_PROBLEM);
                $order->save_meta_data();
            }

            return;
        }

        if ( 0 !== self::get_unclear_since($order) && 0 === strpos($saved, $order_number . '|') ) {
            return;
        }

        $order->update_meta_data(self::META_PROBLEM, $order_number . '|' . self::UNCLEAR_RETURN_CODE . '|' . time());
        $order->save_meta_data();

        // Already explained by the note of 1.9.2 / 1.9.3.
        if ( '' === $saved ) {
            $order->add_order_note(sprintf(
                'WMS: kód %1$s u DPD (výdejka %2$s) – zásilka nejspíš čeká na výdejním místě. Stav se zatím nemění a zákazníkovi nic nejde. Doručení i vrácení plugin nastaví sám; když kód vydrží 10 dní, považuje zásilku za vrácenou.',
                self::UNCLEAR_RETURN_CODE,
                $order_number
            ));
        }
    }

    /**
     * Informs the shop that a parcel is coming back. The status is already set and the customer informed.
     */
    private function notify_return ( WC_Order $order, string $order_number ): void
    {
        $to = trim((string)get_option('flash_shipping_alert_email', ''));
        $to = is_email($to) ? $to : (string)get_option('admin_email');

        if ( '' === $to ) {
            return;
        }

        wp_mail(
            $to,
            sprintf('[%1$s] Objednávka %2$s se vrací na sklad', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $order->get_order_number()),
            sprintf(
                "Dopravce vrací zásilku s objednávkou %1\$s (výdejka %2\$s). Stav objednávky plugin nastavil sám na „%3\$s“, včetně e-mailu zákazníkovi, pokud je pro tento stav zapnutý.\n\n%4\$s",
                $order->get_order_number(),
                $order_number,
                wc_get_order_status_name($order->get_status()),
                $order->get_edit_order_url()
            )
        );
    }

    /**
     * True when the WMS reports delivery or return (the end of this shipment).
     */
    private function is_final_remote ( array $data ): bool
    {
        $codes = array_filter([
            $this->normalize_remote_status_key($data['shipping_status'] ?? ''),
            $this->normalize_remote_status_key($data['status'] ?? ''),
        ]);

        return (bool)array_intersect($codes, array_merge($this->delivered_statuses, $this->returned_statuses));
    }

    /**
     * Finds the newest re-shipment "<base>-2" … "<base>-9" after the current number.
     *
     * @return array{number:string, data:array}|null
     */
    private function get_next_reshipment_suffix ( string $base_number, string $current_number ): int
    {
        if ( preg_match('/^' . preg_quote($base_number, '/') . '-(\d+)$/', $current_number, $matches) ) {
            return (int)$matches[1] + 1;
        }

        return 2;
    }

    private function find_newer_reshipment ( string $base_number, string $current_number ): ?array
    {
        $start = $this->get_next_reshipment_suffix($base_number, $current_number);
        $found = null;

        for ( $suffix = $start; $suffix <= self::MAX_RESHIPMENT_SUFFIX; $suffix++ ) {
            $number = $base_number . '-' . $suffix;
            $data   = $this->fetch_remote_order_by_number($number);

            if ( !$data ) {
                break;
            }

            $found = [ 'number' => $number, 'data' => $data ];
        }

        return $found;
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
            // Only orders that can still move forward:
            // Zpracovává se → Zabaleno → Na cestě → Doručeno / Vráceno na sklad.
            // Delivered and returned orders leave the queue, so every open order is checked in each run.
            'status'   => [
                'wc-processing',
                'wc-' . self::STATUS_PACKED,
                'wc-' . self::STATUS_IN_TRANSIT,
                'wc-' . self::STATUS_TO_PICK,
            ],
            'orderby'  => 'ID',
            'order'    => 'ASC',
            'return'   => 'ids',
        ];

        $order_ids = array_values(array_filter(array_map('absint', wc_get_orders($args))));
        $order_ids = array_values(array_unique(array_merge($order_ids, $this->get_sent_on_hold_ids())));

        // Wholesale: spirits shipped by S & V STOCK are not in this WMS.
        if ( class_exists('ZG_B2B_SV_Stock') ) {
            $order_ids = array_values(array_filter($order_ids, static function ( $order_id ) {
                $order = wc_get_order($order_id);

                return $order instanceof WC_Order && Flash_Services_B2B::HOLD_SV !== Flash_Services_B2B::get_hold_reason($order);
            }));
        }
        $run_id    = strtolower(wp_generate_password(20, false, false));

        set_transient(self::SNAPSHOT_TRANSIENT_PREFIX . $run_id, $order_ids, self::SNAPSHOT_LIFETIME);

        return [ 'run_id' => $run_id, 'order_ids' => $order_ids ];
    }

    /**
     * Orders put on hold after they were sent (e.g. waiting for the customer). Checked only so that
     * the orders list shows whether they are in the WMS; their status is never changed.
     *
     * @return int[]
     */
    private function get_sent_on_hold_ids (): array
    {
        $orders = wc_get_orders([
            'type'         => 'shop_order',
            'limit'        => -1,
            'status'       => [ 'wc-on-hold' ],
            'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
        ]);

        $ids = [];

        foreach ( is_array($orders) ? $orders : [] as $order ) {
            if ( $order instanceof WC_Order && '' !== (string)$order->get_meta(Flash_Services_Order::META_SENT, true) ) {
                $ids[] = $order->get_id();
            }
        }

        return $ids;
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
     * Hotovo → Zabaleno, carrier took over → Na cestě, at a pickup point → K vyzvednutí, delivered → Doručeno,
     * on its way back or back in the warehouse → Vráceno na sklad. Never backwards.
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

        $ranks = [
            'processing'             => 0,
            self::STATUS_PACKED      => 1,
            self::STATUS_IN_TRANSIT  => 2,
            self::STATUS_TO_PICK     => 3,
        ];

        if ( !isset($ranks[$old_status]) ) {
            return $result;
        }

        $codes  = array_filter([ $shipping_status, $status ]);
        $target = '';

        if ( $this->is_unclear_return($order, $data) ) {
            return $result; // See track_unclear_return().
        }

        if ( array_intersect($codes, $this->returned_statuses) ) {
            $target = self::get_returned_status();
        } elseif ( array_intersect($codes, $this->delivered_statuses) ) {
            $target = self::get_delivered_status();
        } elseif ( array_intersect($codes, $this->pickup_statuses) ) {
            $has_status = !function_exists('wc_get_order_statuses') || array_key_exists('wc-' . self::STATUS_TO_PICK, wc_get_order_statuses());
            $target     = $has_status ? self::STATUS_TO_PICK : self::STATUS_IN_TRANSIT;
        } elseif ( array_intersect($codes, $this->carrier_statuses) ) {
            $target = self::STATUS_IN_TRANSIT;
        } elseif ( 'rpd' === $shipping_status && self::STATUS_PACKED === $old_status && in_array($status, $this->done_status_aliases, true)
                   && 'messenger' === $this->order_tracking->detect_carrier_for_order($order) ) {
            // Messenger keeps "rpd" in the WMS until the delivery day although the courier already has the parcel.
            // Only from "Zabaleno", so the customer first gets the e-mail about packing.
            $target = self::STATUS_IN_TRANSIT;
        } elseif ( in_array($status, $this->done_status_aliases, true) ) {
            $target = self::STATUS_PACKED;
        }

        if ( '' !== $shipping_status && 'rpd' !== $shipping_status && 'can' !== $shipping_status
             && !array_intersect([ $shipping_status ], array_merge($this->returned_statuses, $this->delivered_statuses, $this->pickup_statuses, $this->carrier_statuses)) ) {
            $this->log(
                'info',
                'Unmapped WMS delivery status.',
                [
                    'order_number'    => $this->get_base_number($order),
                    'status'          => $status,
                    'shipping_status' => $shipping_status,
                ]
            );
        }

        if ( '' === $target || $target === $old_status ) {
            return $result;
        }

        // Statuses outside the workflow (Doručeno, Vráceno na sklad) are final, so they always move forward.
        $target_rank = $ranks[$target] ?? 4;

        if ( $target_rank <= $ranks[$old_status] ) {
            return $result;
        }

        // WooCommerce turns an unknown status into "pending" – never let that happen
        // (e.g. when the snippet registering Zabaleno / Na cestě is switched off).
        if ( function_exists('wc_get_order_statuses') && !array_key_exists('wc-' . $target, wc_get_order_statuses()) ) {
            $this->log(
                'warning',
                'Target order status is not registered, status left unchanged.',
                [
                    'order_number' => $this->get_base_number($order),
                    'target'       => 'wc-' . $target,
                ]
            );

            return $result;
        }

        $order->update_status($target, sprintf('WMS: %s', '' !== $shipping_status ? $shipping_status : $status));
        $result['new_status'] = $target;

        return $result;
    }

    /**
     * Order status (without "wc-") set when the WMS reports delivery. Default: Dokončeno.
     */
    public static function get_delivered_status (): string
    {
        return self::get_status_option('flash_shipping_delivered_status', 'wc-completed');
    }

    /**
     * Order status (without "wc-") set when the parcel comes back. Default: Vráceno na sklad.
     */
    public static function get_returned_status (): string
    {
        return self::get_status_option('flash_shipping_returned_status', 'wc-vraceno-na-sklad');
    }

    private static function get_status_option ( string $option, string $default ): string
    {
        $value = (string)get_option($option, $default);

        if ( function_exists('wc_get_order_statuses') && !array_key_exists($value, wc_get_order_statuses()) ) {
            $value = $default;
        }

        return preg_replace('/^wc-/', '', $value);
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
