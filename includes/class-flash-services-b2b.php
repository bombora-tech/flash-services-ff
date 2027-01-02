<?php

/**
 * Wholesale shop (Bombora B2B Agent): spirits are shipped by S & V STOCK from its tax warehouse,
 * everything else by VonTom. Spirits must never get to the VonTom WMS.
 *
 * The shop has one general shipping method ("Doprava"): the carrier is chosen by hand for each order.
 *
 * Does nothing on shops without the B2B Agent.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_B2B
{
    /** The whole order is shipped by S & V STOCK. */
    public const HOLD_SV    = 'sv';
    /** The order still contains spirits; it is sent after they are split off in the B2B Agent. */
    public const HOLD_SPLIT = 'split';

    /** The shipping method has no WMS carrier and nobody has chosen one for the order yet. */
    public const HOLD_CARRIER = 'carrier';

    /** ID of the WMS shipping type chosen by hand for the order. */
    public const META_CARRIER = '_flash_wms_carrier';

    private const META_SV_ORDER = '_zg_sv_order';

    public static function is_wholesale_shop (): bool
    {
        return class_exists('ZG_B2B_SV_Stock');
    }

    /**
     * Why the order must not be sent to the WMS now, an empty string when it may be sent.
     */
    public static function get_hold_reason ( WC_Order $order ): string
    {
        $reason = '';

        if ( 'yes' === (string)$order->get_meta(self::META_SV_ORDER, true) ) {
            $reason = self::HOLD_SV;
        } elseif ( class_exists('ZG_B2B_SV_Stock') && method_exists('ZG_B2B_SV_Stock', 'sv_items')
                   && ZG_B2B_SV_Stock::enabled() && ZG_B2B_SV_Stock::sv_items($order) ) {
            $reason = self::HOLD_SPLIT;
        } elseif ( self::is_wholesale_shop() && !Flash_Services_Order::has_carrier($order) ) {
            $reason = self::HOLD_CARRIER;
        }

        return (string)apply_filters('flash_services_hold_reason', $reason, $order);
    }

    public static function get_hold_message ( string $reason ): string
    {
        if ( self::HOLD_SV === $reason ) {
            return __('Lihoviny expeduje S & V STOCK, do WMS VonTom se neposílají.', 'flash-services');
        }

        if ( self::HOLD_SPLIT === $reason ) {
            return __('Objednávka obsahuje lihoviny. Nejdřív je oddělte do objednávky pro S & V STOCK, zbytek se pak do WMS odešle sám (nebo po výběru dopravce).', 'flash-services');
        }

        if ( self::HOLD_CARRIER === $reason ) {
            return __('Čeká na výběr dopravce. Vyberte ho v objednávce v rámečku Flash WMS a klikněte na „Odeslat do WMS“.', 'flash-services');
        }

        return __('Objednávka se do WMS neposílá.', 'flash-services');
    }
}
