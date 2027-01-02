<?php

/**
 * "WMS" column in the orders list: shows which orders are in the WMS.
 * Uses only data stored with the order (last status check), never calls the WMS.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Order_Column
{
    private const COLUMN = 'flash_wms';

    public function add_column ( $columns ): array
    {
        $result = [];

        foreach ( is_array($columns) ? $columns : [] as $key => $label ) {
            $result[$key] = $label;

            if ( 'order_status' === $key ) {
                $result[self::COLUMN] = __('WMS', 'flash-services');
            }
        }

        // The status column may be removed by another plugin.
        return $result + [ self::COLUMN => __('WMS', 'flash-services') ];
    }

    /**
     * @param string       $column
     * @param WC_Order|int $order Order object (HPOS) or post ID (legacy storage).
     */
    public function render_column ( $column, $order ): void
    {
        if ( self::COLUMN !== $column ) {
            return;
        }

        $order = $order instanceof WC_Order ? $order : wc_get_order($order);

        if ( !$order instanceof WC_Order ) {
            return;
        }

        [ $state, $icon, $text ] = self::get_state($order);

        printf(
            '<span class="fs-wms-icon fs-wms-icon--%1$s dashicons dashicons-%2$s" title="%3$s" aria-hidden="true"></span><span class="screen-reader-text">%3$s</span>',
            esc_attr($state),
            esc_attr($icon),
            esc_attr($text)
        );

        $suffix = self::get_resend_suffix($order);

        if ( '' !== $suffix ) {
            echo '<span class="fs-wms-suffix" title="' . esc_attr($text) . '">' . esc_html($suffix) . '</span>';
        }
    }

    /**
     * "-2", "-3", … when the order follows a repeated shipment, otherwise an empty string.
     */
    public static function get_resend_suffix ( WC_Order $order ): string
    {
        $prefix = (string)get_option('flash_shipping_order_prefix', '');
        $base   = Flash_Services_Order_Sync::get_wms_base_number($order, $prefix);
        $number = Flash_Services_Order_Sync::get_tracked_number($order, $prefix);

        // The prefix is optional: it may have changed since the order was sent.
        $pattern = '/^(?:' . preg_quote($base, '/') . '|[A-Za-z]*' . preg_quote((string)$order->get_order_number(), '/') . ')(-\d+)$/';

        return preg_match($pattern, $number, $matches) ? $matches[1] : '';
    }

    /**
     * @return array{0:string, 1:string, 2:string} State, dashicon and tooltip.
     */
    public static function get_state ( WC_Order $order ): array
    {
        $number = Flash_Services_Order_Sync::get_tracked_number($order, (string)get_option('flash_shipping_order_prefix', ''));

        if ( '' !== (string)$order->get_meta(Flash_Services_Order::META_SENT, true) ) {
            $synced_at = Flash_Services_Order_Sync::get_synced_at($order);
            $checked   = $synced_at ? ' ' . sprintf(__('Kontrola %s.', 'flash-services'), wp_date('j. n. Y H:i', $synced_at)) : '';

            if ( '' !== (string)$order->get_meta(Flash_Services_Order_Sync::META_WMS_MISSING, true) ) {
                return [ 'missing', 'dismiss', sprintf(__('Výdejka %s ve WMS není (byla odeslaná, pak smazaná). Automaticky se znovu nepošle.', 'flash-services'), $number) . $checked ];
            }

            if ( '' !== (string)$order->get_meta(Flash_Services_Order_Sync::META_PROBLEM, true) && $order->has_status([ 'arrival-shipment', 'to_pick' ]) ) {
                return [ 'missing', 'flag', sprintf(__('DPD: zásilka nejspíš čeká na výdejním místě (výdejka %s). Další stav plugin nastaví sám.', 'flash-services'), $number) . $checked ];
            }

            $code  = (string)$order->get_meta(Flash_Services_Order_Sync::META_WMS_STATUS, true);
            $label = Flash_Services_Admin::WMS_STATUS_LABELS[$code] ?? $code;

            return [ 'ok', 'yes-alt', sprintf(__('Ve WMS: výdejka %s', 'flash-services'), $number) . ( '' !== $label ? ' – ' . $label : '' ) . '.' . $checked ];
        }

        $hold = $order->has_status([ 'cancelled', 'refunded', 'failed' ]) ? '' : Flash_Services_B2B::get_hold_reason($order);

        if ( '' !== $hold ) {
            $icons = [
                Flash_Services_B2B::HOLD_SPLIT   => [ 'missing', 'randomize' ],
                Flash_Services_B2B::HOLD_CARRIER => [ 'missing', 'car' ],
            ];

            [ $state, $icon ] = $icons[$hold] ?? [ 'none', 'minus' ];

            // Waiting for the carrier matters only for orders that are to be shipped.
            if ( Flash_Services_B2B::HOLD_CARRIER !== $hold || $order->has_status([ 'processing', 'on-hold' ]) ) {
                return [ $state, $icon, Flash_Services_B2B::get_hold_message($hold) ];
            }

            return [ 'none', 'minus', __('Do WMS neodesláno.', 'flash-services') ];
        }

        $error = (string)$order->get_meta(Flash_Services_Order::META_SEND_ERROR, true);

        if ( '' !== $error && $order->has_status([ 'processing', 'on-hold' ]) ) {
            return [ 'error', 'warning', sprintf(__('Neodesláno do WMS: %s', 'flash-services'), $error) ];
        }

        if ( $order->has_status('processing') ) {
            return [ 'waiting', 'clock', __('Čeká na odeslání do WMS.', 'flash-services') ];
        }

        return [ 'none', 'minus', __('Do WMS neodesláno.', 'flash-services') ];
    }
}
