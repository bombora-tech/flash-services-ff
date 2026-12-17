<?php

/**
 * Registers the custom order status "Vráceno na sklad" (wc-vraceno-na-sklad)
 * used when the carrier returns the parcel to the sender.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Order_Statuses
{
    public const RETURNED = 'wc-vraceno-na-sklad';

    public function register_post_status (): void
    {
        if ( get_post_status_object(self::RETURNED) ) {
            return;
        }

        register_post_status(
            self::RETURNED,
            [
                'label'                     => _x('Vráceno na sklad', 'Order status', 'flash-services'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: number of orders */
                'label_count'               => _n_noop(
                    'Vráceno na sklad <span class="count">(%s)</span>',
                    'Vráceno na sklad <span class="count">(%s)</span>',
                    'flash-services'
                ),
            ]
        );
    }

    /**
     * Adds the status to WooCommerce's list (after "Dokončeno") unless another plugin already did.
     */
    public function add_to_order_statuses ( $statuses ): array
    {
        $statuses = is_array($statuses) ? $statuses : [];

        if ( isset($statuses[self::RETURNED]) ) {
            return $statuses;
        }

        $result = [];

        foreach ( $statuses as $key => $label ) {
            $result[$key] = $label;

            if ( 'wc-completed' === $key ) {
                $result[self::RETURNED] = _x('Vráceno na sklad', 'Order status', 'flash-services');
            }
        }

        if ( !isset($result[self::RETURNED]) ) {
            $result[self::RETURNED] = _x('Vráceno na sklad', 'Order status', 'flash-services');
        }

        return $result;
    }

    /**
     * Adds "Změnit stav na Vráceno na sklad" to the bulk actions of the order list.
     */
    public function add_bulk_action ( $actions ): array
    {
        $actions = is_array($actions) ? $actions : [];
        $actions['mark_vraceno-na-sklad'] = __('Změnit stav na Vráceno na sklad', 'flash-services');

        return $actions;
    }

    /**
     * Gives the status its own colour in the order list.
     */
    public function print_admin_styles (): void
    {
        echo '<style>.order-status.status-vraceno-na-sklad{background:#f8dda7;color:#94660c}</style>';
    }
}
