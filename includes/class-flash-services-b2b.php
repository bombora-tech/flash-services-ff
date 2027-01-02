<?php

/**
 * Wholesale shop (Bombora B2B Agent): spirits are shipped by S & V STOCK from its tax warehouse,
 * everything else by VonTom. Spirits must never get to the VonTom WMS.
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

    private const META_SV_ORDER = '_zg_sv_order';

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
        }

        return (string)apply_filters('flash_services_hold_reason', $reason, $order);
    }

    public static function get_hold_message ( string $reason ): string
    {
        if ( self::HOLD_SV === $reason ) {
            return __('Lihoviny expeduje S & V STOCK, do WMS VonTom se neposílají.', 'flash-services');
        }

        if ( self::HOLD_SPLIT === $reason ) {
            return __('Objednávka obsahuje lihoviny. Nejdřív je oddělte do objednávky pro S & V STOCK, zbytek se pak do WMS odešle sám.', 'flash-services');
        }

        return __('Objednávka se do WMS neposílá.', 'flash-services');
    }
}
